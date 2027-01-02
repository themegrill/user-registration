# Plan and execute

## Plan

Copy [ledger.json](../templates/ledger.json) to a folder outside the repository. For formal QA set assignmentId to a stable identifier such as URM-1739 and roundId to a fresh workspace.mjs id for each round. Keep both on publication retries. Keep screenshots, logs and traces beside it.

Write each case with its expected result before running it. Include:

- the reported case with its exact settings, and every acceptance criterion
- the matching playbook's "must stay true" list and the misses that apply
- each affected edition, add-on, role and gateway
- one negative control that would fail if the feature were off or the wrong build were running

Choose by risk, not by combining everything. Put first what could lock out a paying customer, charge wrongly, lose data or block signups. Note which combinations you left out and why. Run a normal PR without waiting for approval. A major release needs its plan approved first.

### List the risks

Fill `risks` before the first run. Read the issue and its comments, every PR review and thread, and the diff. Get the challenger's list for high and critical changes and releases. Add the playbook items that apply. Write each thing that could go wrong for a customer as one entry:

`{"risk": "An old renewal marker gives a second period", "source": "code review", "cases": ["R1"]}`

- `source` is `issue`, `code review`, `diff`, `challenger`, `playbook` or `exploration`.
- `cases` names the required tests that answer it. The gate does not pass while one is unfinished. If a risk may be impossible here, plan its case with `required: false`. Then either prove that and mark it `N/A`, or promote it to required and test it. "The reviewer said it does not block" is not proof.
- Include risks this change did not create but now exposes. Fixing a check that never ran can wake up old saved data, so test with the leftovers customers already have as well as new members.
- Set `security` on a risk as you would on a case.
- Never leave a risk only in `review`, `excluded` or the report. The gate cannot read those. Before the verdict, search your own notes for "not run", "not tested" and "gap", and move each one here.

### Select by impact

Set `impact` to the level below. The gate requires a challenger for `high`, `critical` and releases.

Use the smallest level that covers the reachable risk. Escalate as evidence changes. Record reasons for omissions.

- Low: isolated text or layout. Follow AGENTS.md for focused checks.
- Medium: settings and form behavior. Test the main journey, rejection, persistence and nearest sibling path.
- High: roles, shared data, upgrades or integrations. Add independent challenge, existing customers, affected editions, recovery and compatibility.
- Critical: charges, authentication, access or destructive migration. Add real sandbox effects where applicable, retry and concurrency.

After reading the review handoff, reconcile routes, editions, hidden prerequisites and uncertainties, and ask what observation would disprove each claim. A success notice proves only the message: follow effects through saved state, customer access, mail or gateway and recovery.

For newly discovered material risk, append a required case or promote the same optional case in the working ledger. Set required and material true, with reason naming the reachable trigger and impact. Preserve the original plan and other case fields. Reapprove expanded major release scope. Missing proof keeps the case open.

## Keep it fast

- Prioritize the main journey. Report confirmed defects promptly. Continue independent cases and mark dependent ones NOT TESTED with a reason. Reproduce once on base per symptom and group cases by build.
- Reuse a verified baseline only within this run for identical build, dependencies, configuration, actors and initial data. Recheck after changes. Use a fresh context per PR and separate sites for parallel runs. Keep one-off scripts in the external run folder (never write `.qa-*.mjs` or temporary scripts inside any repository). Use [setup tools](payments-setup.md), then exercise the changed behavior in a browser. Wait for observable state and inspect each changed screen. Reproduce tool errors before attributing them to the product.
- Keep output small. Leave CI and coding standards to review.

Before the first run, tell the user how many cases and build switches you plan. If they ask for a **quick check,** run only the main journey of each PR and edition. A quick check ends in FAIL or INCOMPLETE, never PASS.

## Prepare the site

