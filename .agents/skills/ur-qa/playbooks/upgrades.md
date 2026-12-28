# Upgrades, modules and editions

## How it works

- An update runs `UR_Install::install()` on the next page load when `user_registration_version` is lower than the plugin version. A page must be loaded after updating before you check anything.
- Migrations live in `includes/class-ur-install.php`. Free and Pro run different option lists, so test both when one changes. A failed option migration is only written to the debug log and the version still moves on: **check the migrated data, never the version number.**
- Membership tables use `CREATE TABLE IF NOT EXISTS`. A new column never appears on an old site without a migration, so a fresh install can pass while every existing customer breaks.
- Flags such as `urm_is_new_installation`, `urm_is_legacy_paypal_user` and `urm_is_legacy_payment_fields_user` keep old sites on old behavior. A new install never exercises those paths.

## The upgrade test

1. Install the previous released ZIP. Not a branch with the version number changed.
2. **Design and seed a realistic pre-upgrade customer world tailored to this change** — never rely on a generic static fixture alone, because every PR or release threatens different stored data. Always cover the core archetypes (two forms with conflicting global vs per-form login/captcha settings, a filled custom profile, a user linked to a deleted form, active, trial, canceled-still-in-paid-period, expired-with-prior-paid-order and pending members, a modern access rule, a legacy `urcr_meta_override_global_settings` per-post override, and customized email text), **plus** the exact options, legacy flags (`urm_is_legacy_*`), gateways, and add-on records (`woocommerce`, `conditional-logic`, `multi-part`, `customize-my-account`, `stripe`, etc.) that this change touches.
3. Snapshot the pre-upgrade state relevant to the change (DB rows/schemas, options, user/post meta, cron schedule, and access decisions).
4. Install the candidate ZIP over it and load one admin page and one public page so `UR_Install::install()` runs naturally.
5. Diff against step 3, check `debug.log` for new warnings/errors, and **exercise day-2 lifecycle actions as the pre-existing seeded users** — login, edit profile without wiping old fields, restricted access, renewal/expiry/backfill crons, upgrade/cancel plan, and submit pre-existing forms with add-ons active — not only newly created records.
6. Reload pages and re-run affected cron jobs twice to prove migrations and jobs are idempotent.

## What must stay true

- Saved settings, forms, members, orders and access are unchanged unless the release notes say otherwise.
- A new option's default keeps old sites behaving as they did.
- Deactivating and reactivating loses nothing. Uninstall removes data only when the uninstall option is on.
- Scheduled jobs exist once each: `wp cron event list`.

## Settings screens

- Save while a field is hidden, disabled or replaced by a notice. Other settings on the screen keep their values.
- Delete the page, plan or form that a setting points to, then reload and save.
- Find the setting through settings search, and open the result.
- Check every other screen that uses the changed settings method.
- Turn the related module off and on again.

## Editions

- Pro deactivates Free. Confirm which one is active before trusting a result.
- For a shared Free change, test the Free build and also Pro with that change applied. See [discovery and impact](../references/discovery-and-impact.md#free-to-pro).
- Test each affected module and add-on on, off, and off after having been used.
- Test an add-on at its current release against the new core, not only at its newest commit.
- Run at the PHP floor (7.4) and at the newest PHP, with `WP_DEBUG_LOG` on. A new warning or notice is a finding.
- Test next to other ThemeGrill plugins when shared code changes.

## Broke before

- The Plugins page crashed on PHP 8 when Everest Forms was also active (`c76998d97`).
