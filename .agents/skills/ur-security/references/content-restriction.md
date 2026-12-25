# Content restriction

Code: `modules/content-restriction/`. The module is loaded from `user-registration.php` even when membership is off. Membership conditions and content drip need their modules on. Drip loads only when membership, content restriction, and content drip are all on (`modules/content-drip/`).

## Two systems

1. **Access rules.** Posts of type `urcr_access_rule`. The rule is JSON in `post_content`: `enabled`, `target_contents` (`whole_site` is one type), `logic_map`, `actions`. `actions[0].access_control` is `access` or `restrict`. Only published rules count.
2. **Legacy options and per-post meta.** Options `user_registration_content_restriction_*` and meta `urcr_meta_override_global_settings`, `urcr_allow_to`, `urcr_meta_roles`, `urcr_meta_memberships`. `urcr_is_basic_access_granted()` interprets `0` logged in, `1` roles, `2` logged out, `3` memberships. Migrators exist. Un-migrated sites must keep working.

## The decision

`urcr_is_content_access_granted()` in `modules/content-restriction/functions-urcr-core.php` is the only decision point. New channels call it. They do not reimplement role or membership tests.

Order that is already shipped, and that a cleanup must not silently flip:

1. Global switch `user_registration_content_restriction_enable` off means **allow**.
2. A target that is not a post means **allow**.
3. A super admin, or a user who can `edit_post` that post, is allowed.
4. An excluded page is allowed.
5. A per-post override uses the per-post basic settings instead of the global rules. A role restriction with no roles selected means **allow**.
6. Otherwise published access rules are matched. A non-evaluable rule is skipped.
7. Content drip pending (`urcr_is_content_drip_pending()`) means **deny** after the rule decision.

Changing any of those edge results changes what existing sites show. Treat that as a product change.

`urcr_is_allow_access()` condition types include `roles`, `capabilities`, `user_state`, `membership`, `email_domain`, `registration_source`, `post_count`, `profile_completeness`, `user_registered_date`, `access_period`, `ur_form_field`. New types belong in that switch and in `src/content-restriction`.

## Channels

Each of these is separate code. A fix in one does not cover the others.

| Channel | Where |
| --- | --- |
| Page render, whole site, blog page, WooCommerce visibility | `modules/content-restriction/class-urcr-frontend.php` |
| Core REST, including post collections | `modules/content-restriction/class-urcr-rest-restriction.php` (`rest_prepare_*`) |
| WooCommerce REST and Store API | The same REST class (`woocommerce_rest_prepare_*`, `/wc/store/*`, `/wc/v*/products`) |
| Feeds, search, excerpts, comment feeds, oEmbed, sitemaps | `modules/content-restriction/class-urcr-syndication-restriction.php` |
| Elementor sections | Frontend plus `class-urcr-rest-restriction.php` for saved section data |
| Oxygen and Elementor widgets | Shortcode escape cases under `tests/security/` |
| Shortcodes and the Gutenberg block | `class-urcr-shortcodes.php`, `includes/blocks/` |
| Content drip delay | `urcr_is_content_drip_pending()` and `modules/content-drip/includes/Frontend.php` |
| Form and email previews | Preview templates and email render. A preview must not reveal restricted body content to a logged-out visitor. |

Representative regressions: `rest-post-collection-restriction.php`, `rest-comment-restriction.php`, `rest-product-restriction.php`, `rest-elementor-section-restriction.php`, `restricted-excerpt.php`, `search-feed-total-restriction.php`, `posts-page-restriction.php`, `elementor-section-excerpt.php`, `wc-product-restriction.php`. The Posts page and a secondary loop are easy to miss. Do not cache an access answer across a re-entrant excerpt or across blogs without the blog id in the key.

When the restriction module's global switch is off, content is allowed. Do not "fail closed" that switch without an explicit product decision. When the switch is on, a channel that forgets to call `urcr_is_content_access_granted()` is a bypass.