**Use persistent QA sites.** `node .agents/skills/urm-qa/tools/site.mjs list` shows each as running or halted and who holds it. Reuse plans, forms and sandbox settings. Use them only through `site.mjs`, which cannot see other use.
- For normal sites use [workspace isolation](../../urm-workspace-isolation/SKILL.md) and its `workspace.mjs take` wrapper. For special pools use `site.mjs take RUN KIND` with a unique run ID. Announce the site and use the returned SITE@RUN for commands. `take` gives a running site first and starts a halted one. Unknown status requires a successful WP-CLI probe. If warned, verify HTTP before UI work. A short-lived reservation lock protects updates. `take` passes over a site that is locked, unreadable, does not start, fails its check or has a broken QA marker, and lists it in `skipped`: report it. No command repairs a marker. Never edit or delete its reservation or lock until you have verified no command owns it. `take` stops when it cannot confirm its own reservation or lock was released; report that as printed. Always finish with `site.mjs free SITE@RUN`; nothing frees it for you. A stale reservation may be a crashed run: ask the user before freeing it with that run's name.
- If none is marked for QA, ask and wait for a choice. Recommend `site.mjs create qa` with Local running. Alternatives are Playground or an approved disposable site (`site.mjs claim NAME`, then take). Never claim working copies. Outside Local use the WordPress path. Windows needs UR_QA_WP_CLI pointing to wp-cli.phar.
- One site per concurrent test session, even on the same PR. Respect the shared pool limit and bounded wait. Never auto-create extra sites on contention. `create` refuses while a site of that kind is free. Never share or release someone else's site.

On QA only, manage plugins, users, members, orders and settings freely. Leave reusable fixtures in place. A plan, form, field, member or setting a case needs but the site lacks is not a missing resource: create it, such as a free plan or a gateway in test mode. `setup` makes paid plans only. NOT TESTED is for what only a person can give, such as a key or license; say what you tried.

