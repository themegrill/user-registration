<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a Subscriber cannot upgrade to a higher paid plan without paying by chaining
 * an empty-gateway payment-method check, a premature subscription write, and a reactivation that
 * trusts an older completed order for a different plan.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.Files.OneObjectStructurePerFile.MultipleFound

require __DIR__ . '/bootstrap.php';

function urm_get_all_active_payment_gateways( $membership_type = 'paid' ) {
	return $GLOBALS['active_gateways'] ?? array();
}

function ur_check_module_activation( $module ) {
	return ! empty( $GLOBALS['modules'][ $module ] );
}

eval(
	'class PaymentMethodRunner { public '
	. security_function( 'modules/membership/includes/Admin/Services/MembershipService.php', 'is_valid_payment_method_for_membership' )
	. ' private function is_full_discount_free_order() { return ! empty( $GLOBALS["full_discount"] ); } }'
);

$runner = new PaymentMethodRunner();

// Defect 1: empty plan + empty site gateways must deny any payment method on a paid plan.
$GLOBALS['active_gateways'] = array();
$paid_meta                   = array(
	'type'             => 'paid',
	'payment_gateways' => array(),
);
security_assert( false === $runner->is_valid_payment_method_for_membership( $paid_meta, 'fabricated', array() ), 'An empty gateway list denies a fabricated payment method' );
security_assert( false === $runner->is_valid_payment_method_for_membership( $paid_meta, 'stripe', array() ), 'An empty gateway list denies a real gateway key too' );
security_assert( false === $runner->is_valid_payment_method_for_membership( $paid_meta, '', array() ), 'An empty gateway list denies an empty payment method' );

// A configured plan still accepts only its enabled gateways.
$GLOBALS['active_gateways'] = array();
$stripe_plan                 = array(
	'type'             => 'paid',
	'payment_gateways' => array(
		'stripe' => array( 'status' => 'on' ),
		'paypal' => array( 'status' => 'off' ),
	),
);
security_assert( true === $runner->is_valid_payment_method_for_membership( $stripe_plan, 'stripe', array() ), 'An enabled plan gateway remains valid' );
security_assert( false === $runner->is_valid_payment_method_for_membership( $stripe_plan, 'paypal', array() ), 'A disabled plan gateway is rejected' );
security_assert( false === $runner->is_valid_payment_method_for_membership( $stripe_plan, 'fabricated', array() ), 'A fabricated method is rejected when gateways are configured' );

// Site-wide gateways still count when the plan list is empty.
$GLOBALS['active_gateways'] = array( 'bank' => 'Bank' );
security_assert( true === $runner->is_valid_payment_method_for_membership( $paid_meta, 'bank', array() ), 'A site-wide active gateway is accepted' );
security_assert( false === $runner->is_valid_payment_method_for_membership( $paid_meta, 'stripe', array() ), 'A gateway not active site-wide is rejected' );

// Free method on a paid plan still requires a verified 100% coupon.
$GLOBALS['active_gateways'] = array( 'stripe' => 'Stripe' );
$GLOBALS['full_discount']   = false;
security_assert( false === $runner->is_valid_payment_method_for_membership( $paid_meta, 'free', array( 'coupon' => 'FULL' ) ), 'free without a full discount is rejected' );
$GLOBALS['full_discount'] = true;
security_assert( true === $runner->is_valid_payment_method_for_membership( $paid_meta, 'free', array( 'coupon' => 'FULL' ) ), 'free with a full discount remains valid' );

// Free plans only accept an empty or free method.
security_assert( true === $runner->is_valid_payment_method_for_membership( array( 'type' => 'free' ), '', array() ), 'A free plan accepts an empty method' );
security_assert( false === $runner->is_valid_payment_method_for_membership( array( 'type' => 'free' ), 'stripe', array() ), 'A free plan rejects a forged gateway' );

// Defect 2: build_response must not promote the subscription row for an unknown payment method.
$build_response = security_function( 'modules/membership/includes/Admin/Services/PaymentService.php', 'build_response' );
security_assert( false !== strpos( $build_response, "'free' === \$this->payment_method" ) || false !== strpos( $build_response, 'in_array( $this->payment_method' ), 'Unknown payment methods must not fall through to an immediate subscription update' );
security_assert( false === (bool) preg_match( '/\} else \{\s*\$subscription_repository->update\(/s', $build_response ), 'The upgrade else-branch must not update the subscription for every non-gateway method' );

// Defect 3: reactivation must require the order's item_id to match the subscription plan.
$reactivate = security_function( 'modules/membership/includes/AJAX.php', 'reactivate_membership' );
security_assert( false !== strpos( $reactivate, 'item_id' ), 'reactivate_membership checks the order against the subscription membership' );
security_assert(
	false !== strpos( $reactivate, 'get_latest_completed_order_by_subscription_and_item' )
	|| false !== strpos( $reactivate, 'get_order_by_subscription_and_item' )
	|| ( false !== strpos( $reactivate, "['item_id']" ) && false !== strpos( $reactivate, '$membership_id' ) ),
	'reactivate_membership refuses an order belonging to a different membership plan'
);

$repo_reactivate = security_function( 'modules/membership/includes/Admin/Repositories/SubscriptionRepository.php', 'reactivate_subscription_by_id' );
security_assert(
	false !== strpos( $repo_reactivate, 'item_id' ),
	'reactivate_subscription_by_id scopes payment proof to the subscription membership'
);

// Failed upgrades that delete the order must restore the previous subscription row and pending role.
$upgrade_lock = security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'upgrade_membership_under_lock' );
security_assert( false !== strpos( $upgrade_lock, 'urm_previous_subscription_data' ), 'A failed upgrade response restores from urm_previous_subscription_data' );
security_assert( false !== strpos( $upgrade_lock, "delete_user_meta( \$user->ID, 'urm_pending_role' )" ), 'A failed upgrade response clears urm_pending_role' );
