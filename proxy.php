<?php
/**
 * PHP Reverse Proxy — forwards requests from Apache/LiteSpeed (cPanel) to a
 * Node.js app (PM2) listening on a local port, without mod_proxy's [P] flag.
 *
 * Requires PHP 7.4–8.5 with ext-curl.
 */

$config = require __DIR__ . '/config.php';

/* ------------------------------------------------------------------------
 * 0. Runtime setup: kill output buffering/compression so we can stream.
 * --------------------------------------------------------------------- */
@ini_set('zlib.output_compression', '0');
@ini_set('implicit_flush', '1');
@ini_set('default_mimetype', '');       // don't let PHP inject its default Content-Type
@ini_set('display_errors', '0');
ignore_user_abort(false);
while (ob_get_level() > 0) {
    @ob_end_clean();
}

if (!function_exists('curl_init')) {
    pr_fail(500, 'PHP cURL extension is not enabled.', 'Enable the "curl" extension in cPanel › Select PHP Version.', true);
}

/* ------------------------------------------------------------------------
 * 1. Request info & public-facing connection details.
 * --------------------------------------------------------------------- */
$method   = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$inHeaders = pr_request_headers();                 // [lowercase-name => [Name, value]]
$trust    = !empty($config['trust_forwarded_headers']);

$clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
$isHttps  = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
         || (($_SERVER['REQUEST_SCHEME'] ?? '') === 'https')
         || (($_SERVER['SERVER_PORT'] ?? '') == '443');
$publicProto = $isHttps ? 'https' : 'http';
$publicHost  = $inHeaders['host'][1] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
$publicPort  = (string) ($_SERVER['SERVER_PORT'] ?? ($isHttps ? '443' : '80'));

if ($trust) {
    if (!empty($inHeaders['x-forwarded-proto'][1])) {
        $publicProto = strtolower(trim(explode(',', $inHeaders['x-forwarded-proto'][1])[0]));
    }
    if (!empty($inHeaders['x-forwarded-host'][1])) {
        $publicHost = trim(explode(',', $inHeaders['x-forwarded-host'][1])[0]);
    }
    if (!empty($inHeaders['x-forwarded-port'][1])) {
        $publicPort = trim(explode(',', $inHeaders['x-forwarded-port'][1])[0]);
    }
}

/* ------------------------------------------------------------------------
 * 1b. Resolve the upstream by domain. Always keyed on the real Host header
 *     (never X-Forwarded-Host) so clients can't pick a route themselves.
 * --------------------------------------------------------------------- */
$routeHost = $inHeaders['host'][1] ?? ($_SERVER['SERVER_NAME'] ?? '');
$route     = pr_match_route($routeHost, (array) ($config['routes'] ?? []));
if ($route !== null) {
    $config = array_merge($config, is_array($route) ? $route : ['upstream' => $route]);
}
if (empty($config['upstream'])) {
    pr_fail(421, 'Misdirected Request', 'This domain is not configured on the proxy.', true);
}
$timeout = (int) $config['timeout'];
@set_time_limit($timeout > 0 ? $timeout + 30 : 0);

// Base path: the directory proxy.php lives in, relative to the document root.
$basePath = $config['base_path'];
if ($basePath === null) {
    $basePath = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
}
$basePath = rtrim((string) $basePath, '/');
if ($basePath !== '' && $basePath[0] !== '/') {
    $basePath = '/' . $basePath;
}
$stripBase = !empty($config['strip_base_path']) && $basePath !== '';

/* ------------------------------------------------------------------------
 * 2. Build the upstream URL.
 * --------------------------------------------------------------------- */
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
if ($uri === '' || $uri[0] !== '/') {           // absolute-form: keep path + query only
    $p   = parse_url($uri);
    $uri = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    if ($uri === '' || $uri[0] !== '/') {
        $uri = '/' . $uri;
    }
}
$publicUri = $uri;                               // URI before the base path is stripped
if ($stripBase) {
    $uri = pr_strip_base($uri, $basePath);
}
$upstream    = rtrim((string) $config['upstream'], '/');
$upstreamUrl = $upstream . $uri;

/* ------------------------------------------------------------------------
 * 3. Headers forwarded upstream.
 * --------------------------------------------------------------------- */
