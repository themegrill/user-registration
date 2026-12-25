# Learning

Most QA runs change nothing here. Say "No reusable changes" and stop.

Record something only if it is verified and would change what the next tester does. Find the existing entry first and correct it in place. Add a new line only when there is none.

| What you learned | Its one home |
| --- | --- |
| A product fact: option, table, screen, limit, test-site trap | `.themegrill-qa/knowledge.md` in Free, or in Pro if it is Pro only |
| A way to test, a trap, or a fixed bug worth repeating | One line in the matching [playbook](../playbooks/) |
| A journey worth automating | Propose a spec in `tests/e2e/specs/` |
| Test runs, screenshots, logs, passed cases | Nowhere. Keep them with the ledger. |

- **Generated, never edit:** `.themegrill-qa/docs/`, `docs-index.json`, `testcases/` and `testcase-index.json`. The next import overwrites them. Correct the fact in `knowledge.md` and report the stale public page.
- `knowledge.md` is safe to edit. The team's import tool writes a separate draft instead of replacing it.
- Give each fact its source, such as a file and symbol, and the version you checked. Only an issue or a product decision sets expected behavior.
- When behavior changes, keep the old case while supported sites still have it, with its version or setting. Otherwise replace it.
- Remove a line when it is wrong, or when the code makes it obvious. Merge before you add.
- When a run was slow, find the step that cost the most and fix that step here.
- When a bug escaped QA, find the step that should have caught it and improve that step.
- These files are public: no credentials, customer data or unfixed security defects.
- Never loosen a hard rule, verdict rule or permission without the owner's approval.
- In pre-QA, propose the edit in chat. Do not add it to the developer's branch.

After an edit, run `node --test .agents/skills/ur-qa/tools/test.mjs`.
