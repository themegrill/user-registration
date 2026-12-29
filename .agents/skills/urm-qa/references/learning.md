# Learning

For developers, code reviewers and QA. Most tasks change nothing: say "No reusable changes" and stop.

Record something only if it is verified and would change what the next developer, reviewer or tester does. Search the existing instructions and knowledge first. Correct, merge, generalize or remove before you add. One fact has one home; other roles link to it.

## After a mistake

A defect review or QA found in your change, a wrong or missed review finding, a QA escape, a wrong verdict or slow setup.

1. Find the root cause from evidence, and which step should have caught it. Name one kind: slip (the instruction was clear and right), missing knowledge, unclear instruction, missing coverage, tool defect, unclear requirement or one-off.
2. A one-off or a first slip changes nothing. An unclear requirement goes to whoever owns the issue, not into a skill. A tool defect is fixed in the tool, with a regression test.
3. For a repeated mistake a script can decide, propose a test or check in an existing tool instead of another sentence.
4. A new file, tool or mandatory check needs a reason the existing ones cannot meet.

Propose a change with: root cause, how likely it is to recur, expected benefit, files, size change and how you checked it. Replay the original mistake: the change must catch or prevent it, and one correct case must still pass.

## Where it goes

| What you learned | Its one home |
| --- | --- |
| A product fact: option, table, screen, limit, test-site trap | `.themegrill-qa/knowledge.md` in Free, or in Pro if it is Pro only |
| A way to test, a trap, or a fixed bug worth repeating | One line in the matching [playbook](../playbooks/) |
| Something review should check, or should stop flagging | `urm-code-review/SKILL.md` |
| A hidden caller, contract or coding trap in the plugin | `urm-codebase`, or the matching `urm-security` reference at a trust boundary |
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
- These files are public: no credentials, customer data or unfixed security defects.
- Never loosen a hard rule, verdict rule or permission without the owner's approval.
- Never add an edit to the branch under test. Show it to the user, and with their yes put it on its own branch from `develop`.

After an edit, run `node --test .agents/skills/urm-qa/tools/test.mjs`.
