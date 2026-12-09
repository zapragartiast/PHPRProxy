<?php
/**
 * WebSocket bridge for the PHP Reverse Proxy.
 *
 * Apache/PHP-FPM on shared hosting can't pass through "Upgrade: websocket", so the
 * browser loads a shim (ws-client.js) that replaces window.WebSocket:
 *
 *   Browser ──SSE  GET  {ws_path}/connect──> ws.php ══ native WebSocket ══> Node.js
 *   Browser ──POST      {ws_path}/send────> ws.php ──unix socket──┘ (connect worker)
 *
 * The "connect" worker owns the upstream WebSocket for the lifetime of the session,
 * relays Node -> browser frames as SSE events, and accepts browser -> Node messages
 * that /send hands over through a local Unix socket.
 */

const PR_WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

/**
 * @param string $action  client.js | connect | send
 * @param array  $req     request context built by proxy.php
 */
function pr_ws_handle(string $action, array $req): void
{
    switch ($action) {
        case 'client.js':
            pr_ws_serve_client();
            break;
        case 'connect':
            pr_ws_connect($req);
            break;
        case 'send':
            pr_ws_send($req);
            break;
        default:
            pr_fail(404, 'Not Found', '', false);
    }
    exit;
}

/* ------------------------------------------------------------------------
 * GET {ws_path}/client.js — browser-side WebSocket shim.
 * --------------------------------------------------------------------- */
function pr_ws_serve_client(): void
{
    $file = __DIR__ . '/ws-client.js';
    if (!is_file($file)) {
        pr_fail(404, 'Not Found', 'ws-client.js is missing.', true);
    }
    $etag = '"' . md5_file($file) . '"';
    header_remove();
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        return;
    }
    header('Content-Length: ' . filesize($file));
    readfile($file);
}

/* ------------------------------------------------------------------------
 * GET {ws_path}/connect?path=/socket&protocols=a,b  (EventSource)
 * --------------------------------------------------------------------- */
