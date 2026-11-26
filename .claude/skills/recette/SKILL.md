---
name: recette
description: Run a wave of acceptance-testing feedback ("retours de recette") on Portia from raw feedback to merged PRs — verify every ticket claim in the code, plan, open one GitHub issue per approved ticket, build each ticket on its own branch with mutation-proven tests and an independent external check, write the decisions for the product owner, integrate everything on a local test branch, and hand over a test checklist. Use when the user brings recette feedback, a recette backlog, or asks to verify, plan, fix, test or ship recette tickets.
---

# Recette (acceptance-testing waves)

A *recette* is one wave of feedback from the acceptance environment, dated (e.g. "recette du 02/11"). Each wave becomes a backlog of tickets, then branches, issues and PRs. The method below was built on the 02/11 wave of the Studios; follow it in order.

## Where things live (shared with the team)

- **Notes of a wave**: `docs/recette/retours/AAAA-MM-JJ/` in the repo, in French, through a PR like any doc. `docs/recette/` itself holds the per-feature test books (JSON + hub); do not mix them.

  | File | Content |
  |---|---|
  | `01-backlog.md` | the tickets (format in [references/ticket-format.md](references/ticket-format.md)) |
  | `02-verification.md` | every ticket claim checked against the code |
  | `03-plan.md` | PRs, order, dependencies |
  | `04-pr.md` | PR titles and bodies, ready to paste |
  | `05-decisions.md` | decisions for the product owner (format in [references/decisions.md](references/decisions.md)) |
  | `06-tests.md` | where and how to test each ticket |

- **Tickets approved for fix**: one GitHub issue each on `lagenceXancien/portia` (see [references/issues-and-prs.md](references/issues-and-prs.md)).
- **Personal copy (optional)**: if an Obsidian connector is available in the session and the user wants it, mirror the notes to their vault (folder they name, e.g. `X/Portia/recette JJ-MM/`) with the Obsidian tools. The repo stays the source; skip this step when there is no connector.

## The rules that matter most

1. **Verify before planning.** Every claim of a ticket (cause, file, line, count, "X does Y") is checked in the current code and marked true / partly true / false with file:line. Plan from the verification, not from the backlog.
2. **One PR = one ticket.** A PR implements what its ticket text asks and nothing else. Anything found on the way that no ticket sentence covers becomes a ticket of a **new, separate** wave (with its own issue), never extra code or an extra decision in the current wave. Every decision cites the exact ticket sentence it comes from.
3. **Tests must fail without the feature.** Tests call the real code (mounted Alpine component, rendered Twig, real script, real PHP builder) and assert behaviour. Every test is proven: revert check + at least 6 targeted mutations. Forbidden: assertions on source text or on one's own mocks.
4. **Author → self-check → external check.** The builder proves its own tests; an independent agent then re-checks without trusting the report (own revert check, own mutations, scope). See [references/agent-briefs.md](references/agent-briefs.md).
5. **External facts are sourced.** Provider prices, limits, deprecations: quote, URL and date read. Unconfirmed = marked as estimate.
6. **Merging and deploying need the owner.** Pushing a branch, opening a PR and creating issues need no go. Merging into `main` and deploying need the owner's explicit go every time (decision of 26/11). Merging to `main` deploys to the acceptance server (recette); there is no production yet.

## Steps

1. **Backlog** — turn the raw feedback into tickets in `01-backlog.md` (ids by lot: A1, A2… / B1… by priority).
2. **Verification** — one agent per lot checks every claim (`02-verification.md`). Correct the backlog where it is wrong.
3. **Plan** — `03-plan.md`: one branch per ticket (`fix/`, `feat/`, `chore/`) from `origin/main`; stacked branches only when a ticket needs another's code, and say so.
4. **Issues** — one issue per ticket; follow-ups that extend a ticket's feature become sub-issues (closing a parent does not close its sub-issues).
5. **Build** — one builder per ticket in its own worktree, then the external check (agent briefs). Run independent tickets in parallel.
6. **Test audit** — if any doubt on the tests, a test auditor reverts and mutates (`test-auditor` agent or the brief).
7. **Decisions** — `05-decisions.md` for the owner: only product/money/data decisions, each with options, a recommendation and its ticket sentence; technical choices go in "Je m'en charge"; out-of-ticket items move to a new wave.
8. **Local test branch** — merge every ticket branch into the owner's local branch (e.g. `sana`) in dependency order, keep both sides on conflicts, regenerate translation catalogs, run the suites and `npm run build`, then an independent verifier checks no commit is lost.
9. **Tests for the owner** — `06-tests.md`: per ticket, which apps the ticket requires (quoted), where the same code also appears, what to check, and what costs money.
10. **E2E** — the scenarios a ticket's "C'est fini quand" requires, in `tests/e2e`, gated by an env var, generation intercepted (no paid call), run signed in against the local stack (`AVATAWORK_E2E_EMAIL` / `AVATAWORK_E2E_PASSWORD` in `.env`, never printed or committed).
11. **PRs** — bring the branch up to date with `main`, push, open the PR with the body from `04-pr.md` (`Closes #N` / `Refs #N`). Merging waits for the owner's go.

## Environment notes (this repo)

- `composer analyse`, full PHPStan, phpmd and `npm run qa:static-debt` can exceed 15 minutes locally: run PHPStan/phpcs on the changed files and let CI run the full gate.
- Translations: English in code with `__()`, French by hand in `locale/fr-FR/LC_MESSAGES/messages.po`, then `npm run assets:locales`. Never `app:locale:extract`.
- Worktrees have no `vendor/`: link the main checkout's (`cmd /c mklink /J vendor <main>\vendor`) and remove only the link afterwards.
- Agents may be restarted from scratch: brief them to commit early and to continue from the existing branch state.
