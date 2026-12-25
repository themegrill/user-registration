# Learning

Most QA runs should change nothing here. Say "No reusable changes" and stop.

## When to record something

Record it only if it would change what the next tester does: a dependency nobody listed, a product rule that is not obvious, a bug QA missed, or a repeatable cause of false alarms. Search the playbooks and [knowledge](../knowledge/README.md) first, and update the existing entry instead of adding a second one.

| What you learned | Where it goes |
| --- | --- |
| A way to test, a trap, or a fixed bug worth repeating | One line in the matching playbook |
| Who depends on a hook, option or table | A record in `knowledge/dependencies.json` |
| Test runs, screenshots, logs | Nowhere here. Keep them with the ledger. |

These files are public. Never add credentials, customer data or an unfixed security defect.

## Rules

- Separate what you observed from what the product should do. Only an issue or a product decision sets an expected result. A failing test never changes one.
- When a feature changes, keep the old case for sites still on the old behavior and add the new one with its version or setting.
- If a fact is out of date, mark it `needs revalidation`, or `retired` with a reason. Do not delete it silently.
- When a bug escaped QA, ask which step should have caught it and fix that step.
- Do not loosen a hard rule, a verdict rule or a permission without the owner's approval.
- In pre-QA, propose the change in chat. Do not push it to the developer's branch.

After an edit, run `node .agents/skills/ur-qa/tools/knowledge.mjs` and `node --test .agents/skills/ur-qa/tools/test.mjs`.

## Writing instructions

Say when to do it, what to do and what to see. Replace "check approval carefully" with "sign in as the new user before and after approval, and compare the access". Keep each rule in one place and link to it.
