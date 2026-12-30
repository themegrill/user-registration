# Defensive security audit checklists

First-party code audit checklists for Step 1 (Enumerate & audit) of `/urm-security-hunt` in our `user-registration` plugin. Do not skim a file and assume it is safe — verify every applicable invariant below against the actual code path.

## 1. Role & object-ownership matrix (AJAX, REST, Abilities, Previews)

For each entry point, verify authorization for every caller tier that can reach it (e.g., `nopriv` / public routes: unauthenticated + subscriber + another member; logged-in endpoints: subscriber + another member + contributor; admin endpoints: subscriber + contributor + admin for stored output escaping / CSRF):
- **Unauthenticated visitor** (no session cookies, missing or public-page nonce)
- **Subscriber** (logged in with `read` only, holding a valid My Account or registration nonce)
- **Another member (User B)** (valid logged-in member sending User A's `user_id`, `order_id`, `subscription_id`, `membership_id`, `team_id`, or `form_id`)
- **Contributor / Author** (can edit own drafts/posts, lacks `manage_options` or `edit_others_posts`)
- **Admin** (verify lower-privileged inputs are properly escaped before rendering on admin screens)

Verify specifically:
- Does `current_user_can()` check the exact capability required for the action (not merely `is_user_logged_in()` or `read`)?
- Is `wp_verify_nonce()` / `check_ajax_referer()` still enforced when a parameter is empty, array-typed, or omitted?
- Can an ID parameter (`id`, `post_id`, `user_id`, `order_id`, `subscription_id`, `form_id`, `team_id`) resolve to another user's record or a draft/private/trashed post?

## 2. Payment & membership state-machine checklist

Trace every step from client POST -> AJAX/REST -> Service -> Repository -> Gateway -> DB update -> Cron/Backfill:
- **Server-side source of truth:** check `membership_id`, `upgrade_from`, `plan_id`, `price`, `amount`, `tax`, `quantity`, `coupon`, `payment_method=free`, `payment_status=succeeded`, `team_id`, and `role`. Confirm every branch derives authoritative plan, amount, and eligibility from the DB rather than trusting client-supplied values.
- **Fail-closed on gateway errors:** verify behavior when the gateway returns `false`, `null`, `WP_Error`, HTTP 4xx/5xx, `requires_action` (3DS), or `incomplete`. Confirm local subscription status, order status, and `urm_pending_role` do not flip to active/completed.
- **Idempotency & event ordering:** verify duplicate delivery of the same Stripe PaymentIntent ID, invoice ID, webhook event, or PayPal IPN, and webhook arriving before the return URL. Confirm one payment cannot complete two orders or extend expiry twice.
- **Refund / dispute / retry edges:** partial refund vs. full refund; dispute inquiry vs. lost dispute; failed renewal retry (`past_due`) vs. premature expiry; admin-assigned subscription with empty payment method.
- **Legacy & install-flag branches:** check `urm_is_legacy_paypal_user`, `urm_is_legacy_payment_fields_user`, frozen form payment fields (`ur_legacy_payment_fields_enabled()`), and module-off paths (`ur_check_module_activation()`).

## 3. Content restriction & privacy channel parity checklist

Whenever a post, product, form, or section is restricted, verify **every** delivery channel calls `urcr_is_content_access_granted()`:
- Frontend single view, archive/blog/Posts page (`page_for_posts`), secondary `WP_Query` loops
- Core REST API: `/wp/v2/posts`, `/wp/v2/posts/<id>`, `/wp/v2/comments`, `/wp/v2/search`, `/wp/v2/users`
- WooCommerce REST & Store API (`/wc/v*/products`, `/wc/store/*`, variations, linked products, cart/checkout)
- Syndication & discovery: RSS/Atom feeds, comment feeds, auto-generated excerpts, site search, oEmbed, XML sitemaps
- Page builders & blocks: Elementor saved sections & widgets, Oxygen widgets, Gutenberg blocks
- Previews & notifications: form preview, email preview, admin/front AJAX preview endpoints
- Caching & multisite: confirm no static/in-memory cache leaks access decisions across re-entrant excerpts, different users, or `switch_to_blog()`

## 4. Auth, tokens, transients & session checklist

- **Re-authentication checks:** confirm profile save and AJAX cannot update `user_pass` or `user_email` without verifying the current password, and partial request keys cannot overwrite protected user meta (`wp_capabilities`, `wp_user_level`, `urm_pending_role`).
- **Transient key isolation:** grep every `get_transient`, `set_transient`, `delete_transient` reachable from request input. Confirm keys are strictly prefixed and sanitized so user input cannot read or delete another feature's transient (pending login, rate limit, lock, or third-party transient).
- **Token & crypto validation:** check `crypt_the_string()` callers for `$allow_legacy`, HMAC verification before decrypt, `hash_equals()` comparisons, expiry enforcement, user binding, and single-use invalidation.
- **Rate-limit & redirect safety:** confirm proxy headers (`X-Forwarded-For`, etc.) are ignored unless trusted proxies are explicitly configured, and `redirect_to` / login / payment return URLs use `wp_safe_redirect()` / `wp_validate_redirect()`.

## 5. Files, imports & output escaping checklist

- **File path confinement:** trace every `move_uploaded_file`, `rename`, `copy`, `unlink`, `file_get_contents`, `file_put_contents`. Confirm relative segments (`../`), null bytes, symlinks, or untrusted file tokens cannot escape the `realpath()`-verified upload directory.
- **Upload type validation:** confirm non-image extensions, double extensions, and SVG/HTML files are rejected for public upload directories.
- **Import/export allowlisting:** in form/user/settings import, confirm imported JSON cannot set arbitrary `post_type`, `post_status`, `post_author`, or unallowlisted `post_meta` / `options`.
- **Late output escaping & shortcode safety:** trace user-controlled fields (display name, bio, checkboxes, custom profile fields, form titles, error notices, smart tags) into:
  - Admin list tables & user profile screens
  - Tooltipster / help-tip attributes (rendered as HTML)
  - `do_shortcode()` / smart-tag expansion (confirm user values cannot trigger shortcode execution)
  - Elementor/Oxygen widget output and lost-password/notice messages
