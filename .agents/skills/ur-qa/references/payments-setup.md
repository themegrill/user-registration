# Payment tests on the QA site

## Once per computer

1. **PayPal sandbox app and buyer.** Ask the user to save both in `.ur-qa/keys.json` in their home folder. Every QA site then gets them during setup. Never ask for them in chat, open the file, print it or copy it into a repository.

   ```json
   {"paypal":{"client_id":"","client_secret":"","email":"","password":""}}
   ```
2. **Tunnel program.** After the user agrees, install `cloudflared` from [Cloudflare's own releases](https://github.com/cloudflare/cloudflared/releases), or with `brew install cloudflared`. On Windows, save it as `.ur-qa/cloudflared.exe` in the home folder.

If one of these is missing, ask for that one thing and test everything that does not need it.

## Every payment run

Run from the Free repository root. The browser steps need its `node_modules`.

```sh
QA=.agents/skills/ur-qa/tools
node $QA/site.mjs install qa user-registration BUILD_DIR
node $QA/site.mjs wp qa plugin activate user-registration
node $QA/site.mjs tunnel qa    # leave running in the background, wait for the address
node $QA/site.mjs setup qa     # prints the plan IDs and registers the webhook
UR_QA_EVIDENCE=RUN_FOLDER node $QA/journey.mjs signup qa NEWNAME PLAN_ID
node $QA/site.mjs close qa     # at the end: cancels sandbox subscriptions, removes the webhook, stops the tunnel
```

- Run `setup` after every tunnel start, because the address changes and PayPal must learn the new one. It is safe to run again.
- `journey.mjs` does `signup`, `renew`, `cancel` or `access`. It prints what the browser showed, whether the member can sign in and see protected content, and the stored subscriptions and orders. Judge the result yourself. It does not decide pass or fail.
- `site.mjs wp qa eval-file "$PWD/$QA/qa-member.php" NAME due` makes a subscription due in two days, for a renewal test.
- Set the option under test first, for example `site.mjs wp qa option update user_registration_renewal_behaviour manual`.
- Different members can run side by side on one build. Never switch the build while a journey is running.
- `failed` means the script stopped, not that the plugin failed. Open the screenshot. If PayPal changed its page, fix `journey.mjs`.
- A return from PayPal is not proof of payment. For a case about money, check the payment in the PayPal sandbox too.
- While the tunnel is open, anyone with the address can reach the site. Run `close` as soon as the payment cases are done.

For Pro, install it as `user-registration-pro` and switch the active plugin. Stripe, Mollie and Authorize.Net have no journey script yet. The first time a run needs one, add that gateway to `journey.mjs` instead of writing a separate script, then keep it as [learning](learning.md) describes.