$hopByHop = [
    'connection', 'keep-alive', 'proxy-connection', 'proxy-authenticate', 'proxy-authorization',
    'te', 'trailer', 'transfer-encoding', 'upgrade', 'host', 'content-length', 'expect',
    'x-forwarded-for', 'x-forwarded-proto', 'x-forwarded-host', 'x-forwarded-port',
    'x-forwarded-prefix', 'x-real-ip',
];
if (isset($inHeaders['connection'])) {          // headers declared hop-by-hop via Connection
    foreach (explode(',', $inHeaders['connection'][1]) as $h) {
        $hopByHop[] = strtolower(trim($h));
    }
}

$out = [];
foreach ($inHeaders as $lc => [$name, $value]) {
    if (!in_array($lc, $hopByHop, true)) {
        $out[$lc] = $name . ': ' . $value;
    }
}

$xff = $inHeaders['x-forwarded-for'][1] ?? '';
$out['x-forwarded-for']   = 'X-Forwarded-For: ' . ($xff !== '' ? $xff . ', ' : '') . $clientIp;
$out['x-real-ip']         = 'X-Real-IP: ' . (($trust && !empty($inHeaders['x-real-ip'][1])) ? $inHeaders['x-real-ip'][1] : $clientIp);
$out['x-forwarded-proto'] = 'X-Forwarded-Proto: ' . $publicProto;
$out['x-forwarded-host']  = 'X-Forwarded-Host: ' . $publicHost;
$out['x-forwarded-port']  = 'X-Forwarded-Port: ' . $publicPort;
if ($stripBase) {
    $out['x-forwarded-prefix'] = 'X-Forwarded-Prefix: ' . $basePath;
}
if (!empty($config['preserve_host'])) {
    $out['host'] = 'Host: ' . $publicHost;
}
$out['expect'] = 'Expect:';                      // suppress cURL's "100-continue"

/* ------------------------------------------------------------------------
 * 3b. WebSocket: bridge endpoints + shim injection into HTML pages.
 * --------------------------------------------------------------------- */
$wsEnabled = !empty($config['websocket']);
$wsPrefix  = $basePath . '/' . trim((string) ($config['ws_path'] ?? '/__wsproxy'), '/');
$injectWs  = false;

if ($wsEnabled) {
    $publicPath = (string) strtok($publicUri, '?');
    if (strncmp($publicPath, $wsPrefix . '/', strlen($wsPrefix) + 1) === 0) {
        require __DIR__ . '/ws.php';
        $forwarded = [];
        foreach (['x-forwarded-for', 'x-real-ip', 'x-forwarded-proto', 'x-forwarded-host', 'x-forwarded-port', 'x-forwarded-prefix'] as $k) {
            if (isset($out[$k])) {
                $forwarded[] = $out[$k];
            }
        }
        pr_ws_handle(substr($publicPath, strlen($wsPrefix) + 1), [
            'config'      => $config,
            'method'      => $method,
            'headers'     => $inHeaders,
            'forwarded'   => $forwarded,
            'publicProto' => $publicProto,
            'publicHost'  => $publicHost,
            'basePath'    => $basePath,
            'stripBase'   => $stripBase,
        ]);
    }

    // Browser navigations: request an uncompressed body so we can inject the <script>.
    if (!empty($config['ws_inject_client']) && $method === 'GET'
        && stripos($inHeaders['accept'][1] ?? '', 'text/html') !== false) {
        $injectWs = true;
        $out['accept-encoding'] = 'Accept-Encoding: identity';
    }
}

/* ------------------------------------------------------------------------
 * 4. Request body.
 * --------------------------------------------------------------------- */
$bodyStream = null;
$bodyLength = null;                              // null = unknown (chunked)
$contentType = $inHeaders['content-type'][1] ?? '';
$declaredLen = isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] !== '' ? (int) $_SERVER['CONTENT_LENGTH'] : null;
$isChunked   = stripos($inHeaders['transfer-encoding'][1] ?? '', 'chunked') !== false;
$hasBody     = ($declaredLen !== null && $declaredLen > 0) || $isChunked;

if ($hasBody) {
    $postParsed = (bool) ini_get('enable_post_data_reading');
    if ($postParsed && stripos($contentType, 'multipart/form-data') === 0) {
        // PHP already consumed the multipart body, so php://input is empty.
        // Fallback: rebuild it from $_POST and $_FILES.
        [$bodyStream, $bodyLength, $boundary] = pr_rebuild_multipart($declaredLen);
        $out['content-type'] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
    } else {
        $bodyStream = fopen('php://input', 'rb');
        $bodyLength = $isChunked ? null : $declaredLen;
    }
}

