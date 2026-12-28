# Ecosystem, add-on coupling, twin paths, and backward-compatibility architecture

Use this as a high-signal map of real coupling points and recurring failure patterns across User Registration & Membership Free, Pro, and the sibling add-on repositories — never as a ceiling on what to trace.

## Free ↔ Pro sync and runtime divergence

- **Ownership:** Free (`themegrill/user-registration`) owns every path listed in `.github/sync-file-list.yml` (`includes/`, `modules/`, `src/`, `templates/`, `assets/`, `uninstall.php`, `wpml-config.xml`, `tests/e2e`, and listed `tests/security/abilities-*.php` files). Sync flows one-way from Free `develop` into `user-registration-pro` `develop`.
- **Direct Pro edits:** Editing a synced path directly in Pro creates conflicts and gets overwritten on the next sync. Fix it in Free unless a coordinated hotfix requires both.
- **Runtime difference:** Pro deactivates Free and runs its own synced copy with `UR_PRO_ACTIVE === true`. Pro schedules membership expiration/renewal/retry/backfill crons that Free only defines, writes rows to `ur_membership_subscription_events` (listened via `ur_membership_subscription_event_triggered`), offers `admin_approval_after_email_confirmation`, and runs its own option-migration list in `includes/class-ur-install.php`.
- **Always check drift:** A Free checkout passing never proves Pro works if Pro lags behind Free on touched files or holds Pro-only listeners/overrides.

## Add-on coupling map (35+ sibling repos)

When reviewing a change in Free or Pro, search `../user-registration-*` for both literal symbols and the shared contracts below:

| Family | Representative add-ons | Coupling surfaces to inspect |
| --- | --- | --- |
| Payment gateways & commerce | `stripe`, `authorize-net`, `mollie`, `woocommerce` | Payment method keys, order/subscription status enums (`pending`/`completed`/`failed`/`refunded`; `active`/`trial`/`pending`/`canceled`/`expired`), webhook verification, refund/cancel/upgrade flows, `ur_membership_orders` & `ur_membership_subscriptions` writes, `total_amount` / currency / tax / coupon handling |
| Form lifecycle & integrations | `activecampaign`, `brevo`, `convertkit`, `google-sheets`, `klaviyo`, `mailchimp`, `mailerlite`, `mailpoet`, `salesforce`, `zapier`, `learndash` | `user_registration_after_register_user_action` (must stay deferred via `ur_deferred_after_register_args` until payment succeeds and fire once), `ur_user_*` dynamic approval/status hooks, `ur_form_id`, submitted field value formatting |
| Form builder & fields | `advanced-fields`, `conditional-logic`, `conversational-forms`, `field-visibility`, `file-upload`, `form-restriction`, `geolocation`, `invite-codes`, `multi-part`, `repeater-fields`, `save-and-continue`, `style-customizer` | `user_registration_validate_form_data` (callbacks must return the array), dynamic registration hooks (`user_registration_registered_form_fields`, `user_registration_field_keys`, `user_registration_one_time_draggable_form_fields`), form JSON schema (`post_content`), DOM selectors & AJAX submit payload |
| Account, auth & profile | `customize-my-account`, `email-templates`, `pdf-form-submission`, `post-submissions`, `private-notes`, `profile-completeness`, `profile-connect`, `social-connect`, `two-factor-authentication`, `import-users` | My Account endpoint slugs (configurable options, never hardcode), `templates/myaccount/` dual templates (`form-edit-profile.php` vs `form-edit-profile-non-urm-user.php`), dual profile-save paths (AJAX vs standard POST), login option precedence (user meta → form → global), email smart tags & templates |
| Content restriction & drip | Pro modules (`content-restriction`, `content-drip`) + `woocommerce` | Single decision gate `urcr_is_content_access_granted()` across every channel: singular, Posts page, front page, archive, search, excerpt, RSS, REST, sitemap, oEmbed, comments, page builders, and WooCommerce product/cart/Store API |

