# Release QA

Test what customers will install, as one product. Earlier PR passes help you plan. They do not prove the release.

1. **Find the real release scope.** For each releasing product (Free, Pro, and any releasing add-on), compare the last shipped release tag with the candidate commit. Account for every merged PR, direct commit, Free→Pro sync, and revert — never rely on milestones or dates. If either ref is unclear, ask.
2. **Synthesize collision zones and cross-product risk.** Read the linked issues and diffs together to spot **hotspots**: workflows, services, tables, hooks, settings screens, or JS assets touched by multiple PRs in this release, or Free changes that interact with Pro/add-on code. Write explicit combined-scenario cases for every hotspot, not just isolated per-PR happy paths.
3. **Write the plan:** products, versions and commits, every included PR, collision hotspots, a **change-specific pre-upgrade customer seed design** covering every PR and legacy flag, environments, missing resources, and known risks. **For a major release, wait for the user to approve it before running any test.** Ask if you are not sure it is major. Approval covers that scope and candidate only.
4. **Test the real ZIPs** built from the candidate, including the actual Free to Pro sync. Record each with `node .agents/skills/ur-qa/tools/qa.mjs hash FILE.zip`. Follow the [upgrade playbook](../playbooks/upgrades.md). For every product, test:
   - a fresh install
   - an upgrade from the last release seeded with realistic existing-customer data tailored to this release's PRs and hotspots (verify both data survival and real journeys executed *as those pre-existing customers*)
   - older versions when a migration, legacy path or known customer group makes them risky. Say why you chose or skipped them.
5. **Cover every included PR,** every collision hotspot, core revenue/auth/access journeys, real gateway sandboxes, supported WordPress and PHP limits (floor 7.4 and latest), and add-ons at their current public versions — watching PHP/plugin logs, DB state, and rendered emails throughout.
6. **Recheck the hashes, then decide.** Run a cold challenger (`urm-devil-advocate` or a fresh subagent) to check whether any included PR, hotspot, twin path, or legacy path lacks proof. GO needs every required case passed. NO-GO means a confirmed blocking defect. HOLD means something required is missing.

In the ledger set `mode`, `major`, `previous` (last version per product) and, for a major release, `approvedBuild` and `approval`. Each product needs one required case with `kind: "fresh"` and one with `kind: "upgrade"` and `from`.

Put the report where the user asks. Do not publish, tag or merge.
