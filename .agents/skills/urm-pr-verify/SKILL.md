---
name: urm-pr-verify
description: Mandatory cold, multi-file verification before creating a pull request, finishing a GitHub issue or bug fix, or reviewing a User Registration PR. Checks security invariants, Pro/addon contracts, migrations, PHP 7.4, and the changed behavior, then runs phpcs, JS or CSS checks when those files changed, and matching security regressions.
---

# PR verify

For isolated low-risk work as defined in AGENTS.md, inspect the exact change and direct consumers, apply relevant file checks from section 4 and verify the outcome. Stop there if conclusive. No fetch, delegation or full checklist is needed unless scope or risk expands.

Use this when creating or reviewing a PR. Form your own view from the code. Ignore the author's explanation of why the change is correct. A coordinator launches this check once per pinned candidate. A worker returns missing checks to the parent and never recursively delegates. When running `urm-pr-verify` right after writing code in the same session, delegate it to a **fresh read-only subagent** (if your tool supports subagents) so it reviews cold without inheriting your reasoning.

Do not inspect only added diff lines. Read each changed function in full, then search callers and callees.

## 1. List the change

From the plugin root:

```sh
# Resolve BASE to the verified target SHA first. Fetch missing refs if possible.
git diff --name-only BASE...HEAD
git diff --cached --name-only
git diff --name-only
git status --porcelain
```

Include uncommitted files. Then read those files. For a security-sensitive path, also read the functions they call. For cross-repo review apply `.agents/skills/urm-code-review/SKILL.md` in the same pass. If already running it, return the checks to that review without restarting either skill. Keep the independent challenge separate.

## 2. Load the matching security notes

Read `SECURITY.md` when present for reportability and `.agents/skills/urm-security/SKILL.md` for implementation pointers. Open each reference that matches the changed boundaries:

| Changed paths | Also read |
| --- | --- |
| `modules/membership/`, `modules/stripe/`, `modules/paypal/`, `modules/payment-history/` | `.agents/skills/urm-security/references/membership-payments.md` |
| `modules/content-restriction/`, `modules/content-drip/` | `.agents/skills/urm-security/references/content-restriction.md` |
| Hooks, options, meta, tables, AJAX, REST, shortcodes, templates, `includes/class-ur-install.php`, `uninstall.php` | `.agents/skills/urm-security/references/contracts-and-ecosystem.md` |

## 3. Check invariants

In this order:

- **Security.** Who can reach the code (logged out, which capability)? Input sanitized, output escaped late, `$wpdb->prepare()`, object ownership, `hash_equals()`, webhook verification before state changes, server-side price and plan, fail closed on gateway refusal. Match the change against the Patchstack catalog in the security skill.
- **Contracts.** Renamed, removed, or re-signed hook, function, option, meta key, table, route, AJAX action, shortcode, or template `$args`. Dynamic hook names are in the contracts reference. When sibling checkouts (`../user-registration-pro`, `../user-registration-*`) exist beside this repo, search them directly with `git grep` / `rg` (including indirect hooks and shared data shapes); list any missing or dirty repos honestly instead of guessing.
- **Migrations.** A stored-value change without a versioned callback in `includes/class-ur-install.php`. A migration that is not idempotent.
- **PHP 7.4 / WordPress 5.5.** Follow the compatibility floor in `AGENTS.md`.
- **Generated files.** A hand-edit of `vendor/`, `*.min.js`, compiled CSS that has a sibling `.scss`, or `languages/*.pot`.
- **Security test discipline.** Only ask for a new regression when the PR changes a trust boundary (see `.agents/skills/urm-security-test/SKILL.md` anti-bloat rules); prefer adding assertions to an existing `tests/security/` file for that surface over creating a new file.

## 4. Run the checks that match

Only developers install dependencies in the working checkout, modify source, regenerate tracked files or commit. Reviewers inspect the generated diff and run required builds in a disposable copy of the pinned candidate with trusted dependencies. Compare outputs without modifying the source checkout. Record missing evidence if unavailable.

- Changes to urm-qa tooling or instructions require `node --test .agents/skills/urm-qa/tools/test.mjs`. Exercise any affected CLI with both passing and rejected fixtures. Distinguish fixture results from product QA.
- **Behavior.** Exercise the changed behavior through its normal entry point. For a trust-boundary change, select relevant allowed and denied cases by caller, resource ownership, feature state, and persisted data. Where a mutation can be retried or run concurrently, verify the resulting records and side effects. Record what ran and what happened. During a **Code Review** (`urm-code-review`), do not boot Local sites, Playground, browsers, or tunnels for this step — verify behavior statically and with fast isolated or CLI tests, and hand live runtime verification to `urm-qa`.
- **Policy and skills.** For a documentation-only change, verify that referenced paths and regression names resolve and that the instructions match current code. When changing `SECURITY.md`, check each changed statement against the code it describes.
- Changed `src/**/*.{js,jsx,ts,tsx}` or any `*.scss`: `pnpm exec prettier --check` on those files (`pnpm prettier` checks the same set). Changed `*.ts` or `*.tsx`: `pnpm typecheck`.
- Changed `assets/**/*.js`: `pnpm exec grunt js`. Changed an `.scss` file that has a sibling `.css`: `pnpm exec grunt css`. Commit the `.css` and `-rtl.css` files grunt writes next to the SCSS. Do not commit `*.min.js` or `*.min.css`; release builds regenerate them. Never hand-edit generated files.
- `php vendor/bin/phpcs -s -p` on changed PHP files only (if `vendor/bin/phpcs` is missing, run `composer install` first). Do not run `phpcbf` across a whole legacy file. Pre-existing violations on untouched lines are not part of this review; say so.
- Search `git grep -l <symbol> -- tests/security tests/e2e/specs`, then check relevant tests named after the flow or denial condition. In Code Review run only the applicable isolated checks and hand runtime cases to QA. In development run selected isolated PHP cases with their documented arguments and selected runtime specs with Playwright. Use runtime checks when the behavior depends on browser, WordPress, or integration state.
- **A required check for the current role that could not run means the gate is not passed.** Runtime checks assigned to QA are outside Code Review. Do not report "clean" if `phpcs`, a matching security test, prettier, typecheck, or a grunt rebuild was skipped or missing. If an existing `tests/security/` case already crashes on the pinned base from an outdated test double (pre-existing test rot, not caused by this PR), verify it fails identically on the pinned base, record it under **Not checked**, and do not mistake it for a PR regression.
- Do not run the full Playwright suite unless asked. A spec that only wraps an isolated PHP case is `pnpm exec playwright test tests/e2e/specs/<file>`.

## 5. Report

Findings first, most severe first. For each: `file:line`, whether it is **confirmed** (you traced it) or **suspected** (say what you could not finish), and a concrete scenario (who does what, what happens).

End with:

- **Checked** — files, commands, and results you actually produced.
- **Not checked** — Pro and add-on consumers, live e2e, or anything you did not run.

If review or QA found a mistake, the developer fixes it. Reviewers and QA remain read-only on source. After correction, follow [learning](../urm-qa/references/learning.md).

If you find nothing, say so and still give both lists. An unrelated vulnerability goes in its own section. Do not fold it into the change.
