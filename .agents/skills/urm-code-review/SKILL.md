---
name: urm-code-review
description: Review URM PRs, branches and local changes across Free, Pro and add-ons for regressions, compatibility, migrations, concurrency and security.
---

For Pro or add-on assignments load these skills from the verified Free checkout, follow the owning repository’s local rules and pin both revisions. Stop only affected checks if a required checkout is missing.

# URM code review

Review workers remain read-only. The coordinator owns authorized publication. Route requested fixes separately through [development](../urm-development/SKILL.md). Derive expected behavior from the issue and base. Pin base/head and include staged, unstaged and untracked work for local reviews.

For an isolated low-risk review follow the focused path in [urm-pr-verify](../urm-pr-verify/SKILL.md). Expand only if impact warrants it or a full review was requested.

## Establish impact

State the customer outcome and what must remain unchanged before considering previous verdicts. Verify claims from authors, agents and reviewers independently. For each material concern trace a reachable trigger through guards to an observable consequence. Try the strongest contrary explanation, including upstream checks and alternative routes. Distinguish an introduced defect, existing behavior, uncertain requirement and optional improvement. Drop disproven findings. Zero defects is a valid result.

On a revision, pin old and new heads. Inspect the delta and recheck each finding, new risks and affected callers against the full final diff. Reuse observations only within the same run with unchanged inputs. Changes to assumptions, dependencies or base reopen affected checks. Explain why disputed findings stand or were withdrawn.

## Prove the finding

For shared changes use [regression](../urm-regression/SKILL.md) to select affected paths. Check [coding standards](../urm-coding-standards/SKILL.md) and the static portion of [UI/UX](../urm-ui-ux/SKILL.md) where applicable. Start from the real caller. For changed strings and settings, follow interpolation, localization, rendering and consumption. A changed variable with no reader cannot deliver a fix.

For each potential blocker compare the same actor, data and action on base and head. Identify the first differing decision and the observable outcome. Check upstream guards and a nearby unaffected control. Report the smallest decisive evidence. If the base already fails, distinguish an unmet issue requirement from an unrelated existing bug. Neither an unverified hypothesis nor a style preference is a confirmed regression.

On re-review list each previous finding as resolved, still open, withdrawn with reason, or unverified. Separate new issues from that list. If the prior SHA is unavailable, inspect the full current change and disclose the comparison gap.

## Trace the change

Use [urm-pr-verify](../urm-pr-verify/SKILL.md) once for the diff, security notes and applicable checks. Share that inventory within this review. Read complete changed functions and follow callers and callees. Search by symbol before expanding. Look for upstream guards, schema guarantees and competing explanations. Use Git history (`git log -S` or `-L`) before accepting removed, rewritten, reordered or weakened conditions, fallbacks, guards, writes, queries or hook priorities.

Read matching sections of [review paths](references/review-paths.md) by heading. Follow evidence beyond these examples.

- **Parallel entry points** — compare every route to the behavior. Does the change fix the cause across them?
- **Free, Pro and add-on consumers** — check sync ownership, drift, direct and implicit contracts including timing. For shared behavior read [ecosystem and compatibility](references/ecosystem-and-backward-compat.md).
- **Existing installations and migrations** — verify old data without re-saving, deleted references, public overrides and repeatable migrations in both editions.
- **PHP and WordPress behavior** — check platform floors, strict types, falsey values, multisite, cache and time boundaries.
- **Timing and partial failure** — trace retries, reordering, duplicate events and recovery after external effects.
- **Trust boundaries** — use `SECURITY.md` for reportability, and apply urm-security and its matching reference. Keep security findings private.

## Verify independently

Keep Code Review deep, fast, and strictly code-level: trace full call graphs, contracts, migrations, concurrency, and security rigorously, and run fast deterministic local checks (`php -l`, `phpcs`, `prettier`/`typecheck`, isolated PHP security/unit tests, CLI tests, or tiny standalone PHP/Node probes outside the checkout). If offline and local PHPCS is missing, try the sibling Pro vendor binary. Check dependency changes against manifests and generated lockfiles. Separate old violations from regressions. Do **not** boot Local WordPress sites, WordPress Playground, browsers, tunnels, or payment sandboxes during Code Review — runtime and browser verification belong to `.agents/skills/urm-qa/SKILL.md`, and handing them to QA is expected rather than a blocker.

For non-trivial approvals require a fresh read-only challenger given the issue and diff without prior conclusions. Pass the complete diff or a readable file path, candidate checkout and both SHAs. Use Claude's `urm-devil-advocate` or an equivalent isolated reviewer. Verify each lead. Delegate separate cross-repo tracing only when useful. Keep challenges independent of implementation and prior reviews.

## Coverage before the verdict

- For each requirement trace the trigger, guards, writes, failure exits and downstream effect on base and candidate. Give concrete file and symbol references. Include a counterexample that would fail if the implementation were wrong. Keep uncovered requirements visible.
- For each affected contract record repository, revision and dirty state, consumer, old vs new behavior and proof or gap. Distinguish inspected consumers, ruled-out consumers (why), and unavailable ones. A sibling is required when its behavior could change the safety conclusion. Apply this same rule to sync, indirect reads and changed timing even if no symbol changed.
- For each behaviour the issue or PR claims, name the screen, button or request a user reaches it through and the condition that shows it. A correct handler behind a hidden control does not deliver the claim.
- Inspect affected release tags for release exposure claims, hotfixes, upgrade regressions or security impact. For other bug fixes compare the pinned base and head. Distinguish code-level exposure from reproduced customer impact. Leave unverified versions explicit.
- Record the independent challenge and resolution of each lead. If independent review is required and unavailable, leave it open. For tooling changes exercise the CLI and inspect failure output. A passing suite alone cannot establish that a regression test detects the defect.
- Compare the final revision and local diff with the reviewed inputs. Reopen affected checks after changes.

## Verdict & report

If one of your findings proves wrong, or a defect you missed turns up, follow [learning](../urm-qa/references/learning.md).

- Decide in order. **CHANGES REQUESTED** for confirmed blockers or major regressions, even with other gaps. Otherwise **BLOCKED** for unresolved material risks, missing required checks, missing required consumers or stale inputs. Otherwise **APPROVE FOR QA**. Report unrelated unavailable siblings without blocking. Approval covers review only.
- Findings first, ordered `BLOCKER` → `MAJOR` → `MINOR`. For each: `repo:file:line`, **Confirmed** or **Suspected**, exact causal failure scenario (existing state / add-on → trigger → broken outcome), and minimal fix direction.
- End with **Checked** (repos/files traced, commands run, exact results) and **Not checked** (missing repos, live browser/sandbox verification handed off to `.agents/skills/urm-qa/SKILL.md`). Never report "clean" if a required check or affected repo was skipped.
- **For QA:** list what changed and, for nearby behaviour that did not change, what it does today, so QA does not expect something the product never did. Include entry conditions, affected editions, highest-impact counterexample and unverified assumptions. Keep implementation observations distinct from requirements. Give QA the original requirements first so it can derive independent expectations.
- **Handoff:** Return the verdict and pinned base/head to the coordinator. Follow [GitHub workflow](../urm-github-workflow/SKILL.md) for authorized publication and status. Keep security details out of public reviews, issues and links. A chat review never changes a card.

Use the [plain-language handoff](../urm-github-workflow/comments.md) for the final report. Follow the assigned publication scope.
