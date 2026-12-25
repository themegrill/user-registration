# Plan and execute

## Plan

Copy [ledger.json](../templates/ledger.json) to a folder outside the repository. Keep screenshots, logs and traces beside it.

Write each case with its expected result before running it. Include:

- the reported case with its exact settings, and every acceptance criterion
- the matching playbook's "must stay true" list and the misses that apply
- each affected edition, add-on, role and gateway
- one negative control that would fail if the feature were off or the wrong build were running

Choose by risk, not by combining everything. Put first what could lock out a paying customer, charge wrongly, lose data or block signups. Note which combinations you left out and why. Run a normal PR without waiting for approval. A major release needs its plan approved first.

## Keep it fast

Most of the time goes to browser runs and site switches, and most of the tokens go to code read early and carried through every later step. None of these rules lowers what a PASS needs.

1. **Main journey first.** From the issue and the diff alone, get the main journey of each PR running before you study the code. Read more only when a result needs explaining. Search for the function and read that part, not whole files.
2. **Tell the user about the first confirmed defect at once,** then carry on.
3. **Do not test through a broken step.** Once the main journey fails on the PR and works on the base build, the verdict is FAIL. Still run the cases that take another route. Mark the ones that depend on the broken step NOT TESTED with "waits for the fix", and run them in the retest.
4. **One base run per symptom.** Do not repeat it for every case that shows the same symptom.
5. **Switch builds as few times as possible.** Group the cases by installed build, and run the base cases together.
6. **Test several PRs one at a time, each in a fresh context:** a separate agent if you have one, otherwise a new session. Pass on only the site notes, the case list and the ledger. Agents may run side by side only on separate sites.
7. **Scripts prepare, you test.** Use [the ready tools](payments-setup.md) for the site, build, tunnel, sandbox login and paid members. Do the changed behavior yourself in the browser and look at each changed screen, because a script sees only what it was told to check. A script that stops is never a defect until you repeat the step yourself. Any script you write for one PR stays in the run folder. Wait for a page or message to appear, never a fixed number of seconds.
8. **Print little.** Return the few values that decide the case. Look at one screenshot of each screen the change touches. Elsewhere, open one only when text cannot decide it.
9. **Leave CI failures and coding standards to the code review.**

Before the first run, tell the user how many cases and build switches you plan. If they ask for a **quick check,** run only the main journey of each PR and edition. A quick check ends in FAIL or INCOMPLETE, never PASS.

## Prepare the site

**Test on the QA site.** It is a local site that belongs to QA and stays from one run to the next, so plans, forms and sandbox gateway settings are entered once. There can be several, such as `qa`, `qa2` and `qa3`. Find them with `node .agents/skills/ur-qa/tools/site.mjs list`.

- **At least one has `qa: true`:** run `site.mjs take RUN`, with a name such as `PR-1554`. It reserves an idle site and prints `SITE@RUN`, such as `qa@PR-1554`. Every other command needs that, and refuses a site another run holds. Say "Using qa" and start. Do not ask again. Run `site.mjs free SITE@RUN` when you finish.
- **None has it:** ask the user which they want, and wait for the answer:
  1. A new site only for QA (recommended). With Local by Flywheel open, `site.mjs create qa` makes and claims it.
  2. A site they already have and no longer need for anything else.
  3. Playground for this run.

  For 2, run `site.mjs claim NAME`. Then `take`. It refuses a site that holds someone's working copy. If they do not use Local, give the WordPress folder instead of a name. On Windows, also set `UR_QA_WP_CLI` to a `wp-cli.phar`.

**Several PRs at once:** one agent, one site and one run name per PR. If every site is busy, run `site.mjs create qa2` (then `qa3`), tell the user, and go on. Three is enough for one computer; after that, wait for a free one. Never share a site, and never free another run's site without asking.

On the QA site you may install, activate, deactivate and delete plugins, and change any user, member, order or setting, without asking. You do not need to clean it up. Do these instead:

- Install a build with `site.mjs install SITE@RUN PLUGIN_FOLDER BUILD_DIR`, or a release ZIP through wp-admin.
- Use new people in every run, and set each option the case depends on. Never assume what the last run left behind.
- For a fresh install, a first-run screen, or a failure that leftover data could explain, run `site.mjs reset SITE@RUN`. It takes seconds and wipes that site's database.
- When a sandbox key is missing, follow [payment setup](payments-setup.md). Never print keys or ask for them in chat.
- **To see what customers have now,** use the stable site: `site.mjs take RUN stable`, then `site.mjs release SITE@RUN`. It installs the latest released Free and Pro, or the plugins you name, such as `user-registration-mollie`, and refuses any other build. If there is none yet, run `site.mjs create qa-stable`. Use it to say whether a defect is already in the released version. It does not replace the base build, because the base may be newer than the release. To test an update, install the release ZIP and then the new build on a normal QA site.
- When the case needs HTTPS, run `site.mjs https SITE@RUN`. Local's certificate is its own, so open the browser with `ignoreHTTPSErrors` or `curl -k`, and never change the computer's trusted certificates. A tunnel address has a real one.
- When the case needs multisite, run `site.mjs take RUN multisite`. If there is none, `site.mjs create qa-ms` makes one with subfolders; add `subdomain` for subdomains. For a fresh start there, add a sub-site with `site.mjs wp SITE@RUN site create --slug=NEW`. Test network activation and activation on one sub-site when the change touches install, options, users or roles.
- Still close what lives outside the site: tunnels, gateway webhooks and sandbox subscriptions. `site.mjs close SITE@RUN` does this for PayPal.

