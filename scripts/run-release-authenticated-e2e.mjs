import { randomBytes } from 'node:crypto';
import { createReadStream, createWriteStream, mkdirSync, statSync } from 'node:fs';
import { createServer, request as httpRequest } from 'node:http';
import { mkdtemp, rm, mkdir, copyFile, readFile, writeFile, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, extname, join, resolve, sep } from 'node:path';
import { createRequire } from 'node:module';
import { spawn, spawnSync } from 'node:child_process';
import { createServer as createPortProbe } from 'node:net';
import { fileURLToPath } from 'node:url';
import process from 'node:process';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const mysql = process.env.AVATAWORK_MYSQL_QUALIFICATION === '1';
if (mysql && (process.env.DB_NAME !== 'avatawork_test' || process.env.DB_HOST !== '127.0.0.1' || process.env.ENVIRONMENT !== 'test')) {
  throw new Error('Only the disposable local MySQL database is supported.');
}
const require = createRequire(import.meta.url);
const php = process.env.PHP_BINARY || 'php';
const scratch = await mkdtemp(join(tmpdir(), 'avatawork-release-e2e-'));
const databasePath = join(scratch, 'release.sqlite');
const storageState = resolve(
  root,
  'test-results/release-authenticated/storage-state.json',
);
const email = `release-e2e-${Date.now()}@example.test`;
const password = `R-${randomBytes(24).toString('base64url')}!9`;
const jwtToken = randomBytes(32).toString('base64url');
const encryptionKey = randomBytes(32).toString('base64');
const auditKey = randomBytes(32).toString('base64');
const providerApiKey = randomBytes(32).toString('base64url');
const providerRequests = [];

let appServer;
let proxyServer;
let providerServer;
let shuttingDown = false;
let exitCode = 1;
const serverOutput = [];
const testOutput = [];

