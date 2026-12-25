# Product discovery and impact

## Commands

Run from the Free repository root with Node 20 or later. These commands do not change any repository.

```sh
QA=.agents/skills/ur-qa/tools
node $QA/qa.mjs inventory ..                              # Free, Pro and add-on checkouts, with uncommitted changes
node $QA/qa.mjs range BASE_SHA HEAD_SHA .                 # commits and files; use the merge base for a diverged PR
node $QA/qa.mjs impact user_registration_some_hook ..     # who uses this symbol
node $QA/qa.mjs sync . ../user-registration-pro           # shared files that differ from Pro
node $QA/qa.mjs stale .agents/skills/ur-qa/knowledge/dependencies.json BASE_SHA HEAD_SHA
node $QA/project-pro.mjs FREE_BASE FREE_HEAD ../user-registration-pro PRO_REF [ADDON_DIR ADDON_REF ...]
```

`impact` finds literal names in the checkouts beside Free. It misses hook names built at runtime, saved data and repositories you do not have.

`project-pro` writes Pro with this Free change applied, plus any add-ons, to a new temporary folder. Use it for every Free PR that affects Pro, even when there is no Pro PR:

1. Pin current commits. FREE_HEAD must already contain FREE_BASE.
2. Read `projection.json`. Resolve excluded files, drift, deletions and conflicts before relying on the copy.
3. It contains source only. Build assets and dependencies inside the copy, then install it on an isolated site. Never copy it over a checkout.
4. Compare unchanged Pro with projected Pro, using the same add-ons, settings and license state.

## Establish the test oracle first

Retrieve the parent issue, acceptance criteria, product owner decisions, linked PRs (including cross-repo companions), current head/base SHAs, related issues and relevant public documentation. Read actual approved requirements first. Record conflicts, version-specific differences and unknowns. Source, current observed behavior and prior release are evidence, not permission to redefine the expected result. If the original issue is unclear, propose concrete expected behavior and ask only for the unresolved decision. Do other independent tests while waiting.

For an existing bug, reproduce on the correct baseline when possible using its exact configuration. For enhancements, establish prior behavior and intentional differences. Capture the required results before inspecting implementation deeply; revise only with explicit evidence of intended behavior, not because the candidate differs.

## Find the ecosystem

Start from the actual checkout and remotes, not a presumed path, machine, branch or repository owner. Discover Free, Pro, add-on repos and supported versions, inspect current manifests/bootstrap/module activation/dependencies/readmes, packaging and sync workflows, and confirm on a site. Read applicable project subsystem instructions before unfamiliar areas; if a standalone add-on lacks instructions, discover the canonical Free repo instructions and use those alongside actual add-on contracts. Do not assume a machine-specific path. Map free/pro-only features, add-on enable/disable states, public contracts, roles, routes, persistence and external providers from evidence. Do not assume all local checkouts are current or all visible plugins are active. If an affected repository/build is unavailable, identify the missing access and mark impact unresolved.

Product onboarding is iterative: inventory every discovered edition/add-on, map each workflow from setup to real user outcome and admin management, identify saved settings and state transitions, then exercise representative journeys. Mark undiscovered/unverified areas as such. Start QA on an assigned issue without waiting for a full-product inventory, but complete the affected portion before a verdict. Record verified facts by following [learning](learning.md); never claim complete onboarding based on reading source.

## Trace impact in both directions

For each changed behavior/file and contract:
1. Locate full changed behavior in context (not merely the diff). Follow upstream triggers, downstream consumers, shared services, saved data, hooks/filters, shortcode/block/template args, AJAX/REST, cron, webhooks, feature flags, settings and capabilities.
2. Search Free, Pro and each potentially consuming add-on for actual direct and dynamic references; inspect registration/activation and configuration dependencies. A symbol with no Free callers may be an external API. Track transitive edges until no new relevant consumer or side effect appears. State unknowns explicitly.
3. Enumerate user-visible surfaces and state transitions: admin configuration, frontend use, existing data, notifications, access/roles, asynchronous changes, external systems and cleanup.
4. Record coverage/rationale for each discovered affected workflow, edition and add-on, including plausible negative interactions. Exclude unrelated paths with evidence, not convenience. Reassess after findings/new commits.

Prompts, not a fixed checklist: registration/approval/login, profile/My Account, builder/validation, membership lifecycle (purchase/renew/upgrade/downgrade/cancel/expire/reactivate/refund), content access, teams, billing and emails, WP integrations, feature flags and licensed/unlicensed states, old settings and imports. Discover actual current features; do not assume these all apply or are supported in Free.

## Free to Pro

Pro is a separate distribution that currently deactivates Free and runs shared synced code plus premium code. Verify current behavior and canonical sync config/workflow rather than assuming bitwise equality of every file. Identify sync sources/exclusions and target branches, generated assets and release packaging, Pro-specific files and overlays. Identify whether a companion Pro/add-on PR is required.

For a shared Free change:
- Test Free candidate, then build an isolated Pro candidate using the exact sync rules and target revision, preserving Pro-only files and applying companion changes in correct order. Record source SHA, Pro base SHA, companion SHAs, manifest/exclusions, artifact identity and actual installed selection. Never copy an entire Free checkout over Pro or hand-edit generated files.
- Test shared behavior AND Pro-only dependents and affected add-ons against the projected integrated build. Test relevant supported existing version combinations, particularly release/skew or upgrade paths. Never treat Free+Pro simultaneously active as equivalent to actual Pro if bootstrap disables Free.
- A predicted sync is not proof of actual post-merge sync. Record required post-merge check, synchronization state and release order separately. Before release verify actual merged Pro revision and distributable; if a companion/unresolved sync is required for a safe merge, withhold Ready to Merge until verified. A documented, authorized merge sequence may defer the actual post-merge sync check only when all applicable required projected behavior and companion compatibility have passed beforehand; it cannot waive missing tests, and release remains on HOLD until actual sync is verified.
- No pushing companion production fixes or changing sync workflow as QA. If unavailable, request exact build/access and mark required coverage BLOCKED.

For a Pro/add-on-only change, still verify relevant shared Free contracts, minimum supported combinations, and detect whether a change to a synced path will be overwritten. Pro-only success is not a reason to omit affected Free/add-on coverage.
