# QA report

Written for developers and the product owner. Lead with the result, use plain words, and leave out ledger terms. Keep the parts below in this order. `qa.mjs report LEDGER.json CURRENT_BUILD_ID` prints the result line, the three answers, the counts, any blocking problems and the tables from the ledger. Paste them as they are. Write each case's `note` first: it is what the reader sees. Give each older bug its issue number there. Separate verified candidate results, base reproduction and released impact. Keep improvements separate from defects.

```markdown
<!-- ur-qa-report: assignment identifier -->
<!-- urm-qa-round: unique round identifier -->
**QA result: ❌ FAIL** for #PR at `commit`

**Reported bug fixed:** Yes

**New regression:** Yes, duplicate order after retry

**Ready to merge:** No

One or two sentences: the most serious problem.

The counts and tables from `qa.mjs report`: tests for this change, older bugs and open questions.

Screenshots of the failures, or of the main result when all passed.

### Not tested
What was not covered and why. Never leave this out. If everything planned ran, name the nearest thing you did not cover.

**Tested on:** exact plugin build, edition, WordPress, PHP, gateway mode, and whether the bug was reproduced on the base build first.

**Next:** what happens now, such as the card's new status, and that a new commit needs a retest.
```

- **Show it, do not only say it.** Every failure a person can see gets a screenshot in the report and in its issue, with the base build beside it for a regression. Upload with `gh issue comment NUMBER --attach './file.png#what it shows'` (`issue create` takes it too), then reread the post and check the image is there. Hide names, emails, site addresses and keys. A failure with nothing to see, such as billing, gets the record or log lines instead. If an upload fails, say so in the report.
- Several PRs or gateways: start with a table of PR, tested commit, passed and failed, then one test table for each.
- Releases use GO, NO-GO or HOLD.
- Do not invent coverage percentages. If a person accepts a known risk, say who did. It is not a pass.
- In chat, also say what you learned for the next run.