try {
  await mkdir(join(scratch, 'config/registry'), { recursive: true });
  await mkdir(join(scratch, 'runtime'), { recursive: true });
  await mkdir(join(scratch, 'uploads'), { recursive: true });
  await copyFile(join(root, 'config/registry/base.json'), join(scratch, 'config/registry/base.json'));
  const registryPath = join(scratch, 'config/registry/base.json');
  const registry = JSON.parse(await readFile(registryPath, 'utf8'));
  registry.directory[0].models.push({ key: 'avatawork-e2e-agent', name: 'Fournisseur simulé local', type: 'llm', enabled: true });
  // The Agent of agent-conversation.spec.ts names it; off, so the chat never offers it, and nothing calls out.
  registry.directory.find(service => service.key === 'anthropic')
    .models.push({ key: 'claude-opus-5-6', name: 'Claude Opus 5.6', type: 'llm', enabled: false });
  // Showcase: one image model to draw the Image studio with, and two video models for the Video studio's
  // Edit tool (Kling O1 Pro beside Seedance 2.5, #444); FLUX 3 (ten references) and Ideogram 4.5 (one) for
  // studio-keep-references (#696), FLUX 3 also for a Remix, which must be seen to bring a model back (#441).
  // Both rank after Nano Banana Pro, which stays the Image studio's first model (FLUX Kontext would sort before it and change what the other studio specs open on).
  // Their keys are dummies and no test lets them call out.
  if (process.env.AVATAWORK_E2E_SHOWCASE === '1') {
    const fal = registry.directory.find(service => service.key === 'falai');
    for (const key of [
      'fal-ai/nano-banana-pro',
      'fal-ai/kling-video/o1/image-to-video',
      'bytedance/seedance-2.5',
      'blackforestlabs/flux-3/text-to-image',
      'ideogram/v4.5',
    ]) {
      const model = fal?.models.find(candidate => candidate.key === key);
      if (model) model.enabled = true;
    }
  }
  await writeFile(registryPath, JSON.stringify(registry));
  await rm(storageState, { force: true });

  providerServer = createServer(async (request, response) => {
    const url = new URL(request.url ?? '/', 'http://127.0.0.1');
    if (request.headers.cookie) {
      respondJson(response, 400, {
        success: false,
        error: 'Browser cookies must never reach a data provider.',
      });
      return;
    }
    if (request.method === 'GET' && url.pathname === '/__stats') {
      respondJson(response, 200, {
        total: providerRequests.length,
        paths: providerRequests,
      });
      return;
    }

    providerRequests.push(`${request.method} ${url.pathname}`);
    if (request.method === 'POST' && url.pathname === '/v2/map') {
      respondJson(response, 200, {
        success: true,
        data: {
          links: [{
            url: 'https://example.com/release-e2e',
            title: 'Release E2E',
          }],
        },
        creditsUsed: 1,
      });
      return;
    }

    if (request.method === 'POST' && url.pathname === '/v2/scrape') {
      respondJson(response, 200, {
        success: true,
        data: {
          markdown: '# Release E2E\n\nDeterministic provider content.',
          metadata: {
            title: 'Release E2E',
            sourceURL: 'https://example.com/release-e2e',
          },
        },
        creditsUsed: 1,
      });
      return;
    }

    if (request.method === 'POST' && url.pathname === '/v2/crawl') {
      respondJson(response, 200, {
        success: true,
        id: 'release-e2e-crawl',
        creditsUsed: 0,
      });
      return;
    }

    if (
      request.method === 'GET'
      && url.pathname === '/v2/crawl/release-e2e-crawl'
    ) {
      respondJson(response, 200, {
        success: true,
        status: 'completed',
        data: [],
        creditsUsed: 0,
      });
      return;
    }

    respondJson(response, 404, {
      success: false,
      error: 'Unknown deterministic provider route.',
    });
  });
  await listen(providerServer);
  const providerAddress = providerServer.address();
  if (!providerAddress || typeof providerAddress === 'string') {
    throw new Error('Unable to resolve the deterministic provider address.');
  }
  const providerBaseUrl =
    `http://127.0.0.1:${providerAddress.port}`;

  const appPort = await freePort();
  const baseUrl = `http://127.0.0.1:${appPort}`;
  const runtimeEnvironment = {
    ...process.env,
    AVATAWORK_E2E_SQLITE_PATH: databasePath,
    AVATAWORK_E2E_EMAIL: email,
    AVATAWORK_E2E_PASSWORD: password,
    AVATAWORK_E2E_PROVIDER_BASE_URL: providerBaseUrl,
    AVATAWORK_E2E_PROVIDER_API_KEY: providerApiKey,
    AVATAWORK_E2E_BASE_URL: baseUrl,
    AVATAWORK_E2E_STORAGE_STATE: storageState,
    AVATAWORK_E2E_RELEASE_AUTHENTICATED: '1',
    AVATAWORK_E2E_REGISTRY_ROOT: scratch,
    AVATAWORK_E2E_RUNTIME_ROOT: join(scratch, 'runtime'),
    DB_DRIVER: mysql ? 'mysql' : 'sqlite',
    SQLITE_PATH: databasePath,
    ENVIRONMENT: 'test',
    DEBUG: 'false',
    // Exercise the application caches too, exclusively inside the disposable runtime.
    CACHE: 'true',
    PRIVATE_STORAGE_DRIVER: process.env.AVATAWORK_E2E_S3 === '1' ? 's3' : 'local',
    AGENT_WORK_PROFILE: join(scratch, 'mission-profile.json'),
    AVATAWORK_E2E_DETERMINISTIC_AGENTS: '1',
    ACCESS_POLICY_MODE: 'enforce',
    AVATAWORK_E2E_DETERMINISTIC_AI: '1',
    JWT_TOKEN: jwtToken,
    BYOK_KEK_KEYRING: JSON.stringify({ 1: encryptionKey }),
    BYOK_KEK_CURRENT_VERSION: '1',
    // Every login writes an audit entry, and the trail refuses to record
    // without a keyring. A fresh checkout has none, so the endpoint answered
    // 500 where the suite expects a plain 401.
    AUDIT_LOG_HMAC_KEYS: JSON.stringify({ 1: auditKey }),
    AUDIT_LOG_HMAC_CURRENT_VERSION: '1',
  };

  const bootstrap = spawnSync(
    php,
    [
      '-d',
      'variables_order=EGPCS',
      'scripts/bootstrap-release-e2e.php',
    ],
    {
      cwd: root,
      env: runtimeEnvironment,
      encoding: 'utf8',
      timeout: 300_000,
    },
  );
  if (bootstrap.error || bootstrap.status !== 0) {
    throw new Error(
      bootstrap.error?.message
        || bootstrap.stderr
        || 'Release E2E bootstrap failed.',
    );
  }

  const fixtureResult = JSON.parse(bootstrap.stdout.trim().split(/\r?\n/).at(-1));
  if (fixtureResult.mission_credit_checks !== 12) throw new Error('Persisted mission credit checks did not finish.');
  console.log(`Mission credits: 12 persisted ${mysql ? 'MySQL' : 'SQLite'} checks passed (local simulated costs).`);
  if (!fixtureResult.mission_settlement_races?.settle15 || !fixtureResult.mission_settlement_races?.release) throw new Error('Settlement race checks did not finish.');
  console.log('Mission settlement races: ' + JSON.stringify(fixtureResult.mission_settlement_races));
  testOutput.push(JSON.stringify({ database: mysql ? 'mysql' : 'sqlite', simulated_provider: true,
    persisted_billing_checks: fixtureResult.mission_credit_checks, settlement_races: fixtureResult.mission_settlement_races }) + '\n');
  runtimeEnvironment.AVATAWORK_E2E_MISSION_SOURCE_ID = fixtureResult.mission_source_id;

  // La sortie du serveur n'existait qu'en mémoire, et seulement jusqu'au
  // démarrage : une exception survenue pendant les scénarios ne laissait que
  // « unexpected_error » et un identifiant de corrélation sans destination.
  const serverLogPath = join(root, 'test-results', 'release-authenticated-server.log');
  mkdirSync(dirname(serverLogPath), { recursive: true });
  const serverLog = createWriteStream(serverLogPath, { flags: 'w' });
  const keep = (chunk) => { serverOutput.push(String(chunk)); serverLog.write(chunk); };

  const phpPort = await freePort();
  const publicRoot = resolve(root, 'public');
  const mimeTypes = {
    '.js': 'application/javascript; charset=utf-8',
    '.mjs': 'application/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
    '.svg': 'image/svg+xml',
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.webp': 'image/webp',
    '.ico': 'image/x-icon',
    '.woff': 'font/woff',
    '.woff2': 'font/woff2',
    '.ttf': 'font/ttf',
    '.txt': 'text/plain; charset=utf-8',
    '.webmanifest': 'application/manifest+json',
  };
  let restartPromise = null;
  const spawnPhp = () => {
    const child = spawn(
      php,
      [
        '-d',
        'variables_order=EGPCS',
        '-d',
        'memory_limit=512M',
        // JIT off: it crashed this server (SIGSEGV) up to 48 times a run. `enable_cli` does not reach `php -S`.
        '-d',
        'opcache.jit_buffer_size=0',
        '-d',
        `upload_tmp_dir="${join(scratch, 'uploads').replaceAll('\\', '/')}"`,
        '-d',
        'display_errors=0',
        '-S',
        `127.0.0.1:${phpPort}`,
        '-t',
        'public',
        'tests/e2e/php-router.php',
      ],
      {
        cwd: root,
        env: runtimeEnvironment,
        stdio: ['ignore', 'pipe', 'pipe'],
      },
    );
    child.stdout.on('data', keep);
    child.stderr.on('data', keep);
    appServer = child;
    return child;
  };
  // A server killed by a signal (a crash) has no exit code: `signalCode` says it is gone (20/12).
  const phpRuns = () => appServer && appServer.exitCode === null && appServer.signalCode === null;
  let phpStartedAt = 0;
  // `failedSince`: when the request that asks for a restart was sent. A server started after that is not
  // the one that failed it: it is kept, so requests failing together do not restart it one after the other.
  const ensurePhpReady = async (forceRestart = false, failedSince = Infinity) => {
    if (shuttingDown) return;
    if (restartPromise) return restartPromise;
    if (forceRestart && phpStartedAt > failedSince) forceRestart = false;
    if (!forceRestart && phpRuns()) return;
    restartPromise = (async () => {
      if (phpRuns() && forceRestart) {
        try { appServer.kill(); } catch {}
      }
      phpStartedAt = Date.now();
      const child = spawnPhp();
      await waitForApplication(`http://127.0.0.1:${phpPort}`, child, serverOutput);
    })().finally(() => {
      restartPromise = null;
    });
    return restartPromise;
  };
  await ensurePhpReady(true);

  // Serve static files directly from Node.js and supervise php -S for dynamic
  // requests so PHP 8.2 built-in server crashes under asset bursts never fail E2E.
  proxyServer = createServer(async (req, res) => {
    try {
      const reqUrl = new URL(req.url ?? '/', `http://127.0.0.1:${appPort}`);
      if (req.method === 'GET' || req.method === 'HEAD') {
        const decoded = decodeURIComponent(reqUrl.pathname);
        if (decoded !== '/' && !decoded.endsWith('.php')) {
          const candidate = resolve(publicRoot, `.${decoded}`);
          if (candidate.startsWith(`${publicRoot}${sep}`)) {
            try {
              const stat = statSync(candidate);
              if (stat.isFile()) {
                const contentType = mimeTypes[extname(candidate).toLowerCase()] ?? 'application/octet-stream';
                res.writeHead(200, { 'Content-Type': contentType, 'Content-Length': stat.size });
                if (req.method === 'HEAD') { res.end(); return; }
                createReadStream(candidate).pipe(res);
                return;
              }
            } catch {}
          }
        }
      }

      const chunks = [];
      for await (const chunk of req) chunks.push(chunk);
      const body = Buffer.concat(chunks);

      // A failed request restarts the server only if nobody restarted it since (20/12): before, each of the
      // requests failing together restarted it in turn, killing the others, until all gave up with a 502.
      const attempts = 5;
      let sentAt = Infinity;
      for (let attempt = 0; attempt < attempts; attempt += 1) {
        if (attempt > 0) await new Promise((wait) => setTimeout(wait, 250 * attempt));
        try {
          // Inside the try (23/12): a server that crashes again while starting is one more failed attempt, not a 502.
          await ensurePhpReady(attempt > 0, sentAt);
          sentAt = Date.now();
          await new Promise((resolveReq, rejectReq) => {
            const upstream = httpRequest(
              {
                hostname: '127.0.0.1',
                port: phpPort,
                method: req.method,
                path: req.url,
                headers: { ...req.headers, connection: 'close' },
              },
              (upRes) => {
                upRes.once('error', rejectReq);
                // A read is answered once whole (23/12): PHP dying halfway sent a cut « 200 » that nothing could
                // retry, and the screen took it for an answer. Streams still pass as they come.
                if (['GET', 'HEAD'].includes(req.method) && !/event-stream/.test(upRes.headers['content-type'] ?? '')) {
                  const parts = [];
                  upRes.on('data', (part) => parts.push(part));
                  upRes.once('end', () => {
                    res.writeHead(upRes.statusCode ?? 502, upRes.headers);
                    res.end(Buffer.concat(parts));
                    resolveReq();
                  });
                  return;
                }
                res.writeHead(upRes.statusCode ?? 502, upRes.headers);
                upRes.pipe(res);
                upRes.once('end', resolveReq);
              },
            );
            upstream.once('error', rejectReq);
            if (body.length > 0) upstream.write(body);
            upstream.end();
          });
          return;
        } catch (err) {
          console.log(`E2E proxy: ${req.method} ${reqUrl.pathname} attempt ${attempt + 1} failed (${err.code ?? err.message.split('\n')[0]})`);
          if (res.headersSent || attempt === attempts - 1) throw err;
        }
      }
    } catch {
      // Already begun: cut the connection, an answer completed with these words would read as a success.
      if (res.headersSent) { res.destroy(); return; }
      res.writeHead(502, { 'Content-Type': 'text/plain' });
      res.end('E2E upstream error');
    }
  });
  await new Promise((resolveListen, rejectListen) => {
    proxyServer.once('error', rejectListen);
    proxyServer.listen(appPort, '127.0.0.1', () => {
      proxyServer.off('error', rejectListen);
      resolveListen();
    });
  });
  await waitForApplication(baseUrl, appServer, serverOutput);

  const playwrightCli = require.resolve('@playwright/test/cli');
  const publicResult = await runPlaywright(
    playwrightCli,
    'release-public',
    {
      ...runtimeEnvironment,
      AVATAWORK_E2E_JUNIT_OUTPUT:
        'test-results/release-public.xml',
    },
  );
  if (publicResult.error) {
    throw publicResult.error;
  }
  if ((publicResult.status ?? 1) !== 0) {
    exitCode = publicResult.status ?? 1;
  } else {
    // Le téléphone d'abord : la barre latérale du suivi disparaît sous `xl` et
    // une commande hors de l'écran ne se voit qu'ici. Il passe avant les autres
    // parce que ceux-ci dépensent le crédit de l'espace, et qu'un refus de
    // crédits ne dirait rien de l'écran. Un rejeu filtré (AVATAWORK_E2E_GREP)
    // vise un scénario du projet authentifié : il ne repasse pas par le téléphone.
    // AVATAWORK_E2E_MOBILE_GREP (11/11) replays phone scenarios alone, without the desktop ones.
    const mobileGrep = process.env.AVATAWORK_E2E_MOBILE_GREP;
    const mobileResult = process.env.AVATAWORK_E2E_GREP && !mobileGrep ? { status: 0 } : await runPlaywright(
      playwrightCli,
      'release-authenticated-mobile',
      {
        ...runtimeEnvironment,
        AVATAWORK_E2E_JUNIT_OUTPUT:
          'test-results/release-authenticated-mobile.xml',
      },
    );
    if (mobileResult.error) {
      throw mobileResult.error;
    }
    exitCode = mobileResult.status ?? 1;

    if (exitCode === 0 && !mobileGrep) {
      const authenticatedResult = await runPlaywright(
        playwrightCli,
        'release-authenticated',
        {
          ...runtimeEnvironment,
          AVATAWORK_E2E_JUNIT_OUTPUT:
            'test-results/release-authenticated.xml',
        },
      );
      if (authenticatedResult.error) {
        throw authenticatedResult.error;
      }
      exitCode = authenticatedResult.status ?? 1;
    }
  }
} finally {
  await mkdir(join(root, 'var/reports'), { recursive: true });
  await writeFile(join(root, `var/reports/agents-api-authenticated-${mysql ? 'mysql' : 'sqlite'}-tests.txt`), testOutput.join('') + `\nExit code: ${exitCode}\n`);
  await writeFile(join(root, 'var/reports/agents-api-authenticated-server.txt'), serverOutput.join(''));
  const failures = [];
  for (const entry of await readdir(join(scratch, 'runtime/log'), { withFileTypes: true }).catch(() => [])) {
    if (!entry.isFile() || !entry.name.endsWith('.log')) continue;
    const log = await readFile(join(scratch, 'runtime/log', entry.name), 'utf8');
    // Preserve only exception summaries from this disposable harness, never complete logs or request bodies.
    for (const line of log.split(/\r?\n/)) {
      if (line.includes('Unhandled request exception')) failures.push(line.split('[stacktrace]')[0].slice(0, 5000));
    }
  }
  await writeFile(join(root, `var/reports/agents-api-authenticated-${mysql ? 'mysql' : 'sqlite'}-errors.txt`), failures.join('\n'));
  shuttingDown = true;
  if (proxyServer) {
    await new Promise((resolveClose) => proxyServer.close(resolveClose));
  }
  if (appServer && appServer.exitCode === null) {
    appServer.kill();
  }
  if (providerServer) {
    await new Promise((resolveClose) => providerServer.close(resolveClose));
  }
  await rm(storageState, { force: true });

  const resolvedScratch = resolve(scratch);
  const resolvedTemporaryRoot = resolve(tmpdir()) + sep;
  if (!resolvedScratch.startsWith(resolvedTemporaryRoot)) {
    throw new Error('Refusing to remove an E2E path outside the temp root.');
  }
  await rm(resolvedScratch, { recursive: true, force: true });
}