/* ------------------------------------------------------------------------
 * 5. cURL setup.
 * --------------------------------------------------------------------- */
$state = ['status' => 0, 'headers' => [], 'sent' => false, 'inject' => false, 'ibuf' => ''];
$ctx = [
    'config'      => $config,
    'publicProto' => $publicProto,
    'publicHost'  => $publicHost,
    'basePath'    => $stripBase ? $basePath : '',
    'upstream'    => $upstream,
    'injectWs'    => $injectWs,
    'wsTag'       => '<script src="' . htmlspecialchars($wsPrefix . '/client.js', ENT_QUOTES) . '"></script>',
];

$ch = curl_init($upstreamUrl);
$opts = [
    CURLOPT_RETURNTRANSFER   => false,
    CURLOPT_HEADER           => false,
    CURLOPT_FOLLOWLOCATION   => false,
    CURLOPT_HTTP_VERSION     => CURL_HTTP_VERSION_1_1,
    CURLOPT_CONNECTTIMEOUT   => (int) $config['connect_timeout'],
    CURLOPT_TIMEOUT          => $timeout,
    CURLOPT_BUFFERSIZE       => (int) ($config['buffer_size'] ?? 65536),
    CURLOPT_HTTPHEADER       => array_values($out),
    CURLOPT_NOPROGRESS       => false,
    // Tear down the upstream request once the client is gone (matters for SSE).
    CURLOPT_XFERINFOFUNCTION => static function () {
        return connection_aborted() ? 1 : 0;
    },
    CURLOPT_HEADERFUNCTION   => static function ($ch, string $line) use (&$state, $ctx) {
        $len  = strlen($line);
        $trim = rtrim($line, "\r\n");
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trim, $m)) {
            $state['status']  = (int) $m[1];
            $state['headers'] = [];
        } elseif ($trim === '') {
            if ($state['status'] >= 200) {       // skip interim 1xx responses
                pr_emit_headers($state, $ctx);
            }
        } elseif (($pos = strpos($trim, ':')) !== false) {
            $state['headers'][] = [trim(substr($trim, 0, $pos)), trim(substr($trim, $pos + 1))];
        }
        return $len;
    },
    CURLOPT_WRITEFUNCTION    => static function ($ch, string $data) use (&$state, $ctx) {
        if (!$state['sent']) {
            pr_emit_headers($state, $ctx);
        }
        $len = strlen($data);
        if ($state['inject']) {                 // hold output until <head> shows up
            $state['ibuf'] .= $data;
            $data = pr_inject_tag($state, $ctx['wsTag'], false);
            if ($data === '') {
                return $len;
            }
        }
        echo $data;
        flush();
        return $len;
    },
];

if (!empty($config['unix_socket'])) {
    $opts[CURLOPT_UNIX_SOCKET_PATH] = (string) $config['unix_socket'];
}

if ($method === 'HEAD') {
    $opts[CURLOPT_NOBODY] = true;
} else {
    $opts[CURLOPT_CUSTOMREQUEST] = $method;
    if ($bodyStream !== null) {
        $opts[CURLOPT_UPLOAD] = true;            // stream the body, never buffer it in memory
        $opts[CURLOPT_INFILE] = $bodyStream;
        if ($bodyLength !== null) {
            $opts[CURLOPT_INFILESIZE] = $bodyLength;
        }
    } elseif (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        $opts[CURLOPT_POSTFIELDS] = '';          // send "Content-Length: 0"
        if (!isset($out['content-type'])) {
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type:'; // stop cURL defaulting to x-www-form-urlencoded
        }
    }
}

curl_setopt_array($ch, $opts);

/* ------------------------------------------------------------------------
 * 6. Execute.
 * --------------------------------------------------------------------- */
$ok = curl_exec($ch);

if ($ok === false) {
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    if ($errno === 42 /* CURLE_ABORTED_BY_CALLBACK */ || connection_aborted()) {
        exit;                                    // client went away
    }
    error_log("[php-reverse-proxy] {$method} {$upstreamUrl} failed: ({$errno}) {$error}");
    if (!$state['sent']) {
        if ($errno === 28 /* CURLE_OPERATION_TIMEDOUT */) {
            pr_fail(504, 'Gateway Timeout', "Upstream did not respond in time. ({$error})", !empty($config['debug']));
        }
        pr_fail(502, 'Bad Gateway', "Could not reach the upstream application. ({$error})", !empty($config['debug']));
    }
    exit;
}

