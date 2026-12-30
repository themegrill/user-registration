---
name: urm-regression
description: Plan URM regression coverage for changes with shared behavior, persisted state or integrations.
---

# Trace impact before choosing tests

Write one row per distinct outcome: actor and initial state | entry point | base result | expected change or invariant | candidate result | proof or gap. Pin revisions and distinguish observed behavior from requirements.

- Start at the real screen or request. Trace validation, early exits, persistence, hooks, caches, background work and external effects. Search by key and hook as well as function. Compare alternate routes such as admin edits, frontend forms, API and scheduled jobs.
- Pick cases by risk: old unsaved configuration, add-on disabled after use, overlapping memberships, missing references, rejected changes or retries. For shared behavior check [downstream consumers](../urm-code-review/references/ecosystem-and-backward-compat.md). State why an unavailable consumer matters.
- For example, when changing a role after activation, check the role before activation, after activation, after a repeated event and on expiration with another active plan. Check unrelated roles remain intact. Derive expected precedence from the issue and base.
- Exercise a changed case and a nearby unchanged control. Verify durable state after reload and count side effects where duplication matters. Reuse relevant tests. Follow the security test discipline in AGENTS.md. On revision rerun affected rows and add cases for newly touched paths.
