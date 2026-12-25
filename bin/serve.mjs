#!/usr/bin/env node
/**
 * TransitOps dev server.
 *
 * Runs the real PHP application (PHP 8.3 → WebAssembly) behind a small Node
 * HTTP front. Static assets are served straight from disk; every other request
 * is handed to the PHP front controller (`public/index.php`).
 *
 *   npm install && npm start        →  http://localhost:8080
 *
 * No system PHP / MySQL is required for the demo: the app auto-provisions a
 * SQLite copy of the schema in `var/transit.sqlite` on first request.
 */
import http from 'node:http';
import path from 'node:path';
import { createReadStream, existsSync, statSync } from 'node:fs';
import { PHP, PHPRequestHandler } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const ROOT = path.resolve(new URL('..', import.meta.url).pathname);
const DOCROOT = path.join(ROOT, 'public');
const PORT = Number(process.env.PORT || 8080);
const HOST = process.env.HOST || '0.0.0.0';

const MIME = {
  '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.gif': 'image/gif',
  '.webp': 'image/webp',
  '.ico': 'image/x-icon',
  '.woff2': 'font/woff2',
  '.map': 'application/json; charset=utf-8',
  '.txt': 'text/plain; charset=utf-8',
  '.webmanifest': 'application/manifest+json',
};

const log = (...args) => console.log(new Date().toISOString().slice(11, 19), ...args);

function serveStatic(req, res, urlPath) {
  const rel = decodeURIComponent(urlPath.replace(/^\/+/, ''));
  const filePath = path.resolve(DOCROOT, rel);

  if (!filePath.startsWith(DOCROOT + path.sep)) {
    res.writeHead(403).end('Forbidden');
    return true;
  }
  if (!existsSync(filePath) || !statSync(filePath).isFile()) return false;

  const ext = path.extname(filePath).toLowerCase();
  const stat = statSync(filePath);
  res.writeHead(200, {
    'Content-Type': MIME[ext] || 'application/octet-stream',
    'Content-Length': stat.size,
    // vendor/leaflet + qrcode never change → cache long; app code stays fresh
    'Cache-Control': rel.includes('vendor/') ? 'public, max-age=604800' : 'no-cache',
  });
  if (req.method === 'HEAD') return res.end(), true;
  createReadStream(filePath).pipe(res);
  return true;
}

async function readBody(req) {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  return Buffer.concat(chunks);
}

const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1 } });
const php = new PHP(runtime);
useHostFilesystem(php);
php.chdir(ROOT);

const handler = new PHPRequestHandler({
  php,
  documentRoot: DOCROOT,
  absoluteUrl: `http://localhost:${PORT}`,
  // Anything that is not a real file goes through the SPA front controller.
  getFileNotFoundAction: (relativePath) =>
    relativePath.startsWith('/api/')
      ? { type: 'internal-redirect', uri: '/index.php' }
      : { type: 'internal-redirect', uri: '/index.php' },
});

const server = http.createServer(async (req, res) => {
  const started = Date.now();
  const urlPath = new URL(req.url, 'http://localhost').pathname;

  try {
    if (urlPath.startsWith('/assets/') && serveStatic(req, res, urlPath)) {
      return;
    }

    const body = req.method === 'GET' || req.method === 'HEAD' ? undefined : await readBody(req);
    const host = req.headers.host || `localhost:${PORT}`;
    const headers = {};
    for (const [key, value] of Object.entries(req.headers)) {
      if (key === 'host' || key === 'connection' || key === 'content-length') continue;
      headers[key] = value;
    }
    // php-wasm keeps one PHP process alive, so superglobals can survive between
    // requests. Always sending this header (even when empty) guarantees the
    // application sees the *current* request's cookies, never a stale set.
    headers['x-transit-cookie'] = req.headers.cookie || '-';

    const response = await handler.request({
      url: `http://${host}${req.url}`,
      method: req.method,
      headers,
      body: body && body.length ? new Uint8Array(body) : undefined,
    });

    const out = {};
    for (const [key, values] of Object.entries(response.headers || {})) {
      out[key] = values.length === 1 ? values[0] : values;
    }
    const bytes = response.bytes;
    if (!out['content-length'] && bytes?.length) out['content-length'] = String(bytes.length);
    res.writeHead(response.httpStatusCode, out);
    res.end(Buffer.from(bytes || new Uint8Array()));
    if (!urlPath.startsWith('/assets/')) {
      log(`${req.method} ${urlPath} → ${response.httpStatusCode} ${Date.now() - started}ms`);
    }
  } catch (error) {
    log(`ERROR ${req.method} ${urlPath}:`, error?.message || error);
    if (!res.headersSent) {
      res.writeHead(500, { 'content-type': 'application/json; charset=utf-8' });
    }
    res.end(JSON.stringify({ error: 'server_error', message: String(error?.message || error) }));
  }
});

server.listen(PORT, HOST, () => {
  log(`TransitOps ready → http://${HOST}:${PORT}  (docroot ${DOCROOT})`);
});

for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => {
    log('shutting down');
    server.close(() => process.exit(0));
    setTimeout(() => process.exit(0), 1500);
  });
}
