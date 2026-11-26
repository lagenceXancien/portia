# Issues and PRs

## Issues (one per ticket approved for fix)

- Use the `github-issues` skill templates, in English like the repo:
  - Bug: Description / Steps to Reproduce / Expected Behavior / Actual Behavior / Additional Context (cause in one plain sentence if known).
  - Feature: Summary / Motivation / Proposed Solution / Acceptance Criteria (checkboxes) / Additional Context.
  - Task: Objective / Details / Checklist / Dependencies / Notes.
- Describe what users see. No file paths, function names or implementation steps.
- Labels: `bug` or `enhancement`, plus `php` / `javascript` / `github_actions` / `documentation` when relevant (the account has no issue types).
- `Additional Context` ends with `Source: Recette JJ/MM – <id>`.
- Follow-ups of another wave: a **sub-issue** when the problem only exists because of the parent's feature (its "Retour" names that ticket); a separate issue with `Related to #N` when it already existed on `main`. One parent per issue. Closing a parent does not close its sub-issues.
- Create with `gh api repos/lagenceXancien/portia/issues -X POST -f title=… -F body=@file -f 'labels[]=…'` (use Windows paths with Node/PowerShell; a title with quotes must be passed as one argument).
- An issue found not legitimate when the ticket is picked up and re-verified is closed as "not planned" with one sentence why.

## PR bodies (04-pr.md)

- English, short, plain sentences, like merged PRs of the repo. No AI attribution, no "Generated with", no `Co-Authored-By` for an agent.
- Sections: one or two opening sentences (what and why, "Recette JJ/MM – <id>"), What changes, How it was verified (tests added, the revert/mutation proof in one line, suites with counts), Not run (be honest), Risks.
- First line: `Closes #N` for the ticket's issue, `Refs #N` when the PR does only part of it (the last PR of a shared ticket closes it).
- Stacked PR: say which PRs must merge first.
- Have a second agent fact-check every claim of the body against the branch before using it.
