---
name: urm-development
description: Use when implementing a URM issue, fixing a bug, adding a feature or addressing review feedback.
---

For Pro or add-on assignments load these skills from the verified Free checkout, follow the owning repository’s local rules and pin both revisions. Stop only affected checks if a required checkout is missing.

# Develop an issue

When delegated, the parent owns assignment, all GitHub writes, independent verification and pre-QA. The worker owns local steps 2–5 and the authorized candidate commit. Supply the parent with scope, base/head, worktree, checks and gaps. The parent resumes steps 6–7 without repeating the implementation. Before editing or testing use [workspace isolation](../urm-workspace-isolation/SKILL.md).

For review feedback pin the reviewed SHA and latest head. Read unresolved threads, reproduce each concern and record fixed, disputed or blocked with evidence. Recheck affected callers and controls, update the same branch and PR and request a fresh verdict. Respect holds. Do not resolve threads or post replies outside the assignment.


For a low-risk isolated change inspect the diff and direct users, make the smallest fix, run focused [PR verification](../urm-pr-verify/SKILL.md) and report evidence. For authorized delivery use step 1, pin the candidate as described below before verification, then use step 7. Escalate to the full path on shared impact or uncertainty.

**Pin the candidate.** When authorized to commit, stage only intended files, inspect the staged diff and commit locally after self-review. Verify that exact commit against the pinned base in a clean environment. Record both SHAs with the results. For local-only edits without commit authorization verify the working diff and leave board handoff pending.

1. For issue delivery read [GitHub workflow](../urm-github-workflow/SKILL.md). Resolve the issue, latest product decisions, related work, owner repo, base, existing PR and local changes. Claim the card on assignment. Reuse the correct branch or branch from the verified target following recent project conventions. Protect unrelated local work. For a local request stay local.
2. Describe the customer outcome and what must stay unchanged. For bugs reproduce on base and trace the cause. If unavailable record the exact gap and use a failing test or static proof where conclusive. For features compare nearby implementations. Ask only about material unresolved product decisions.
3. For shared or uncertain changes, write a short plan before editing. Identify the owning code with [codebase](../urm-codebase/SKILL.md), record actor, starting state, action, expected result and forbidden side effects per requirement, map [regressions](../urm-regression/SKILL.md), and state the smallest compatible approach, trade-offs and proof per requirement. Use the focused AGENTS.md path for isolated work. Follow any narrower user instructions on delivery.
4. Apply [coding standards](../urm-coding-standards/SKILL.md). For visible changes use [UI/UX](../urm-ui-ux/SKILL.md) before designing. Apply the AGENTS.md trust-boundary gates before editing. Trace Pro and add-ons when shared contracts change. Use urm-ecosystem-tracer for independent cross-repo tracing where useful. Link issues with owner/repo#N and use closing keywords only when this PR fully resolves the issue and closure is intended. Implement in small steps. Prefer a test that fails on base and passes on the candidate.
5. Self-review the entire resulting diff, including new files and build output. Follow each change from actual caller to visible or stored effect. Remove unrelated edits, dead paths and unnecessary abstractions. Exercise the highest-risk negative case. Fix, then rerun affected checks.
6. Pin the candidate as above. Before Code Review, including on the developer's own PR, the coordinator assigns a fresh read-only reviewer to run [PR verification](../urm-pr-verify/SKILL.md) on the full-path diff. For full-path user-facing work also assign an independent QA worker to run [pre-QA](../urm-qa/SKILL.md) on the same candidate in isolation. Both checks return evidence in chat, without approval, publication or board changes. Keep the card in development when a required check fails, is incomplete or cannot run. These checks never replace formal Code Review or formal QA. Run independent verification and pre-QA in parallel only when they can use the same immutable candidate in separate environments. Give fresh reviewers requirements and revisions without your conclusions. Ask the coordinator for independent runs if necessary. A missing required check stays open.
7. For authorized delivery push the same verified commit to the confirmed feature branch. If the commit or base changed, refresh affected checks before handoff. Create or update one PR using .github/PULL_REQUEST_TEMPLATE.md and recent target-branch naming and commit conventions. Include the issue link, cause, scope, reproduction, checks and gaps. Keep incomplete work draft when opening a PR. Recheck remote head, required CI and holds before marking ready and handing off. Never advance an unverified build.

Return issue and PR links, revision, requirement results with evidence, checks not run, actual board state and remaining owner. Recheck the final base and head before handoff. After changes rerun affected checks and refresh the verdict. Never carry a QA PASS to another build.

Use the [plain-language handoff](../urm-github-workflow/comments.md) for the final report. Follow the assigned publication scope.
