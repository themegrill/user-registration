---
name: urm-security-test
description: Write and run User Registration security regressions. Tier 1 is an isolated PHP script under tests/security. Tier 2 is a Playwright spec under tests/e2e/specs.
---

# Security tests

Read `tests/security/README.md` and `tests/security/bootstrap.php` before adding a case. The suite does not boot WordPress and does not touch a database. Unexpected PHP warnings fail the run (`set_error_handler` throws).

## Tier 1 — isolated PHP

Run from the plugin root:

```sh
php tests/security/<case>.php
```

Four cases need a real WordPress checkout in `$argv[1]` (`smart-tags.php`, `admin-settings-notice-markup.php`, `help-tip-markup.php`, `notice-error-markup.php`). Your local WordPress site root (e.g., `app/public`) works directly:

```sh
php tests/security/smart-tags.php /path/to/wordpress
php tests/security/help-tip-markup.php /path/to/wordpress
```

Stdout ends with `N assertions completed` (the bootstrap shutdown handler) or `N assertions passed` (a case that prints its own total). Stderr must be empty. `tests/e2e/support/security.ts` accepts either sentence.

What the harness gives you:

- `security_assert( $condition, $message )` counts a passing check and throws on failure.
- `security_function( $relative, $name )` extracts one function body from a production file with `token_get_all`. Use it when you need the real function and not the rest of the file.
- `security_response( $callback )` catches `wp_send_json_success` / `wp_send_json_error`, which throw `SecurityResponse`.
- `wp_verify_nonce( 'valid', ... )` succeeds. Any other nonce value fails. `check_ajax_referer` uses that.
- Options and writes go through `$GLOBALS['options']` and `$GLOBALS['writes']`. Capabilities go through `$GLOBALS['caps']`.

Write the smallest doubles that let the real handler run. A double that stubs out the check you claim to test proves nothing. Hostile strings and missing escaping belong in the fixture. Production code stays on the normal coding standard. Put PHPCS exceptions on the fixture only, the same way `bootstrap.php` does.

A new security fix gets a case that fails on the old behavior and passes after the fix. Name the file after the bug, not after the ticket number alone.

## When to add a test (anti-bloat)

Do not add a security test file for every PR.

- **Add a test only when a trust boundary changes:** auth, capability, nonce, object ownership/IDOR, payment or subscription state transition, webhook/IPN, content restriction channel, crypto/token/transient, upload/path boundary, SQL, or XSS/escaping.
- **Skip a security test when:** the PR is UI/CSS/copy, admin labels, a pure refactor that leaves trust boundaries untouched, or a feature already covered by existing guards.
- **Extend before creating:** check `git ls-files tests/security/` first. If a file already covers the same handler or surface (for example `stripe-*.php`, `rest-*-restriction.php`, `abilities-*.php`), add assertions to that file (and update its Playwright assertion count) instead of creating a new file. Keep one file per surface/handler, not one file per PR.

## Tier 2 — Playwright

Most `tests/e2e/specs/security-*.spec.ts` files call `runSecurityRegression()` in `tests/e2e/support/security.ts`, which shells out to the Tier 1 script and checks stderr plus the assertion count. Run one of those with:

```sh
pnpm exec playwright test tests/e2e/specs/<file>
```

or the whole isolated set:

```sh
pnpm exec playwright test --grep "isolated PHP"
```

PHP must be on `PATH`. `UR_SECURITY_PHP_BINARY` selects a binary. `UR_SECURITY_WP_ROOT` points the four WordPress-core specs (`smart-tags`, `admin-settings-notice-markup`, `help-tip-markup`, `notice-error-markup`) at a local WordPress checkout (e.g., `app/public`). Without it, `withWordPressCore()` downloads WordPress 6.8.3, checks the pinned SHA-256 in `security.ts`, and deletes the fixture.

A few specs drive a real browser or a live site (tax inputs, form preview, and the specs that are not "isolated PHP"). Those need Chromium (`pnpm exec playwright install chromium`) or a site, and they change plugin settings. Do not run them unless asked.

When you add a Tier 1 case, add a short Playwright spec that calls `runSecurityRegression( '<case>', <assertion count> )` so CI runs the same script. Keep the count equal to the number the PHP process prints.

## What not to claim

A Tier 1 pass does not prove a live webhook, cron, or REST stack. Say which tier ran. A Tier 1 failure caused by an incomplete double is not a product bug. Fix the double or move the case to Tier 2.