process.exit(exitCode);

function runPlaywright(playwrightCli, project, environment) {
  return new Promise((resolveRun) => {
    const child = spawn(
      process.execPath,
      [
        playwrightCli,
        'test',
        `--project=${project}`,
        // Filtre facultatif, pour rejouer un seul scénario pendant un diagnostic.
        // Il ne s'applique qu'au projet authentifié : les autres n'ont pas de
        // scénario correspondant et échoueraient sur « No tests found ».
        ...(process.env.AVATAWORK_E2E_GREP && project === 'release-authenticated'
            ? ['--grep', process.env.AVATAWORK_E2E_GREP]
            : []),
        ...(process.env.AVATAWORK_E2E_MOBILE_GREP && project === 'release-authenticated-mobile'
            ? ['--grep', process.env.AVATAWORK_E2E_MOBILE_GREP]
            : []),
      ],
      {
        cwd: root,
        env: environment,
        stdio: ['ignore', 'pipe', 'pipe'],
      },
    );
    child.stdout.on('data', chunk => { testOutput.push(String(chunk)); process.stdout.write(chunk); });
    child.stderr.on('data', chunk => { testOutput.push(String(chunk)); process.stderr.write(chunk); });
    let error;
    // Ten minutes for a release; a longer replay of one file (AVATAWORK_E2E_GREP) may ask for more.
    const limitMinutes = Number(process.env.AVATAWORK_E2E_PROJECT_MINUTES) || 10;
    const timeout = setTimeout(() => {
      error = new Error(
        `Playwright project "${project}" exceeded the ${limitMinutes} minute timeout.`,
      );
      child.kill();
    }, limitMinutes * 60_000);

    child.once('error', (spawnError) => {
      error = spawnError;
    });
    child.once('close', (status, signal) => {
      clearTimeout(timeout);
      resolveRun({
        error,
        status,
        signal,
      });
    });
  });
}

