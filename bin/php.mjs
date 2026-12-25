#!/usr/bin/env node
/**
 * Headless PHP runner (works with no system PHP installed).
 *
 *   node bin/php.mjs db/migrate.php
 *   node bin/php.mjs db/seed.php
 *
 * It boots PHP 8.3 compiled to WebAssembly, mounts the host filesystem,
 * chdir()s to the project root and executes the given script.
 */
import path from 'node:path';
import { existsSync } from 'node:fs';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const root = path.resolve(new URL('..', import.meta.url).pathname);
const script = process.argv[2];

if (!script) {
  console.error('usage: node bin/php.mjs <script.php> [args...]');
  process.exit(64);
}

const abs = path.isAbsolute(script) ? script : path.join(root, script);
if (!existsSync(abs)) {
  console.error(`php: script not found: ${abs}`);
  process.exit(66);
}

let exitCode = 0;
try {
  const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1 } });
  const php = new PHP(runtime);
  useHostFilesystem(php);
  php.chdir(root);

  const out = await php.runStream({
    scriptPath: abs,
    scriptArgs: process.argv.slice(3),
    env: { TRANSIT_CLI: '1', TRANSIT_ARGS: process.argv.slice(3).join(' '), ...process.env },
  });

  process.stdout.write(await out.stdoutText);
  process.stderr.write(await out.stderrText);
  const code = await out.exitCode;
  exitCode = typeof code === 'number' ? code : 0;
} catch (error) {
  process.stderr.write(`\nphp-wasm error: ${error?.message ?? error}\n`);
  exitCode = 1;
}

process.exit(exitCode);
