# Contracts and ecosystem

Free, Pro, and the add-ons are three pieces. This checkout is only free.

- **Pro** is a standalone plugin, not an add-on. Activating it deactivates free. `UR_PRO_ACTIVE` is `false` in free and `true` in Pro. Pro contains a synced copy of free plus Pro-only code.
- **Sync** is one-way, from this repo's `develop` into Pro, using `.github/sync-file-list.yml`. A change under `includes/`, `modules/`, `src/`, `templates/`, or `assets/` ships to Pro. `.gitignore` and `.gitattributes` are on that list too. `tests/security/bootstrap.php` is not synced; Pro keeps its own. Selected `tests/security/abilities-*.php` files are synced one by one.
- **Add-ons** are separate plugins (`themegrill/user-registration-<name>`). Most refuse to run unless Pro is active. They are not in this checkout. If you cannot search them, say that in the report and list the hooks and helpers you changed.

`ur_membership_subscription_event_triggered` is fired here and listened to in Pro. The events table is created and read here. The writer is Pro. A symbol with no free caller is not dead code.

## Public surface

| Surface | Convention | How to enumerate |
| --- | --- | --- |
| Hooks | `user_registration_*`, `ur_membership_*`, `urcr_*`, `urm_*`, `ur_pro_*` | Search `apply_filters` and `do_action`, including concatenation |
| Functions and classes | `ur_*`, `UR_*`, `WPEverest\URMembership\` | Search the name |
| AJAX | `user_registration_<event>` from `includes/class-ur-ajax.php`; `user_registration_membership_<event>` from `modules/membership/includes/AJAX.php` | Search `wp_ajax_` |
| REST | `user-registration/v1` under `includes/RestApi/`, `includes/Analytics/Controllers/V1/`, `modules/content-restriction/includes/RestApi/`; unversioned `user-registration/stripe-webhook` and `user-registration/paypal-webhook` | Search `register_rest_route` |
| Shortcodes | `includes/shortcodes/`, membership `ShortCodes.php`, `urcr_restrict` | Search `add_shortcode` |
| Templates | `templates/**` via `ur_get_template()` in `includes/functions-ur-template.php` | File names and `$args` keys |
| Stored data | Options `user_registration_*`, `urm_*`, `urcr_*`; CPTs `user_registration`, `ur_membership`, `urcr_access_rule`; the `ur_membership_*` tables | `TableList.php` and `get_option` / `update_option` |
| Abilities | `includes/class-ur-abilities*.php`, `includes/README-abilities.md` | `wp_register_ability` and `UR_Abilities_Guard` |

## Dynamic names

Some hooks are built at runtime. A literal search finds no caller and the hook is still public.

- `do_action( 'ur_user_' . $action_label, ... )` in `includes/admin/class-ur-admin-user-manager.php` fires `ur_user_approved` and the sibling status hooks.
- Settings hooks `user_registration_settings_<page>`, `user_registration_get_settings_<page>`, `user_registration_get_sections_<page>`, and `user_registration_settings_save_<page>` are dynamic.
- Add-ons register fields through `user_registration_registered_form_fields`, `user_registration_field_keys`, and `user_registration_one_time_draggable_form_fields`.

Search the prefix and the concatenation before calling a hook unused.

## Change rules

- New parameters go last. New array keys do not replace old ones. Add a hook rather than changing the meaning of one.
- Do not rename an option, meta key, or AJAX action without a migration and a read fallback.
- Deprecate with `ur_deprecated_function()`, `ur_deprecated_hook()`, `ur_deprecated_argument()`, and `ur_do_deprecated_action()` in `includes/functions-ur-deprecated.php`. Do not delete.
- Template file names and the `$args` keys they receive stay stable. Themes override these files.
- Do not widen who may call a route or an AJAX action. Flipping a membership AJAX flag from `false` to `true` makes it public.
- `user_registration_after_register_user_action` is delayed for paid membership until payment succeeds (`ur_deferred_after_register_args`). Add-ons rely on that once-only timing.

## Migrations

`includes/class-ur-install.php` holds `UR_Install::$db_updates` (callbacks in `includes/functions-ur-update.php`) and a separate option-migration list keyed by `user_registration_migration_version`. Pro-active sites use a different list. A migration must be idempotent, must not destroy data, and must not silently reinterpret stored values. Register it in the list. Do not gate it with an ad hoc `if` on a front-end request.

Membership tables are `CREATE TABLE IF NOT EXISTS`, so altering them always needs an explicit migration. Install flags such as `urm_is_new_installation`, `urm_is_legacy_paypal_user`, `urm_is_legacy_payment_fields_user`, and `urm_is_legacy_ecommerce_addons_user` keep old behavior alive. Read the flag. Do not delete the legacy path because a fresh install does not hit it.

`uninstall.php` deletes plugin data only when `user_registration_general_setting_uninstall_option` is set or `UR_REMOVE_ALL_DATA` is defined. Widening that delete is data-loss.

In the PR, list each changed contract, whether the change is additive, the migration or deprecation shim, and that Pro and add-on consumers were not verified from this repo when that is true.
