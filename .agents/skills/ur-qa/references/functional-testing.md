# Plan and execute

## Plan

Start from [the ledger template](../templates/test-ledger.md), or copy [ledger.json](../templates/ledger.json) if you will use the verdict gate. Keep it outside the repository.

Write each case with its expected result before running it. Include:

- the reported case with its exact settings, and every acceptance criterion
- the matching playbook's "must stay true" list and the misses that apply
- each affected edition, add-on, role and gateway
- one negative control that would fail if the feature were off or the wrong build were running

Choose by risk, not by combining everything. Put first what could lock out a paying customer, charge wrongly, lose data or block signups. Note which combinations you left out and why. Run a normal PR without waiting for approval. A major release needs its plan approved first.

## Prepare the site

1. Pick a site you may change: a disposable local site, WordPress Playground, a sandbox or dedicated staging. Ask before touching anything shared.
2. Prove which build is running. Record the commit or ZIP hash, the active plugin folder, versions, modules, theme, PHP and gateway mode. Bundled assets must come from the tested commit too.
   `wp eval-file .agents/skills/ur-qa/tools/wordpress.php` prints most of this. Run it before and after testing.
3. Make sure you can read outgoing mail, for example Mailpit in Local by Flywheel or a mail-logging plugin. If you cannot, email cases are BLOCKED.
4. Turn on `WP_DEBUG_LOG` and note where the log ends, so you read only new lines.
5. Use made-up people. Remember what you create so you can remove it.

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

## Verdict gate

`node .agents/skills/ur-qa/tools/qa.mjs gate LEDGER.json CURRENT_BUILD_ID`

The build ID is one string for the whole tested set, for example a hash of all SHAs and ZIP hashes. Exit code 2 means not passed.

| Field | Rule |
| --- | --- |
| `before`, `after`, each case's `build` | Must equal the current build ID |
| `method` | `browser`, `sandbox`, `manual-live`, `api` or `cli`. `mock` never satisfies a required case. |
| `real` | `true` for a journey through an outside service. Then `api` and `cli` are not enough. |
| `result: FAIL` | Add `confirmed: true` once reproduced |
| Unrelated existing bug | `required: false`, a `reason`, and `finding` naming a confirmed `existing` or `suggestion` finding |
| Old failure on an earlier build | Keep it and set `supersededBy` to the new required case with the same product and scope |
| `sync` | `actual`, `projected` with `followUp`, or `unaffected` with `syncReason` |
| `reviewed` | `true` only after the four checks above |

The gate checks that the ledger is complete and consistent. It cannot tell whether evidence is true or whether you forgot a case. Actions it prints are suggestions, not permission.
