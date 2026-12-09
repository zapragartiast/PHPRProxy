# PHP Reverse Proxy for Node.js on cPanel

Since the EasyApache 4 hardening update, cPanel no longer allows the `[P]` (mod_proxy)
flag in per-directory `.htaccess`, so rules like
`RewriteRule ^(.*)$ http://localhost:3000/$1 [P]` now return **403 Forbidden**.
This project swaps that for a plain internal rewrite to `proxy.php`, which forwards the
request to your Node.js app (PM2) over cURL.

```mermaid
flowchart LR
    B[Browser] -- HTTPS --> A["Apache / LiteSpeed<br/>(cPanel)"]
    A -- internal rewrite --> P[proxy.php]
    P -- cURL --> N["Node.js (PM2)<br/>127.0.0.1:3000"]
```

## Layout

| File           | Purpose |
|----------------|---------|
| `proxy.php`    | The proxy itself (streams requests and responses). |
| `config.php`   | Upstream address and options. |
| `.htaccess`    | Routes every request to `proxy.php` (no `[P]`). |
| `.user.ini`    | PHP settings: raw request bodies for uploads, no output buffering. |
| `ws.php`       | WebSocket bridge (SSE + POST ⇄ native WebSocket to Node). |
| `ws-client.js` | Browser-side `window.WebSocket` shim (auto-injected). |
| `example/`     | Socket.IO test app with an automated test page ([guide](example/README.md)). **Do not** upload it to `public_html`. |

## Installation

1. Run your Node app under PM2, bound to loopback:
   ```bash
   PORT=3000 pm2 start app.js --name myapp
   ```
   ```bash
   pm2 save
   ```
2. Upload `proxy.php`, `config.php`, `.htaccess`, `.user.ini`, `ws.php` and `ws-client.js`
   to the document root of the domain/subdomain (e.g. `public_html/` or `public_html/app/`).
   Remove any leftover `index.html` / `index.php`.
3. Adjust `config.php` (at minimum, `upstream`).
4. Make sure the **curl** extension is enabled (cPanel › *Select PHP Version* / *MultiPHP*).
5. Hit the domain in a browser. `.user.ini` changes can take up to 5 minutes to kick in.

To get the real client IP and scheme in Node, enable *trust proxy* — in Express:
`app.set('trust proxy', 'loopback')`.

## Multiple domains, different ports

A single proxy install can front several domains/subdomains, each pointing at a different
PM2 app. Populate `routes` in `config.php`:

```php
'upstream' => null,   // reject unknown domains (421), or set a URL to use as the fallback
'routes' => [
    'example.com, www.example.com' => 'http://127.0.0.1:3000',
    'api.example.com'              => 'http://127.0.0.1:4000',
    'admin.example.com'            => ['upstream' => 'http://127.0.0.1:5000', 'timeout' => 60],
    '*.example.net'                => 'http://127.0.0.1:6000',
],
```

- Precedence: exact name → longest wildcard (`*.a.example.com` beats `*.example.com`)
  → default `upstream`. `*.example.net` does **not** match the apex `example.net`.
- An array value can override any option for that domain (`timeout`, `preserve_host`,
  `unix_socket`, `base_path`, …).
- Routing keys off the real `Host` header, never `X-Forwarded-Host`, so a client can't
  steer its request into another app.
- On cPanel, point every routed domain's document root at the same directory
  (cPanel › *Domains* › tick *Share document root*, or edit its *Document Root*). Domains
  with their own document root just get their own copy of the proxy.

## WebSocket

Apache + PHP-FPM can't pass through `Upgrade: websocket`, so the proxy bridges it:

```mermaid
flowchart LR
    B[Browser]
    subgraph PHP [PHP workers]
        C["ws.php<br/>connect worker"]
        S["ws.php<br/>send request"]
    end
    N[Node.js]

    B -- "EventSource GET /__wsproxy/connect" --> C
    B -- "fetch POST /__wsproxy/send" --> S
    S -. unix socket .-> C
    C <== native WebSocket ==> N
```

- The proxy injects `<script src="/__wsproxy/client.js">` at the top of `<head>` on every
  HTML page. It replaces `window.WebSocket` for `ws(s)://` URLs on the same host; anything
  cross-origin keeps using the browser's native implementation.
- **No app changes required**: `new WebSocket('/chat')`, the `ws` package server-side,
  Socket.IO, etc. Node still receives a genuine WebSocket connection (with cookies,
  `Origin`, `Sec-WebSocket-Protocol`, `X-Forwarded-For`).
- Supported: text and binary frames (`ArrayBuffer`, typed arrays, `Blob`), subprotocols,
  `close(code, reason)`, ping/pong, fragmented messages, strict message ordering.
  When a tab goes away, Node sees a `1001` close within roughly `ws_heartbeat` seconds.