## Twin execution paths specific to URM

Always verify whether a fix covered **all** twin doors, not just the one mentioned in the ticket:

- **Form submit:** `UR_AJAX::user_form_submit` vs non-AJAX `UR_Frontend_Form_Handler` vs WooCommerce checkout registration vs Social Connect.
- **Profile edit:** `UR_AJAX::update_profile_details` vs `UR_Form_Handler::save_profile_details`, AND `form-edit-profile.php` (URM-linked user) vs `form-edit-profile-non-urm-user.php` (wp-admin / imported / deleted-form user).
- **Login & approval:** AJAX login vs standard POST login vs `wp-login.php` vs auto-login after signup vs 2FA vs Pro's compound `admin_approval_after_email_confirmation`.
- **Payment completion & state sync:** Browser return redirect vs async webhook/IPN vs hourly missed-payment backfill vs daily expiry/renewal/retry/delayed-change cron.
- **Restriction enforcement:** Main `the_content` loop vs Posts page (`is_home()`) vs front page vs secondary `WP_Query` vs excerpt/search/RSS/REST/sitemap/oEmbed vs WooCommerce product/cart/Store API.
- **Settings & admin saves:** Classic option screen vs React dashboard/REST API vs Abilities API vs per-form/per-post overrides.

## WordPress & PHP runtime traps in URM

- **PHP 7.4 floor + PHP 8.2+ strictness:** Reject PHP 8+ syntax/functions in non-test PHP (`?->`, `match`, `str_contains`/`str_starts_with`/`str_ends_with`, `array_is_list`, `enum`, `readonly`, union types, constructor promotion, named args). Also reject unguarded calls passing nullable/`false`/`WP_Error` WP returns into `trim()`, `strlen()`, `count()`, `json_decode()`, or `array_*`.
- **Truthiness & money math:** `empty('0')` drops valid `'0'` input/prices/coupons; non-strict `in_array()`; `strpos() != false` misses index `0`; float precision issues on JPY/zero-decimal and comma-decimal currencies.
- **Multisite & caching:** `$wpdb->prefix` vs `$wpdb->base_prefix` (shared `users`/`usermeta` vs per-blog `capabilities`/`options`/`ur_membership_*`); stale object cache after direct `$wpdb` queries; `get_posts()` sets `suppress_filters = true`; hook re-entrancy on `save_post` / `profile_update` / `updated_user_meta`.
- **Timezones:** Mixing UTC (`time()`, `gmdate()`) with site-local (`current_time()`) shifts drip releases, expiry windows, and backfill lookbacks.

## Recurring backward-compatibility traps

1. **`CREATE TABLE IF NOT EXISTS` never alters existing tables.** New columns/indexes require a versioned, idempotent migration in `includes/class-ur-install.php`.
2. **Free and Pro run different migration lists.** Failed option migrations log silently while the stored version still advances — verify migrated data, never just the version string.
3. **Legacy customer flags keep old sites working.** Never delete or ignore `urm_is_new_installation`, `urm_is_legacy_paypal_user`, `urm_is_legacy_payment_fields_user`, or `urm_is_legacy_ecommerce_addons_user`.
4. **Orphan & un-migrated data exists on real sites.** Users may reference deleted forms (`ur_form_id`), deleted plans, unset per-form settings (e.g. captcha type), or legacy per-post overrides (`urcr_meta_override_global_settings = 'on'`, where empty `urcr_meta_roles` intentionally allows everyone).
5. **Child-theme template overrides.** Renaming files under `templates/` or changing `$args` keys breaks customer overrides silently.
6. **Contract changes must be additive.** Put new parameters last with defaults, keep old array keys, and deprecate with `ur_deprecated_function()`, `ur_deprecated_hook()`, `ur_deprecated_argument()`, or `ur_do_deprecated_action()`.
