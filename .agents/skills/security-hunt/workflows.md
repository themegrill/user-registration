# Workflows for /security-hunt

Each workflow lists starting entry points and core invariants. Always run the live `git grep` enumeration in `.agents/skills/security-hunt/SKILL.md` first so newly added handlers are never missed.

## membership

Payments, plans, coupons, upgrades, webhooks, returns, cron, backfill.

- Starting entry points: `modules/membership/includes/AJAX.php`, `modules/payment-history/AJAX.php`, `modules/membership/includes/Admin/Services/MembershipService.php`, `modules/membership/includes/Admin/Services/SubscriptionService.php`, `modules/membership/includes/Admin/Services/UpgradeMembershipService.php`, `modules/membership/includes/Admin/Services/Stripe/StripeService.php`, `modules/membership/includes/Admin/Services/Paypal/PaypalService.php`, `modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php`, `modules/membership/includes/Admin/Services/PaymentGatewaysWebhookActions.php` (including `handle_membership_paypal_ipn` and `handle_paypal_redirect_response`), `modules/membership/includes/Crons.php`, `modules/masteriyo/includes/Frontend.php`.
- Reference: `.agents/skills/ur-security/references/membership-payments.md`.
- Invariants: server-side plan, price, and coupon; signature verified before state change; replay and out-of-order events are no-ops; refusal and pending do not grant a role; `urm_pending_role` is applied only for `active` or `trial`; public AJAX stays bound to the pending member.

## content-restriction

Access rules, legacy options, drip, and every delivery channel.

- Starting entry points: `modules/content-restriction/functions-urcr-core.php` (`urcr_is_content_access_granted`, `urcr_is_content_drip_pending`), `modules/content-restriction/class-urcr-frontend.php`, `modules/content-restriction/class-urcr-rest-restriction.php`, `modules/content-restriction/class-urcr-syndication-restriction.php`, `modules/content-restriction/class-urcr-ajax.php`, `modules/content-restriction/includes/RestApi/`, `modules/content-drip/includes/Frontend.php`.
- Reference: `.agents/skills/ur-security/references/content-restriction.md`.
- Invariants: one decision function; module switch off means allow; any channel not calling the decision function is a bypass; no cross-blog or re-entrant excerpt cache leak.

## auth

Login (form & AJAX), lost password, email confirmation, approval, rate limits, transients, tokens.

- Starting entry points: `includes/class-ur-user-approval.php`, `includes/class-ur-email-confirmation.php`, `includes/class-ur-email-approval.php`, `includes/class-ur-form-handler.php` (`process_login`, `process_lost_password`, `process_reset_password`), `includes/class-ur-ajax.php` (`ajax_login_submit`), `includes/functions-ur-core.php` (`ur_process_registration`, `crypt_the_string`).
- Invariants: tokens compared with `hash_equals()`; legacy decrypt only with `$allow_legacy` after a separate check; transients are prefixed and not keyed by raw user input; rate limits fail closed; redirects use `wp_safe_redirect()`.

## profile

Registration submit, profile save, form fields, import.

- Starting entry points: `includes/frontend/class-ur-frontend-form-handler.php`, `includes/class-ur-form-handler.php` (`save_profile_details`, `save_change_password`), `includes/class-ur-ajax.php` (`user_form_submit`, `update_state_field`), `includes/admin/class-ur-admin-import-export-forms.php`.
- Invariants: password and email changes re-check the current password; roles and meta come from an allowlist; `user_registration_validate_form_data` callbacks return the array; client price and membership fields are not trusted.

## uploads

Profile pictures, temp uploads, crypto, public directories.

- Starting entry points: `crypt_the_string()`, `ur_get_tmp_dir()`, `ur_upload_profile_pic()`, `ur_protect_public_upload_directory()` in `includes/functions-ur-core.php`; move confinement in `includes/class-ur-ajax.php` (`realpath` check before `move_uploaded_file`).
- Invariants: HMAC verified before decrypt; moved files stay under temp-uploads or profile-pictures after `realpath()`; directories are public and image-only (`docs/security/public-uploads.md`).

## admin

REST, AJAX, abilities, AI Connect, builders, shortcodes, list tables, settings notices.

- Starting entry points: `includes/class-ur-ajax.php`, `includes/RestApi/class-ur-rest-api.php`, `includes/Analytics/Controllers/V1/AnalyticsController.php`, `includes/class-ur-abilities.php`, `includes/class-ur-abilities-guard.php`, `includes/class-ur-abilities-connect.php`, `includes/shortcodes/`, `includes/3rd-party/DiviBuilder/`, `modules/content-restriction/class-urcr-abilities.php`, `modules/payment-history/Abilities.php`.
- Reference: `.agents/skills/ur-security/references/contracts-and-ecosystem.md`.
- Invariants: real `permission_callback`; abilities use `UR_Abilities_Guard` and cannot toggle protected payment modules; Application Password issuance (`class-ur-abilities-connect.php`) strictly requires admin capability + nonce; shortcode and help-tip output escaped.

## Cross-workflow chains (always check)

1. Pending-member session / transient -> `confirm_payment`
2. Temp-upload encrypted token (`crypt_the_string()`) -> profile meta save / file move
3. Social connect -> free-membership role grant (`urm_pending_role` / `ur_membership_get_safe_role()`)
4. Access-rule REST or Abilities module toggle -> `urcr_is_content_access_granted()`

## all

Process the six workflows above independently and keep a compact coverage ledger. Use separate sessions only when needed to keep context bounded; avoid repeating source checks. File a cross-workflow bug under the workflow whose entry point performs the write.
