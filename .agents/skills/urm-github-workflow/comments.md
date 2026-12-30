# GitHub comments people can scan

Use the reader's language, defaulting to simple English. Lead with one sentence answering whether the user can finish the task. Use real numbers, clear headings and short rows. Never paste this guide or empty placeholders. One sentence is enough for a small change. For longer reports keep decisions and failures visible and put supporting detail inside a GitHub details block. Never publish automatically just because a template exists.

## Developer handoff

**Ready for review** or **Work remaining** · PR link and short SHA

Explain the user problem, why it happened and what changed in two or three sentences. If behavior changed intentionally, say what the user will now see.

| Check | Expected | Observed | Result |
| --- | --- | --- | --- |
| Use the actual action and starting state | Intended outcome | A specific observation | Passed, failed or not run |

**Evidence** — link a relevant test, annotated screenshot or sanitized before/after result. State what it proves. If unavailable, explain the gap.

**Remaining risk and next step** — name the affected surface and owner. Mention a card move only after confirming it. On a follow-up list the earlier finding, resolution and proof instead of repeating the original description.

## Code review

**Changes requested**, **Blocked** or **Approved for QA** · reviewed SHA

For each finding use a heading such as “Major · Members lose their role after renewal”. Give a file and line link. In plain words describe the starting state, action, expected and actual outcome, and why it matters. Give decisive code or test evidence and a minimal fix direction. Do not publish sensitive material. Separate optional suggestions and pre-existing problems.

**Checked** — list the main paths and results. **Not checked** — list missing evidence. **For QA** — give the highest-risk user action and expected result. On re-review use a short table of previous finding, status and evidence, followed by new findings. When there are none, say so directly.

## QA and specialist reports

Use the [QA report](../urm-qa/templates/qa-report.md) for test results and post it exactly as `qa.mjs report` prints it. Each bug it lists has its own sub-issue. The ecosystem tracer returns affected edition, consumer, impact and evidence to the parent. The challenger returns scenario, contrary evidence and unresolved question. Neither posts separately. The coordinator verifies their claims before combining them into one authorized comment.
