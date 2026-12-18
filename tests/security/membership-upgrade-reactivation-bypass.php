<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a Subscriber cannot upgrade to a higher paid plan without paying by chaining
 * an empty-gateway payment-method check, a premature subscription write, and a reactivation that
 * trusts an older completed order for a different plan.
 *
 * Behavioural checks run the real handlers with doubles. A mutation that drops the subscription
 * restore from clear_failed_upgrade_promotion() must fail this file.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.WP.AlternativeFunctions.json_encode_json_encode

namespace WPEverest\URMembership\Admin\Services {
	class SubscriptionService {
		public function prepare_upgrade_subscription_data() {
			return array(
				'item_id' => 99,
				'status'  => 'pending',
			);
		}
	}

	// PaymentService resolves SubscriptionRepository via a use-import; the extracted method
	// body looks for it in this namespace, so the double lives here.
	class SubscriptionRepository {
		public function update( $id, $data ) {
			$GLOBALS['subscription_updates'][] = array( $id, $data );
		}
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	function urm_get_all_active_payment_gateways( $membership_type = 'paid' ) {
		return $GLOBALS['active_gateways'] ?? array();
	}
	function ur_check_module_activation( $module ) {
		return ! empty( $GLOBALS['modules'][ $module ] );
	}
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['user_meta'][ $user_id ][ $key ] = $value;
	}
	function get_user_meta( $user_id, $key = '', $single = true ) {
		$value = $GLOBALS['user_meta'][ $user_id ][ $key ] ?? '';
		return $value;
	}
	function delete_user_meta( $user_id, $key ) {
		$GLOBALS['deleted_user_meta'][] = array( $user_id, $key );
		unset( $GLOBALS['user_meta'][ $user_id ][ $key ] );
	}
	function urm_get_thank_you_page() {
		return 'https://example.test/thanks';
	}
	function esc_html__( $text ) {
		return $text;
	}
	function get_current_user_id() {
		return 7;
	}
	function wp_die() {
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

	$GLOBALS['active_gateways'] = array( 'bank' => 'Bank' );
	security_assert( true === $runner->is_valid_payment_method_for_membership( $paid_meta, 'bank', array() ), 'A site-wide active gateway is accepted' );
	security_assert( false === $runner->is_valid_payment_method_for_membership( $paid_meta, 'stripe', array() ), 'A gateway not active site-wide is rejected' );

	$GLOBALS['active_gateways'] = array( 'stripe' => 'Stripe' );
	$GLOBALS['full_discount']   = false;
	security_assert( false === $runner->is_valid_payment_method_for_membership( $paid_meta, 'free', array( 'coupon' => 'FULL' ) ), 'free without a full discount is rejected' );
	$GLOBALS['full_discount'] = true;
	security_assert( true === $runner->is_valid_payment_method_for_membership( $paid_meta, 'free', array( 'coupon' => 'FULL' ) ), 'free with a full discount remains valid' );

	security_assert( true === $runner->is_valid_payment_method_for_membership( array( 'type' => 'free' ), '', array() ), 'A free plan accepts an empty method' );
	security_assert( false === $runner->is_valid_payment_method_for_membership( array( 'type' => 'free' ), 'stripe', array() ), 'A free plan rejects a forged gateway' );

	// Defect 2 (behavioural): fabricated payment_method must not call SubscriptionRepository::update().
	eval(
		'namespace WPEverest\\URMembership\\Admin\\Services;'
		. 'class BuildResponseRunner {'
		. ' public $payment_method = "fabricated";'
		. ' public function get_payment_data( $data ) { return $data; }'
		. ' public function build_stripe_response() { return array( "data" => true ); }'
		. ' public function build_paypal_response() { return array( "payment_url" => "x" ); }'
		. ' public function build_authorize_response() { return null; }'
		. ' public function build_mollie_response() { return array( "payment_url" => "x" ); }'
		. ' public function build_direct_bank_response() { return array( "data" => true ); }'
		. ' public function build_free_upgrade_response() { return array( "thank_you_page_url" => "https://example.test/thanks" ); }'
		. ' public '
		. security_function( 'modules/membership/includes/Admin/Services/PaymentService.php', 'build_response' )
		. ' }'
	);

	$GLOBALS['subscription_updates'] = array();
	$GLOBALS['user_meta']            = array();
	$build_runner                    = new \WPEverest\URMembership\Admin\Services\BuildResponseRunner();
	$build_runner->payment_method    = 'fabricated';
	$build_runner->build_response(
		array(
			'upgrade'         => true,
			'membership'      => 99,
			'member_id'       => 7,
			'subscription_id' => 5,
			'subscription_data'=> array(
				'ID'      => 5,
				'item_id' => 10,
				'status'  => 'active',
			),
		)
	);
	security_assert( array() === $GLOBALS['subscription_updates'], 'A fabricated payment method does not rewrite the subscription row' );

	$GLOBALS['subscription_updates'] = array();
	$GLOBALS['user_meta']            = array();
	$build_runner->payment_method    = 'authorize';
	$build_runner->build_response(
		array(
			'upgrade'         => true,
			'membership'      => 99,
			'member_id'       => 7,
			'subscription_id' => 5,
			'subscription_data'=> array(
				'ID'      => 5,
				'item_id' => 10,
				'status'  => 'active',
			),
		)
	);
	security_assert( array( array( 5, array( 'item_id' => 99, 'status' => 'pending' ) ) ) === $GLOBALS['subscription_updates'], 'Authorize updates the subscription immediately so the add-on can find the destination plan row' );
	security_assert( empty( $GLOBALS['user_meta'][7]['urm_next_subscription_data'] ), 'Authorize does not defer via urm_next_subscription_data' );

	$GLOBALS['subscription_updates'] = array();
	$build_runner->payment_method    = 'free';
	$build_runner->build_response(
		array(
			'upgrade'         => true,
			'membership'      => 99,
			'member_id'       => 7,
			'subscription_id' => 5,
			'subscription_data'=> array(
				'ID'      => 5,
				'item_id' => 10,
				'status'  => 'active',
			),
		)
	);
	security_assert( array( array( 5, array( 'item_id' => 99, 'status' => 'pending' ) ) ) === $GLOBALS['subscription_updates'], 'A free upgrade still updates the subscription immediately' );

	// Failed-upgrade promotion cleanup must restore the row and clear all promotion bags.
	eval(
		'class RollbackRunner { public $subscription_repository; public '
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'clear_failed_upgrade_promotion' )
		. ' }'
	);