function pr_ws_connect(array $req): void
{
    $config = $req['config'];
    ignore_user_abort(true);                      // detect aborts ourselves so we can clean up
    @set_time_limit(0);

    $path = (string) ($_GET['path'] ?? '/');
    if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x20\x7f]/', $path)) {
        pr_fail(400, 'Bad Request', 'Invalid "path" parameter.', true);
    }
    if ($req['stripBase']) {
        $path = pr_strip_base($path, $req['basePath']);
    }
    $protocols = [];
    foreach (explode(',', (string) ($_GET['protocols'] ?? '')) as $p) {
        $p = trim($p);
        if ($p !== '' && preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $p)) {
            $protocols[] = $p;
        }
    }

    // SSE headers + 2 KB of padding to push past any intermediary buffers.
    header_remove();
    http_response_code(200);
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-store, no-transform');
    header('X-Accel-Buffering: no');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    echo ':' . str_repeat(' ', 2048) . "\nretry: 86400000\n\n";
    flush();

    $closeEvent = static function (int $code, string $reason, bool $clean, bool $error = false): void {
        pr_ws_event('c', json_encode(['code' => $code, 'reason' => $reason, 'wasClean' => $clean, 'error' => $error]));
    };

    // 1. WebSocket handshake with Node.
    $hs = pr_ws_open_upstream($config, $path, $protocols, $req);
    if (isset($hs['error'])) {
        error_log("[php-reverse-proxy] WebSocket {$path} failed: {$hs['error']}");
        $closeEvent(1006, '', false, true);
        return;
    }
    $up = $hs['socket'];

    // 2. Unix socket that receives messages from the /send endpoint.
    $sid      = bin2hex(random_bytes(16));
    $dir      = pr_ws_ipc_dir($config);
    pr_ws_gc($dir);
    $sockPath = pr_ws_sock_path($dir, $sid);
    $old      = umask(0077);
    $ipc      = @stream_socket_server('unix://' . $sockPath, $errno, $errstr);
    umask($old);
    if (!$ipc) {
        error_log("[php-reverse-proxy] WebSocket: cannot create unix socket {$sockPath}: {$errstr}");
        pr_ws_write($up, pr_ws_frame(8, pack('n', 1011)));
        fclose($up);
        $closeEvent(1011, 'proxy ipc unavailable', false, true);
        return;
    }
    register_shutdown_function(static function () use ($sockPath) {
        @unlink($sockPath);
    });

    pr_ws_event('o', json_encode(['sid' => $sid, 'protocol' => $hs['protocol'], 'extensions' => '']));

    // 3. Main loop.
    $maxMsg    = (int) ($config['ws_max_message'] ?? 16777216);
    $heartbeat = max(5, (int) ($config['ws_heartbeat'] ?? 15));
    $buf       = $hs['rest'];                    // frame bytes that arrived with the handshake
    $frag      = null;
    $fragOp    = 0;
    $clients   = [];                             // id => [resource, buffer]
    $lastBeat  = time();
    $closing   = false;                          // browser initiated close; awaiting Node's reply
    $deadline  = 0;
    $result    = null;                           // [code, reason, wasClean] once finished

    while ($result === null) {
        // Drain every complete frame in the buffer.
        while ($result === null && ($f = pr_ws_parse_frame($buf)) !== null) {
            [$fin, $op, $payload] = $f;
            if (strlen($payload) > $maxMsg || ($frag !== null && strlen($frag) + strlen($payload) > $maxMsg)) {
                pr_ws_write($up, pr_ws_frame(8, pack('n', 1009)));
                $result = [1009, 'message too big', false];
                break;
            }
            if ($op === 0x0) {                   // continuation
                if ($frag === null) {
                    continue;
                }
                $frag .= $payload;
                if ($fin) {
                    pr_ws_deliver($fragOp, $frag);
                    $frag = null;
                }
            } elseif ($op === 0x1 || $op === 0x2) {
                if ($fin) {
                    pr_ws_deliver($op, $payload);
                } else {
                    $frag   = $payload;
                    $fragOp = $op;
                }
            } elseif ($op === 0x8) {             // close
                $code   = strlen($payload) >= 2 ? unpack('n', substr($payload, 0, 2))[1] : 1005;
                $reason = strlen($payload) > 2 ? substr($payload, 2) : '';
                if (!$closing) {                 // Node initiated: echo the close frame
                    pr_ws_write($up, pr_ws_frame(8, $code === 1005 ? '' : pack('n', $code)));
                }
                $result = [$code, $reason, true];
            } elseif ($op === 0x9) {             // ping -> pong
                pr_ws_write($up, pr_ws_frame(0xA, $payload));
            }
        }
        if ($result !== null) {
            break;
        }

        $read = [$up, $ipc];
        foreach ($clients as $c) {
            $read[] = $c[0];
        }
        $w = $e = null;
        $n = @stream_select($read, $w, $e, 1, 0);
        if ($n === false) {
            $result = [1006, '', false];
            break;
        }

        foreach ($read as $s) {
            if ($s === $up) {
                $d = fread($up, 65536);
                if ($d === '' || $d === false) {
                    if (feof($up)) {
                        $result = $closing ? [1000, '', false] : [1006, '', false];
                        break;
                    }
                    continue;
                }
                $buf .= $d;
            } elseif ($s === $ipc) {
                $c = @stream_socket_accept($ipc, 0);
                if ($c) {
                    $clients[(int) $c] = [$c, ''];
                }
            } else {
                $id = (int) $s;
                $d  = fread($s, 65536);
                if ($d !== '' && $d !== false) {
                    $clients[$id][1] .= $d;
                }
                if (feof($s)) {                  // sender finished writing: process the batch
                    $ok = true;
                    foreach (pr_ws_parse_records($clients[$id][1]) as [$type, $data]) {
                        if ($closing) {
                            break;
                        }
                        if ($type === 't') {
                            $ok = pr_ws_write($up, pr_ws_frame(1, $data)) && $ok;
                        } elseif ($type === 'b') {
                            $ok = pr_ws_write($up, pr_ws_frame(2, $data)) && $ok;
                        } elseif ($type === 'c') {
                            $ok       = pr_ws_write($up, pr_ws_frame(8, $data)) && $ok;
                            $closing  = true;
                            $deadline = time() + 5;
                        }
                    }
                    @fwrite($s, $ok ? "\x01" : "\x00");   // ACK is what guarantees ordering
                    fclose($s);
                    unset($clients[$id]);
                }
            }
        }
        if ($result !== null) {
            break;
        }

        if (time() - $lastBeat >= $heartbeat) {
            echo ": ping\n\n";
            flush();
            $lastBeat = time();
        }
        if (connection_aborted()) {              // browser closed the EventSource
            pr_ws_write($up, pr_ws_frame(8, pack('n', 1001)));
            $result = null;
            break;
        }
        if ($closing && time() > $deadline) {
            $result = [1006, '', false];
        }
    }

    foreach ($clients as $c) {
        @fwrite($c[0], "\x00");
        @fclose($c[0]);
    }
    @fclose($ipc);
    @fclose($up);
    @unlink($sockPath);
    if ($result !== null && !connection_aborted()) {
        $closeEvent($result[0], $result[1], $result[2]);
    }
}

