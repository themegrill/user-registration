# Knowledge records

| File | Load it when the change touches |
| --- | --- |
| [dependencies.json](dependencies.json) | Registration events, approval, email confirmation, or add-ons that listen to them |

Each file is a JSON array with one record per fact.

- Required: `id` (such as `registration.after-register`), `status`, `checked` (YYYY-MM-DD), `paths` (used by `qa.mjs stale`), `evidence`, `testIntent`.
- `status` is `verified`, `source-observed, runtime unverified`, `needs revalidation` or `retired` (with `reason`).
- Optional: `scope`, `symbol`, `trigger`, `expected`, `related`, `replaces`, `reason`.

Recheck a record against the current code before relying on it. See [learning](../references/learning.md) for what belongs here.
