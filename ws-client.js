/*!
 * PHP Reverse Proxy — WebSocket shim.
 *
 * Replaces window.WebSocket for ws(s):// URLs pointing at the page's own host.
 * Server -> client traffic arrives over EventSource (SSE), client -> server goes
 * out via fetch POST; server-side, ws.php holds a native WebSocket to Node.js.
 * Cross-origin URLs fall through to the browser's native WebSocket.
 *
 * Must load BEFORE app code (the proxy injects it at the top of <head>):
 *   <script src="/__wsproxy/client.js"></script>
 */
(function () {
  'use strict';

  var Native = window.WebSocket;
  if (!Native || Native.__phpProxyShim || typeof EventSource === 'undefined') return;

  var script = document.currentScript;
  var BASE = script && script.src
    ? script.src.replace(/\/client\.js(?:[?#].*)?$/, '')
    : location.origin + '/__wsproxy';

  function toBase64(bytes) {
    var s = '';
    for (var i = 0; i < bytes.length; i += 0x8000) {
      s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    }
    return btoa(s);
  }

  function fromBase64(b64) {
    var bin = atob(b64);
    var out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  }

  function byteLength(str) {
    return new TextEncoder().encode(str).length;
  }

  class ProxyWebSocket extends EventTarget {
    constructor(url, protocols) {
      super();
      var u = new URL(url, location.href);
      if (u.protocol === 'http:') u.protocol = 'ws:';
      if (u.protocol === 'https:') u.protocol = 'wss:';
      // Only same-host sockets go through the bridge; everything else stays native.
      if (u.host !== location.host || (u.protocol !== 'ws:' && u.protocol !== 'wss:')) {
        return protocols === undefined ? new Native(url) : new Native(url, protocols);
      }
      if (u.hash) throw new DOMException("The URL contains a fragment identifier ('" + u.hash + "').", 'SyntaxError');

      var list = protocols === undefined ? [] : (Array.isArray(protocols) ? protocols : [protocols]);
      list = list.map(String);

      this.url = u.href;
      this.readyState = 0;
      this.protocol = '';
      this.extensions = '';
      this.bufferedAmount = 0;
      this.binaryType = 'blob';
      this.onopen = this.onmessage = this.onerror = this.onclose = null;

      this._sid = null;
      this._queue = [];
      this._sending = false;
      this._closeTimer = 0;

      var q = new URLSearchParams({ path: u.pathname + u.search });
      if (list.length) q.set('protocols', list.join(','));
      var es = this._es = new EventSource(BASE + '/connect?' + q.toString());
      var self = this;

      es.addEventListener('o', function (e) {
        var d = JSON.parse(e.data);
        self._sid = d.sid;
        self.protocol = d.protocol || '';
        self.extensions = d.extensions || '';
        if (self.readyState !== 0) return;
        self.readyState = 1;
        self._emit(new Event('open'));
        self._flush();
      });
      es.addEventListener('t', function (e) {
        self._message(JSON.parse(e.data));
      });
      es.addEventListener('b', function (e) {
        var bytes = fromBase64(e.data);
        self._message(self.binaryType === 'arraybuffer' ? bytes.buffer : new Blob([bytes]));
      });
      es.addEventListener('c', function (e) {
        var d = JSON.parse(e.data);
        if (d.error) self._emit(new Event('error'));
        self._finish(d.code, d.reason || '', !!d.wasClean);
      });
      es.onerror = function () {
        if (self.readyState === 3) return;
        self._emit(new Event('error'));
        self._finish(1006, '', false);
      };
    }

    send(data) {
      if (this.readyState === 0) {
        throw new DOMException("Failed to execute 'send' on 'WebSocket': Still in CONNECTING state.", 'InvalidStateError');
      }
      var item, size;
      if (typeof data === 'string') {
        item = ['t', data];
        size = byteLength(data);
      } else if (data instanceof ArrayBuffer) {
        item = ['b', toBase64(new Uint8Array(data))];
        size = data.byteLength;
      } else if (ArrayBuffer.isView(data)) {
        item = ['b', toBase64(new Uint8Array(data.buffer, data.byteOffset, data.byteLength))];
        size = data.byteLength;
      } else if (typeof Blob !== 'undefined' && data instanceof Blob) {
        item = data.arrayBuffer().then(function (buf) { return ['b', toBase64(new Uint8Array(buf))]; });
        size = data.size;
      } else {
        data = String(data);
        item = ['t', data];
        size = byteLength(data);
      }
      this.bufferedAmount += size;
      if (this.readyState !== 1) return;        // matches native: silently dropped
      this._queue.push({ item: item, size: size });
      this._flush();
    }

    close(code, reason) {
      if (code !== undefined && code !== 1000 && !(code >= 3000 && code <= 4999)) {
        throw new DOMException("The code must be either 1000, or between 3000 and 4999. " + code + ' is neither.', 'InvalidAccessError');
      }
      reason = reason === undefined ? '' : String(reason);
      if (byteLength(reason) > 123) {
        throw new DOMException('The message must not be greater than 123 bytes.', 'SyntaxError');
      }
      if (this.readyState >= 2) return;
      if (this.readyState === 0) {
        this.readyState = 2;
        this._emit(new Event('error'));
        this._finish(1006, '', false);
        return;
      }
      this.readyState = 2;
      this._queue.push({ item: ['c', code === undefined ? null : code, reason], size: 0 });
      this._flush();
      var self = this;
      this._closeTimer = setTimeout(function () { self._finish(1006, '', false); }, 10000);
    }

    _message(data) {
      if (this.readyState !== 1) return;
      this._emit(new MessageEvent('message', { data: data, origin: new URL(this.url).origin }));
    }

    _emit(ev) {
      var handler = this['on' + ev.type];
      if (typeof handler === 'function') {
        try { handler.call(this, ev); } catch (err) { setTimeout(function () { throw err; }); }
      }
      this.dispatchEvent(ev);
    }

    _finish(code, reason, wasClean) {
      if (this._finished) return;
      this._finished = true;
      this.readyState = 3;
      clearTimeout(this._closeTimer);
      this._es.close();
      this._queue = [];
      this._emit(new CloseEvent('close', { code: code, reason: reason, wasClean: wasClean }));
    }

    async _flush() {
      if (this._sending || !this._sid || !this._queue.length) return;
      this._sending = true;
      try {
        while (this._queue.length && !this._finished) {
          var batch = this._queue.splice(0);    // one in-flight POST at a time, batched, preserves order
          var items = await Promise.all(batch.map(function (b) { return b.item; }));
          var res = await fetch(BASE + '/send?sid=' + this._sid, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(items),
            credentials: 'same-origin',
            cache: 'no-store'
          });
          if (!res.ok) throw new Error('send failed: HTTP ' + res.status);
          for (var i = 0; i < batch.length; i++) this.bufferedAmount -= batch[i].size;
        }
      } catch (err) {
        if (!this._finished) {
          this._emit(new Event('error'));
          this._finish(1006, '', false);
        }
      } finally {
        this._sending = false;
      }
    }
  }

  ['CONNECTING', 'OPEN', 'CLOSING', 'CLOSED'].forEach(function (name, i) {
    Object.defineProperty(ProxyWebSocket, name, { value: i, enumerable: true });
    Object.defineProperty(ProxyWebSocket.prototype, name, { value: i, enumerable: true });
  });
  ProxyWebSocket.__phpProxyShim = true;
  ProxyWebSocket.Native = Native;
  window.WebSocket = ProxyWebSocket;
})();