function respondJson(response, status, payload) {
  response.writeHead(status, {
    'Content-Type': 'application/json',
    'Cache-Control': 'no-store',
  });
  response.end(JSON.stringify(payload));
}

function listen(server) {
  return new Promise((resolveListen, rejectListen) => {
    server.once('error', rejectListen);
    server.listen(0, '127.0.0.1', () => {
      server.off('error', rejectListen);
      resolveListen();
    });
  });
}

function freePort() {
  return new Promise((resolvePort, rejectPort) => {
    const probe = createPortProbe();
    probe.once('error', rejectPort);
    probe.listen(0, '127.0.0.1', () => {
      const address = probe.address();
      if (!address || typeof address === 'string') {
        probe.close();
        rejectPort(new Error('Unable to reserve an application port.'));
        return;
      }
      const { port } = address;
      probe.close((error) => {
        if (error) {
          rejectPort(error);
        } else {
          resolvePort(port);
        }
      });
    });
  });
}

async function waitForApplication(baseUrl, server, output) {
  const deadline = Date.now() + 180_000;
  while (Date.now() < deadline) {
    if (server.exitCode !== null || server.signalCode !== null) {
      throw new Error(
        `Release E2E server exited early.\n${output.join('')}`,
      );
    }

    try {
      const response = await fetch(`${baseUrl}/login`, {
        redirect: 'manual',
        signal: AbortSignal.timeout(60_000),
      });
      if (response.status < 500) {
        return;
      }
    } catch {
      // The server may still be booting.
    }

    await new Promise((resolveDelay) => setTimeout(resolveDelay, 250));
  }

  throw new Error(
    `Release E2E server did not become ready.\n${output.join('')}`,
  );
}
