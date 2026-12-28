# My Account

## How it works

- Tab slugs are options, so read them from settings instead of assuming `/edit-profile/`. Membership, payments and Masteriyo each add a tab.
- There are two profile templates in `templates/myaccount/`: `form-edit-profile.php` for users linked to a form, and `form-edit-profile-non-urm-user.php` for everyone else.
- There are two save paths: a normal post (`UR_Form_Handler::save_profile_details`) and AJAX (`UR_AJAX::update_profile_details`), chosen by `user_registration_ajax_form_submission_on_edit_profile`. A pass on one says nothing about the other.
- Changing the email keeps the old one until confirmed. The new one waits in `user_registration_pending_email`.

## Build the matrix first

Pick rows from these. Cover each affected value at least once, and combine the risky ones.

| Factor | Values |
| --- | --- |
| How the account was made | URM form, wp-admin, another plugin, social login, form since deleted |
| Save path | AJAX on, AJAX off |
| Related add-on or module | Active, inactive after having been used |
| Existing data | Every field filled, optional fields empty |
| Site | One language, or a translated My Account page. Default or renamed endpoint slugs |

## What must stay true

- Saving one field changes only that field. Record all the user's meta before and after, and compare.
- What was saved shows after reload, in wp-admin, and at the next login.
- Every link and button on every tab lands on a working page in the visitor's language.
- A member sees only their own records.
- The password changes only with the correct current password, and the old one stops working.

Where WP-CLI works, compare `wp user meta list USER_ID --format=json` from before and after. Otherwise compare every field on the profile and in wp-admin.

## Cases people miss

- Open the profile, change nothing, press save.
- Clear an optional field. Uncheck every checkbox. A checkbox with no options.
- Upload, replace and remove a file, then save without touching it.
- The bare My Account URL, and the highlighted tab.
- The page built with the shortcode, the block and a page builder.
- Empty states: no membership, no payments, a deleted plan.

## Broke before

- A checkbox without options saved the wrong value on profile update (`e45ae67df`).
- My Account links did not open the renewal and upgrade form (`e196992b6`).
- The bare My Account URL highlighted the wrong tab on new installs (`3312ec772`).
- Deleting a user whose form was gone raised PHP errors (`cbfe505ed`, `e40ec429f`).
