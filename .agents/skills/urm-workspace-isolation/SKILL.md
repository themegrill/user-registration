---
name: urm-workspace-isolation
description: Isolate concurrent URM edits, candidate builds, browser sessions and QA site reservations across agents and worktrees.
---

# One workspace per writer

Use this from the Free tools checkout. Run Git operations from the owning repository. The coordinator records issue, role, run ID, repository, base, branch, worktree and site handle outside the checkout. Use a distinct ID for each worker even on the same issue. Read-only inspection needs no worktree.

## Code and builds

- Before editing, inspect git status and git worktree list --porcelain. Use the current workspace only if dedicated to this assignment. For concurrent writers or uncertain ownership run `node PATH/workspace.mjs start FULL_SHA NEW_BRANCH` from the owning repository. PATH is the absolute directory of this skill. This creates a dedicated linked worktree and prints its location and unique run ID. Omit NEW_BRANCH for detached verification. To resume an existing branch use its verified tip SHA and `--existing BRANCH` after the SHA. If occupied, coordinate with the owner or use a separate branch. Never force checkout, stash, reset, overwrite or share an index.
- Work only inside the returned tree. Build separately in each tree. Pin companion revisions and isolate writable siblings too. Point qa.mjs inventory and impact at the original sibling root. Search each pinned temporary tree separately because discovery by repository name misses random worktree names. Never interpret empty discovery as no consumers. Serialize shared sandbox accounts, webhook endpoints or inboxes unless independently isolated. Keep artifacts, temporary scripts (never write `.qa-*.mjs` inside a repository), browser profiles, evidence, ports and sandbox identities separate by run ID. Verify the installed edition and build before testing. Do not run migrations on shared development sites.
- After handoff inspect status including ignored files. From the original repo run `git worktree remove PATH_TO_OWN_TREE` only for a clean tree you created with all work committed and preserved on a branch or remote. Never force removal. Retain dirty, unpushed or uncertain work and report its location. Keep evidence outside disposable trees.

## Shared QA pool

- Reserve just before reproduction or runtime testing. Use the same Local registry and [QA protocol](../urm-qa/references/functional-testing.md) in every client. For ordinary sites run `node PATH/workspace.mjs take` and keep the returned SITE@RUN. Use `node PATH/../urm-qa/tools/site.mjs free SITE@RUN` in a finally step after stopping your workers and tunnels, including on failure or cancellation.
- For a bounded foreground test prefer `node PATH/workspace.mjs run PROGRAM ARG...`. The child receives URM_QA_HANDLE and URM_QA_SITE. It must target that reservation, finish all work before exiting and leave no background jobs. The wrapper frees the reservation on normal exit, failed start or test failure. On handled SIGINT or SIGTERM it waits for any pending claim, skips launch or signals the running child, then frees the site only after the child closes. A forced kill may still require manual recovery. Never share a developer's reservation with independent QA.
- The helper selects up to URM_QA_MAX_SITES normal sites (default 3) by stable Local ID, preferring a running site within that pool. Set the same limit across clients. It polls contention for URM_QA_WAIT_SECONDS (default 60) then reports a blocker. This limits helper selection, not manual use. Never create on contention. Coordinate new sites explicitly within the limit. Stable and multisite use their own pools via site.mjs with a fresh ID from `workspace.mjs id`.
- A crash may leave a busy marker. Check the owner, processes, tunnels and last activity with site.mjs list. Never reclaim by age alone. Obtain user confirmation before freeing an abandoned handle. A client bypassing the protocol or using a different registry is outside this coordination.
