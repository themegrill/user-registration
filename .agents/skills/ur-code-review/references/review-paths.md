# URM review paths

## Parallel entry points

A fix can leave a parallel entry point broken. Locate and compare every parallel entry point into the same behavior:
- **Registration & profile:** AJAX vs standard POST submit; URM form-linked user (`form-edit-profile.php`) vs non-URM / deleted-form user (`form-edit-profile-non-urm-user.php`); shortcode vs Gutenberg block vs Elementor/Divi/Oxygen widget vs WooCommerce checkout vs Social Connect vs Invite Codes vs admin manual creation vs REST/Abilities.
- **Login & approval:** AJAX vs POST login vs `wp-login.php` vs auto-login after signup vs My Account login vs 2FA challenge vs `admin_approval_after_email_confirmation` (Pro compound state).
- **Payments & lifecycle:** Browser return redirect vs asynchronous webhook/IPN vs hourly missed-payment backfill vs daily expiration/renewal/retry/delayed-plan cron; PayPal REST vs Legacy PayPal Standard vs Stripe vs Authorize.Net vs Mollie vs Bank Transfer vs 100% coupon / free plan.
- **Content restriction:** Singular view vs Posts page (`is_home()`) vs front page vs archive/search/excerpt vs REST API vs RSS feed vs oEmbed/sitemap vs WooCommerce product, add-to-cart, and Store API.

## Free, Pro and add-on consumers

- Check `.github/sync-file-list.yml`: reject direct edits in Pro to Free-owned synced paths (the next sync overwrites them). For Free changes to synced paths, trace how the exact code executes inside `../user-registration-pro` when `UR_PRO_ACTIVE === true` (where Free is deactivated and Pro's crons, `subscription_events` writer, and Pro option migrations run), and note any Free/Pro drift on touched files.
- Trace `../user-registration-pro` and `../user-registration-*` for both **direct symbols** and **implicit contracts**: dynamic hooks (`ur_user_{$action}`, `user_registration_settings_{$page}`, JS `trigger` / `wp.hooks`), hook firing timing & count (`user_registration_after_register_user_action` deferred until payment succeeds and fired once), filter return values (`user_registration_validate_form_data`), DB/postmeta/usermeta JSON shapes, REST/AJAX response keys, and DOM selectors. Read [ecosystem and backward compatibility](ecosystem-and-backward-compat.md).
- Check local sibling checkouts in `..` (`../user-registration-pro`, `../user-registration-*`) first. When a teammate does not have an affected sibling repo cloned locally, check org consumers read-only with `gh search code "<symbol>" --owner themegrill` (if `gh` is authenticated). If still unavailable, list the unverified repo under **Not checked**, and apply the main review skill verdict. A search miss alone cannot exclude dynamic consumers.

## Existing installations and migrations

Mentally deploy this diff onto an old live site that updates without re-saving a single form, plan, or setting:
- Missing array/JSON keys; older shapes/types (`'yes'`, `'1'`, `0`, `''`, `false`, `null`, legacy serialized arrays); users/orders pointing to a **deleted form (`ur_form_id`), trashed plan, or deleted page**; unset per-form settings (e.g. captcha type); un-migrated per-post overrides (`urcr_meta_override_global_settings`).
- Legacy install flags (`urm_is_new_installation`, `urm_is_legacy_paypal_user`, `urm_is_legacy_payment_fields_user`, `urm_is_legacy_ecommerce_addons_user`) — never delete or bypass legacy branches just because fresh installs skip them.
- Migrations: `CREATE TABLE IF NOT EXISTS` never alters existing tables. Verify versioned, idempotent migrations in `includes/class-ur-install.php`, checking **both Free and Pro** migration lists (failed option migrations log silently while version still bumps).
- Public contracts & overrides: new function/method params optional and last, visibility never tightened, hooks/options/meta/routes/shortcodes deprecated (not deleted), and child-theme `templates/**` overrides & `$args` preserved.

## PHP and WordPress behavior

- **PHP floor & strictness:** No PHP 8+ syntax/functions (`?->`, `match`, `str_contains`/`str_starts_with`/`str_ends_with`, `array_is_list`, `enum`, `readonly`, union types, constructor promotion, named args) in non-test PHP, AND no PHP 8.2+ `TypeError` when WordPress helpers return `null`, `false`, or `WP_Error` into `trim()`, `strlen()`, `count()`, `json_decode()`, or `array_*`.
- **Loose truthiness & math:** `empty('0')` wiping valid `'0'` values/prices/discounts; non-strict `in_array()`; `strpos() != false` missing index `0`; float rounding on zero-decimal (JPY) and comma-decimal currencies.
- **WordPress internals:** Multisite `$wpdb->prefix` vs `$wpdb->base_prefix` (global `users`/`usermeta` vs per-blog `capabilities`/`options`/`ur_membership_*`), stale object cache after raw `$wpdb` writes, `get_posts()` `suppress_filters` vs `WP_Query`, hook re-entrancy loops on `save_post` / `profile_update` / `updated_user_meta`, and UTC `time()`/`gmdate()` vs site-local `current_time()` timezone mismatches in drip, expiry, and backfill windows.

## Timing and partial failure

Trace every event sequence on a real busy site:
- **200ms earlier:** webhook beats the browser return redirect.
- **Simultaneously:** double-click submit, two open tabs, overlapping cron runs.
- **Twice in a row:** webhook replay or cron rerun — must produce 1 order, 1 state change, 1 email.
- **Out of order:** an old subscription's `CANCELLED` webhook arriving after an upgrade reused the row.
- **Partial failure:** gateway charge/cancel succeeds while local DB write fails (or vice versa), or an API call fails mid-backfill — must fail closed, preserve retry metadata, never advance sync cursors past failed windows, and never double-charge or lock out a paid member.
- **30 days later:** renewal, failed-renewal retry (`past_due` grace), canceled-inside-paid-period access, expiry, delayed downgrade, upgrade onto trial, 100% coupon (recurring vs one-time), partial vs full refund, module/add-on turned off after having been used.