if (!$state['sent']) {
    pr_emit_headers($state, $ctx);              // body-less responses (204, 304, HEAD, ...)
}
if ($state['inject']) {                         // short HTML without a <head>
    echo pr_inject_tag($state, $ctx['wsTag'], true);
}
exit;


/* ========================================================================
 * Helpers
 * ===================================================================== */

/**
 * Collect all request headers as [lowercase => [OriginalName, value]].
 */
function pr_request_headers(): array
{
    $headers = [];
    if (function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $name => $value) {
            $headers[strtolower((string) $name)] = [(string) $name, (string) $value];
        }
    } else {
        foreach ($_SERVER as $key => $value) {
            if (strncmp($key, 'HTTP_', 5) === 0) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[strtolower($name)] = [$name, (string) $value];
            }
        }
        if (!empty($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = ['Content-Type', (string) $_SERVER['CONTENT_TYPE']];
        }
        if (isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] !== '') {
            $headers['content-length'] = ['Content-Length', (string) $_SERVER['CONTENT_LENGTH']];
        }
    }

    // PHP-FPM/CGI tends to drop Authorization; recover it from the env set in .htaccess.
    if (empty($headers['authorization'][1])) {
        unset($headers['authorization']);
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            if (!empty($_SERVER[$k])) {
                $headers['authorization'] = ['Authorization', (string) $_SERVER[$k]];
                break;
            }
        }
        if (!isset($headers['authorization']) && isset($_SERVER['PHP_AUTH_USER'])) {
            $headers['authorization'] = ['Authorization', 'Basic ' . base64_encode($_SERVER['PHP_AUTH_USER'] . ':' . ($_SERVER['PHP_AUTH_PW'] ?? ''))];
        }
    }
    return $headers;
}

/**
 * Strip the base path from a URI ("/app/users?x" -> "/users?x").
 */
function pr_strip_base(string $uri, string $basePath): string
{
    $bl = strlen($basePath);
    if ($bl && strncmp($uri, $basePath, $bl) === 0 && (strlen($uri) === $bl || in_array($uri[$bl], ['/', '?'], true))) {
        $uri = substr($uri, $bl);
        if ($uri === '' || $uri[0] === '?') {
            $uri = '/' . $uri;
        }
    }
    return $uri;
}

/**
 * Insert $tag right after <head ...>. Returns '' while <head> hasn't appeared in
 * the buffer yet (wait for the next chunk), otherwise the HTML ready to flush.
 */
