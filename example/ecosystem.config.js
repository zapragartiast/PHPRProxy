// PM2 config:  pm2 start ecosystem.config.js
// Run a single instance in "fork" mode. Socket.IO in cluster mode needs sticky
// sessions, which you can't get behind the PHP proxy.
module.exports = {
  apps: [
    {
      name: 'socketio-example',
      script: 'server.js',
      cwd: __dirname,
      exec_mode: 'fork',
      instances: 1,
      env: {
        PORT: 3000,          // must match 'upstream' in the proxy's config.php
        HOST: '127.0.0.1',   // loopback only — never expose the app directly
      },
    },
  ],
};