/* ------------------------------------------------------------------------
 * POST {ws_path}/send?sid=...   body: [["t","text"],["b","base64"],["c",1000,"reason"]]
 * --------------------------------------------------------------------- */
function pr_ws_send(array $req): void
{
    if ($req['method'] !== 'POST') {
        pr_ws_reply(405);
    }
    $sid = (string) ($_GET['sid'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $sid)) {
        pr_ws_reply(400);
    }
    $items = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($items)) {
        pr_ws_reply(400);
    }

    $payload = '';
    foreach ($items as $it) {
        if (!is_array($it) || !isset($it[0])) {
            continue;
        }
        if ($it[0] === 't') {
            $d = (string) ($it[1] ?? '');
        } elseif ($it[0] === 'b') {
            $d = base64_decode((string) ($it[1] ?? ''), true);
            if ($d === false) {
                pr_ws_reply(400);
            }
        } elseif ($it[0] === 'c') {
            $code = isset($it[1]) ? (int) $it[1] : null;
            $d    = $code === null ? '' : pack('n', $code) . substr((string) ($it[2] ?? ''), 0, 123);
        } else {
            continue;
        }
        $payload .= $it[0] . pack('N', strlen($d)) . $d;
    }

    $path = pr_ws_sock_path(pr_ws_ipc_dir($req['config']), $sid);
    $c    = @stream_socket_client('unix://' . $path, $errno, $errstr, 3);
    if (!$c) {
        if (in_array($errno, [61, 111], true)) {  // ECONNREFUSED: stale socket from a dead worker
            @unlink($path);
        }
        pr_ws_reply(410);
    }
    stream_set_timeout($c, 10);
    pr_ws_write($c, $payload);
    stream_socket_shutdown($c, STREAM_SHUT_WR);
    $ack = fread($c, 1);
    fclose($c);
    pr_ws_reply($ack === "\x01" ? 204 : 502);
}

/* ========================================================================
 * Helpers
 * ===================================================================== */

/**
 * Open a client-side WebSocket connection to the upstream.
 * @return array{socket?: resource, rest?: string, protocol?: string, error?: string}
 */
