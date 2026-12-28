---
name: ur-security
description: Trust boundaries, Patchstack bug patterns, and payment, restriction, and Pro/addon contracts for User Registration & Membership. Use before editing membership, payments, webhooks, content restriction, auth, tokens, transients, uploads, crypto, AJAX, REST, abilities, or shortcodes.
---

# URM security

Use this before editing a trust boundary or when another review skill routes here. Read `SECURITY.md` when present for scope and reportability. Use this map to find implementation and regression evidence on the branch under review. Treat discrepancies between documented intent and code as questions to resolve.

Open the references that match the boundaries the change crosses:

| You are touching | Read |
| --- | --- |
| Membership, Stripe, PayPal, coupons, orders, cron, backfill | `.agents/skills/ur-security/references/membership-payments.md` |
| Content restriction or content drip | `.agents/skills/ur-security/references/content-restriction.md` |
| Hooks, options, meta, tables, routes, templates, migrations, Pro or add-ons | `.agents/skills/ur-security/references/contracts-and-ecosystem.md` |

## Trust boundaries

| Boundary | Where | Requirement |
| --- | --- | --- |
| Public `nopriv` AJAX | `UR_AJAX::add_ajax_events()` in `includes/class-ur-ajax.php` (`true` registers `wp_ajax_nopriv_`, including `ajax_login_submit` and `update_state_field`); `modules/membership/includes/AJAX.php` (`confirm_payment`, `create_stripe_subscription`, `validate_coupon`, `validate_stripe_card_mode`); `modules/masteriyo/includes/Frontend.php` (`urm_masteriyo_single_membership_redirect`). | Treat every field as untrusted. A WordPress nonce is a CSRF check for an action and context. Check identity, capability, and ownership independently where required. |
| Logged-in AJAX | Remaining `$ajax_events` (`false`), `modules/payment-history/AJAX.php` (`approve_payment`, `create_order`, `edit_order`), `modules/content-restriction/class-urcr-ajax.php`, `includes/class-ur-abilities-connect.php` (issues Application Passwords), `includes/3rd-party/DiviBuilder/*` (`wp_ajax_urm_d5_preview`). | Nonce **and** a real capability for anything that reads or changes another user, order, subscription, credential, or setting. |
| REST | `includes/RestApi/class-ur-rest-api.php`, `includes/Analytics/Controllers/V1/AnalyticsController.php`, `modules/content-restriction/includes/RestApi/`, and `modules/membership/includes/Admin/Services/PaymentGatewaysWebhookActions.php`. | Each route must declare an explicit `permission_callback`. Require capability and object authorization for private reads and writes. A permissive callback is appropriate only for deliberately public operations. Verify gateway authenticity on webhook routes. |
| Webhooks, IPN & returns | REST `user-registration/stripe-webhook` and `user-registration/paypal-webhook`, legacy PayPal IPN `?ur-membership-listener=IPN` (`PaymentGatewaysWebhookActions::handle_membership_paypal_ipn()`), and public GET PayPal return (`PaymentGatewaysWebhookActions::handle_paypal_redirect_response()`). | Verify signatures before any state change. Replay, wrong amount, forged return params, and out-of-order events must not extend a membership or create a second order. |
| Abilities | `includes/class-ur-abilities.php` and `includes/class-ur-abilities-guard.php`. Also `modules/content-restriction/class-urcr-abilities.php` and `modules/payment-history/Abilities.php`. | Trace registration through `UR_Abilities_Access`, the role wrapper, and the ability-specific permission callback. Check allowed targets and output fields on reads as well as writes. For confirmation flows, verify the token is bound to the caller and exact operation and that preview leaves state intact. Keep protected user, role, and module rules enforced. |
| Shortcodes and blocks | `includes/shortcodes/`, `modules/membership/includes/ShortCodes.php`, `modules/content-restriction/class-urcr-shortcodes.php`. | Shortcode attributes and builder widget text are untrusted. Escape on output. Do not let smart-tag values run shortcodes. |
| Sessions and caches | `includes/class-ur-session-handler.php`, `includes/class-ur-cache-helper.php`, and viewer-sensitive content responses. | Track the account or guest session and the current site. Check that another visitor cannot receive its response, nonce, or cached access decision. |
| Package installation and release | `includes/class-ur-plugin-updater.php`, `includes/class-ur-abilities-connect.php`, `includes/admin/updater/`, and `.github/workflows/`. | Verify caller capabilities, package provenance, and what can reach a privileged workflow or published artifact. |
| Uploads and crypto | `crypt_the_string()` and `ur_upload_profile_pic()` in `includes/functions-ur-core.php`. Temp uploads in `includes/class-ur-ajax.php`. | See the catalog below. |

