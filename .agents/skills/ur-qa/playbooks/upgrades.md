# Upgrades, modules and editions

## How it works

- An update runs `UR_Install::install()` on the next page load when `user_registration_version` is lower than the plugin version. A page must be loaded after updating before you check anything.
- Migrations live in `includes/class-ur-install.php`. Free and Pro run different option lists, so test both when one changes. A failed option migration is only written to the debug log and the version still moves on: **check the migrated data, never the version number.**
- Membership tables use `CREATE TABLE IF NOT EXISTS`. A new column never appears on an old site without a migration, so a fresh install can pass while every existing customer breaks.
- Flags such as `urm_is_new_installation`, `urm_is_legacy_paypal_user` and `urm_is_legacy_payment_fields_user` keep old sites on old behavior. A new install never exercises those paths.

## The upgrade test

1. Install the previous released ZIP. Not a branch with the version number changed.
2. Seed it through the UI: two forms with different settings, a filled profile, active, expired and canceled members, a payment, an access rule and changed email text.
3. Record settings, user meta and row counts.
4. Install the candidate ZIP over it and load one admin page and one public page.
5. Compare with step 3, then walk through the main journeys as the users who already existed.
6. Load pages again. Migrations must not run twice.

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
