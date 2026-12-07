# Agent briefs

Templates for the agents dispatched by the dev-workflow skill. Every brief shares the same shape: context, scope, constraints, expected output. Fill the placeholders — never send a brief with an unfilled placeholder.

## Review package (build before dispatching reviewers)

Give every reviewer the same factual base:

- Repo and branch: `pawdesk`, branch `<name>` from `main`
- Issue: link + one-line summary of the *Fix proposto*
- Commits in scope: `git log --oneline main..HEAD`
- Diff: `git diff main...HEAD` (inline if it fits, otherwise generate a file and pass the path)
- Constraint: **read-only** — no edits, no commits, no branch operations
- Output contract (same for all reviewers):
  - Verdict first: **Approved** or **Needs fixes**
  - Findings by severity: Critical / Important / Minor, each with `file:line`, why it matters, and a proposed fix
  - Verify every claim against the actual code — and against vendor code (`vendor/`) when the claim is about framework behavior. No speculation: if something can't be verified, say so
  - Pre-existing issues (not introduced by this diff) marked separately
  - Strengths worth preserving, briefly

## Per-reviewer focus

Compose the section for each reviewer in the panel, then add 2–4 diff-specific questions (below).

### `code-reviewer`

- Compliance with the issue's *Fix proposto*: every checklist item addressed, nothing missing
- Quality: naming, duplication, dead code, error handling
- Edge cases the diff misses
- Scope creep: changes beyond the issue
- Factual basis of any documented deviation (is the stated reason true in the code?)

### `laravel-specialist`

- Laravel/Filament idiom and version-correct API usage, verified against the installed vendor code
- Multi-tenant coherence: scoping, policies, global scopes on every touched query
- Eloquent health: N+1, transactions, observer/hook ordering
- Migration quality: `down()` fidelity, index-before-column drops on SQLite
- `pint`/`phpstan` expectations

### `security-engineer`

- Enumerate **all** write paths / attack surface for the changed behavior (UI actions? bulk? crafted requests? admin paths?)
- Multi-tenant isolation: IDOR, cross-tenant leaks, fail-closed defaults
- Auth: policies, mass assignment, validation of untrusted input
- Races / TOCTOU on check-then-act patterns
- Secrets, sensitive data in logs
- GDPR touchpoints when customer data or consent is involved

### `test-automator`

- Do tests assert observable behavior (DB state, notification content, side effects) or just routing and counts?
- TDD evidence credible: was the RED failure the real bug?
- Vacuity: which test would still pass tomorrow if the feature regressed?
- Flakiness: `sleep()`, time dependence, parallel safety, cache isolation between tests
- Rerun the affected tests and quote the actual numbers — don't trust the report

### Diff-specific focus questions

Always add 2–4 questions tailored to THIS diff. Shape them from the issue's risk, past cycles' examples:

- "Is the bypass closed on *all* write paths, not just the obvious one?"
- "Does the 404 in the new tests discriminate a broken scope from a broken policy?"
- "Is the old email leaked anywhere in the notification sent to the new address?"

A review without diff-specific questions is a rubber stamp.

## Implementer brief (when dispatching an implementation subagent)

- Context: repo, branch, issue link + *Fix proposto* summary, relevant rulings already taken
- Constraints:
  - TDD: failing test first (red → green → refactor); document the RED evidence
  - Follow the `laravel-best-practices` and `testing-best-practices` skills
  - `vendor/bin/pint --dirty --format agent` before finishing
  - Conventional commits, subject in Italian
  - Tests-only task → zero production code changes; if a test exposes a real bug, STOP and report
  - Stay in scope; if the letter of the instructions is impossible, preserve the intent, deviate, and document the factual basis
- Expected report: test numbers before/after, list of red tests, files touched, commits, documented deviations

## Fix-round brief

- The consolidated findings list — deduped, each with: severity, `file:line`, reviewer source, proposed fix
- The rulings already taken (binding — don't re-litigate)
- Constraint: one round — address the bundle, plus cheap minors sharing the same files
- Expected: fix commit + updated test evidence (numbers, not claims)

## Re-review brief

- Scope: **only the fix-round diff** (base = last pre-fix commit, head = branch tip)
- Checklist: each consolidated finding → ADDRESSED? any new regression introduced by the fix?
- Special attention to anything load-bearing that came out of the panel (e.g. "verify the admin path is actually closed, including crafted payloads")
- Verdict: clean → PR can proceed · not clean → residual findings listed for another round