function pr_ws_open_upstream(array $config, string $path, array $protocols, array $req): array
{
    $u      = parse_url(rtrim((string) $config['upstream'], '/'));
    $scheme = strtolower($u['scheme'] ?? 'http');
    $host   = $u['host'] ?? '127.0.0.1';
    $port   = $u['port'] ?? ($scheme === 'https' ? 443 : 80);
    $prefix = rtrim($u['path'] ?? '', '/');

    $addr = !empty($config['unix_socket'])
        ? 'unix://' . $config['unix_socket']
        : ($scheme === 'https' ? 'tls://' : 'tcp://') . $host . ':' . $port;
    $s = @stream_socket_client($addr, $errno, $errstr, (float) $config['connect_timeout']);
    if (!$s) {
        return ['error' => "connect {$addr}: {$errstr}"];
    }
    stream_set_timeout($s, max(5, (int) $config['connect_timeout']));

    $key  = base64_encode(random_bytes(16));
    $hostHeader = !empty($config['preserve_host'])
        ? $req['publicHost']
        : $host . (isset($u['port']) ? ':' . $u['port'] : '');
    $lines = [
        "GET {$prefix}{$path} HTTP/1.1",
        'Host: ' . $hostHeader,
        'Upgrade: websocket',
        'Connection: Upgrade',
        'Sec-WebSocket-Key: ' . $key,
        'Sec-WebSocket-Version: 13',
    ];
    if ($protocols) {
        $lines[] = 'Sec-WebSocket-Protocol: ' . implode(', ', $protocols);
    }
    foreach (['cookie', 'authorization', 'user-agent', 'accept-language', 'origin'] as $lc) {
        if (isset($req['headers'][$lc])) {
            $lines[] = $req['headers'][$lc][0] . ': ' . $req['headers'][$lc][1];
        }
    }
    if (!isset($req['headers']['origin'])) {
        $lines[] = 'Origin: ' . $req['publicProto'] . '://' . $req['publicHost'];
    }
    foreach ($req['forwarded'] as $line) {
        $lines[] = $line;
    }
    pr_ws_write($s, implode("\r\n", $lines) . "\r\n\r\n");

    $resp = '';
    while (($pos = strpos($resp, "\r\n\r\n")) === false) {
        $d = fread($s, 8192);
        if ($d === '' || $d === false) {
            $timedOut = stream_get_meta_data($s)['timed_out'];
            fclose($s);
            return ['error' => $timedOut ? 'handshake timed out' : 'connection closed during handshake'];
        }
        $resp .= $d;
        if (strlen($resp) > 65536) {
            fclose($s);
            return ['error' => 'handshake response headers too large'];
        }
    }
    $head  = substr($resp, 0, $pos);
    $rest  = substr($resp, $pos + 4);
    $hl    = explode("\r\n", $head);
    if (!preg_match('#^HTTP/1\.[01] 101\b#', $hl[0])) {
        fclose($s);
        return ['error' => 'upstream replied "' . $hl[0] . '"'];
    }
    $hdr = [];
    foreach (array_slice($hl, 1) as $l) {
        if (($p = strpos($l, ':')) !== false) {
            $hdr[strtolower(trim(substr($l, 0, $p)))] = trim(substr($l, $p + 1));
        }
    }
    if (($hdr['sec-websocket-accept'] ?? '') !== base64_encode(sha1($key . PR_WS_GUID, true))) {
        fclose($s);
        return ['error' => 'invalid Sec-WebSocket-Accept'];
    }
    stream_set_timeout($s, 86400);
    return ['socket' => $s, 'rest' => $rest, 'protocol' => $hdr['sec-websocket-protocol'] ?? ''];
}

/** Build a client frame (client-to-server frames must be masked, RFC 6455 §5.3). */
function pr_ws_frame(int $opcode, string $payload): string
{
    $len = strlen($payload);
    $h   = chr(0x80 | $opcode);
    if ($len < 126) {
        $h .= chr(0x80 | $len);
    } elseif ($len < 65536) {
        $h .= chr(0x80 | 126) . pack('n', $len);
    } else {
        $h .= chr(0x80 | 127) . pack('J', $len);
    }
    $mask = random_bytes(4);
    return $h . $mask . ($len ? $payload ^ substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len) : '');
}