function pr_inject_tag(array &$state, string $tag, bool $final): string
{
    $b = $state['ibuf'];
    if (preg_match('/<head\b[^>]*>/i', $b, $m, PREG_OFFSET_CAPTURE)) {
        $pos = $m[0][1] + strlen($m[0][0]);
    } elseif ($final || strlen($b) > 65536) {
        if ($b === '') {
            $state['inject'] = false;
            return '';
        }
        if (preg_match('/<html\b[^>]*>/i', $b, $m, PREG_OFFSET_CAPTURE)
            || preg_match('/<!doctype[^>]*>/i', $b, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
        } else {
            $pos = 0;
        }
    } else {
        return '';
    }
    $state['inject'] = false;
    $state['ibuf']   = '';
    return substr($b, 0, $pos) . $tag . substr($b, $pos);
}

/**
 * Find the route for a host. Precedence: exact match > longest wildcard.
 *
 * @return string|array|null  route value, or null when nothing matches
 */
function pr_match_route(string $host, array $routes)
{
    $host = strtolower(trim($host));
    $host = rtrim(preg_replace('/:\d+$/', '', $host), '.');   // drop port and trailing dot
    if ($host === '' || !$routes) {
        return null;
    }

    $best    = null;
    $bestLen = -1;
    foreach ($routes as $patterns => $target) {
        foreach (preg_split('/[\s,]+/', strtolower((string) $patterns), -1, PREG_SPLIT_NO_EMPTY) as $p) {
            $p = rtrim($p, '.');
            if ($p === $host) {
                return $target;                                // exact match wins outright
            }
            if (strncmp($p, '*.', 2) === 0) {
                $suffix = substr($p, 1);                       // ".example.com"
                $sl     = strlen($suffix);
                if (strlen($host) > $sl && substr($host, -$sl) === $suffix && $sl > $bestLen) {
                    $best    = $target;
                    $bestLen = $sl;
                }
            }
        }
    }
    return $best;
}

/**
 * Relay the upstream status line and headers to the client (once).
 */
function pr_emit_headers(array &$state, array $ctx): void
{
    if ($state['sent']) {
        return;
    }
    $state['sent'] = true;
    if (headers_sent()) {
        return;
    }

    $skip = ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'te',
             'trailer', 'upgrade', 'proxy-authenticate'];

    // Only inject the WebSocket shim into uncompressed 200 HTML responses.
    if (!empty($ctx['injectWs']) && $state['status'] === 200) {
        $isHtml = false;
        $encoded = false;
        foreach ($state['headers'] as [$name, $value]) {
            $lc = strtolower($name);
            $isHtml  = $isHtml || ($lc === 'content-type' && stripos($value, 'text/html') === 0);
            $encoded = $encoded || ($lc === 'content-encoding' && strtolower($value) !== 'identity');
        }
        if ($isHtml && !$encoded) {
            $state['inject'] = true;
            $skip[] = 'content-length';          // body length changes
        }
    }

    header_remove();
    $isStream = false;
    foreach ($state['headers'] as [$name, $value]) {
        $lc = strtolower($name);
        if (in_array($lc, $skip, true)) {
            continue;
        }
        if (!empty($ctx['config']['rewrite_location'])) {
            if ($lc === 'location' || $lc === 'content-location') {
                $value = pr_rewrite_location($value, $ctx);
            } elseif ($lc === 'set-cookie') {
                $value = preg_replace('/;\s*Domain=\.?(localhost|127\.0\.0\.1|\[::1\])\s*(?=;|$)/i', '', $value);
            }
        }
        if ($lc === 'content-type' && stripos($value, 'text/event-stream') === 0) {
            $isStream = true;
        }
        header($name . ': ' . $value, false);
    }

    if ($isStream) {
        header('X-Accel-Buffering: no');         // tell nginx (ea-nginx) not to buffer
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');      // keep mod_deflate from buffering SSE
        }
    }

    // Set the status LAST: header("Location") in PHP may silently flip it to 302.
    http_response_code($state['status'] >= 100 ? $state['status'] : 502);
    flush();
}

/**
 * Map upstream-local Location values (http://127.0.0.1:3000/x) to the public URL.
 */
function pr_rewrite_location(string $loc, array $ctx): string
{
    $publicBase = $ctx['publicProto'] . '://' . $ctx['publicHost'] . $ctx['basePath'];

    // Root-relative path ("/login") while mounted in a subdirectory.
    if ($ctx['basePath'] !== '' && isset($loc[0]) && $loc[0] === '/' && (!isset($loc[1]) || $loc[1] !== '/')) {
        if (strncmp($loc, $ctx['basePath'] . '/', strlen($ctx['basePath']) + 1) !== 0 && $loc !== $ctx['basePath']) {
            return $ctx['basePath'] . $loc;
        }
        return $loc;
    }

    $u = parse_url($ctx['upstream']);
    if (!$u || empty($u['host'])) {
        return $loc;
    }
    $scheme = strtolower($u['scheme'] ?? 'http');
    $port   = $u['port'] ?? ($scheme === 'https' ? 443 : 80);
    $hosts  = array_unique(array_merge([strtolower($u['host'])], array_map('strtolower', (array) ($ctx['config']['upstream_aliases'] ?? []))));

    foreach ($hosts as $h) {
        $cands = [$scheme . '://' . $h . ':' . $port];
        if (($scheme === 'http' && $port == 80) || ($scheme === 'https' && $port == 443)) {
            $cands[] = $scheme . '://' . $h;
        }
        foreach ($cands as $c) {
            $cl = strlen($c);
            if (strncasecmp($loc, $c, $cl) === 0 && (strlen($loc) === $cl || in_array($loc[$cl], ['/', '?', '#'], true))) {
                $rest = substr($loc, $cl);
                return $publicBase . ($rest === '' ? '/' : $rest);
            }
        }
    }

    // App built an absolute "http://domain" URL while the client is on https.
    if ($ctx['publicProto'] === 'https') {
        $c  = 'http://' . $ctx['publicHost'];
        $cl = strlen($c);
        if (strncasecmp($loc, $c, $cl) === 0 && (strlen($loc) === $cl || in_array($loc[$cl], ['/', '?', '#'], true))) {
            return 'https://' . substr($loc, 7);
        }
    }
    return $loc;
}

