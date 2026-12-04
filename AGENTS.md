# AGENTS.md

Guidance for AI coding agents (Claude Code, Codex, Cursor, Copilot, ...) and developers working in this repository.

Avatawork (product name in recent work: "Portia") is a multi-workspace AI SaaS: PHP 8.2 backend (custom PSR-15 stack on `iziphp/*`, Doctrine ORM, Twig) plus a Vite-built front-end (Alpine.js, React islands, Tiptap). Project docs are written in French; the main entry points are `docs/developer/ARCHITECTURE.md`, `DEVELOPMENT-GUIDE.md`, `MODULES.md` and `SECURITY.md`.

## Project rules

- This repo is the source of truth, never production. `public_html/` is a deployment mirror — never edit it.
- **Merging/pushing to `main` deploys automatically to the VPS** (`.github/workflows/deploy-vps.yml`). Work on short branches (`feat/`, `fix/`, `chore/`, `refactor/`) and go through a PR. A versioned `pre-push` hook blocks direct pushes to `main`: `git config core.hooksPath .githooks`.
- Any other production action happens only on explicit request.
- Commit message style in recent history: `Area: plain sentence describing the behaviour` (e.g. `Audio: seek by time, a recording has no length until decoded`); `ci:`/`fix:`/`feat:` prefixes are also used.
- PR descriptions state what changes, why, how it was verified, and risks. If a check could not be run, say so.
- Acceptance-testing waves (« retours de recette »): follow `.claude/skills/recette/SKILL.md` — verify ticket claims in the code first, one PR per ticket, tests that fail without the feature, an independent check of each branch. Notes go in `docs/recette/retours/AAAA-MM-JJ/`.

## Commands

```bash
composer install && npm install        # deps; copy .env.example to .env
scripts/first-start.sh                 # full Docker stack (PHP-FPM, Nginx, MySQL 8, cron) on :8000, phpMyAdmin on 127.0.0.1:8080

composer analyse                       # phpstan + phpcs + phpmd + phpunit (run before pushing PHP changes)
composer unit-test                     # PHPUnit 9.6, SQLite in-memory, excludes tests/Integration
php vendor/bin/phpunit tests/Unit/Ai/AiProviderFailureTest.php     # single file
php vendor/bin/phpunit --filter testMethodName                       # single test
composer phpstan | phpcs | phpcbf | phpmd
composer qa:sqlite                     # fresh SQLite schema check
composer qa:uploads

# MySQL integration tests (need a migrated MySQL, DB_* set)
php bin/console migrations:migrate --no-interaction
php vendor/bin/phpunit --configuration phpunit.mysql.xml

npm run dev                            # Vite dev server (HMR)
npm run build                          # required after front changes; output goes to public/
npm run test:unit                      # Vitest, tests/js/**/*.test.js
npx vitest run tests/js/agent-thread.test.js                         # single JS test
npm run test:e2e                       # Playwright, tests/e2e (needs a running server; AVATAWORK_E2E_BASE_URL)
npm run qa:static-debt                 # static-debt gate run in CI: must not regress

php bin/sync-openapi-routes.php --check   # routes vs docs/openapi.json + docs/admin-openapi.json
php bin/console                            # Symfony console (migrations, locale extraction, module skeleton, ...)
```

PHPStan runs at level 5 over `src/` but **excludes `src/Presentation`** entirely. phpunit.xml forces `ENVIRONMENT=test`, `DB_DRIVER=sqlite`, and `ACCESS_POLICY_MODE=shadow` (tests that need enforced sharing set it themselves).

## Architecture

**Modular DDD.** Each module in `src/<Module>/` (Ai, Workspace, User, Billing, WorkFolder, ClientPresentation, AgentWork, Rag, Microsoft, Mcp, Access, …) has `Domain` (entities, value objects, repository interfaces), `Application` (use cases), `Infrastructure` (Doctrine repos, provider adapters). `src/Presentation` is the cross-cutting HTTP/UI adapter. Keep business rules in the owning module, not in handlers; the domain depends on interfaces, never on a provider SDK.

