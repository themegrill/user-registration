<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Regression: a deferred Stripe plan change must still expose the coupon when creating the Stripe
 * subscription. After #1619, urms.coupon stays empty until payment; the pending order holds
 * urm_coupon_usage_claim (and sometimes coupon_data). get_order_detail() must prefer those so
 * create_subscription() reaches the 100% schedule branch and the stripe_coupon_id discount.
 *
 * Refs themegrill/user-registration-pro#2157 / #2117.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.Files.OneObjectStructurePerFile.MultipleFound

namespace {
	require __DIR__ . '/bootstrap.php';

	$GLOBALS['order_meta'] = array();

	eval(
		'namespace WPEverest\URMembership\Admin\Repositories;'
		. 'class OrdersCouponRunner { '
		. 'public function get_order_meta_by_order_id_and_meta_key( $order_id, $key ) { return $GLOBALS["order_meta"][ $order_id ][ $key ] ?? array(); } public '
		. security_function( 'modules/membership/includes/Admin/Repositories/OrdersRepository.php', 'resolve_order_coupon' )
		. ' }'
	);

	$runner = new \WPEverest\URMembership\Admin\Repositories\OrdersCouponRunner();

	// 1. Deferred upgrade: subscription coupon empty, claim on the pending order → claim wins.
	$GLOBALS['order_meta'][55] = array(
		'urm_coupon_usage_claim' => array( 'meta_value' => 'QA100' ),
	);
	security_assert( 'QA100' === $runner->resolve_order_coupon( 55, '' ), 'Claim on a deferred-upgrade order supplies the coupon when urms.coupon is still empty' );

	// 2. Partial coupon via claim, same deferred shape.
	$GLOBALS['order_meta'][56] = array(
		'urm_coupon_usage_claim' => array( 'meta_value' => 'QA50' ),
	);
	security_assert( 'QA50' === $runner->resolve_order_coupon( 56, '' ), 'Partial-coupon claim is returned for a deferred upgrade order' );

	// 3. Signup / legacy: coupon_data meta when claim was already settled.
	$GLOBALS['order_meta'][57] = array(
		'coupon_data' => array(
			'meta_value' => json_encode(
				array(
					'coupon_code'          => 'SAVE25',
					'coupon_discount_type' => 'percent',
					'coupon_discount'      => 25,
				)
			),
		),
	);
	security_assert( 'SAVE25' === $runner->resolve_order_coupon( 57, '' ), 'coupon_data meta supplies the coupon when the claim marker is gone' );

	// 4. Claim beats both coupon_data and the subscription column (order is source of truth for the charge).
	$GLOBALS['order_meta'][58] = array(
		'urm_coupon_usage_claim' => array( 'meta_value' => 'CLAIMED' ),
		'coupon_data'            => array(
			'meta_value' => json_encode( array( 'coupon_code' => 'OTHER' ) ),
		),
	);
	security_assert( 'CLAIMED' === $runner->resolve_order_coupon( 58, 'ROW' ), 'Claim takes precedence over coupon_data and urms.coupon' );

	// 5. No order-scoped coupon → fall back to the subscription column (pre-deferral / after apply).
	$GLOBALS['order_meta'][59] = array();
	security_assert( 'LEGACY' === $runner->resolve_order_coupon( 59, 'LEGACY' ), 'urms.coupon is used when the order has no claim or coupon_data' );

	// 6. Nothing anywhere → empty string (create_subscription must not invent a discount).
	security_assert( '' === $runner->resolve_order_coupon( 59, '' ), 'Empty when neither order meta nor subscription has a coupon' );

	// 7. Wiring: get_order_detail must call resolve_order_coupon; create_subscription still gates on order_detail coupon.
	$get_order_detail = security_function( 'modules/membership/includes/Admin/Repositories/OrdersRepository.php', 'get_order_detail' );
	security_assert( false !== strpos( $get_order_detail, 'resolve_order_coupon' ), 'get_order_detail() applies resolve_order_coupon so Stripe reads the order-scoped code' );

	$create_sub = security_function( 'modules/membership/includes/Admin/Services/Stripe/StripeService.php', 'create_subscription' );
	security_assert(
		false !== strpos( $create_sub, "get_order_detail( \$member_order['ID'] )" )
		&& false !== strpos( $create_sub, "order_detail['coupon']" ),
		'create_subscription() still builds discounts from get_order_detail()[coupon]'
	);
	security_assert(
		false !== strpos( $create_sub, 'is_full_discount_subscription' )
		&& false !== strpos( $create_sub, "order_detail['coupon']" ),
		'The 100% schedule branch still requires order_detail coupon (now filled from the claim)'
	);
}