- With auto-injection off (`'ws_inject_client' => false`), add the tag yourself before
  any app script: `<script src="/__wsproxy/client.js"></script>` (prefixed with the base
  path when mounted in a subdirectory).

Options in `config.php`: `websocket`, `ws_inject_client`, `ws_path`, `ws_ipc_dir`,
`ws_heartbeat`, `ws_max_message`.

**Bridge caveats**

- Every open WebSocket pins **one PHP worker** for its whole lifetime, plus a short POST
  per batch of browser → server messages. Budget for CloudLinux *Entry Processes* and
  PHP-FPM `pm.max_children` accordingly.
- Browser → server latency is a bit higher than native WebSocket (one POST per batch).
  Server → browser stays real-time.
- Over HTTP/1.1 browsers cap connections at 6 per host and each bridged socket holds one.
  Enable HTTP/2 (usually on by default with SSL on cPanel) if users keep many tabs open.
- If the host reaps long-running PHP workers (`request_terminate_timeout`), the socket
  drops with `1006`; clients like Socket.IO reconnect on their own.
- Requires `stream_socket_server` / `stream_socket_client` (Unix sockets). If the temp
  dir isn't usable, point `ws_ipc_dir` outside `public_html`, e.g. `/home/USER/tmp/ws`.
- Only the page's `window.WebSocket` is patched; WebSockets opened inside Web Workers are not.
- Under a Content-Security-Policy, `script-src` must allow `'self'`.
- HTML responses that get the injected script are requested from Node uncompressed
  (Apache's mod_deflate can still compress them); every other asset keeps Node's compression.

## Features

- All HTTP methods, query strings, cookies, and the `Authorization` header (PHP-FPM included).
- Streamed request bodies – large uploads aren't capped by `upload_max_filesize` when
  `enable_post_data_reading = Off`. There's a multipart-rebuild fallback when that setting
  can't be changed.
- Streamed responses: large downloads, SSE (`text/event-stream`), long-polling.
- gzip/br from Node is passed through untouched.
- `X-Forwarded-For/Proto/Host/Port`, `X-Real-IP`, `X-Forwarded-Prefix`.
- `Location` rewriting (`http://127.0.0.1:3000/x` → `https://domain/x`) and stripping of
  `Set-Cookie; Domain=localhost`.
- Subdirectory mounts (`/app` is stripped before forwarding).
- 502 (Node down) and 504 (timeout) pages; details go to `error_log`.
- Unix socket upstreams (`unix_socket` in the config).

## Limitations

- WebSocket goes through the bridge (see **WebSocket**), not a direct connection.
- Every in-flight request occupies a PHP worker. Long-lived connections (SSE) count
  against CloudLinux *Entry Processes* too.
- Paths containing `%2F` are rejected by Apache before PHP sees them (`AllowEncodedSlashes Off`).
- The multipart fallback (when `enable_post_data_reading` stays On) is lossy: bounded by
  `upload_max_filesize`/`post_max_size`, PHP mangles dots/spaces in field names to `_`,
  and field order may change.
- SSE can be held back by buffering in front of PHP; see the `no-gzip` options in `.htaccess`.

## Troubleshooting

| Symptom | Fix |
|---------|-----|
| 502 Bad Gateway | Check `pm2 status` and the port in `config.php`; temporarily set `'debug' => true`. |
| 421 Misdirected Request | Domain isn't in `routes` and the default `upstream` is `null`. |
| WebSocket closes immediately with `1006` | Check `error_log`: Node rejected the handshake, wrong port, or the Unix socket couldn't be created (set `ws_ipc_dir`). |
| WebSocket connects but messages from Node lag | Something buffers in front of PHP; make sure the `SetEnvIf … no-gzip` block in `.htaccess` is active. |
| `WebSocket.__phpProxyShim` is undefined in the console | The shim didn't load: check your CSP, or add the `<script>` tag manually. |
| A domain serves the wrong app | Check the spelling of the `routes` keys; an exact match always beats a wildcard. |
| 500 Internal Server Error | Check *Errors* in cPanel; drop the `<IfModule mod_php…>` blocks from `.htaccess` if the host rejects them. |
| Upload fails / 413 | Make sure `.user.ini` is in effect (`enable_post_data_reading = Off`), or set it via *MultiPHP INI Editor*. |
| Redirects point to `127.0.0.1:3000` | `rewrite_location` must be `true`; add any other host names to `upstream_aliases`. |
| Node always sees 127.0.0.1 as the client IP | Enable `trust proxy` in the Node app. |

> The supported alternative: many cPanel (CloudLinux) hosts ship **Setup Node.js App**
> (Passenger), which needs no proxy at all — worth checking before going the PM2 route.
