/**
 * Socket.IO test app for the PHP Reverse Proxy.
 *
 *   PORT=3000 HOST=127.0.0.1 node server.js
 *
 * Open the page through the proxy and hit "Run all tests".
 */
'use strict';

const http = require('http');
const fs = require('fs');
const path = require('path');
const { Server } = require('socket.io');

const PORT = Number(process.env.PORT) || 3000;
const HOST = process.env.HOST || '127.0.0.1';
const PAGE = path.join(__dirname, 'public', 'index.html');

const log = (...args) => console.log(new Date().toISOString(), ...args);

const server = http.createServer((req, res) => {
  const { pathname } = new URL(req.url, 'http://localhost');

  if (pathname === '/' || pathname === '/index.html') {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' });
    fs.createReadStream(PAGE).pipe(res);
    return;
  }
  if (pathname === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ ok: true, uptime: process.uptime(), clients: io.engine.clientsCount }));
    return;
  }
  res.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' });
  res.end('Not found');
});

const io = new Server(server, {
  maxHttpBufferSize: 5e6, // allow up to 5 MB per message for the large-payload test
});

const pick = (obj, keys) => Object.fromEntries(keys.filter((k) => obj[k] !== undefined).map((k) => [k, obj[k]]));
const clean = (v, max) => String(v ?? '').slice(0, max);

io.on('connection', (socket) => {
  const hs = socket.handshake;
  const ip = hs.headers['x-forwarded-for'] || hs.address;
  log(`connect    ${socket.id} transport=${socket.conn.transport.name} ip=${ip}`);
  socket.conn.on('upgrade', (t) => log(`upgrade    ${socket.id} -> ${t.name}`));
  socket.on('disconnect', (reason) => log(`disconnect ${socket.id} (${reason})`));

  // Echo the payload back verbatim (text, objects, Buffers) via the ack.
  socket.on('echo', (data, cb) => typeof cb === 'function' && cb(data));

  // What Node actually sees — proves the proxy headers make it through.
  socket.on('whoami', (cb) => typeof cb === 'function' && cb({
    id: socket.id,
    transport: socket.conn.transport.name,
    address: hs.address,
    headers: pick(hs.headers, ['host', 'origin', 'cookie', 'user-agent', 'x-forwarded-for',
      'x-forwarded-proto', 'x-forwarded-host', 'x-forwarded-port', 'x-forwarded-prefix', 'x-real-ip']),
  }));

  // Server-initiated push: emit n events in order.
  socket.on('ticks', (n) => {
    const total = Math.min(Number(n) || 0, 100);
    let i = 0;
    const timer = setInterval(() => {
      socket.emit('tick', ++i);
      if (i >= total) clearInterval(timer);
    }, 100);
    socket.once('disconnect', () => clearInterval(timer));
  });

  // Ordering check: bounce each message straight back.
  socket.on('seq', (n) => socket.emit('seq', n));

  // Rooms & chat (broadcast to every member of the room, sender included).
  socket.on('join', (room, cb) => {
    socket.join(clean(room, 64) || 'lobby');
    if (typeof cb === 'function') cb(true);
  });
  socket.on('chat', (msg) => {
    const room = clean(msg && msg.room, 64) || 'lobby';
    io.to(room).emit('chat', {
      room,
      name: clean(msg && msg.name, 32) || 'anonymous',
      text: clean(msg && msg.text, 2000),
      at: Date.now(),
    });
  });
});

// Server clock: pushed to every client once a second.
setInterval(() => io.volatile.emit('clock', Date.now()), 1000);

server.listen(PORT, HOST, () => log(`Socket.IO example listening on http://${HOST}:${PORT}`));
