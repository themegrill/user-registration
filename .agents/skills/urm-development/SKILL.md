---
name: urm-development
description: Use when implementing a URM issue, fixing a bug, adding a feature or addressing review feedback.
---

# Develop an issue

1. Read [GitHub workflow](../urm-github-workflow/SKILL.md). Resolve the issue, latest product decisions, related work, owner repo, base, existing PR and local changes. Claim the card on assignment. Reuse the correct branch or branch from the verified target following recent project conventions. Protect unrelated local work. For a local request stay local.
2. Describe the customer outcome and what must stay unchanged. For bugs reproduce on base and trace the cause. If unavailable record the exact gap and use a failing test or static proof where conclusive. For features compare nearby implementations. Ask only about material unresolved product decisions.
3. For shared or uncertain changes, write a short plan before editing. Identify the owning code with [codebase](../urm-codebase/SKILL.md), map [regressions](../urm-regression/SKILL.md), and state the smallest compatible approach, trade-offs and proof per requirement. Use the focused AGENTS.md path for isolated work. Follow any narrower user instructions on delivery.
4. Apply [coding standards](../urm-coding-standards/SKILL.md). For visible changes use [UI/UX](../urm-ui-ux/SKILL.md) before designing. Apply the AGENTS.md trust-boundary gates before editing. Trace Pro and add-ons when shared contracts change. Implement in small steps. Prefer a test that fails on base and passes on the candidate.
5. Self-review the entire resulting diff, including new files and build output. Follow each change from actual caller to visible or stored effect. Remove unrelated edits, dead paths and unnecessary abstractions. Exercise the highest-risk negative case. Fix, then rerun affected checks.
6. Run [PR verification](../urm-pr-verify/SKILL.md) on the final diff. For full-path user-facing work run independent [pre-QA](../urm-qa/SKILL.md) on the candidate in isolation. Give fresh reviewers requirements and revisions without your conclusions. Ask the coordinator for independent runs if necessary. A missing required check stays open.
7. For authorized delivery stage only intended files, inspect the staged diff, commit and push to the verified feature branch. Create or update one PR using the repository template, issue link, cause, scope, reproduction, checks and gaps. Keep incomplete work draft when opening a PR. Recheck remote head, required CI and holds before marking ready and handing off. Never advance an unverified build.

Return issue and PR links, revision, requirement results with evidence, checks not run, actual board state and remaining owner. A new commit invalidates affected proof.
