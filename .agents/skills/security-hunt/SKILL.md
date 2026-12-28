---
name: security-hunt
description: First-party security hunt for exploitable authorization, business-logic, state-machine, input-validation, and output-escaping flaws in User Registration. Use for /security-hunt or a requested bug hunt; never edits production code or posts findings externally.
---

# Security hunt (`/security-hunt`)

Use this for a defensive audit of this plugin when asked for `/security-hunt <workflow>` or a security bug hunt. Workflows are `membership`, `content-restriction`, `auth`, `profile`, `uploads`, `admin`, and `all`. Also run it when changes to membership, payments, webhooks, content restriction, or auth add or rewrite an entry point, state transition, or authorization check. Ordinary bug fixes use `.agents/skills/pr-verify/SKILL.md`.

Read `.agents/skills/security-hunt/workflows.md`, `.agents/skills/security-hunt/playbooks.md`, `.agents/skills/ur-security/SKILL.md`, `.agents/skills/security-test/SKILL.md`, and the one trust-boundary reference named by the chosen workflow. Trust source code over stale notes.

## Boundaries and scan tools

- Do not edit production PHP, JS, CSS, templates, or configuration; do not alter production data. Do not fix findings, open a PR, or send findings to GitHub, Jira, Slack, email, advisories, or other external destinations.
- Keep reports and temporary probes only in the existing gitignored `.security-hunt/` area. Remove temporary probes after recording their source and results in the local report.
- Audit local source offline. Do not target deployed systems or call payment, identity, or other external services. Use Tier 2 only against the configured local WordPress test site when required; avoid real payment or account side effects.
- When Codex Security or Daybreak scan tools are available, use one canonical scan for the requested target and scope when it adds coverage. Prefer a standard scan for a workflow or repository review; use deep analysis when a complex state machine or cross-module path warrants it. Use attack-path and validation phases for candidates when supported. Follow the active tool's current scope, launch, phase, and artifact instructions.
- Do not run equivalent full scans through both tools. Treat all scanner output as candidates: trace the code and validate locally before reporting. Never create or publish tracker issues from scan findings. If a tool is unavailable or adds no useful coverage, proceed with the focused source audit and do not claim the tool ran.

## 1. Enumerate and trace

Start by enumerating live entry points; do not rely on the workflow lists alone:

```sh
git grep -nE "wp_ajax_|admin_post_|register_rest_route|add_shortcode|wp_register_ability" -- includes modules
git grep -nE "add_action\s*\(\s*['\"](init|wp_loaded|template_redirect|parse_request)['\"]" -- includes modules
```

Also inspect `=> true` entries in `UR_AJAX::add_ajax_events()` and `modules/membership/includes/AJAX.php`.

Trace one entry point and its call chain at a time. For each lead, state the caller, attacker-controlled or unexpected input, failed invariant, and concrete security impact. Follow wrappers, callbacks, shared services, persistence, cron, and asynchronous events far enough to find the actual authorization or state-transition control and sink. For complex logic, write down the relevant actors, states, events, and invariants; check replay, duplicate delivery, out-of-order events, and cross-object binding where applicable.

Check the strongest counterevidence early: capability and ownership checks, signature verification, authoritative database reads, state checks, escaping at the final output, module-off behavior, and safe sibling paths. A nonce, suspicious API, missing local check, or failing test is not by itself proof of exploitability. A failing existing `tests/security/` case may be stale; reproduce the production behavior before treating it as a regression.

Keep context bounded: use targeted searches and narrow source ranges, avoid dumping whole files, and do not broaden into unrelated workflows. For `all`, process the six workflows independently and keep a compact coverage ledger; split sessions only if needed to control context.

## 2. Verify every surviving lead

Each plausible candidate needs a focused check using `.agents/skills/security-test/SKILL.md`:

- **Tier 1:** run the real handler with minimal doubles using an isolated script under `.security-hunt/probes/<workflow>-<short-name>.php` and `tests/security/bootstrap.php`.
- **Tier 2:** only when necessary, run one scoped request/spec against the configured local WordPress site and existing e2e fixtures. Do not run the full e2e suite or tests that call external services.

The probe must exercise the real vulnerable path and must not stub out the guard under review. If the check passes, or fails because a double bypassed the real guard, drop the lead. If the exact path cannot be exercised safely or the required environment is missing, keep it **Unproven** and state the precise proof gap. Never infer confirmation from scanner output or from a synthetic reimplementation.

Use these dispositions consistently:

- **Confirmed:** the real path is reachable and the check demonstrates the broken security invariant and concrete impact; the observed result has no unexpected warnings or errors.
- **Unproven:** the path is plausible but a stated precondition, reachable caller, real guard behavior, or impact could not be established.
- **Refuted:** inspected code or a valid check shows an effective control blocks the claimed path, or no security impact exists.

Report severity from demonstrated impact and prerequisites, not from a pattern name or scanner score.

## 3. Keep a local report

Write progress to `.security-hunt/reports/YYYY-MM-DD-<workflow>.md` so work can resume without repeating checks. Include each checked entry point and any deferred work. A final report must account for every enumerated entry point in scope, even when no issue is confirmed.

For each Confirmed or Unproven item, include:

- Status, severity/impact, attacker capability, and required preconditions.
- Exact `file:line` locations for entry point, root control, and sink as applicable.
- A short source-to-impact trace and counterevidence considered.
- The exact check command and observed result, or the exact proof gap and next evidence needed.

Include **Confirmed**, **Unproven**, **Refuted**, **Checked**, and **Not checked** sections. For confirmed issues, include the reproduction steps and probe source, then delete the temporary probe. Be explicit about scanner modes and test tiers actually used. Do not claim that an unchecked workflow, external behavior, or live deployment is safe.

Stop after the local report. Production fixes and external communications require a separate request.
