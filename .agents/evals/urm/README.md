# URM focused review benchmark

Run only for a requested evaluation. This is outside the development, PR and release checks.

Ten historical fixes, each paired with its first parent. Each panel contains one version per case. A and B are complementary. The label concerns only the named behavior. A fixed excerpt can still contain other bugs. No checkout, plugin execution, network, project dependencies or GitHub access is needed. Run from the Free repository root with Node and local Git history.

## Run

1. Pick a private seed. For example, in PowerShell run `node .agents/evals/urm/bench.mjs prompt run27 A`. Give **only stdout** to a fresh reviewer without history, checkout, other panels or answer key. Repeat B in a separate fresh context. Never give both versions to the same reviewer. Use a private folder outside the checkout for transcripts and answers.
2. Save each original response before opening the key. For a comparison use identical packets, runtime, model settings and time budget. Change only one factor, such as providing review guidance. Record configuration separately. The packet hash identifies the excerpts. A new seed reshuffles known material and does not provide new holdout data.
3. Run `node .agents/evals/urm/bench.mjs key run27 A`. Inspect the target with `git show FIX`. In a copy of the response add boolean `matches` and a brief `judgment` to every defect call. Credit only an accurate cause and effect in a pre-fix excerpt. Independently adjudicate disagreements. Investigate valid unrelated findings separately. Do not claim a score if the reference label is disputed.
4. Run `node .agents/evals/urm/bench.mjs score run27 A PATH/answers.json`. Repeat for B. Verify the scorer with `node --test .agents/evals/urm/test.mjs`.

Answer shape (one row illustrated, all ten required):

```json
{"packet":"<from prompt>","answers":[{"id":1,"call":"defect","reason":"specific expression and effect","matches":true,"judgment":"cause agrees with fix"}]}
```

For each panel add measured top-level `inputTokens`, `outputTokens`, `seconds` and `costUSD` when available. Omit unknowns. Use provider totals including tool calls and delegated work. Measure wall time from dispatch through final response, excluding grading.

## Interpret

- Accuracy counts correct diagnoses and correct clear calls over all cases. Recall counts correct diagnoses over pre-fix cases. Precision counts correct diagnoses over all defect calls. A wrong diagnosis on a broken case is both a miss and a false alarm.
- A false clear is an explicit clear on a broken case. Unsure earns no credit and is counted separately. Pool counts across panels before computing ratios.
- These prompts supply the contract and localize the code. Results do not measure discovery across a full PR, runtime QA, real-world defect prevalence or merge readiness. For each miss save the cause, improve only the relevant workflow, and retest on unseen material.
