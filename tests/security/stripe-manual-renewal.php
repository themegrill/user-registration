<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this fixture.
/**
 * Regression: a Renew Manually Stripe renewal is one charge, and days already paid for stay on the local expiry.
 *
 * A cancel date past the period Stripe just opened makes Stripe bill that gap later. Syncing Stripe's
 * period end back onto the membership would drop the days the renewal kept.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, WordPress.Files.FileName.InvalidClassFileName, Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

require __DIR__ . '/bootstrap.php';

function urm_get_renewal_behaviour( $member_id, $subscription_id = 0 ) {
	return $GLOBALS['saved_behaviour'][ $subscription_id ] ?? $GLOBALS['renewal_behaviour'] ?? 'automatic';
}

$stripe_service = 'modules/membership/includes/Admin/Services/Stripe/StripeService.php';
$methods        = '';
foreach ( array( 'manual_subscription_end', 'should_apply_stripe_period_end', 'manual_access_outlasts_stripe', 'renewal_is_manual' ) as $method ) {
	$methods .= security_function( $stripe_service, $method );
}
eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged
	'class StripeManualRenewalHarness {
		public $members_subscription_repository;
		' . $methods . '
		public function check() {
			$renewal_end = $this->manual_subscription_end( true, "1", "year" );
			security_assert( array( "cancel_at_period_end" => true ) === $renewal_end, "A manual renewal cancels at the end of the period just opened, with no later cancel date" );

			$first_end = $this->manual_subscription_end( false, "1", "year" );
			$cancel_at = $first_end["cancel_at"] ?? 0;
			security_assert( ! isset( $first_end["cancel_at_period_end"] ), "A first manual purchase does not use cancel at period end" );
			security_assert( $cancel_at > strtotime( "+360 days" ) && $cancel_at < strtotime( "+370 days" ), "A first manual purchase still ends one period after checkout" );

			$local = array(
				"ID"          => 7,
				"user_id"     => 76,
				"expiry_date" => "2027-01-09 00:00:00",
			);
			$GLOBALS["renewal_behaviour"] = "manual";
			security_assert( false === $this->should_apply_stripe_period_end( $local, "2026-12-10 00:00:00" ), "A manual renewal does not pull a later local expiry back to the Stripe period end" );
			security_assert( true === $this->should_apply_stripe_period_end( $local, "2027-01-09 00:00:00" ), "A Stripe period end that matches the local expiry is still applied" );
			security_assert( true === $this->should_apply_stripe_period_end( array( "ID" => 7, "user_id" => 76 ), "2026-12-10 00:00:00" ), "A row with no expiry still takes the Stripe period end" );

			$GLOBALS["renewal_behaviour"] = "automatic";
			security_assert( true === $this->should_apply_stripe_period_end( $local, "2026-12-10 00:00:00" ), "An automatic subscription follows Stripe even when the local expiry is later" );

			$future = array( "ID" => 7, "user_id" => 76, "expiry_date" => gmdate( "Y-m-d H:i:s", strtotime( "+30 days" ) ) );
			$past   = array( "ID" => 7, "user_id" => 76, "expiry_date" => gmdate( "Y-m-d H:i:s", strtotime( "-1 day" ) ) );
			$GLOBALS["renewal_behaviour"] = "manual";
			security_assert( true === $this->manual_access_outlasts_stripe( $future ), "A canceled Stripe subscription does not end a manual membership that still has days left" );
			security_assert( false === $this->manual_access_outlasts_stripe( $past ), "A manual membership whose expiry has passed can follow Stripe into canceled" );
			$GLOBALS["renewal_behaviour"] = "automatic";
			security_assert( false === $this->manual_access_outlasts_stripe( $future ), "An automatic membership follows Stripe when the subscription is canceled" );

			// A lookup row has the plan ID in "ID" and the subscription row, where the setting is saved, in "sub_id".
			$lookup                     = array( "ID" => 30, "sub_id" => 7 ) + $future;
			$GLOBALS["saved_behaviour"] = array( 7 => "manual" );
			security_assert( false === $this->should_apply_stripe_period_end( $lookup, gmdate( "Y-m-d H:i:s", strtotime( "+1 day" ) ) ), "A sync keeps paid days after the site setting changes to automatic" );
			security_assert( true === $this->manual_access_outlasts_stripe( $lookup ), "A canceled Stripe subscription keeps a manual membership after the site setting changes" );
			unset( $GLOBALS["saved_behaviour"] );

			$this->members_subscription_repository = new class() {
				public function get_membership_by_subscription_id( $id, $secondary = false ) {
					return array( "user_id" => 76, "sub_id" => 7 );
				}
			};
			$GLOBALS["renewal_behaviour"] = "manual";
			security_assert( true === $this->renewal_is_manual( "sub_manual" ), "Reactivate must not clear the period-end cancel on a manual renewal" );
			$GLOBALS["renewal_behaviour"] = "automatic";
			security_assert( false === $this->renewal_is_manual( "sub_auto" ), "Reactivate still clears the period-end cancel on an automatic subscription" );
			$this->members_subscription_repository = null;
			security_assert( false === $this->renewal_is_manual( "sub_auto" ), "A subscription with no local row is not treated as a manual renewal" );
		}
	}'
);

( new StripeManualRenewalHarness() )->check();

define( 'ARRAY_A', 'ARRAY_A' );
function wp_json_encode( $value ) {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Stand-in for the WordPress function.
}
function wp_get_current_user() {
	return (object) array(
		'ID'    => 0,
		'roles' => array(),
	);
}
function get_post( $id, $output = null ) {
	return array(
		'ID'         => $id,
		'post_title' => 'Plan',
	);
}
function get_post_meta( $id, $key, $single = false ) {
	return wp_json_encode(
		array(
			'type'         => 'subscription',
			'amount'       => '420',
			'trial_status' => 'on',
		)
	);
}
function ur_check_module_activation( $module ) {
	return false;
}

eval( security_function( 'modules/functions-ur-modules.php', 'urm_apply_renewal_trial_rule' ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged
	'class OrderServiceHarness {
		' . security_function( 'modules/membership/includes/Admin/Services/OrderService.php', 'prepare_orders_data' ) . '
		public function total( $method, $is_renewal ) {
			$data = array( "membership_data" => array( "membership" => 5, "payment_method" => $method ) );
			return $this->prepare_orders_data( $data, 76, array( "ID" => 7 ), null, $is_renewal )["orders_data"]["total_amount"];
		}
		public function trial( $method, $is_renewal ) {
			$data = array( "membership_data" => array( "membership" => 5, "payment_method" => $method ) );
			return $this->prepare_orders_data( $data, 76, array( "ID" => 7 ), null, $is_renewal )["orders_data"]["trial_status"];
		}
		public function check() {
			$GLOBALS["renewal_behaviour"] = "manual";
			security_assert( "off" === $this->trial( "stripe", true ), "A manual Stripe renewal of a trial plan is not recorded as a trial" );
			security_assert( "on" === $this->trial( "stripe", false ), "A first purchase of a trial plan is still recorded as a trial" );
			security_assert( "420.00" === $this->total( "stripe", true ), "A manual Stripe renewal of a trial plan is recorded at full price, as Stripe charges it" );
			security_assert( "0.00" === $this->total( "stripe", false ), "A first purchase of a trial plan is still recorded at 0" );
			security_assert( "0.00" === $this->total( "paypal", true ), "A PayPal renewal keeps its trial and stays at 0" );
			$GLOBALS["renewal_behaviour"] = "automatic";
			security_assert( "0.00" === $this->total( "stripe", true ), "An automatic Stripe renewal keeps its trial and stays at 0" );
		}
	}'
);

( new OrderServiceHarness() )->check();