**Boot.** `bootstrap/autoload.php` → `bootstrap/container.php` (loads `.env`, validates security invariants — production refuses to boot with `DEBUG` on, cache off, short `JWT_TOKEN`, bad audit HMAC keyring or BYOK init failure) → `bootstrap/app.php` registers `config/providers.php` then runs module bootstrappers from `config/bootstrappers.php`. **Bootstrapper order is a real dependency**; moving one can break services another module needs at boot. A module not listed there is inactive (e.g. `Publication`). New services/listeners are registered in the module's bootstrapper.

**Request cycle.** `public/index.php` → `Presentation\ServerRequestHandler` → PSR-15 middleware (route, auth, CSRF, authorization) → handler. Routes are PHP attributes on handlers in `src/Presentation/RequestHandlers/`, discovered by `RoutingBootstrapper`; JSON shapes live in `src/Presentation/Resources/Api/`. Handlers do **not** flush Doctrine: `ResponsePersistenceFinalizer` flushes after the response is built. In CLI (`bin/console`) and cron, flushing is explicit. Route changes must update the relevant OpenAPI file.

**API auth.** `X-Api-Key` (user's Avatawork key) plus optional, verified `X-Workspace-Id`. Distinct from provider BYOK keys, which belong to a workspace and are stored encrypted.

**Multi-tenancy.** `Workspace` is the tenant boundary. Fetching by ID is not authorization — use the existing repositories and AccessControl services, and keep workspace isolation in every path (search, export, cron, webhooks).

**Persistence.** Doctrine attribute mappings, UUID/binary IDs. Schema changes need **both** `migrations/mysql/` and `migrations/sqlite/`. Never `schema:update --force` in production. Private files live in `var/private/`, outside the docroot.

**Secrets in options.** Admin options can hold secrets; always read/write them through the existing secret codec, never raw.

**AI providers.** Module `Ai`: `AiServiceFactory` maps capabilities → providers → models; the model registry is schema-validated data under `config/registry/` (`base.json` + imports; the merged `registry.json` is a generated, ignored artifact). Never add a model only in the UI, and never put a key in `config/registry/base.json`, tests or fixtures. Generation flow: validate → resolve model → reserve credits → call adapter → normalize to library item/message; async providers finish via polling, cron or signed webhook, and failures must release/adjust the reservation idempotently.

**Background work.** `cron.php` dispatches one `CronEvent`; listeners must be idempotent, bounded per run, and tolerate missed or concurrent runs. Long workflows also use Temporal workers in `bin/*-temporal-worker.php` (config in `config/temporal/`).

**Event server.** Module `Realtime` (off unless `REALTIME_ENABLED`): Centrifugo holds the connections, a RoadRunner worker (`bin/realtime-worker.php`) answers who may connect. A signal carries no data — save first, then ring: `AfterCommitSignal` in a request handler, `SignalInterface` after an explicit flush elsewhere; every subscriber keeps a periodic check. See `docs/infrastructure/REALTIME.md`.

**Plugins/packages.** Sources in `packages/avatawork/*` (default theme, loops, paystack, ax-brain, composer installer). Composer installs them into `extra/extensions/` — that copy is runtime state, not source.

**Front-end.** Not a SPA: Twig SSR (`resources/views/`) + Alpine for local state, lazy modules/custom elements for heavy features, React for Visual Studio (XYFlow), Tiptap for structured documents. Vite entries are in `vite.config.mjs` (base, app, auth, admin, visualStudioShared, clientPresentationPublic, styles); sources under `resources/assets/`, output and manifest in `public/`. Public pages use a separate entry — test them separately. Don't duplicate one piece of state across Twig/Alpine/React.

**Translations.** Catalogs in `locale/`, extracted via the console; use the existing translation mechanism (`__()`) rather than JS-only strings or concatenation.

## Do not edit as source

Generated Vite bundles in `public/`, `var/` (cache, logs, reports), the merged AI registry, `extra/extensions/`, `public_html/`, `vendor/`, `node_modules/`.