## Patchstack bug-pattern catalog

These are patterns that have already shipped in 5.2.8 through current `develop`, with a regression in `tests/security/` or `tests/e2e/specs/security-*.spec.ts`. A new change that reopens one is a defect even when the diff looks local.

1. **Client-supplied identity, plan, price, coupon, or team.** The browser sends `membership_id`, upgrade target, price, quantity, tax, coupon, and `team_id`. The server must load the plan, order, and coupon from the database and compute the amount. Forged IDs have bypassed upgrade checks (`tests/security/membership-upgrade-path.php`) and price checks (`tests/security/registration-client-price-fields.php`, `tests/security/stripe-intent-amount.php`). Never take `team_id` from `members_data` posted by the browser.

2. **Gateway failure must fail closed.** Refusal, pending, timeout, abandoned 3DS, and a webhook that arrives before the return URL must not grant a role, complete an order, or switch the plan. State moves only after the server re-fetches the PaymentIntent or verifies the IPN/webhook. Representative cases: `stripe-3ds-pending-order.php`, `stripe-abandoned-upgrade.php`, `stripe-replayed-invoice.php`, `stripe-backfill-and-failed-invoice.php`, `paypal-ipn-cancel.php`, `paypal-ipn-upgrade.php`, `subscription-reactivation-gateway.php`, `subscription-reactivation-no-gateway.php`. A full refund may cancel. An inquiry is not a lost dispute. Expiry stays held while Stripe is still collecting (`past_due` / retry). Details are in the payments reference.

3. **Crypto and file moves.** `crypt_the_string()` is AES-256-CBC plus HMAC-SHA256 (`v2.` tokens). Do not decrypt a legacy token unless the caller passes `$allow_legacy` after a separate check such as `hash_equals()` against stored meta. Do not compare tokens with `==` or `===`. Temp-upload and profile-picture moves must stay inside the directory after `realpath()` (`includes/class-ur-ajax.php`, `ur_upload_profile_pic()`). Profile and temp upload directories are public and image-only (`docs/security/public-uploads.md`, `tests/security/upload-directories.php`). Nginx does not honor the Apache rules; the doc says so. Never store identity documents there.

4. **Transients and predictable tokens.** Do not call `get_transient()` / `delete_transient()` with unsanitized user input, and do not use an unprefixed key. Login and approval errors use a prefixed key (`tests/security/login-error-transient.php`, `tests/security/urm-error-transient-prefix.php`). Pending-login, email-confirmation, approval, and reset tokens are single use, bound to the user, and compared with `hash_equals()`.

5. **Profile and registration writes.** Changing password or email requires the current password (or an equivalent re-auth). Do not assign a role from request data. `ur_membership_get_safe_role()` in `includes/Functions/CoreFunctions.php` downgrades a privileged membership role. Registration honors a privileged form role only for a logged-in user who can manage users; everyone else gets `subscriber`. User meta written from a form must be an allowlist. `user_registration_validate_form_data` callbacks must return the array or the form data is wiped. Checkbox and file meta have their own cases (`checkbox-profile-update.php`, `edit-profile-file-meta.php`, `profile-save-password-bypass.php`).

6. **Content restriction on every channel.** Fixing the template does not fix REST, RSS, excerpts, search, oEmbed, sitemaps, WooCommerce products, Elementor, Oxygen, Gutenberg, form preview, or email preview. The decision function is `urcr_is_content_access_granted()` in `modules/content-restriction/functions-urcr-core.php`. Channels and the module-off behavior are in the restriction reference.

7. **Admin and builder XSS.** Escape help tips, Tooltipster content, list-table columns, settings notices, and shortcode output. Cases include `help-tip-markup.php`, `list-table-column-escape.php`, `admin-settings-notice-markup.php`, `notice-error-markup.php`, `lost-password-message-shortcode.php`, `elementor-widgets-shortcode-escape.php`, `oxygen-widgets-shortcode-escape.php`.

Also already hardened, and easy to reopen: public nonce refresh limited to known actions (`nonce-refresh.php`), CAPTCHA and login settings limited to declared fields (`captcha-options.php`), bulk status CSRF (`bulk-status.php`), form import (`form-import.php`), login and registration rate limits (`login-rate-limit.php`, `registration-rate-limit.php`), trusted proxy IP (`trusted-proxy-ip.php`, `docs/security/trusted-proxies.md`).

Redirects use `wp_safe_redirect()` / `wp_validate_redirect()`. SQL with a variable uses `$wpdb->prepare()`. Membership table names come from `modules/membership/includes/TableList.php`. Do not log gateway secrets, card data, or raw tokens. `PaymentGatewayLogging` already stores raw webhook bodies.
