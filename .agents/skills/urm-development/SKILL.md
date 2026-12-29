---
name: urm-development
description: Use when implementing a URM issue, fixing a bug, adding a feature or addressing review feedback.
---

# Develop an issue

For a low-risk isolated change inspect the diff and direct users, make the smallest fix, run focused [PR verification](../urm-pr-verify/SKILL.md) and report evidence. For authorized delivery use step 1, pin the candidate as described below before verification, then use step 7. Escalate to the full path on shared impact or uncertainty.

**Pin the candidate.** When authorized to commit, stage only intended files, inspect the staged diff and commit locally after self-review. Verify that exact commit against the pinned base in a clean environment. Record both SHAs with the results. For local-only edits without commit authorization verify the working diff and leave board handoff pending.

1. For issue delivery read [GitHub workflow](../urm-github-workflow/SKILL.md). Resolve the issue, latest product decisions, related work, owner repo, base, existing PR and local changes. Claim the card on assignment. Reuse the correct branch or branch from the verified target following recent project conventions. Protect unrelated local work. For a local request stay local.
2. Describe the customer outcome and what must stay unchanged. For bugs reproduce on base and trace the cause. If unavailable record the exact gap and use a failing test or static proof where conclusive. For features compare nearby implementations. Ask only about material unresolved product decisions.
3. For shared or uncertain changes, write a short plan before editing. Identify the owning code with [codebase](../urm-codebase/SKILL.md), record actor, starting state, action, expected result and forbidden side effects per requirement, map [regressions](../urm-regression/SKILL.md), and state the smallest compatible approach, trade-offs and proof per requirement. Use the focused AGENTS.md path for isolated work. Follow any narrower user instructions on delivery.
4. Apply [coding standards](../urm-coding-standards/SKILL.md). For visible changes use [UI/UX](../urm-ui-ux/SKILL.md) before designing. Apply the AGENTS.md trust-boundary gates before editing. Trace Pro and add-ons when shared contracts change. Implement in small steps. Prefer a test that fails on base and passes on the candidate.
5. Self-review the entire resulting diff, including new files and build output. Follow each change from actual caller to visible or stored effect. Remove unrelated edits, dead paths and unnecessary abstractions. Exercise the highest-risk negative case. Fix, then rerun affected checks.
6. Pin the candidate as above. Run [PR verification](../urm-pr-verify/SKILL.md) on the final diff. For full-path user-facing work run independent [pre-QA](../urm-qa/SKILL.md) on the candidate in isolation. Run independent verification and pre-QA in parallel only when they can use the same immutable candidate in separate environments. Give fresh reviewers requirements and revisions without your conclusions. Ask the coordinator for independent runs if necessary. A missing required check stays open.
7. For authorized delivery push the same verified commit to the confirmed feature branch. If the commit or base changed, refresh affected checks before handoff. Create or update one PR using the repository template, issue link, cause, scope, reproduction, checks and gaps. Keep incomplete work draft when opening a PR. Recheck remote head, required CI and holds before marking ready and handing off. Never advance an unverified build.

Return issue and PR links, revision, requirement results with evidence, checks not run, actual board state and remaining owner. Recheck the final base and head before handoff. After changes rerun affected checks and refresh the verdict. Never carry a QA PASS to another build.