- Install a build with `site.mjs install SITE@RUN PLUGIN_FOLDER BUILD_DIR`, or a release ZIP through wp-admin.
- Use new people in every run, and set each option the case depends on. Never assume what the last run left behind.
- For a fresh install, a first-run screen, or a failure that leftover data could explain, run `site.mjs reset SITE@RUN`. It takes seconds and wipes that site's database.
- When a sandbox key is missing, follow [payment setup](payments-setup.md) and [ask for it](#finish-every-case). Never print a key or have one pasted in chat.
- **Released baseline:** create `qa-stable` once if absent. Use `site.mjs take RUN stable` then `site.mjs release SITE@RUN` for Free and Pro, or name every plugin to update, Free and Pro included, because named slugs replace that default. Free installs from WordPress.org and activates after deactivating Pro. Pro and add-ons use their own GitHub releases. Activate Pro separately to test it and verify the running edition. Compare failures on the PR base too. Run upgrades on a normal QA site.
- When the case needs HTTPS, run `site.mjs https SITE@RUN`. Local's certificate is its own, so open the browser with `ignoreHTTPSErrors` or `curl -k`, and never change the computer's trusted certificates. A tunnel address has a real one.
- When the case needs multisite, use `site.mjs take RUN subdir` or `site.mjs take RUN subdomain` for a specific topology. Legacy `take RUN multisite` accepts either. If there is none, `site.mjs create qa-ms` makes one with subfolders; add `subdomain` for subdomains. For a fresh start there, add a sub-site with `site.mjs wp SITE@RUN site create --slug=NEW`. Test network activation and activation on one sub-site when the change touches install, options, users or roles.
- Still close what lives outside the site: tunnels, gateway webhooks and sandbox subscriptions. `site.mjs close SITE@RUN` does this for PayPal.

**Other sites:** get consent before changes, protect working copies and restore settings.

Use [TasteWP](https://tastewp.com/) or try.new for temporary hosting when necessary. Retain evidence before expiry. Only upload public Free unless approved. Ask before sharing any sandbox key.

Use Playground for other PHP versions or when Local is unavailable. It uses Node and SQLite and cannot receive webhooks. Ask only for missing resources, never live keys. Continue unblocked tests.

Start sites by impact. Compare base and candidate, adding Pro or PHP versions as needed. Preserve required coverage.

### Playground

Put a **built copy** of the plugin in BUILD, never the checkout, because the site can write to it. Make it outside the WordPress folders. `git archive` leaves out the build files, so use a clone, and give it the exact commit because `origin/develop` inside a clone is your local branch:

```sh
git clone --shared --no-checkout . BUILD && git -C BUILD checkout --detach COMMIT_SHA
cd BUILD && composer install --no-dev && pnpm install --frozen-lockfile && pnpm build:no-makepot
```

If you copy `vendor`, `chunks` or `build` from a checkout instead, first check that the change does not touch their sources, and say so in the report.

Copy `qa-mail-log.php` and `wordpress.php` from `tools/` into an empty folder MU, and save this as `blueprint.json`:

```json
{"preferredVersions":{"php":"8.3","wp":"latest"},"steps":[
  {"step":"defineWpConfigConsts","consts":{"WP_DEBUG":true,"WP_DEBUG_LOG":"/wordpress/wp-content/mu-plugins/debug.log"}},
  {"step":"activatePlugin","pluginPath":"user-registration/user-registration.php"}]}
```

```sh
npx @wp-playground/cli@3.1.53 server --port=FREE_PORT --blueprint=blueprint.json \
  --mount-dir BUILD /wordpress/wp-content/plugins/user-registration \
  --mount-dir MU /wordpress/wp-content/mu-plugins
```

- Set PHP in the blueprint. With a blueprint, `--php` is ignored although the banner repeats it.
- For Pro, change both plugin paths to `user-registration-pro`.
- In Git Bash, set `MSYS_NO_PATHCONV=1` first.
- The first login can take over 25 seconds. Sign in once with a 60-second timeout before the real run, as `admin` / `password`.
- Mail appears in `MU/qa-mail.jsonl` and PHP errors in `MU/debug.log`.
- Stopping `npx` can leave the server running. Find the process that listens on your port, check that its command line is yours, and stop only that one.

### On any site

- Activating the plugin does not create its pages or form. Open the setup wizard once, as a real owner would. See "Environment notes" in `.themegrill-qa/knowledge.md`.
- Prove which build is running, before and after testing: commit or ZIP hash, active plugin folder, versions, modules, theme, PHP and gateway mode. `tools/wordpress.php` prints most of it, through `wp eval-file` or, in Playground, at `/wp-admin/?qa_snapshot=1` while signed in as admin. Report versions from the running site, never from the command you typed. Assets must match the tested commit.
- Make sure you can read outgoing mail. Local has Mailpit. If you cannot, email cases are BLOCKED.
- Read only log lines written during your test.
- Use made-up people. On any site except the QA site, remove what you created.

## Execute

- **Use a real browser for what a user does.** Use Playwright (`@playwright/test` is in this repo), the browser tool you have, or both. When running a one-off Playwright script from your external run folder with cwd at the Free root, load Playwright via `createRequire(join(process.cwd(), 'package.json'))('@playwright/test')` or import `open` from `browser.mjs` using an absolute `file://` URL — never place `.qa-*.mjs` inside the repository to resolve `node_modules`. WP-CLI, the API and the database are for setup and checking, not for doing the step under test.
- Use a separate browser context for each person: visitor, member, admin.
- Verify UI after reload/re-login, DB deltas including untouched fields, and external effects (mail with resolved tags, gateway, access). Check source for leaks and logs for PHP/DB errors, warnings, console and HTTP failures. On rejection verify no write, charge, grant or email.
- Test keyboard, focus, labels, phone width and translations for UI. Explore double clicks, back/refresh/abandon and retry, zero prices, escaping, timezone, conflicting settings, duplicate jobs and races as relevant.
- Seed legacy data on base before switching builds. Exercise upgraded customer accounts including deleted references and disabled add-ons per [upgrades](../playbooks/upgrades.md).
- On a failure, repeat it from clean data, then run the same steps on the base build and the released version (`qa-stable`). That tells you whether the PR caused it and whether users already have it. Do the same before you expect behaviour the issue does not state.
- For a flaky result, keep the first failure and find the cause. A lucky retry is not a pass.

### Finish every case

Untested is not a result you may choose. For each open case:

1. **Try other ways first.** Create the data, reserve another QA site, use a sandbox, a test clock, a tunnel, Playground or another PHP version. Write what you tried in `tried`.
2. **Then ask for one exact thing.** Put it in `ask`: which key, account, licence or decision, where to save it and which tests need it. The gate returns these as `askUser`. The parent asks the user in chat, all in one message. A worker cannot ask, so it returns them to the parent and stays ready to continue.
3. **Keep going.** Finish everything that does not need the answer. When it arrives, resume from the same ledger.
4. **Or hand over the step.** Give a person short steps, the expected result and the evidence to send back. Mark that case as tested by them.

The gate's `finish` list is work you still owe. It must be empty before you return a verdict other than FAIL. Report INCOMPLETE only when the user said no, cannot give what you asked for, or wanted a quick check. Quote that in the case's `reason`. Never turn an open case into a pass, an optional case or an `N/A` to close the list.

## Before the verdict

1. Re-read the issue as if someone else had tested it. Which requirement has no case?
2. Name the most likely thing you missed: an old site, a second plan, another language, a module switched off, another edition. Test it.
3. Open your evidence. Does it show the expected result, or only that a page loaded?
4. Confirm the build did not change while you were testing.
5. For a bug, run the reported case on `qa-stable` and say whether the released version has it.

For high and critical impact (payments, access, migrations, cross-addon changes) and releases, a fresh cold challenger (`urm-devil-advocate` or a fresh subagent) derives break scenarios from the issue and diff *before* testing starts, without seeing your ledger. For delegated QA the parent runs it first, with scope, base/head IDs, candidate path and the full diff or a readable patch file, and passes the answer to the worker. Save it as the file named by `challenge` and turn every real scenario into a risk with a test. A worker without one returns to the parent for it. A self-check never replaces it. For smaller changes do a skeptical self-check and note it in the report.

## Prove the comparison

Pin the full base revision or ZIP digest in plan and ledger `base`; when editions differ use one per product, such as `{"Free":"…","Pro":"…"}`. Set `reported: true` on required reproductions. In each compared case, point `baseEvidence` to a JSON observation under the run directory. Copy the case identity (product, scope, method, real, steps, expected, kind and from), set build to that edition's pinned base, and record actual, result and evidence from that separate run. Keep raw proof distinct from candidate proof. Check that base and candidate truly ran with equivalent data and active builds. The CLI checks metadata and files, not their truth.

- A base failure and verified candidate pass prove a fix. Without baseline failure evidence report candidate success separately and leave the fix unproven.
- A base pass and confirmed candidate failure prove a regression. Link the case via finding to a current regression or new ui-blocker. Do not file a child without proof. A ui-blocker on a screen the base lacks needs no base pass: set `noBaseline` on its failed case to say why.
- The same symptom failing on both builds is an older defect. Unknown origin never passes: a required failure, or an optional one nobody calls old, fails, and an optional one called `existing` without base proof leaves the run incomplete. Suggestions cannot excuse failures.
- Record released impact separately with version and proof. Only repeat comparisons for reported bugs, new symptoms and disputed expectations.

## Verdict gate

`node .agents/skills/urm-qa/tools/qa.mjs gate LEDGER.json CURRENT_BUILD_ID`

Before execution, save the planned ledger as plan.json beside the working ledger. Pin target commits and ZIP hashes, requirements, products, sync mode, scope, release major flag and previous versions, case IDs, required flags, method and expected values. Map each product in plugins to its exact plugin file key and code digest from wordpress.php on an independently verified candidate install. Use the SHA-256 from `qa.mjs hash PATH/plan.json` as CURRENT_BUILD_ID. Preserve the original plan. Add discoveries to the working ledger as new cases. Add new behaviors to scope and cover each edition. Expanded major release scope requires a newly approved plan. For a changed candidate start a new plan and append prior failures only to the working ledger. Exit 2 means not passed.

For each PASS and FAIL, case before and after name distinct wordpress.php JSON snapshots bracketing the batch on that installation with the candidate active. If the change stops the plugin from activating, set `activationFailed: true` on the FAIL case; its snapshots then only need this build's files. For upgrades bracket the post-upgrade checks and separately retain the previous state and transition evidence. Record one case per observable state transition (role, initial state, action, expected state and forbidden side effects). Use a control that demonstrably fails with the wrong build or feature disabled. Save the coverage challenge, reviewer, gaps and their disposition in the file named by review. Missing required challenge means reviewed stays false. Old ledgers need new proof before passing.

| Field | Rule |
| --- | --- |
| `test` | A short name for the case, as the report's reader would say it |
| `reported` | `true` on the cases that reproduce the reported bug. The report's "fixed" answer comes from them. |
| `purpose` | Explain the user risk in one sentence. Use public-safe steps and observations, with no customer data or keys. |
| `round`, `previousReport`, `summary`, `tested` | The report's heading, link to the last round, opening sentences and build line. Required for formal QA. See [QA report](../templates/qa-report.md). |
| `evidenceCaption`, `evidenceUrl`, `beforeUrl` | What to look at in the picture, a redacted, approved GitHub attachment, and the same screen without the change. Never substitute a URL for local evidence. |
| `note` | One plain sentence for the report: what happened and why. Write it for every case that did not pass. |
| `actual` | Record the observed value independently in the same units as expected. PASS requires exact equality, and a FAIL whose values are equal is rejected. Split complex assertions and retain raw proof. Never copy expected to force a match. |
| `before`, `after`, each case's `build` | Equal the current build ID. After a new commit, rerun a passed case and update its row. |
| `scope`, `products` | Every affected behavior, and every affected edition and add-on by name. Each behavior needs a passed case in each product. Where one does not apply, add an `N/A` case with the product, scope, reason and evidence. One case may cover several behaviors. |
| `risks`, `impact`, `challenge` | See [List the risks](#list-the-risks). Planned risks cannot change later, but new ones can be added. Impact can be raised, never lowered. |
| `ask`, `tried` | On an open case: the one thing only a person can give, and what you did to avoid needing it. |
| `sync` | `unaffected` with `syncReason`, `projected` with `syncEvidence` and `followUp`, or `actual` with `syncEvidence` |
| `method` | `browser`, `sandbox`, `manual-live`, `api` or `cli`. `mock` never satisfies a required case. |
| `real` | `true` for a journey through an outside service. Then `api` and `cli` are not enough. |
| `evidence` | Comma-separated nonempty local files under the run folder. Keep URLs as context only. |
| `required: false` | Needs a `reason`. If it says PASS, it needs evidence like any other case. |
| `result: FAIL` | Add `confirmed: true` once reproduced, and `finding` with the finding's key |
| Failure from an earlier build | Keep the row. Set `supersededBy` to the current case with the same method, product, scope, steps and expected result. A required, material or reported row needs a required one. An optional row may also use an optional case that passed. |
| `findings` | One per bug: `key`, `title`, `type`, `confirmed`, `build`, and `issue` once filed, such as `#123`. Types: `regression`, `incomplete`, `ui-blocker`, `security`, `existing`, `suggestion`. Give a blocking one a `note`, one plain sentence: the report shows it when no failed test does. |
| `type: existing` | Set finding build to current; its baseEvidence names one case's. Each case needs `required: false`, a `reason`, `finding` and its own baseEvidence showing the same failure. Keep `actual` free of run-specific IDs so both builds can match. A failed required case always blocks. |
| `security` | `true` or `"uncertain"` on the run, case or finding. Any value except `false` counts as private. Nothing is proposed for GitHub and the output must stay private. |
| `reviewed` | `true` only after the four checks above |

The CLI compares the plan, local files, recorded values and active code hashes. `notRun` and `nonBlocking` list what a pass leaves open. Put both in the report. It cannot tell whether evidence is true, or whether you left out a risk or a case. Actions it prints are suggestions, not permission.
