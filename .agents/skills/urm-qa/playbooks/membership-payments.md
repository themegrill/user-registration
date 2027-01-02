# Membership and payments

Read `.agents/skills/urm-security/references/membership-payments.md` for the data model, state machine and gateway rules. This page covers how to test them.

## Where to look

After every payment event, compare all five. A defect is often two of them disagreeing.

1. Gateway test dashboard: the charge, subscription and next billing date.
2. `{prefix}ur_membership_orders`: `status` is `pending`, `failed`, `completed` or `refunded`. Check amount and transaction ID.
3. `{prefix}ur_membership_subscriptions`: `status` is `active`, `trial`, `pending`, `canceled` or `expired`. Check `expiry_date` and `next_billing_date`.
4. The member: role, `urm_pending_role`, `urm_membership_process`, and real access to a protected page.
5. What people see: My Account, the admin member and payment screens, and the emails.

## What must stay true

- No access before payment is confirmed, and no lost access while a paid period remains.
- One payment gives one order, one subscription and one set of emails, even if the webhook and the return page both report it.
- The server decides price, tax, coupon and plan. The gateway charges exactly what the checkout showed.
- A failed or abandoned upgrade leaves the old plan working.
- A full refund cancels. A partial refund does not. A first failed renewal does not expire the member while Stripe is still retrying.

## Building the state

For PayPal, use the ready scripts in [payment tests on the QA site](../references/payments-setup.md) before writing your own.

- **[Stripe test cards](https://docs.stripe.com/testing)**, for interactive checkout: `4242 4242 4242 4242` succeeds, `4000 0000 0000 0002` is declined, `4000 0000 0000 3220` always needs 3D Secure, `4000 0000 0000 0341` can be saved but fails when charged. `4000 0025 0000 3155` needs 3D Secure on checkout, but not on later renewals once it is saved.
- **Real renewals, retries and missed webhooks:** use Stripe test clocks with webhooks reaching the site. Moving database dates proves the site's own job, not the gateway.
- **Site-side time:** on a disposable site, set the date on one test subscription and run only that job with `wp cron event run HOOK`. Only Pro schedules these jobs. Free has the code but never runs it by itself, so a job forced in Free with `wp eval "do_action( 'HOOK' );"` shows what the code does, not what a Free customer sees.

  | Hook | What it needs |
  | --- | --- |
  | `urm_daily_membership_expiration_check` | `active`, `expiry_date` older than the grace period (`urm_expiry_grace_hours`, 12 hours by default), and a latest order of type `subscription`. If Stripe still reports it `active`, `trialing` or `past_due`, the member is kept on purpose, so end it at Stripe first. |
  | `urm_daily_membership_renewal_check`, `urm_daily_membership_expiring_soon_check` | `next_billing_date` inside the reminder window, and that email switched on |
  | `urm_daily_membership_ended_check` | A recently `expired` subscription, and that email switched on |
  | `urm_run_delayed_subscription` | A plan change that is now due |
  | `urm_daily_payment_retry_check` | `user_registration_payment_retry_enabled` on (off by default) and a recently updated `expired` subscription |
  | `urm_missed_payment_events_check` | An event the site missed |

  Run each job twice. The second run must not repeat an email or a change.

## Cases people miss

- Free, one-time, recurring, trial, and a 100% coupon on both a one-time and a recurring plan.
- Close the tab at the gateway. Decline, then retry with a good card. Finish 3D Secure late.
- A paid signup combined with admin approval or email confirmation.
- Upgrade, downgrade, renew, cancel now, cancel at expiry, reactivate. When the change alters what is created at the gateway, give each of these its own case on such a member. Try cancel even if signup left them stuck, because a person who paid must be able to get out. Then do a second change before the first takes effect.
- Two plans giving the same role: cancel one and check the role stays.
- Zero-decimal currency (JPY), comma decimals, tax included and excluded, a price edited after someone subscribed.
- Admin creates, edits and deletes a member or a subscription. Check the gateway too.
- Leftovers. Start a renewal or an upgrade and abandon it, then delete the subscription, or let it expire, and buy the same plan again. Approve the new order: one payment gives one period.
- Members saved by the released version. Create the half-finished renewal, upgrade or payment there, update to this build, then finish it.
- Each affected gateway separately, including bank transfer approval and legacy PayPal sites.
- Membership module off, and an old form that still has legacy payment fields.

## Broke before

- A Stripe plan change applied before its payment succeeded (`373557d68`).
- Members expired while Stripe was still collecting a failed renewal (`7e45fe41e`).
- Auto-login after signup invalidated the payment nonce for a plan change (`fefe9b552`).
- Coupon use was not counted on upgrade checkout (`c79976736`).
- Reminder emails were lost when cron missed a day (`ef7091aec`).
- Deleting a subscription in admin left it running at the gateway (`a3b2e77d5`).
- Payment History showed duplicate rows (`9b1884343`).
