# Membership and payments

Read `modules/membership/` before changing this. Membership runs only when `ur_check_module_activation( 'membership' )` is true. Test the module-off path.

## Data model

- Plans are posts of type `ur_membership`. Configuration is JSON in `post_content` (`type` `free|paid|subscription`, amount, gateway status). Groups are `ur_membership_groups`. Teams are `ur_membership_team` posts and exist only when the `team` module is on.
- Tables are created in `modules/membership/includes/Admin/Database/Database.php` with `CREATE TABLE IF NOT EXISTS` through `$wpdb->query()`, not `dbDelta`. That statement never alters an existing table. A new column or ENUM value needs a migration in `includes/class-ur-install.php`. Names come from `TableList.php`.
- Subscription `status` ENUM: `active`, `canceled`, `expired`, `trial`, `pending`. Order `status` ENUM: `pending`, `failed`, `completed`, `refunded`. Order `order_type` ENUM: `free`, `paid`, `subscription`. The admin-create path in `SubscriptionService` writes `one-time` for a non-recurring order. That string is not in the ENUM. Do not add another order type without a migration, and do not treat `one-time` as a stored status unless you have verified the row.
- Usermeta used by the flows includes `urm_membership_process` (`upgrade`, `renew`, `multiple`), `urm_pending_role`, `urm_next_subscription_data`, `urm_previous_subscription_data`, `urm_stripe_dispute`, `urm_paypal_dispute`, gateway ids, and reminder markers. Read `urm_get_membership_process()` rather than inventing a new bag.
- Other slugs checked with `ur_check_module_activation()` include `coupon`, `payments`, `stripe`, `team`, `taxes`, `content-drip`, `multiple-registration`. Test the off case.

## State machine

`MembershipService::create_membership_order_and_subscription()` writes the subscription and order inside a transaction. A paid plan does not grant its role at registration. The role is stored in `urm_pending_role` and applied by `MembersService::maybe_grant_pending_role()` only when that subscription is `active` or `trial`. `ur_membership_get_safe_role()` in `includes/Functions/CoreFunctions.php` downgrades a privileged role unless the plan author can `promote_users`. Never assign a membership role from request data.

`MembershipService::is_valid_payment_method_for_membership()` is shared by registration, extra purchase, and upgrade. A `free` method on a paid plan is valid only for a 100% coupon on a one-time plan. An empty gateway list (plan + site-wide) fails closed. Use it instead of a local check. `PaymentService::build_response()` must not rewrite the subscription row for an unknown payment method; reactivation must require the order's `item_id` to match the subscription plan (`tests/security/membership-upgrade-reactivation-bypass.php`).

Upgrades, renewals, and extra purchases go through `SubscriptionService` and `UpgradeMembershipService`. The upgrade target comes from the member's current plan on the server, not from a posted `membership_id` (`tests/security/membership-upgrade-path.php`).

## Stripe

`modules/membership/includes/Admin/Services/Stripe/StripeService.php`. Secret keys stay server-side.

`confirm_payment` in `modules/membership/includes/AJAX.php` is public. Keep this order: nonce `urm_confirm_payment`; a pending order or a matching `urm_membership_process` entry; for logged-out callers `verify_pending_member_session()`; then the server retrieves the PaymentIntent. Do not trust client `payment_status` or `paymentIntent.id`. Require livemode to match the configured mode, status `succeeded`, the order to belong to the member, and the transaction id not to complete a different order (the 5.2.8 replay). Amount checks must use the server order, including missed-payment backfill (`tests/security/stripe-intent-amount.php`).

Webhooks: `PaymentGatewaysWebhookActions.php`, route `user-registration/stripe-webhook`. The permission callback verifies the signature before the handler runs. Hourly backfill polls Stripe for events the webhook missed (`Crons.php` to `SubscriptionService`). Backfill has no user and no nonce. A failed window must be searched again. Do not advance the sync cursor when the window failed.

Failed renewal, abandoned upgrade, 3DS pending, deferred coupon, and old-subscription cancel each have a case under `tests/security/stripe-*.php`. Read the case before changing that path.

## PayPal

Two generations both stay working:

- Legacy IPN: `?ur-membership-listener=IPN`, handled in `PaymentGatewaysWebhookActions::handle_membership_paypal_ipn()` (`modules/membership/includes/Admin/Services/PaymentGatewaysWebhookActions.php`) and verified by posting the body back to PayPal via `PaypalService.php`. Public GET return is `PaymentGatewaysWebhookActions::handle_paypal_redirect_response()`.
- REST: `NewPaypalService.php` and `user-registration/paypal-webhook`.

`UR_Install` sets `urm_is_legacy_paypal_user` when old global PayPal settings exist. A signup IPN must not overwrite an order that is no longer pending. A duplicate cancel IPN is a quiet retry. Cases: `paypal-ipn-cancel.php`, `paypal-ipn-upgrade.php`, `paypal-webhook-upgrade.php`.

## Cron

Schedules live in `includes/class-ur-cron.php`. The work runs in `modules/membership/includes/Crons.php` with no user present: daily renewal, expiring, ended, expiration, delayed subscription, and payment retry; hourly missed-payment backfill. Renewal bugs are usually in `SubscriptionService` or the gateway service, not in the checkout form. Overlapping backfill is guarded by the `urm_backfill_running` transient.

## Refunds, disputes, frozen fields

- Only a full refund cancels the subscription. A chargeback or lost dispute revokes access. An inquiry does not.
- Hold expiry while Stripe is still retrying a failed renewal. Do not mark the member expired on the first `invoice.payment_failed`.
- `ur_legacy_payment_fields_enabled()` in `includes/functions-ur-core.php` is per form. Forms that already have `single_item`, `multiple_choice`, `subscription_plan`, `total_field`, or `quantity_field` keep charging. New forms cannot add those fields. Do not delete their handlers. Flags `urm_is_legacy_payment_fields_user` and `urm_is_legacy_ecommerce_addons_user` are set in `UR_Install` and backfilled by `ur_update_529_legacy_payment_fields_flag`. Do not recompute them from live data on each request.

## Logging and events

`PaymentGatewayLogging` records raw webhook data. Do not add keys, tokens, or card numbers.

`ur_membership_subscription_event_triggered` is fired from free. Free does not write `ur_membership_subscription_events`. The writer lives in Pro. Do not delete the hook or the table as dead code.