/**
 * Fallback: rebuild a multipart/form-data body from $_POST and $_FILES.
 * Only used when enable_post_data_reading = On (see .user.ini).
 *
 * @return array{0: resource, 1: int, 2: string}
 */
function pr_rebuild_multipart(?int $declaredLen): array
{
    // Body exceeded post_max_size: PHP silently discarded all of it.
    if (empty($_POST) && empty($_FILES) && $declaredLen !== null && $declaredLen > pr_ini_bytes((string) ini_get('post_max_size'))) {
        pr_fail(413, 'Payload Too Large', 'Request exceeds PHP post_max_size. Set enable_post_data_reading = Off in .user.ini.', true);
    }

    $boundary = '----PHPReverseProxy' . bin2hex(random_bytes(12));
    $body = fopen('php://temp/maxmemory:' . (4 * 1024 * 1024), 'w+b');

    foreach (pr_flatten($_POST) as [$name, $value]) {
        fwrite($body, "--{$boundary}\r\nContent-Disposition: form-data; name=\"" . pr_q($name) . "\"\r\n\r\n{$value}\r\n");
    }

    $files = [];
    foreach ($_FILES as $field => $info) {
        pr_walk_files($files, (string) $field, $info['name'], $info['type'], $info['tmp_name'], $info['error']);
    }
    foreach ($files as [$name, $filename, $type, $tmp]) {
        fwrite($body, "--{$boundary}\r\nContent-Disposition: form-data; name=\"" . pr_q($name)
            . '"; filename="' . pr_q($filename) . "\"\r\nContent-Type: {$type}\r\n\r\n");
        if ($tmp !== null && ($fh = fopen($tmp, 'rb'))) {
            stream_copy_to_stream($fh, $body);
            fclose($fh);
        }
        fwrite($body, "\r\n");
    }
    fwrite($body, "--{$boundary}--\r\n");

    $len = ftell($body);
    rewind($body);
    return [$body, $len, $boundary];
}

function pr_walk_files(array &$out, string $key, $name, $type, $tmp, $err): void
{
    if (is_array($name)) {
        $isList = array_keys($name) === range(0, count($name) - 1);
        foreach ($name as $k => $n) {
            pr_walk_files($out, $key . '[' . ($isList ? '' : $k) . ']', $n, $type[$k], $tmp[$k], $err[$k]);
        }
        return;
    }
    $err = (int) $err;
    if ($err === UPLOAD_ERR_NO_FILE) {
        $out[] = [$key, '', 'application/octet-stream', null];  // empty file input
        return;
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        pr_fail(413, 'Payload Too Large', 'File exceeds PHP upload_max_filesize. Set enable_post_data_reading = Off in .user.ini.', true);
    }
    if ($err !== UPLOAD_ERR_OK) {
        pr_fail(500, 'Upload Error', 'PHP failed to receive the uploaded file (error ' . $err . ').', true);
    }
    $out[] = [$key, (string) $name, $type !== '' ? (string) $type : 'application/octet-stream', (string) $tmp];
}

function pr_flatten(array $data, string $prefix = ''): array
{
    $out    = [];
    $isList = $prefix !== '' && array_keys($data) === range(0, count($data) - 1);
    foreach ($data as $k => $v) {
        $key = $prefix === '' ? (string) $k : $prefix . '[' . ($isList ? '' : $k) . ']';
        if (is_array($v)) {
            foreach (pr_flatten($v, $key) as $pair) {
                $out[] = $pair;
            }
        } else {
            $out[] = [$key, (string) $v];
        }
    }
    return $out;
}

function pr_q(string $s): string
{
    return str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $s);
}

function pr_ini_bytes(string $v): int
{
    $v = trim($v);
    if ($v === '') {
        return PHP_INT_MAX;
    }
    $n = (int) $v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1024;
        // no break
        case 'm': $n *= 1024;
        // no break
        case 'k': $n *= 1024;
    }
    return $n > 0 ? $n : PHP_INT_MAX;
}

/**
 * Render a minimal error page and terminate.
 */
function pr_fail(int $code, string $title, string $detail, bool $showDetail): void
{
    if (!headers_sent()) {
        header_remove();
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $d = $showDetail ? '<p>' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '</p>' : '';
    echo "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>{$code} {$t}</title></head>"
       . "<body style=\"font-family:system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem\">"
       . "<h1>{$code} {$t}</h1>{$d}</body></html>";
    exit;
}
