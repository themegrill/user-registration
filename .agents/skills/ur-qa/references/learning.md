# Learning

Most QA runs change nothing here. Say "No reusable changes" and stop.

Record something only if it is verified and would change what the next tester does. Find the existing entry first and correct it in place. Add a new line only when there is none.

| What you learned | Its one home |
| --- | --- |
| A product fact: option, table, screen, limit, test-site trap | `.themegrill-qa/knowledge.md` in Free, or in Pro if it is Pro only |
| A way to test, a trap, or a fixed bug worth repeating | One line in the matching [playbook](../playbooks/) |
| A journey worth automating | Propose a spec in `tests/e2e/specs/` |
| Setup that many PRs need and that is not the plugin's own screen, such as a sandbox login | The existing file in `tools/`. Extend it. |
| Test runs, screenshots, logs, passed cases, scripts for a feature or PR | Nowhere. Keep them with the ledger. |

- **Generated, never edit:** `.themegrill-qa/docs/`, `docs-index.json`, `testcases/` and `testcase-index.json`. The next import overwrites them. Correct the fact in `knowledge.md` and report the stale public page.
- `knowledge.md` is safe to edit. The team's import tool writes a separate draft instead of replacing it.
- Give each fact its source, such as a file and symbol, and the version you checked. Only an issue or a product decision sets expected behavior.
- When behavior changes, keep the old case while supported sites still have it, with its version or setting. Otherwise replace it.
- Remove a line when it is wrong, or when the code makes it obvious. Merge before you add.
- Size is limited: the tool tests fail when the skill or `knowledge.md` grows past its limit. Merge or remove something old. Only the owner may raise a limit.
- When a run was slow, find the step that cost the most and fix that step here.
- When a bug escaped QA, find the step that should have caught it and improve that step.
- These files are public: no credentials, customer data or unfixed security defects.
- Never loosen a hard rule, verdict rule or permission without the owner's approval.
- Never add an edit to the branch under test. Show it to the user, and with their yes put it on its own branch from `develop`.

After an edit, run `node --test .agents/skills/ur-qa/tools/test.mjs`.
