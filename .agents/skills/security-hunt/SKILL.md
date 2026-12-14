---
name: security-hunt
description: Hunt one User Registration workflow for business-logic bugs and keep only findings a real test confirms. Usage is /security-hunt with a workflow name or all. Never edits production code.
---

# Security hunt

`/security-hunt <workflow>` where `<workflow>` is `membership`, `content-restriction`, `auth`, `profile`, `uploads`, `admin`, or `all`.

Read `.agents/skills/security-hunt/workflows.md`, `.agents/skills/security-hunt/playbooks.md`, `.agents/skills/ur-security/SKILL.md`, and any reference the workflow names. This is a read-and-test loop. Do not edit production PHP, JS, CSS, or templates. Do not open a fix PR. Stop after the report.

## 1. Enumerate & hunt (one entry point at a time)

- **Enumerate live entry points first** (do not trust hand-kept lists alone):
  ```sh
  git grep -nE "wp_ajax_|admin_post_|register_rest_route|add_shortcode|wp_register_ability" -- includes modules
  git grep -nE "add_action\s*\(\s*['\"](init|wp_loaded|template_redirect|parse_request)['\"]" -- includes modules
  ```
  Also inspect `=> true` entries in `UR_AJAX::add_ajax_events()` and `modules/membership/includes/AJAX.php`.
- **Unit of work:** trace **one entry point + its call chain** at a time (do not load 20k lines into one turn). For `all`, run one subagent or separate session per workflow.
- Walk every relevant vector in `.agents/skills/security-hunt/playbooks.md` plus the cross-workflow chains in `.agents/skills/security-hunt/workflows.md`.
- Write each checked entry point to `.security-hunt/reports/YYYY-MM-DD-<workflow>.md` as you go so a context reset can resume without repeating work.
- For each suspicious spot, write a one-sentence hypothesis: who calls which entry point, with which forged or failed input, and which invariant breaks. Drop it immediately if the code you read already enforces the invariant.
- **Test rot rule:** a failing existing test under `tests/security/` is test rot until you prove production behavior actually regressed.

## 2. Verify with a runnable test

Every remaining hypothesis gets one executable check (see `.agents/skills/security-test/SKILL.md`):

- **Tier 1 (isolated PHP):** when the handler can run under `tests/security/bootstrap.php` with minimal doubles. Put the probe in `.security-hunt/probes/<workflow>-<short-name>.php` (gitignored, outside protected `.claude/`) and load the harness with `require_once dirname( __DIR__, 2 ) . '/tests/security/bootstrap.php';`. Run `php .security-hunt/probes/<file>.php`.
- **Tier 2 (live WP):** when the bug needs real WordPress hooks, DB, HTTP, or a browser. Target `TGQA_BASE_URL` / `USER_REGISTRATION_BASE_URL` (`playwright.config.ts`) and existing e2e auth fixtures, running one scoped request or spec. Do not run the full e2e suite.

Interpret the result:
- Invariant holds, or probe failed because a double skipped the real check -> delete the probe and drop the hypothesis.
- Production code breaks the invariant with empty unexpected stderr -> **confirmed**. Copy the probe source into the report and delete the temporary probe file.
- Neither tier could run -> mark **suspected** and state what was missing. Never call it confirmed.

## 3. Write the report

Save to `.security-hunt/reports/YYYY-MM-DD-<workflow>.md` (gitignored, one file per workflow).

For each confirmed bug:
- Severity (concrete attacker gain, not a style score)
- Root cause (one paragraph)
- Call chain (`file:line`)
- Exact HTTP or UI replication steps
- Full probe source and the command that reproduced it

End with **Suspected**, **Checked** (every enumerated entry point accounted for + tests run), and **Not checked**. Write the report even if nothing is confirmed.

Stop and wait for a developer to confirm the report before any production edit.
