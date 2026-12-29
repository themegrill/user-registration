# Operating modes and GitHub

## Authority

Who wrote the PR does not choose the mode. Pre-QA writes nothing to GitHub: no issue, comment, review, label, status, push or merge. Formal QA needs an explicit assignment, completed Code Review and the parent in QA review. Apply [GitHub workflow](../../urm-github-workflow/SKILL.md) before writing. If it is not, do read-only pre-QA or ask. Never move an issue from Code Review to QA review yourself.

## Resolve the target

1. Find the parent issue, even when you were given a PR. If there is none, or several could be it, ask before any write.
2. Read the issue timeline, companion PRs in other repos, holds, and current head and base SHAs:
   Use the complete PR query and hold checks in [GitHub workflow](../../urm-github-workflow/SKILL.md#resolve-before-writing).
3. Read the live board fields with `gh project field-list N --owner OWNER --format json`. Use the exact status names it returns. On the URM board these were `In progress`, `Code Review`, `QA review` and `Ready To Merge` on 2026-12-25.

## What to do with each finding

| Finding | Action |
| --- | --- |
| Confirmed regression from the PR | One native sub-issue per distinct defect under the parent |
| Reported bug still not fixed | One native sub-issue under the parent per finding, whatever the number of tests, editions or gateways: what still fails and how to reproduce it. Keep the finding key on a retest and reuse its sub-issue. |
| Other requested criteria incomplete | Say so in the parent report. No sub-issue for work that was already asked for. |
| New UI problem that stops intended use | Native sub-issue, same place |
| Unrelated bug, proven to fail on the base build too | Separate issue in the owning repo, on the board in Backlog, unless one already exists. It does not block this PR. |
| Improvement idea | Separate suggestion. It does not block. |
| Suspected, not reproduced | Record as a gap and keep investigating. Do not file it. |
| Security defect | See below |

The parent is the main issue QA was asked to test. If it already has child cards, for example one per gateway, still link each new defect directly under the parent, never under a child card, even if older defects sit there.

Then set the parent status: FAIL to `In progress`, PASS to `Ready To Merge`, INCOMPLETE stays in `QA review`. Never approve, merge or release.

## Security defects

`SECURITY.md` helps judge severity. It never narrows the rule below, and its Patchstack route is for outside reporters, not for QA.

A defect is a security defect when someone can see, change, get or skip something they should not: another member's data, a restricted page, a price or plan, an approval, a payment, a role, or code running in someone's browser. If you are not sure, treat it as one.

1. Set `security` in the ledger before running the gate.
2. In pre-QA, tell only the requester, in chat. In formal or release mode, file it in the private `themegrill/user-registration-pro`, after `gh repo view themegrill/user-registration-pro --json isPrivate` returns `true`. `themegrill/user-registration` is public.
3. Never link it from a public issue or PR, and never make it a sub-issue of a public parent.
4. On anything public, leave it out completely: no hint, steps, route, evidence or `security` label. When the gate returns doNotPublish, suppress the entire public report, all public actions and the board transition. Notify the requester privately. Never override the gate by manually redacting a private report.
5. A confirmed defect caused by the change fails QA. One that the base build also has is reported privately and does not block. A suspicion you cannot settle keeps QA INCOMPLETE.
6. Playbooks and `.themegrill-qa` are public too. Never record an unfixed security defect there.

## Write in this order

1. Re-read the heads, status, existing sub-issues and earlier QA report. If a head moved, stop: the verdict is stale.
2. Search for an existing issue with the same reproduction. Update or reopen it instead of filing a duplicate.
3. Create each sub-issue from the [defect template](../templates/defect.md) in the correct repo, then link it natively. A text link is not a sub-issue.
   `gh api repos/OWNER/REPO/issues/CHILD --jq .id`
   `gh api --method POST repos/OWNER/REPO/issues/PARENT/sub_issues -F sub_issue_id=CHILD_ID`
   Read it back with a GET on the same path, and check that PARENT is the main issue.
4. Assign a unique round ID before publishing. Persist it with the external ledger and reuse it on retries. A retest gets a new ID even on the same SHA. Use both markers emitted by qa.mjs report exactly once. If missing, populate assignmentId and roundId in the ledger and regenerate before publishing. Check all parent comments for both exact markers from the authorized author before posting, including after a timeout. If the same round is already published, verify it and resume at the next unfinished step. If publication is uncertain, reconcile before retrying. Post a new report on the parent for every QA round, retests included, in the shape of the [report template](../templates/qa-report.md) with the table from `qa.mjs report`, starting with its `<!-- ur-qa-report: ... -->` marker so the latest one can be found. Never edit an earlier report to carry a new result, only to fix a typo or a broken link. Leave other people's comments alone.
5. Move the status last, then read it back. Linking a PR can move a card by itself, so check again at the end.

If a write fails, retry only that write, and report exactly what is left to do. A GitHub failure never changes the test verdict. Attach only sanitized evidence: no keys, customer data or private repo details in public.

## Retest

Test the new head. Read what changed since the tested head, rerun the failed case, the passes it could affect and any new impact. Keep the old failed row in the ledger and point it at the new one with `supersededBy`. Close a sub-issue only if QA created it and the original steps now pass. If a commit lands after a PASS, that PASS no longer counts.
