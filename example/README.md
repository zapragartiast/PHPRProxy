# Socket.IO test app for the PHP Reverse Proxy

A small Node.js app (Socket.IO 4) with an automated test page. Use it to verify the proxy
– HTTP, long-polling, and the WebSocket bridge — on your host before deploying the real app.

```
example/
├── server.js              # HTTP + Socket.IO server
├── public/index.html      # test page (test suite, chat, header inspector)
├── ecosystem.config.js    # PM2 config
└── package.json
```

## Running on cPanel

1. Upload `example/` **outside** `public_html`, e.g. `/home/USER/socketio-example`.
2. From cPanel's Terminal / SSH:
   ```bash
   cd ~/socketio-example
   ```
   ```bash
   npm install --omit=dev
   ```
   ```bash
   pm2 start ecosystem.config.js
   ```
   ```bash
   pm2 save
   ```
3. Make sure `upstream` in the proxy's `config.php` matches `PORT` in
   `ecosystem.config.js` (default `http://127.0.0.1:3000`).
4. Open your domain and hit **Run all tests**, or go straight to
   `https://your-domain/?autorun`.

Every test should **PASS**, and the status card should read *Transport: websocket* and
*WebSocket shim: active*.

## Running locally (no Apache)

PHP's built-in server needs several workers, since each bridged WebSocket pins one:

```bash
cd example && npm install && PORT=3000 node server.js
```

In another terminal, from the proxy directory (set `'base_path' => ''` in `config.php`):

```bash
PHP_CLI_SERVER_WORKERS=8 php -d enable_post_data_reading=0 -S 127.0.0.1:8080 proxy.php
```

Then open `http://127.0.0.1:8080/?autorun`.

## Test coverage

| Test | What it proves |
|------|----------------|
| Default connection | Socket.IO starts on polling and successfully upgrades to WebSocket through the bridge. |
| WebSocket-only / polling-only | Each transport works on its own. |
| Text echo + ack | JSON objects, Unicode, emoji and newlines round-trip intact. |
| Binary payload | A `Uint8Array` goes out and comes back as an identical `ArrayBuffer`. |
| Large message (1 MB) | Large payloads aren't truncated. |
| Server push | Unsolicited server events arrive, in order. |
| Ordering of 100 messages | Back-to-back browser messages reach the server in order. |
| Broadcast (room) | Two separate connections receive each other's messages. |
| Average latency | Mean round trip of a single acknowledgement. |
| Proxy headers | `X-Forwarded-For`, `X-Forwarded-Proto` and cookies reach Node. |

Tests 4–11 deliberately use `transports: ['websocket']` so the WebSocket path is the one
under test.

If you open the page against Node directly (bypassing the proxy), the shim shows as
*inactive* and the header test reports a **WARN**. That's expected.

## Notes

- Use PM2 `fork` mode with a single instance. Socket.IO in cluster mode needs sticky sessions.
- When the proxy is mounted in a subdirectory (e.g. `public_html/app/`), open it with the
  trailing slash (`/app/`), the page uses a relative `socket.io/` path and adapts automatically.
- `/health` returns a small JSON status for quick checks:
  `curl https://your-domain/health`.
