---
name: dev-workflow
description: "Development process for this repository: issue-driven GitHub flow with one branch per issue, TDD implementation, and a fixed multi-agent review panel before every pull request. Use whenever starting, planning, or executing any change in this repo — feature, bugfix, test addition, refactor, docs edit, or CI change — including requests like 'work on issue #N', 'fix X', 'implement Y', 'review these changes', or 'open a PR'. Do not create branches, edit files, or open PRs in this repo without following this workflow."
---

# Development workflow

pawdesk runs an extended GitHub flow. Every change is tracked by a GitHub issue, built on its own branch, reviewed by a fixed panel of reviewer agents, and lands on `main` via a pull request. No change lands on `main` except through a PR — that is a rule of this workflow, not a GitHub branch protection — and nothing is merged without an explicit request from the user.

```text
issue → branch → TDD implementation → review panel → fix round → scoped re-review → PR
```

Read [`references/briefs.md`](references/briefs.md) before dispatching any reviewer or implementer agent — it holds the brief templates for every phase that uses agents.

## Phase 1 — Issue first

No work without an issue. The issue is the unit of tracking: decisions, review findings, and PRs all refer back to it.

1. If the request maps to an existing issue, use it. Otherwise create one **before** touching anything:
   ```bash
   gh issue create --title "…" --label <area> --label <P1|P2|P3>
   ```
   - **Area label**: `bug`, `security`, `tests`, `gdpr`, `chore`, `enhancement`, `documentation`, …
   - **Priority label**: `P1` (high), `P2` (medium), `P3` (low).
   - Body in Italian with three sections: **Problema** (what's wrong, with `file:line` evidence), **Fix proposto** (checklist of intended changes), **Fonte** (where the finding/request comes from).
2. If the issue hides a design decision (behavior, trade-off, legal/GDPR, product choice), ask the user **before** implementing. Record every decision as a **ruling** the moment it is taken — the review, the fix round, and the PR body must all stay consistent with it.
3. If an untracked bug or out-of-scope problem surfaces mid-work, don't fix it silently: open a separate issue.

## Phase 2 — One branch per issue

```bash
git switch main && git pull
git switch -c <type>/<issue-number>-<slug>   # fix/78-appointment-state-machine
```

- One issue = one branch. Never mix two issues in the same branch.
- `<type>` mirrors the PR title convention: `fix`, `feat`, `chore`, `docs`, `refactor`, …
- Start from up-to-date `main`, and confirm the baseline is green there before branching (at least when starting a new batch of issues), so later failures are attributable to the branch's change.

## Phase 3 — Implementation

TDD for every behavior/logic change: write the failing test first (red → green → refactor). Pure copy, styling, and layout-only changes don't require new tests.

- Read the `laravel-best-practices` and `testing-best-practices` skills before writing code or tests in those domains. Run `vendor/bin/pint --dirty --format agent` **before committing the phase's work** — `--dirty` only covers files with uncommitted changes, so after a commit it checks nothing.
- **Flexible execution** — choose by task size, not ceremony:
  - main agent directly for small, circumscribed tasks;
  - implementer subagent with a written brief (template in `references/briefs.md`) for large features, or when the user asks for it.
- **Tests-only tasks** (e.g. "add the missing policy tests"): write tests only. If a test exposes a real production bug, **stop** — do not fix production code; report and open a new issue.
- Deviations from the issue's *Fix proposto* are allowed when the letter is impossible, but preserve the intent and document them (deviation + factual basis) in the report and PR body. If a deviation needs a design decision, it needs a ruling first.

## Phase 4 — Review panel

Never open a PR without a panel review. Launch the reviewers **in parallel** (single message, multiple Agent calls), each with a brief tailored to the diff — templates and per-reviewer focus in `references/briefs.md`.

| Change type | Panel |
|---|---|
| Production code and/or tests | `code-reviewer` + `laravel-specialist` + `security-engineer` + `test-automator` — the full quadriglia, always |
| Documentation only | `code-reviewer` |
| CI / GitHub Actions only | `code-reviewer` + `security-engineer` |

Mixed or borderline changes take the **widest panel** among the matching rows: any production code or test in the diff → full quadriglia.

Panel rules:

- Every brief must include the diff scope (commits, files touched), the issue link, and **2–4 focus questions specific to this diff**. A review without diff-specific questions is a rubber stamp.
- Every reviewer must verify claims against the actual code — and against vendor code when the claim is about framework behavior — cite `file:line`, and return a verdict: **Approved** or **Needs fixes**, with findings classified Critical / Important / Minor.
- Pre-existing issues (not introduced by the diff) are noted but don't block the verdict; they become follow-up material.
- **Consolidate all verdicts before acting**: dedupe convergent findings into a single bundle. One fix round, not one per reviewer.

## Phase 5 — Fix round

- Any Critical or Important finding → **one mandatory fix round** addressing the whole consolidated bundle.
- Minor findings alone don't trigger a fix round. Fold in the cheap ones if they share files with the bundle; list the rest.
- Findings that need a design decision → ask the user, record the ruling. Findings out of the issue's scope → open a follow-up issue now, so the PR can link it.
- Rulings taken in Phase 1 are binding here: don't re-litigate them in the fix.
- Execution follows Phase 3's flexibility: main agent directly for small bundles; implementer subagent with the fix-round brief (`references/briefs.md`) when the bundle is large.

## Phase 6 — Scoped re-review

After the fix round, re-review **only the fix diff** (base = last pre-fix commit). Same panel composition as Phase 4, with a checklist-based brief:

1. Every consolidated finding is actually ADDRESSED.
2. The fix introduced no new regression.

Clean re-review → proceed to the PR. Not clean → repeat Phase 5 with the residual findings.

## Phase 7 — PR

1. **Follow-up issues first**: open all follow-up issues before the PR, so the body can link them.
2. Title: conventional commit, subject in Italian, issue number: `fix: soggetto della modifica (#78)`.
3. **Labels — by kind of change:**
   - **Release Drafter label, for user-visible changes.** This repo drafts release notes from PR labels (`.github/release-drafter.yml`). If the change affects users, the PR must carry one of:
     `bug` → patch, *Bug Fixes* · `enhancement` → minor, *New Features* · `documentation` → patch, *Documentation* · `breaking changes` → major (also flag it in the body).
     The autolabeler infers these from titles (`fix:`/`bug:`→bug, `feat:`/`feature:`→enhancement, `docs:`→documentation, and `breaking changes` anywhere in the title), but don't rely on it: set the label explicitly with `gh pr edit --add-label`, choosing consciously — defect fix → `bug`; new capability or behavior change → `enhancement`; docs → `documentation`.
   - **Purely internal PRs** (refactor, chore, perf, tests-only — no user-visible change) carry **no** release-drafter label: landing in no release section is the truthful outcome. Forcing `bug` or `enhancement` onto them would misfile them in the notes and force a wrong version bump.
   - **Area label(s)** mirrored from the issue (`security`, `tests`, `gdpr`, …) on every PR, internal or not, so filtering works across issues and PRs. Priority labels belong to the issue, not the PR.
4. Body in Italian, sections: **Problema** (link the issue), **Soluzione**, **Test** (suite numbers and what's covered), **Review** (panel verdicts → fix round → re-review outcome), **Limitazioni / follow-up** (known limitations + links to follow-up issues). End with `Closes #N`.
5. Push the branch, open the PR — and **stop**: merging happens only on explicit user request.

## Per-issue checklist

- [ ] Issue exists (area + priority labels, Problema/Fix proposto/Fonte) — rulings recorded where needed
- [ ] Branch `<type>/<n>-<slug>` from up-to-date `main`
- [ ] TDD red → green; `pint` clean; suite green
- [ ] Panel briefed per diff, launched in parallel; verdicts consolidated
- [ ] Critical/Important → single fix round; follow-up issues opened
- [ ] If a fix round happened: scoped re-review clean (all ADDRESSED, no regressions)
- [ ] PR: `type: subject (#N)` + release-drafter label (none if purely internal) + area labels + body with Problema/Soluzione/Test/Review/Limitazioni + `Closes #N`
- [ ] No merge without an explicit request
