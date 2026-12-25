# Release QA

Test what customers will install, as one product. Earlier PR passes help you plan. They do not prove the release.

1. **Find the scope.** For each releasing product, take the last version customers actually received and compare it with the candidate commit. Account for every commit: merged PRs, direct commits, syncs and reverts. Do not rely on milestones or dates. If the last release or the candidate is unclear, ask.
2. **Look for combined risk.** Read the linked issues and list where changes touch the same feature, table, setting or screen. Add cases for those overlaps and for the core journeys.
3. **Write the plan:** products, versions and commits, included changes, cases, upgrade paths, environments, missing resources and known risks. **For a major release, wait for the user to approve it before running any test.** Ask if you are not sure it is major. Approval covers that scope and candidate only.
4. **Test the real ZIPs** built from the candidate, including the actual Free to Pro sync. Record each with `node .agents/skills/ur-qa/tools/qa.mjs hash FILE.zip`. Follow the [upgrade playbook](../playbooks/upgrades.md). For every product, test:
   - a fresh install
   - an upgrade from the last release, with realistic old data
   - older versions when a migration, legacy path or known customer group makes them risky. Say why you chose or skipped them.
5. **Cover every included change,** the overlaps, the core journeys, real gateway sandboxes, the supported WordPress and PHP limits, and add-ons at their current public versions.
6. **Recheck the hashes, then decide.** GO needs every required case passed. NO-GO means a confirmed blocking defect. HOLD means something required is missing.

In the ledger set `mode`, `major`, `previous` (last version per product) and, for a major release, `approvedBuild` and `approval`. Each product needs one required case with `kind: "fresh"` and one with `kind: "upgrade"` and `from`.

Put the report where the user asks. Do not publish, tag or merge.
