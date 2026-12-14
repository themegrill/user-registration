# Adversarial hunt playbooks

Use these concrete attack matrices during Step 1 (Enumerate & hunt) of `/security-hunt`. Do not skim a file and say "looks safe" — systematically test each relevant vector in the playbook for your workflow.

## 1. Role & object-ownership matrix (AJAX, REST, Abilities, Previews)

For each entry point, test only the callers that can actually reach it (e.g., `nopriv` / public routes get logged-out + subscriber + other-member; logged-in endpoints get subscriber + other-member + contributor; admin endpoints get subscriber + contributor + admin for stored XSS/CSRF):
- **Logged-out visitor** (no cookies, forged/reused public nonce, missing nonce)
- **Subscriber** (logged in, `read` only, valid nonce from My Account or registration page)
- **Other member (User B)** (valid logged-in member attempting to read/modify/cancel/upgrade User A's `user_id`, `order_id`, `subscription_id`, `membership_id`, `team_id`, or `form_id`)
- **Contributor / Author** (can create drafts or own posts, cannot `manage_options` or `edit_others_posts`)
- **Admin** (stored XSS/CSRF escalation from lower-privileged inputs into admin screens)

Check specifically:
- Is `current_user_can()` checking the right capability for the action (not just `is_user_logged_in()` or `read`)?
- Is `wp_verify_nonce()` / `check_ajax_referer()` bypassed when a parameter is empty, array-typed, or missing?
- Can an ID parameter (`id`, `post_id`, `user_id`, `order_id`, `subscription_id`, `form_id`, `team_id`) reference another user's object or a draft/private/trashed post?

## 2. Payment & membership state-machine playbook

Trace every step from client POST -> AJAX/REST -> Service -> Repository -> Gateway -> DB update -> Cron/Backfill:
- **Client parameter tampering:** forge `membership_id`, `upgrade_from`, `plan_id`, `price`, `amount`, `tax`, `quantity`, `coupon`, `payment_method=free`, `payment_status=succeeded`, `team_id`, or `role`. Does any branch trust the request instead of re-deriving from the DB?
- **Fail-open on gateway error:** simulate gateway returning `false`, `null`, `WP_Error`, HTTP 4xx/5xx, `requires_action` (3DS), or `incomplete`. Does local subscription status, order status, or `urm_pending_role` still flip?
- **Out-of-order & replay:** replay the same Stripe PaymentIntent ID, invoice ID, webhook event, or PayPal IPN twice, or deliver webhook before return URL. Can a single payment complete two orders or extend expiry twice?
- **Refund / dispute / retry edges:** partial refund vs full refund; dispute inquiry vs lost dispute; failed renewal retry vs premature expiry; admin-assigned subscription with empty payment method.
- **Legacy & install-flag branches:** check `urm_is_legacy_paypal_user`, `urm_is_legacy_payment_fields_user`, frozen form payment fields (`ur_legacy_payment_fields_enabled()`), and module-off paths (`ur_check_module_activation()`).

## 3. Content restriction & privacy channel parity matrix

Whenever a post, product, form, or section is restricted, check **every** delivery surface for leaks:
- Frontend single view, archive/blog/Posts page (`page_for_posts`), secondary `WP_Query` loops
- Core REST API: `/wp/v2/posts`, `/wp/v2/posts/<id>`, `/wp/v2/comments`, `/wp/v2/search`, `/wp/v2/users`
- WooCommerce REST & Store API (`/wc/v*/products`, `/wc/store/*`, variations, linked products, cart/checkout)
- Syndication & discovery: RSS/Atom feeds, comment feeds, auto-generated excerpts, site search, oEmbed, XML sitemaps
- Page builders & blocks: Elementor saved sections & widgets, Oxygen widgets, Gutenberg blocks
- Previews & notifications: form preview, email preview, admin/front AJAX preview endpoints
- Caching & multisite: does any static/in-memory cache leak access across re-entrant excerpts, different users, or `switch_to_blog()`?

## 4. Auth, tokens, transients & session playbook

- **Re-authentication bypass:** can profile save or AJAX update `user_pass` or `user_email` without verifying the current password? Can partial payload keys overwrite protected user meta (`wp_capabilities`, `wp_user_level`, `urm_pending_role`)?
- **Transient key injection:** grep every `get_transient`, `set_transient`, `delete_transient` reachable from user input. Can an attacker pass an unprefixed key (or traversal/wildcard) to read or delete another feature's transient (e.g., pending login, rate limit, lock, or another plugin's transient)?
- **Token & crypto weaknesses:** check `crypt_the_string()` callers for `$allow_legacy`, missing HMAC verification, non-`hash_equals()` comparisons, missing expiry, missing user binding, or reusable tokens.
- **Rate-limit & redirect bypass:** can `X-Forwarded-For` / proxy headers spoof IP when trusted proxies aren't configured? Can `redirect_to` or login/payment return URLs redirect off-site?

## 5. Files, imports & second-order injection playbook

- **File move/delete confinement:** trace every `move_uploaded_file`, `rename`, `copy`, `unlink`, `file_get_contents`, `file_put_contents`. Can `../`, null bytes, symlinks, or forged encrypted file tokens move/read/delete files outside the `realpath()`-verified upload directory?
- **Upload type & polyglot checks:** can a non-image extension, double extension, or SVG/HTML payload land in a public upload directory?
- **Import/export mass assignment:** in form/user/settings import, can crafted JSON set arbitrary `post_type`, `post_status`, `post_author`, or dangerous `post_meta` / `options`?
- **Second-order XSS & shortcode injection:** trace user-controlled fields (display name, bio, checkboxes, custom profile fields, form titles, error notices, smart tags) into:
  - Admin list tables & user profile screens
  - Tooltipster / help-tip attributes (rendered as HTML!)
  - `do_shortcode()` / smart-tag expansion (can a user value execute arbitrary shortcodes?)
  - Elementor/Oxygen widget output and lost-password/notice messages
