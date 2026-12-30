# QA report for the issue owner

Write clear English a site owner can understand. Start with what the user can or cannot do. Use short, concrete sentences. Explain product impact before implementation details. Keep internal IDs, local paths, credentials, customer data and raw logs out of GitHub.

## Before generating

- Give every case a short action in `test` and a user consequence in `purpose`. Example: “Retry checkout” and “A second click must not charge the member twice.”
- Write public-safe `steps`, `expected` and `actual`. Include the actor, starting state and decisive observation. Use counts when available. The `note` is the one-line table summary. Avoid “works fine”. Use `reason` for a blocker, omitted case or mismatch. Never guess a root cause.
- Keep `evidence` as local files for the gate. Describe what the artifact proves in `evidenceCaption`. For every visible failure capture a screenshot showing the result. For a regression compare the same action on base and candidate. On a clean run capture the main successful journey. For invisible effects use a short, redacted record comparison, email, log excerpt or sandbox receipt.
- Inspect and redact each artifact before authorized sharing. Use `evidenceUrl` only for an approved GitHub user-attachment link that the target audience can access. Check the rendered link after publication. If a link is unavailable, say what was checked and that the proof is local. Never attach private evidence to a public issue. A link cannot replace local proof. Do not publish anything marked doNotPublish.

## Assemble the comment

The first two lines of a public formal report look like this. Use the generated values, never the placeholders.

```markdown
<!-- ur-qa-report: assignment identifier -->
<!-- urm-qa-round: unique round identifier -->
```

Missing or invalid formal public identifiers cause report generation to exit 2 with no report. Correct the ledger before retrying. Run `qa.mjs gate` then `qa.mjs report LEDGER.json CURRENT_BUILD_ID`. Use both generated markers first on formal reports. Keep the generated result, answers, counts and all outcome groups. Add one sentence on the biggest user impact before the tables. Keep failed and incomplete cases visible. Passing details expand on demand. For long runs group by edition or journey and keep all cases accessible. Never turn an unverified result into a pass.

Finish with these short sections:

- **Tested on** — PR link, exact commit, editions, WordPress, PHP and relevant browser or gateway mode. Include base reproduction separately.
- **Not covered** — only what the gate printed in `notRun` and `gaps`, and scope with a proven `N/A`. To write anything else here, first add it to `risks` with a test and run the gate again. If all planned cases ran, state that without claiming every configuration was tested.
- **Next** — who acts next and what needs to change or be retested. Link confirmed defects. Distinguish proposed status from a verified board update.

For retests link the previous round, name the earlier failure and say what changed. Keep old reports intact. Follow [publication rules](../references/modes-and-github.md). For releases use GO, NO-GO or HOLD. Never infer coverage percentages.
