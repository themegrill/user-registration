---
name: security-hunt
description: Defensive first-party audit of User Registration workflows, including security invariants that span multiple handlers and state changes. Use /security-hunt with a workflow name or all. Never edits production code.
---

# Security audit (`/security-hunt`)

This is a **defensive first-party code audit** of our own WordPress plugin (`user-registration`) for authorization, validation, state-machine, and escaping defects.

Run this when a person asks for `/security-hunt`, or when a change to membership, payments, webhooks, content restriction, or auth adds or rewrites an entry point, a state transition, or an authorization check. An ordinary bugfix uses `.agents/skills/pr-verify/SKILL.md` instead.

`/security-hunt <workflow>` where `<workflow>` is `membership`, `content-restriction`, `auth`, `profile`, `uploads`, `admin`, or `all`.

Read `.agents/skills/security-hunt/workflows.md`, `.agents/skills/security-hunt/playbooks.md`, `.agents/skills/ur-security/SKILL.md`, and any reference the workflow names. This is a read-and-test loop. Do not edit production PHP, JS, CSS, or templates. Do not open a fix PR. Stop after the report.

## 1. Enumerate entry points and trace invariants

- **Enumerate live entry points first** (do not trust hand-kept lists alone):
  ```sh
  git grep -nE "wp_ajax_|admin_post_|register_rest_route|add_shortcode|wp_register_ability" -- includes modules
  git grep -nE "add_action\s*\(\s*['\"](init|wp_loaded|template_redirect|parse_request)['\"]" -- includes modules
  ```
  Also inspect `=> true` entries in `UR_AJAX::add_ajax_events()` and `modules/membership/includes/AJAX.php`.
- **Unit of work:** trace one security invariant through every entry point and persistence boundary that can affect it. Start with the normal user journey, then compare AJAX and form submissions, returns and webhooks, scheduled jobs, and legacy paths that act on the same records. For `all`, run one subagent or separate session per workflow.
- Walk every relevant check in `.agents/skills/security-hunt/playbooks.md` plus the cross-workflow chains in `.agents/skills/security-hunt/workflows.md`.
- Write each checked entry point to `.security-hunt/reports/YYYY-MM-DD-<workflow>.md` as you go so a context reset can resume without repeating work.
- For each suspicious spot, write a one-sentence hypothesis: which caller reaches which entry point, with which untrusted or unexpected input, and which security invariant fails. Drop it immediately if the code you read already enforces the invariant.
- **Test rot rule:** a failing existing test under `tests/security/` is test rot until you prove production behavior actually regressed.

## 2. Validate the invariant

For stateful workflows, record the actor, capability, record owner, and authoritative state at each transition. Check which controls are preserved across partial writes, retries, concurrent or out-of-order events, and changes to the current record. Pay particular attention when one handler writes data another handler later treats as proof of authorization or payment. Use the checklists as starting points and add states discovered in the source.

Choose evidence that resolves the uncertainty. Read the actual handler registration, authorization calls, persisted fields, and downstream consumers. Check the strongest alternative explanation, including framework-level capability mapping and deployment prerequisites. Run existing isolated regressions for related controls when useful. Use controlled, disposable fixtures for defensive invariant checks that need real WordPress hooks or storage, following `.agents/skills/security-test/SKILL.md`. Keep live sites, credentials, and gateways outside the audit.

Interpret the result:
- **Source-confirmed:** The reachable caller, failed control, state change or disclosure, and impact are established by the code. Cite those locations and state the prerequisites.
- **Runtime-verified:** A scoped defensive check exercised the real control with disposable fixtures. Record what ran and what it established.
- **Suspected:** Reachability, configuration, downstream effect, or framework behavior is still uncertain. Record the missing evidence and the smallest check that could resolve it.
- **Rejected:** An effective guard or contrary evidence preserves the invariant. Record what ruled it out and remove temporary files.

## 3. Write the report

Save to `.security-hunt/reports/YYYY-MM-DD-<workflow>.md` (gitignored, one file per workflow).

For each source-confirmed or runtime-verified issue:
- Severity (concrete impact on data integrity, access control, or billing)
- Root cause (one paragraph)
- Call chain (`file:line`)
- Evidence, prerequisites, and validation level
- Existing defensive checks run and their results

End with **Suspected**, **Checked** (every enumerated entry point accounted for + tests run), and **Not checked**. Write the report even if nothing is confirmed.

Stop and wait for a developer to confirm the report before any production edit.
