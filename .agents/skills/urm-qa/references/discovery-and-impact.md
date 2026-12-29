# Discovery and impact

## Settle the expected behavior

Collect the issue, acceptance criteria, product decisions and linked PRs in every repository, then the related docs. Write down the expected results before studying the implementation.

- An approved requirement outranks the documentation, and the documentation outranks what the code does today.
- If sources disagree or the issue is vague, propose the concrete behavior you think is right, ask about that one decision, and keep testing the rest.
- A comment from the developer or code reviewer is not a product decision. If it changes the issue's wording, get the owner's answer or report the question.
- The issue may already hold a QA report. Write your own cases before reading it, then say that you saw it.
- For a bug, reproduce it on the base build with the reported settings. For an enhancement, record the old behavior and what is meant to change.

## Use what the team already knows

`.themegrill-qa/` in the Free repository is the product knowledge base. Pro has its own copy that adds only the differences. Search it. Do not load it whole.

| Source | Use it for | Trust |
| --- | --- | --- |
| `knowledge.md` | Options, tables, screens, fragile areas, test-site traps. List headings with `grep -n '^#'` and read the sections you need. | Maintained by hand. Line numbers drift, so search for the name. |
| `docs/` | What customers were promised. `grep -ril TERM .themegrill-qa/docs` | A scrape of the public docs. Many pages are Pro only and some are out of date. |
| `testcase-index.json`, `testcases/` | Scenario ideas from the older suite, by title | A 2026-09 import. Reuse the intent, not the steps or results. |
| `suite.json`, `tests/e2e/specs/` | Which automated specs cover the changed files | A passing spec covers only what it asserts. |

Check every fact against the current code or site before it decides a case. An old result is never evidence for this build. Finish by listing what these sources do not cover, because that is where bugs get through.

When the docs and the product disagree, report it as a finding: either the docs are stale or the product regressed.

## Trace the impact

1. Read each changed function in full, then follow what calls it and what it affects: hooks, saved options and meta, templates, AJAX and REST, cron, webhooks, emails and access.
2. Find consumers in Free, Pro and every add-on. No caller in Free does not mean unused.
3. List each affected workflow, edition, add-on and role, with the reason. For anything you exclude, give evidence.
4. For each affected add-on, check activation, its saved settings and the customer's end result, with the add-on on and off.
5. **Hunt twin entry points.** Whenever one path changed, find and test its siblings: AJAX vs POST, shortcode vs block vs builder vs WooCommerce, URM user vs non-URM/deleted-form user, browser redirect vs webhook vs cron/backfill, singular vs archive/search/REST/feed, global vs per-form/per-post override, and Free vs Pro.
6. Repeat when a new commit or finding changes the picture.

Run from the Free repository root with Node 20 or later. None of these change a repository.

```sh
QA=.agents/skills/urm-qa/tools
node $QA/qa.mjs inventory ..                            # checkouts beside Free, with uncommitted changes
node $QA/qa.mjs range BASE_SHA HEAD_SHA .               # commits and files; use the merge base for a diverged PR
node $QA/qa.mjs impact user_registration_some_hook ..   # who uses this name
node $QA/qa.mjs sync . ../user-registration-pro         # shared files that differ from Pro
```

`impact` finds literal names only, in whatever branch each checkout is on. It misses hook names built at runtime, data shared through options, and repositories you do not have. If an affected repository or build is missing, name it and mark that coverage BLOCKED.

## Free to Pro

Pro deactivates Free and runs its own synced copy. `.github/sync-file-list.yml` decides what is shared. A Free change to a shared path needs testing on Pro before merge, even when there is no Pro PR:

```sh
node $QA/project-pro.mjs FREE_BASE FREE_HEAD ../user-registration-pro PRO_REF [ADDON_DIR ADDON_REF ...]
```

It writes Pro with the Free change applied, plus any add-ons, to a new temporary folder.

1. FREE_HEAD must contain FREE_BASE. Include companion PR revisions through PRO_REF and the add-on arguments.
2. Read `projection.json`. `drift` lists shared files where Pro was already behind Free. If it is not empty, move FREE_BASE back to the last Free commit Pro has received and run it again. Otherwise you test a mix that will never ship.
3. If it stops on a deletion, conflict or changed sync rules, work that file out by hand or mark Pro BLOCKED. Do not skip it.
4. Inside the copy run `pnpm install --frozen-lockfile && pnpm run qa-build`, then install `release/*.zip` on a QA site and record it with `qa.mjs hash`. Never copy it over a checkout. A Free change that shows only through Pro or an add-on is tested this way, not skipped as "needs Pro".
5. Run the shared behavior, the Pro features that depend on it and the affected add-ons, on unchanged Pro and on projected Pro with the same data.

If the change is already merged and synced, test the real thing instead: find the Pro commit that brought it in with `git log -S'NEW CODE' origin/develop -- PATH`, use its parent as the Pro base, and set `sync` to `actual`.

A projection predicts the sync. It does not prove it. Record the check to repeat after the real sync, and keep a release on HOLD until that passes.

For a change made in Pro or an add-on, check that it does not edit a synced path, which the next sync would overwrite. Test it with the oldest supported and the current version of the other products.
