# QA report

Written for developers and the product owner. Lead with the result, use plain words, and leave out ledger terms. Keep the parts below in this order. `qa.mjs report LEDGER.json CURRENT_BUILD_ID` prints the result line, the three answers, the counts and the tables from the ledger. Paste them as they are. Write each case's `note` first: it is what the reader sees. Give each older bug its issue number there.

```markdown
<!-- ur-qa-report: assignment identifier -->
**QA result: ❌ FAIL** for #PR at `commit`

**Reported bug fixed:** Yes

**New regression:** None found in the tests that ran

**Ready to merge:** No

One or two sentences: the most serious problem.

The counts and tables from `qa.mjs report`: tests for this change, older bugs and open questions.

Screenshots of the failures, or of the main result when all passed.

### Not tested
What was not covered and why. Never leave this out. If everything planned ran, name the nearest thing you did not cover.

**Tested on:** exact plugin build, edition, WordPress, PHP, gateway mode, and whether the bug was reproduced on the base build first.

**Next:** what happens now, such as the card's new status, and that a new commit needs a retest.
```

- Several PRs or gateways: start with a table of PR, tested commit, passed and failed, then one test table for each.
- Releases use GO, NO-GO or HOLD.
- Do not invent coverage percentages. If a person accepts a known risk, say who did. It is not a pass.
- In chat, also say what you learned for the next run.
