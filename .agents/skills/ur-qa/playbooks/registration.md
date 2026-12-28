# Registration, login and approval

## How it works

- `.themegrill-qa/knowledge.md` lists the login options, page options and shortcodes. `admin_approval_after_email_confirmation` is offered only by Pro, although Free contains code for it.
- Resolution order: user meta `ur_login_option`, then the form's `user_registration_form_setting_login_options`, then the global `user_registration_general_setting_login_options`. A form setting beats the global one.
- `user_registration_after_register_user_action` drives approval, confirmation and emails. It fires at submission for free signups. For a paid membership it waits until payment is confirmed, then fires once.

## Where to look

| State | User meta |
| --- | --- |
| Approval | `ur_user_status`: `1` approved, `0` pending, `-1` denied |
| Email confirmed | `ur_confirm_email`: `1` or `0` |
| Approval after confirmation | `ur_admin_approval_after_email_confirmation`: `true`, `false`, `denied` |
| Source form | `ur_form_id` |
| Paid signup still waiting | `ur_deferred_after_register_args` present |

Also check the Users list, the member screen, the captured emails and whether the new user can sign in from a clean browser session.

## What must stay true

- One submission creates exactly one user, even after a double click, a back button or a resubmit.
- A pending, denied, unconfirmed or disabled user cannot sign in, and the message says why.
- The user gets the role chosen on the form or plan, and only once they are entitled to it.
- Each email goes out once, to the right person, with every smart tag replaced.
- The password the user typed is the password that works.

## Cases people miss

- Two forms with different login options. Test the form that disagrees with the global setting.
- Every affected option in both orders: confirm then approve, approve then confirm, and deny after approve.
- An old, reused or tampered confirmation link, then a resend.
- Passwords and names with quotes, backslashes, accents and leading or trailing spaces.
- Hidden conditional fields that are also required. Values kept when moving back in a multi-step form.
- AJAX and non-AJAX submission. A server-side error must keep what the user typed.
- Captcha with the per-form type never set, not only with a type chosen.
- WooCommerce checkout registration, classic and block, when that add-on is affected.
- Keyboard only, a phone-width screen and RTL.

## Broke before

- Passwords containing quotes or backslashes could not log in after registration (`80a72693a`).
- Saving a form failed, and captcha was skipped, when the per-form captcha type was unset (`cfe98f7e6`).
- Login and Lost Password needed a page reload before required-field validation worked again (`e139c16ba`).
- Signup emails were missing when a webhook completed a pending 3D Secure order (`5ee2f4910`).
