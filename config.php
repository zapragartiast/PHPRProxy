<?php
/**
 * PHP Reverse Proxy configuration.
 * Returns an array — produces no output if requested directly.
 */
return [
    // DEFAULT upstream: the Node.js (PM2) app on this same host.
    // Used when the request's domain doesn't match any entry in 'routes'.
    // Set to null to reject unknown domains with 421.
    // No trailing slash.
    'upstream' => 'http://127.0.0.1:3000',

    // Per-domain routing to different ports.
    // Key:   domain name. Comma-separate several, or use a wildcard "*.example.com"
    //        (any subdomain — NOT example.com itself).
    //        Precedence: exact match > longest wildcard > default 'upstream'.
    // Value: upstream URL string, OR an array overriding any option in this file
    //        for that domain (upstream, unix_socket, timeout, preserve_host, base_path, ...).
    // All of these domains must share the same document root (where proxy.php lives).
    'routes' => [
        // 'example.com, www.example.com' => 'http://127.0.0.1:3000',
        // 'api.example.com'              => 'http://127.0.0.1:4000',
        // 'admin.example.com'            => ['upstream' => 'http://127.0.0.1:5000', 'timeout' => 60],
        // '*.example.net'                => ['upstream' => 'http://localhost', 'unix_socket' => '/home/USER/app.sock'],
    ],

    // Optional: Unix socket path if the Node app listens on a socket instead of a port,
    // e.g. '/home/USERNAME/app/app.sock'. Leave null for plain TCP.
    'unix_socket' => null,

    // Mount point of the proxy.
    //   null   = auto-detect from proxy.php's location (e.g. "/app" for public_html/app/)
    //   ''     = domain root
    //   '/app' = explicit
    'base_path' => null,

    // true  = "/app/users" reaches Node as "/users"
    // false = forwarded verbatim as "/app/users"
    'strip_base_path' => true,

    // true  = forward the original Host header (e.g. example.com) to Node.
    // false = use the upstream host (127.0.0.1:3000).
    'preserve_host' => true,

    // Rewrite upstream Location / Set-Cookie headers
    // (e.g. "http://127.0.0.1:3000/login" -> "https://example.com/login").
    'rewrite_location' => true,

    // Extra host names treated as the upstream when rewriting Location.
    'upstream_aliases' => ['localhost', '127.0.0.1', '[::1]'],

    // Trust client-supplied X-Forwarded-Proto/Host/Port. Enable ONLY when Apache sits
    // behind a trusted proxy (Cloudflare, cPanel's ea-nginx). When false, they are
    // overwritten with the actual connection details.
    // (X-Forwarded-For is always appended with the client IP, per convention.)
    'trust_forwarded_headers' => false,

    // Timeouts, in seconds.
    'connect_timeout' => 5,
    'timeout'         => 300,   // 0 = unlimited (useful for SSE / long-polling)

    // Read/write buffer size, in bytes.
    'buffer_size' => 65536,

    // ---- WebSocket --------------------------------------------------------
    // Shared hosting can't forward native WebSocket upgrades, so the proxy bridges them:
    // browser <-SSE + POST-> PHP <-native WebSocket-> Node.js.
    // App code keeps using `new WebSocket(...)` / Socket.IO unchanged.
    'websocket' => true,

    // Auto-inject <script src=".../__wsproxy/client.js"> into HTML pages.
    // Turn off if you add that tag to <head> yourself.
    'ws_inject_client' => true,

    // Bridge endpoint path (relative to the base path). Never forwarded to Node.
    'ws_path' => '/__wsproxy',

    // Directory for the inter-process Unix sockets. null = <tmp>/prws-<uid>.
    // Full socket path must stay under ~100 chars.
    'ws_ipc_dir' => null,

    // SSE heartbeat interval (seconds) — keeps idle connections from being reaped
    // and is how client disconnects get detected.
    'ws_heartbeat' => 15,

    // Max size of a single message from Node, in bytes.
    'ws_max_message' => 16777216,

    // Include cURL error details on 502/504 pages. Keep off in production.
    'debug' => false,
];