**If the user names another site,** it is not yours. Get a yes before the first change, never switch, stash, reset or build in a plugin folder that is a working copy, and put settings back afterwards.

**Use a temporary live site** ([TasteWP](https://tastewp.com/), or try.new, which opens ZipWP) when the case needs real hosting: a public address without a tunnel, a different server, or a link for someone else to look at. Copy the evidence out before it expires. It is someone else's server, so upload only a public Free build. Ask the user before uploading Pro, an add-on or an unreleased fix, and before entering any sandbox key.

**Use WordPress Playground for what the QA site cannot do:** another PHP version, or no local site at all. It needs only Node, but it uses SQLite, cannot receive webhooks and is slower.

**If neither fits,** ask for exactly what is missing, such as a Stripe sandbox key, a public webhook address, a license or an older ZIP. Never ask for live keys. Keep testing everything else.

**Start only the sites you need.** A small change needs only the QA site: run the PR build, and install the base build once to reproduce the reported bug and compare any failures. Add Pro when the change reaches it, and another PHP version when the changed code could behave differently there. Fewer sites never means dropping a required case.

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

- **Use a real browser for what a user does.** Use Playwright (`@playwright/test` is in this repo), the browser tool you have, or both. WP-CLI, the API and the database are for setup and checking, not for doing the step under test.
- Use a separate browser context for each person: visitor, member, admin.
- **Check three layers:** what the screen says, what is stored after a reload, and what another person or system sees (access, email, gateway).
- For a rejection, prove that nothing was created, sent, charged or unlocked.
- Watch the console, network errors and the PHP log during every flow.
- For UI changes also check a phone width, keyboard use, focus, labels and long or translated text.
- On a failure, repeat it from clean data, then run the same steps on the base build. That tells you whether the PR caused it.
- For a flaky result, keep the first failure and find the cause. A lucky retry is not a pass.
- If you are blocked, ask for the exact resource, or give a person short steps, the expected result and the evidence to send back. Mark that case as tested by them.

## Before the verdict

1. Re-read the issue as if someone else had tested it. Which requirement has no case?
2. Name the most likely thing you missed: an old site, a second plan, another language, a module switched off, another edition. Test it.
3. Open your evidence. Does it show the expected result, or only that a page loaded?
4. Confirm the build did not change while you were testing.

For payments, access, migrations and releases, have someone fresh list the cases from the issue alone, before they see your plan or verdict. Use a separate agent if you can. Otherwise do it yourself and say in the report that it was a self-check. Run any case you had missed.

## Verdict gate

`node .agents/skills/ur-qa/tools/qa.mjs gate LEDGER.json CURRENT_BUILD_ID`

The build ID is one string for everything under test, such as a hash of all commits and ZIP hashes. Exit code 2 means not passed.

| Field | Rule |
| --- | --- |
| `test` | A short name for the case, as the report's reader would say it |
| `actual` | What happened, in a few plain words. The report prints it. |
| `before`, `after`, each case's `build` | Equal the current build ID. After a new commit, rerun a passed case and update its row. |
| `scope`, `products` | Every affected behavior, and every affected edition and add-on by name. Each behavior needs a passed case in each product. Where one does not apply, add an `N/A` case with the product, scope, reason and evidence. One case may cover several behaviors. |
| `sync` | `unaffected` with `syncReason`, `projected` with `syncEvidence` and `followUp`, or `actual` with `syncEvidence` |
| `method` | `browser`, `sandbox`, `manual-live`, `api` or `cli`. `mock` never satisfies a required case. |
| `real` | `true` for a journey through an outside service. Then `api` and `cli` are not enough. |
| `evidence` | Files beside the ledger, or URLs, separated by commas. At least one must exist. |
| `required: false` | Needs a `reason`. If it says PASS, it needs evidence like any other case. |
| `result: FAIL` | Add `confirmed: true` once reproduced, and `finding` with the finding's key |
| Failure from an earlier build | Keep the row. Set `supersededBy` to the current case with the same product, scope, steps and expected result. |
| `findings` | `key`, `type`, `confirmed`, `build`. Types: `regression`, `incomplete`, `ui-blocker`, `security`, `existing`, `suggestion`. |
| `type: existing` | Needs `baseEvidence`, a file or URL showing the base build fails the same way. Without it, the finding blocks. Its case needs `required: false`, a `reason` and `finding`. A failed required case always blocks, whoever caused it. |
| `security` | `true` or `"uncertain"` on the run, case or finding. Any value except `false` counts as private. Nothing is proposed for GitHub and the output must stay private. |
| `reviewed` | `true` only after the four checks above |

The gate checks that the ledger is complete and consistent, using only what you typed into it. `notRun` and `nonBlocking` list what a pass leaves open. Put both in the report. It cannot tell whether evidence is true or whether you forgot a case. Actions it prints are suggestions, not permission.
