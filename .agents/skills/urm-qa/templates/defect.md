# Sub-issue for one bug

One bug, one sub-issue. Two things a member would notice separately, or that could be fixed separately, are two bugs. The same bug in Free and Pro, or on two gateways with one cause, is one.

`node .agents/skills/urm-qa/tools/qa.mjs defect LEDGER.json CURRENT_BUILD_ID FINDING_KEY` writes the text beside the ledger and prints the title and board status. It holds who is affected, numbered steps, expected and actual, whether it works without the change, one picture and when it is done. Post it as written. Fix wording in the ledger, following [QA report](qa-report.md).

- **Title:** the action and what breaks, such as "Bug: One payment gives two billing periods".
- **Steps:** a developer who never saw this must reproduce it on the first try. Name the account, plan, settings, screen and button, and include any old data that is needed.
- **Never guess the cause.** Name a file or function only if you proved it.

For a bug QA found outside a ledger, use the same sections by hand.
