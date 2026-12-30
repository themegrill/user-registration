# QA report for the issue owner

`qa.mjs report` writes the whole comment. Post it as printed. Do not rewrite, shorten, reorder or add sections by hand: that is how reports end up different every time. If it reads badly, fix the words in the ledger and print it again.

The reader is a developer or product owner who did not see the test. In ten seconds they must know: did it pass, what is broken, who fixes it.

## What the reader gets

1. **Heading** with the round and the result: `## QA round 2: ❌ FAIL`.
2. **Summary**, one or two sentences on what a member or site owner can or cannot do.
3. **Answers:** reported bug fixed, new regression, ready to merge, number of tests.
4. **Bugs to fix**, one entry per bug with its sub-issue, expected, actual and one picture.
5. **Since the last round** on a retest: each earlier bug as fixed or still happening.
6. **One table** of tests, with Free and Pro side by side, then what does not apply and why. Use the same `test`, `steps` and `expected` in both editions so they share a row.
7. **Folded:** other screenshots, then steps and proof for every test.
8. **Tested on** and **Next**.

## Words to put in the ledger

Use plain English and short sentences. Say what the person sees, not how the code works. Keep internal IDs, local paths, keys, customer data and raw logs out.

| Field | Good | Bad |
| --- | --- | --- |
| `summary` | A renewal now extends the membership, but buying the same plan again gives two months for one payment. | Tested approve_payment_status, 1 regression found. |
| `test` | Renew an expired member | C3 renewal check |
| `steps` | One action per sentence, starting with who does it. | Did the renewal flow. |
| `expected`, `actual` | End date moves to January 8, 2027 | end=2027-01-08; status=active |
| `note` | The new order gave two months instead of one. | Works fine. |
| Finding `title` | One payment gives two billing periods | Renewal marker bug |
| Finding `note` | A member who buys the same plan again gets a free month. | `$is_renewing` is true. |

`tested` lists PR links with short commits, editions, WordPress, PHP and gateway mode. `purpose` says why the test matters. Never guess a root cause.

## Pictures

A picture must prove something words cannot. More pictures make a report harder to read.

- **Every visible bug needs one.** Crop to the part that matters, draw a box around the problem, and keep the text readable. Set `evidenceUrl`. If the change broke it, add the same screen without the change as `beforeUrl`, and they are shown side by side.
- **A pass needs one:** the reported bug, before and after. The report shows it under the table.
- **Take the others only when the screen itself was tested,** such as layout or a message. They go in the folded part, one per test.
- **Do not take one** for dates in the database, emails sent or a clean log. Write the values in `expected` and `actual`.
- Use a GIF only when the bug is in the movement, such as a flicker or a double click.
- `evidenceCaption` says what to look at: "The date stayed January 1". Not "Screenshot of My Account".
- Open every picture yourself before sharing. Check for keys, real people and private addresses. Only GitHub user-attachment links the reader can open are shown. Never put private evidence on a public issue. A link never replaces the local proof the gate checks.

## Before posting a formal report

The first two lines are the markers the tool prints:

```markdown
<!-- ur-qa-report: assignment identifier -->
<!-- urm-qa-round: unique round identifier -->
```

The tool prints nothing and says what is missing until `round`, `summary` and `tested` are set, `previousReport` links the last round on a retest, and every bug from this change has a title, a note and its sub-issue number. Follow [the order of writes](../references/modes-and-github.md#write-in-this-order). After posting, open the comment and check that it reads well and every picture loads.

To say something was not covered, first add it to `risks` with a test and run the gate again. Never turn an unverified result into a pass. Do not publish anything marked doNotPublish. For releases use GO, NO-GO or HOLD. Never infer coverage percentages.