	class RollbackOrders {
		public function update( $id, $data ) {
			$GLOBALS['subscription_updates'][] = array( $id, $data );
		}
	}

	$GLOBALS['subscription_updates'] = array();
	$GLOBALS['deleted_user_meta']    = array();
	$GLOBALS['user_meta'][7]         = array(
		'urm_previous_subscription_data' => json_encode(
			array(
				'item_id' => 10,
				'status'  => 'active',
			)
		),
		'urm_pending_role'               => array( 'role' => 'premium' ),
		'urm_next_subscription_data'     => json_encode( array( 'membership' => 99 ) ),
		'urm_previous_order_data'        => json_encode( array( 'ID' => 1 ) ),
	);
	$rollback                            = new RollbackRunner();
	$rollback->subscription_repository   = new RollbackOrders();
	$rollback->clear_failed_upgrade_promotion( 7, 5 );
	security_assert( array( array( 5, array( 'item_id' => 10, 'status' => 'active' ) ) ) === $GLOBALS['subscription_updates'], 'Failed upgrade restore writes the previous subscription columns' );
	security_assert(
		array(
			array( 7, 'urm_previous_subscription_data' ),
			array( 7, 'urm_pending_role' ),
			array( 7, 'urm_next_subscription_data' ),
			array( 7, 'urm_previous_order_data' ),
		) === $GLOBALS['deleted_user_meta'],
		'Failed upgrade clears previous, pending-role, next-subscription and previous-order meta'
	);

	// Defect 3 (behavioural): AJAX reactivation refuses a mismatched plan order.
	class MembershipService {
		public function get_membership_details( $id ) {
			return array(
				'type' => 'paid',
				'id'   => $id,
			);
		}
	}
	class SubscriptionRepository {
		public function retrieve( $id ) {
			return $GLOBALS['ajax_subscription'] ?? array();
		}
		public function update( $id, $data ) {
			$GLOBALS['ajax_updates'][] = array( $id, $data );
			return true;
		}
	}
	class OrdersRepository {
		public function get_order_for_subscription_membership( $subscription_id, $item_id ) {
			$order = $GLOBALS['ajax_order'] ?? array();
			if ( empty( $order['item_id'] ) || (int) $order['item_id'] !== (int) $item_id ) {
				return array();
			}
			return $order;
		}
	}

	eval(
		'class AjaxReactivateRunner { public static '
		. security_function( 'modules/membership/includes/AJAX.php', 'reactivate_membership' )
		. ' }'
	);

	$GLOBALS['caps']             = array( 'edit_user' );
	$GLOBALS['ajax_updates']     = array();
	$GLOBALS['ajax_subscription'] = array(
		'ID'      => 5,
		'user_id' => 7,
		'item_id' => 99,
		'status'  => 'pending',
	);
	$GLOBALS['ajax_order']       = array(
		'item_id'    => 10,
		'status'     => 'completed',
		'order_type' => 'paid',
	);
	$_POST                       = array(
		'security'        => 'valid',
		'subscription_id' => 5,
	);
	$mismatch                    = security_response(
		static function () {
			AjaxReactivateRunner::reactivate_membership();
		}
	);
	security_assert( false === $mismatch->success, 'AJAX reactivation fails when the order belongs to a different membership' );
	security_assert( array() === $GLOBALS['ajax_updates'], 'AJAX reactivation leaves the subscription untouched on a mismatched order' );

	$GLOBALS['ajax_updates'] = array();
	$GLOBALS['ajax_order']   = array(
		'item_id'    => 99,
		'status'     => 'completed',
		'order_type' => 'paid',
	);
	$match                   = security_response(
		static function () {
			AjaxReactivateRunner::reactivate_membership();
		}
	);
	security_assert( true === $match->success, 'AJAX reactivation succeeds when the completed order matches the membership' );
	security_assert( array( array( 5, array( 'status' => 'active' ) ) ) === $GLOBALS['ajax_updates'], 'Matching completed order reactivates to active' );

	$GLOBALS['ajax_updates'] = array();
	$GLOBALS['ajax_order']   = array(
		'item_id'    => 99,
		'status'     => 'pending',
		'order_type' => 'paid',
	);
	$pending                 = security_response(
		static function () {
			AjaxReactivateRunner::reactivate_membership();
		}
	);
	security_assert( true === $pending->success, 'AJAX reactivation accepts a same-plan pending order' );
	security_assert( array( array( 5, array( 'status' => 'pending' ) ) ) === $GLOBALS['ajax_updates'], 'Same-plan pending order stays pending (not elevated to active)' );
}
