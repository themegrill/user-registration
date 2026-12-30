# Payment tests on the QA site

## Once per computer

1. **PayPal sandbox app and buyer.** Ask the user, in chat, to save both in `.ur-qa/keys.json` in their home folder and to say when it is done. Every QA site then gets them during setup. Never have a key pasted in chat, open the file, print it or copy it into a repository.

   ```json
   {"paypal":{"client_id":"","client_secret":"","email":"","password":""}}
   ```
2. **Tunnel program.** After the user agrees, install `cloudflared` from [Cloudflare's own releases](https://github.com/cloudflare/cloudflared/releases), or with `brew install cloudflared`. On Windows, save it as `.ur-qa/cloudflared.exe` in the home folder.

If one of these is missing, ask for that one thing and test everything that does not need it.

## Every payment run

Run from the Free repository root. The browser steps need its `node_modules`.

```sh
QA=.agents/skills/urm-qa/tools; SITE=qa@PR-1554    # what `take` printed
node $QA/site.mjs install $SITE user-registration BUILD_DIR
node $QA/site.mjs wp $SITE plugin activate user-registration
node $QA/site.mjs tunnel $SITE    # leave running in the background, wait for the address
node $QA/site.mjs setup $SITE     # prints the plan IDs and registers the webhook
UR_QA_EVIDENCE=RUN_FOLDER node $QA/browser.mjs member $SITE NEWNAME PLAN_ID   # prepares a paid member
node $QA/site.mjs close $SITE     # at the end: cancels sandbox subscriptions, removes the webhook, stops the tunnel
```

- Run `setup` after every tunnel start, because the address changes and PayPal must learn the new one. Running it again keeps your members and most settings, unless the default form or registration page is gone, when it makes them again and resets the wizard settings. It puts the two QA plans and their members-only rule back, turns on the membership and content restriction modules, registration and PayPal test mode, and sets the thank-you page again.
- `browser.mjs member` prepares a member who paid with PayPal, for cases that start from one. It is setup, not a test. When signup or payment itself is what changed, do that signup yourself.
- Keep your own browser scripts in the external run folder (never inside the repository) and import `open`, `payWithPayPal` and `PASSWORD` from `browser.mjs` using an absolute `file://` URL (running with cwd at the Free root so `browser.mjs` resolves `@playwright/test`), so you never handle the sandbox login. Do renewals, cancellations, upgrades and everything else in the plugin yourself.
- `site.mjs wp $SITE eval-file "$PWD/$QA/qa-member.php" NAME due` makes a subscription due in two days, for a renewal test.
- Set the option under test first, for example `site.mjs wp $SITE option update user_registration_renewal_behaviour manual`.
- Different members can run side by side on one build. Never switch the build while one is being prepared.
- `stopped` means the script stopped, not that the plugin is broken. Do the same step yourself in the browser. Report a defect only if it fails there too. If PayPal changed its page, fix `browser.mjs`.
- **Legacy PayPal sites** have an email address and no REST keys. Set `user_registration_global_paypal_test_email_address` and `..._test_admin_email` to the sandbox merchant's address, which is the payee of any captured sandbox order, and empty `..._test_client_id` and `..._test_client_secret`. Do not print them. `setup` brings the keys back.
- A return from PayPal is not proof of payment. For a case about money, check the payment in the PayPal sandbox too.
- While the tunnel is open, anyone with the address can reach the site. Run `close` as soon as the payment cases are done.

For Pro, install it as `user-registration-pro` and switch the active plugin. Stripe, Mollie and Authorize.Net have no script. Test them yourself, and keep only what saves the next tester time, such as a test card or a trap, as [learning](learning.md) describes.
