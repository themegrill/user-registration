# QA report

Written for developers and the product owner. Lead with the result, use plain words, and leave out ledger terms. Keep the parts below in this order. `qa.mjs report LEDGER.json CURRENT_BUILD_ID` prints the result line, the counts and the table from the ledger. Paste them as they are, so every test shows whether it passed.

```markdown
<!-- ur-qa-report: assignment identifier -->
**QA result: ❌ FAIL** for #PR at `commit`

One or two sentences: does the change do what the issue asks, and what is the most serious problem?

**9 tests:** 6 passed, 2 failed, 1 not tested

| # | Test | Result | What happened |
| --- | --- | --- | --- |
| 1 | Sign up with PayPal, manual renewal | ❌ Fail | Paid $10, stays Pending. #123 |
| 2 | Sign up with PayPal, automatic renewal | ✅ Pass | Active, content opens |

Screenshots of the failures, or of the main result when all passed.

### Older bugs found on the way
Numbered, one line each with its issue. The base build does the same, so they do not block this change. Leave the section out when there are none.

### Not tested
What was not covered and why. Never leave this out. If everything planned ran, name the nearest thing you did not cover.

**Tested on:** exact plugin build, edition, WordPress, PHP, gateway mode, and whether the bug was reproduced on the base build first.

**Next:** what happens now, such as the card's new status, and that a new commit needs a retest.
```

- Several PRs or gateways: start with a table of PR, tested commit, passed and failed, then one test table for each.
- Releases use GO, NO-GO or HOLD.
- Do not invent coverage percentages. If a person accepts a known risk, say who did. It is not a pass.
- In chat, also say what you learned for the next run.
