---
name: ur-code-review
description: Review URM PRs, branches and local changes across Free, Pro and add-ons for regressions, compatibility, migrations, concurrency and security.
---

# URM code review

Stay read-only unless explicitly asked to post or fix. Derive expected behavior from the issue and base. Pin base/head and include staged, unstaged and untracked work for local reviews.

For an isolated low-risk review follow the focused path in [pr-verify](../pr-verify/SKILL.md). Expand only if impact warrants it or a full review was requested.

## Trace the change

Use [pr-verify](../pr-verify/SKILL.md) once for the diff, security notes and applicable checks. Share that inventory within this review. Read complete changed functions and follow callers and callees. Search by symbol before expanding. Look for upstream guards, schema guarantees and competing explanations. Use Git history (`git log -S` or `-L`) before accepting removed, rewritten, reordered or weakened conditions, fallbacks, guards, writes, queries or hook priorities.

Read matching sections of [review paths](references/review-paths.md) by heading. Follow evidence beyond these examples.

- **Parallel entry points** — compare every route to the behavior. Does the change fix the cause across them?
- **Free, Pro and add-on consumers** — check sync ownership, drift, direct and implicit contracts including timing. For shared behavior read [ecosystem and compatibility](references/ecosystem-and-backward-compat.md).
- **Existing installations and migrations** — verify old data without re-saving, deleted references, public overrides and repeatable migrations in both editions.
- **PHP and WordPress behavior** — check platform floors, strict types, falsey values, multisite, cache and time boundaries.
- **Timing and partial failure** — trace retries, reordering, duplicate events and recovery after external effects.
- **Trust boundaries** — use `SECURITY.md` for reportability, and apply ur-security and its matching reference. Keep security findings private.

## Verify independently

Keep Code Review deep, fast, and strictly code-level: trace full call graphs, contracts, migrations, concurrency, and security rigorously, and run fast deterministic local checks (`php -l`, `phpcs`, `prettier`/`typecheck`, isolated PHP security/unit tests, CLI tests, or tiny standalone PHP/Node probes outside the checkout). If offline and local PHPCS is missing, try the sibling Pro vendor binary. Check dependency changes against manifests and generated lockfiles. Separate old violations from regressions. Do **not** boot Local WordPress sites, WordPress Playground, browsers, tunnels, or payment sandboxes during Code Review — runtime and browser verification belong to `.agents/skills/ur-qa/SKILL.md`, and handing them to QA is expected rather than a blocker.

For non-trivial approvals require a fresh read-only challenger given the issue and diff without prior conclusions. Use Claude's `urm-devil-advocate` or an equivalent isolated reviewer. Verify each lead. Delegate separate cross-repo tracing only when useful. Keep challenges independent of implementation and prior reviews.

## Coverage before the verdict

- For each requirement trace the trigger, guards, writes, failure exits and downstream effect on base and candidate. Give concrete file and symbol references. Include a counterexample that would fail if the implementation were wrong. Keep uncovered requirements visible.
- For each affected contract record repository, revision and dirty state, consumer, old vs new behavior and proof or gap. Distinguish inspected consumers, ruled-out consumers (why), and unavailable ones. A sibling is required when its behavior could change the safety conclusion. Apply this same rule to sync, indirect reads and changed timing even if no symbol changed.
- For each behaviour the issue or PR claims, name the screen, button or request a user reaches it through and the condition that shows it. A correct handler behind a hidden control does not deliver the claim.
- For a bug fix, read the latest release tag of each edition and say whether released users have the bug.
- Record the independent challenge and resolution of each lead. If independent review is required and unavailable, leave it open. For tooling changes exercise the CLI and inspect failure output. A passing suite alone cannot establish that a regression test detects the defect.
- Compare the final revision and local diff with the reviewed inputs. Reopen affected checks after changes.

## Verdict & report

- Decide in order. **CHANGES REQUESTED** for confirmed blockers or major regressions, even with other gaps. Otherwise **BLOCKED** for unresolved material risks, missing required checks, missing required consumers or stale inputs. Otherwise **APPROVE FOR QA**. Report unrelated unavailable siblings without blocking. Approval covers review only.
- Findings first, ordered `BLOCKER` → `MAJOR` → `MINOR`. For each: `repo:file:line`, **Confirmed** or **Suspected**, exact causal failure scenario (existing state / add-on → trigger → broken outcome), and minimal fix direction.
- End with **Checked** (repos/files traced, commands run, exact results) and **Not checked** (missing repos, live browser/sandbox verification handed off to `.agents/skills/ur-qa/SKILL.md`). Never report "clean" if a required check or affected repo was skipped.
- **For QA:** list what changed and, for nearby behaviour that did not change, what it does today, so QA does not expect something the product never did.
- **GitHub & board handoff (ask before any write):**
  - Normal (non-security) code review comments belong on the **PR**; board status updates and brief handoff notes belong on the **linked GitHub issue/card** (`QA review` or `In progress`).
  - **Security findings must never be posted on a public PR or public issue.** Keep security details strictly in chat or on a verified private issue (`gh repo view OWNER/REPO --json isPrivate` returns `true`, e.g. `themegrill/user-registration-pro`).
  - On **APPROVE FOR QA**, ask the user in chat: *"Code review looks good and is ready for QA review. Should I move the linked issue to `QA review` (and submit the PR approval)?"*
  - On **CHANGES REQUESTED**, ask the user in chat whether to post the non-security review comments on the PR (putting any security details only on the private issue) and move the linked issue to `In progress` with a brief status note.
  - Never post comments, submit reviews, or move cards until the user confirms.