/** Pop one complete frame off the buffer. @return array{0: bool, 1: int, 2: string}|null */
function pr_ws_parse_frame(string &$buf): ?array
{
    $bl = strlen($buf);
    if ($bl < 2) {
        return null;
    }
    $b0  = ord($buf[0]);
    $b1  = ord($buf[1]);
    $len = $b1 & 0x7F;
    $off = 2;
    if ($len === 126) {
        if ($bl < 4) {
            return null;
        }
        $len = unpack('n', substr($buf, 2, 2))[1];
        $off = 4;
    } elseif ($len === 127) {
        if ($bl < 10) {
            return null;
        }
        $len = unpack('J', substr($buf, 2, 8))[1];
        $off = 10;
    }
    $mask = '';
    if ($b1 & 0x80) {
        if ($bl < $off + 4) {
            return null;
        }
        $mask = substr($buf, $off, 4);
        $off += 4;
    }
    if ($bl < $off + $len) {
        return null;
    }
    $payload = (string) substr($buf, $off, $len);
    $buf     = (string) substr($buf, $off + $len);
    if ($mask !== '' && $len) {
        $payload ^= substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len);
    }
    return [($b0 & 0x80) !== 0, $b0 & 0x0F, $payload];
}

/** Relay a Node message to the browser as an SSE event. */
function pr_ws_deliver(int $op, string $payload): void
{
    if ($op === 0x1) {
        pr_ws_event('t', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    } else {
        pr_ws_event('b', base64_encode($payload));
    }
}

function pr_ws_event(string $event, string $data): void
{
    echo "event: {$event}\ndata: {$data}\n\n";
    flush();
}

/** IPC record layout: [type: 1 byte][length: uint32 BE][data]. */
function pr_ws_parse_records(string $buf): array
{
    $out = [];
    $off = 0;
    $bl  = strlen($buf);
    while ($off + 5 <= $bl) {
        $len   = unpack('N', substr($buf, $off + 1, 4))[1];
        $out[] = [$buf[$off], (string) substr($buf, $off + 5, $len)];
        $off  += 5 + $len;
    }
    return $out;
}

function pr_ws_write($s, string $data): bool
{
    $total = strlen($data);
    $done  = 0;
    while ($done < $total) {
        $n = @fwrite($s, $done ? substr($data, $done) : $data);
        if ($n === false || $n === 0) {
            return false;
        }
        $done += $n;
    }
    return true;
}

function pr_ws_ipc_dir(array $config): string
{
    $dir = $config['ws_ipc_dir'] ?? null;
    if (!$dir) {
        $id  = function_exists('posix_geteuid') ? (string) posix_geteuid() : substr(md5(__DIR__), 0, 8);
        $dir = rtrim(sys_get_temp_dir(), '/') . '/prws-' . $id;
    }
    $dir = rtrim((string) $dir, '/');
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

/**
 * Reap sockets left behind by workers that died abruptly (killed / FPM restart).
 * A socket is considered dead when nothing accepts on it.
 */
function pr_ws_gc(string $dir): void
{
    foreach ((array) glob($dir . '/*.s') as $file) {
        if (!is_string($file) || @filemtime($file) > time() - 60) {
            continue;
        }
        $c = @stream_socket_client('unix://' . $file, $errno, $errstr, 0.5);
        if ($c) {
            fclose($c);                          // still alive
        } elseif (in_array($errno, [2, 61, 111], true)) {   // ENOENT / ECONNREFUSED
            @unlink($file);
        }
    }
}

function pr_ws_sock_path(string $dir, string $sid): string
{
    // Hashed name: keeps the path short (~104-byte sun_path limit) and doesn't leak the sid.
    return $dir . '/' . substr(hash('sha256', $sid), 0, 24) . '.s';
}

function pr_ws_reply(int $code): void
{
    header_remove();
    http_response_code($code);
    header('Cache-Control: no-store');
    exit;
}
