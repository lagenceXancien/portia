# Agent briefs

Copy and fill these when delegating. Run independent tickets in parallel (one worktree each). The user's agents `senior-dev`, `test-writer`, `test-auditor` and `reviewer` already follow these rules when available; the briefs work with any agent.

## Common block (put in every brief)

```
Portia repo (see AGENTS.md). Your own isolated git worktree of the repo; write only inside it. Never touch the main checkout (the owner tests on it). Never push, never open/merge a PR, never touch main. No AI attribution. Commit style "Area: plain sentence describing the behaviour".
- vendor/: junction to the main checkout's vendor, remove only the link at the end. node_modules: npm ci or a junction.
- Never run qa:static-debt, composer analyse, full phpstan or phpmd locally; phpstan/phpcs on changed PHP files only.
- Translations by hand in locale/fr-FR/LC_MESSAGES/messages.po + npm run assets:locales; never app:locale:extract.
- Resume safety: you may be restarted from scratch; inspect git log/status first and continue. Commit as soon as something works. Revert checks and mutations only on committed code (git checkout <base> -- files, then git checkout HEAD -- files); never stash, never reset --hard.
- Scope: the ticket text only (<path to 01-backlog.md>, ticket <id>). Report other problems, do not fix them.
```

## Builder

```
Ticket <id> (issue #<n>): <ticket text or summary, with its "C'est fini quand">.
Setup: git switch -c <branch> origin/main (or the stacked base), or continue it if it exists.
Tests call the real code and assert behaviour; stub only boundaries. Before committing tests: revert check (every test fails without the change) and at least 6 targeted mutations caught. Full npx vitest run + relevant PHPUnit + npm run build.
Return: branch, commits, what changed, tests with the proof (exact counts), what you could not do and why.
```

## External checker

```
EXTERNAL independent check of <id> on branch <branch> (commits …). Do not trust the author's report; use it only to know where to look.
Setup: git switch --detach <branch>.
Check: the change meets the ticket exactly and nothing else (git diff origin/main...HEAD); no test asserts source text or its own mocks; your own revert check; at least 6 NEW mutations of your own; full suites. External facts (prices, limits): re-fetch the source.
Fix what is wrong on your detached HEAD and give the sha (it must fast-forward the branch). Verdict: solid / fixed / blocking.
```

## Test auditor

```
Audit the tests of <id> on <branch>. Classify each test (unit / integration / e2e / fake). Revert check. At least 6 mutations, including the wiring between callers and the new code. List the claims no test would catch. Write stronger tests against the real code, prove them, save them as a patch. Verdict solid / weak / fake.
```

## E2E

```
Write tests/e2e/<name>.spec.ts reproducing exactly: <the ticket's recipe>. Gate it with an env var (skipped otherwise). Intercept every generation endpoint and provider call (no paid generation). Read the available models at runtime and skip with the list if one is missing. Run it signed in against the local stack (AVATAWORK_E2E_BASE_URL, AVATAWORK_E2E_EMAIL, AVATAWORK_E2E_PASSWORD from .env; never print or commit the password). Then an external checker runs it, confirms it passes for real (not skipped), and proves it fails when the feature is broken in the browser.
```

## Integration on the owner's local branch

```
Merge each ticket branch into <local branch> (one merge commit per branch, "Merge <branch> into <local> for local testing"), stacked branches first so their bases are reconciled. On conflicts keep both behaviours; for messages.po keep every entry once; regenerate resources/assets/locales/generated with npm run assets:locales and check php scripts/build-locales.php --check. Then full vitest, PHPUnit on the touched dirs, npm run build. An independent verifier then checks with git cherry that no branch commit is missing and reads every conflict resolution.
```
