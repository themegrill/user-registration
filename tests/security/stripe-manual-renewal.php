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
	return $GLOBALS['renewal_behaviour'] ?? 'automatic';
}

$stripe_service = 'modules/membership/includes/Admin/Services/Stripe/StripeService.php';
$methods        = '';
foreach ( array( 'manual_subscription_end', 'should_apply_stripe_period_end', 'manual_access_outlasts_stripe', 'renewal_is_manual' ) as $method ) {
	$methods .= security_function( $stripe_service, $method );
}
eval(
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
