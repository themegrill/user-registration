<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a verified PayPal cancel IPN only cancels a membership it belongs to.
 *
 * Runs the real `handle_membership_paypal_ipn()`; no live site, database or PayPal account is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.WP.AlternativeFunctions.json_encode_json_encode, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.BraceOnNewLine, PEAR.NamingConventions.ValidClassName.Invalid, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

namespace WPEverest\URMembership\Admin\Services {
	class PaymentGatewayLogging {
		public static function __callStatic( $name, $args ) {
			$GLOBALS['log_codes'][] = $args[2]['error_code'] ?? $name; }
	}
	class EmailService {
		public function send_email() {
			return true; }
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	const MERCHANT   = 'shop@example.com';
	const PAYPAL_SUB = 'I-REAL';
	const PAYMENT_AT = '12:00:00 Nov 23, 2026 PST';

	function is_email( $value ) {
		return false !== strpos( (string) $value, '@' ); }
	function home_url() {
		return 'https://site.test'; }
	function wp_login_url() {
		return 'https://site.test/login'; }
	function esc_html__( $s ) {
		return $s; }
	function get_user_meta() {
		return ''; }
	function update_user_meta() {
		return true; }
	function do_action() {}
	function urm_get_membership_process() {
		return array(); }

	$GLOBALS['options'] = array( 'user_registration_global_paypal_test_email_address' => MERCHANT );

	class DoubleRepo {
		public function __call( $name, $args ) {
			if ( 'update_if_status_matches' === $name ) {
				$GLOBALS['updates'][] = array( 'update', $args[0], $args[1] );
				return 1; }
			if ( in_array( $name, array( 'update', 'update_if_subscription_id_matches' ), true ) ) {
				$GLOBALS['updates'][] = array_merge( array( $name ), $args );
				return 'update_if_subscription_id_matches' === $name ? $GLOBALS['update_result'] : 1; }
			// The handler reads the row once at the start; any later read sees what a concurrent request changed.
			if ( 'get_subscription_data_by_subscription_id' === $name && ! empty( $GLOBALS['reread'] ) && ++$GLOBALS['sub_reads'] > 1 ) {
				return $GLOBALS['reread']; }
			return $GLOBALS['repo'][ $name ] ?? array();
		}
	}

	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\EmailService; class IpnHarness { public $members_orders_repository, $members_subscription_repository, $membership_repository, $orders_repository;'
		. 'public function validate_ipn( $mode ) { return true; }'
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'handle_membership_paypal_ipn' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'is_cancelled_with_paypal_id' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'is_pending_paypal_subscription_order' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'recurring_payment_uses_stored_paypal_id' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'get_merchant_email' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'send_checkout_emails' )
		. '}'
	);

	/** Deliver a PayPal-verified IPN for membership 7 / member 9 / subscription row 3 and return every write it caused. */
	function deliver_ipn( $fields, $stored_paypal_id = PAYPAL_SUB, $status = 'active', $update_result = 1, $order_status = 'completed', $order_total = '', $order_extra = array() ) {
		$GLOBALS['updates']                       = array();
		$GLOBALS['log_codes']                     = array();
		$GLOBALS['sub_reads']                     = 0;
		$GLOBALS['update_result']                 = $update_result;
		$order                                    = array(
			'ID'              => 5,
			'status'          => $order_status,
			'user_id'         => 9,
			'subscription_id' => 3,
			'payment_method'  => 'paypal',
			'order_type'      => 'subscription',
		);
		$order = array_merge( $order, $order_extra );
		if ( '' !== $order_total ) {
			$order['total_amount'] = $order_total;
		}
		$GLOBALS['repo']                          = array(
			'get_member_orders'                        => $order,
			'retrieve'                                 => $order,
			'complete_pending_order'                   => 'pending' === $order['status'],
			'get_single_membership_by_ID'              => array(
				'meta_value' => json_encode(
					array(
						'type'             => 'subscription',
						'amount'           => '10',
						'payment_gateways' => array( 'paypal' => array( 'email' => MERCHANT ) ),
					)
				),
				'post_title' => 'Gold',
			),
			'get_subscription_data_by_subscription_id' => array(
				'ID'              => 3,
				'item_id'         => 7,
				'status'          => $status,
				'subscription_id' => $stored_paypal_id,
			),
		);
		$harness                                  = new WPEverest\URMembership\Admin\Services\Paypal\IpnHarness();
		$harness->members_orders_repository       = new DoubleRepo();
		$harness->members_subscription_repository = new DoubleRepo();
		$harness->membership_repository           = new DoubleRepo();
		$harness->orders_repository               = new DoubleRepo();
		$harness->handle_membership_paypal_ipn( array_merge( array( 'custom' => '7-9-0-3' ), $fields ) );
		return $GLOBALS['updates'];
	}

	function cancel_fields( $business, $subscr_id ) {
		return array(
			'txn_type'  => 'subscr_cancel',
			'business'  => $business,
			'subscr_id' => $subscr_id,
		); }

	security_assert( array() === deliver_ipn( cancel_fields( 'attacker@evil.test', 'I-ATTACKER' ) ), 'A cancel IPN addressed to another merchant does not cancel the member' );
	security_assert( array() === deliver_ipn( cancel_fields( 'attacker@evil.test', PAYPAL_SUB ) ), 'A foreign merchant cannot cancel even with the right PayPal subscription ID' );
	security_assert( array() === deliver_ipn( cancel_fields( '', PAYPAL_SUB ) ), 'A cancel IPN with no merchant does not cancel the member' );
	security_assert( array() === deliver_ipn( cancel_fields( MERCHANT, 'I-OTHER' ) ), 'The site own merchant cannot cancel through a different PayPal subscription' );
	security_assert( array() === deliver_ipn( cancel_fields( MERCHANT, '' ) ), 'A cancel IPN with no PayPal subscription ID does not cancel the member' );
	security_assert( array() === deliver_ipn( cancel_fields( MERCHANT, 'I-FORGED' ), '' ), 'A membership with no stored PayPal ID (one-time) cannot be cancelled by an IPN' );

	$writes = deliver_ipn( cancel_fields( strtoupper( MERCHANT ), PAYPAL_SUB ) );
	security_assert( 1 === count( $writes ), 'The merchant cancelling the stored PayPal subscription cancels the member once' );
	security_assert( array( 'update_if_subscription_id_matches', '3', array( 'status' => 'canceled' ), PAYPAL_SUB ) === $writes[0], 'The write is conditional on the stored PayPal ID' );

	security_assert( array() === deliver_ipn( cancel_fields( MERCHANT, PAYPAL_SUB ), PAYPAL_SUB, 'canceled' ), 'A repeated cancel IPN for an already cancelled membership writes nothing' );
	// The row was rebound to another PayPal subscription (e.g. an upgrade) after the ID check: the conditional write matches no row.
	$writes = deliver_ipn( cancel_fields( MERCHANT, PAYPAL_SUB ), PAYPAL_SUB, 'active', 0 );
	security_assert( 1 === count( $writes ) && 'update_if_subscription_id_matches' === $writes[0][0], 'A cancel never falls back to an unconditional write' );
	security_assert( in_array( 'IPN_STALE_CANCEL', $GLOBALS['log_codes'], true ), 'A cancel that matched no row is reported as stale' );
	// A concurrent retry of this same cancel finished first: the write matches no row, but the row is cancelled and still ours.
	$GLOBALS['reread'] = array(
		'ID'              => 3,
		'item_id'         => 7,
		'status'          => 'canceled',
		'subscription_id' => PAYPAL_SUB,
	);
	deliver_ipn( cancel_fields( MERCHANT, PAYPAL_SUB ), PAYPAL_SUB, 'active', 0 );
	security_assert( ! array_intersect( array( 'IPN_STALE_CANCEL', 'IPN_CANCEL_DB_ERROR' ), $GLOBALS['log_codes'] ), 'A concurrent duplicate cancel is a quiet retry, not a stale cancel' );
	// The row is cancelled but now bound to a different PayPal subscription: that is a real stale cancel.
	$GLOBALS['reread']['subscription_id'] = 'I-NEWER';
	deliver_ipn( cancel_fields( MERCHANT, PAYPAL_SUB ), PAYPAL_SUB, 'active', 0 );
	security_assert( in_array( 'IPN_STALE_CANCEL', $GLOBALS['log_codes'], true ), 'A cancelled row bound to another PayPal subscription is still reported as stale' );
	unset( $GLOBALS['reread'] );
	deliver_ipn( cancel_fields( MERCHANT, PAYPAL_SUB ), PAYPAL_SUB, 'active', false );
	security_assert( in_array( 'IPN_CANCEL_DB_ERROR', $GLOBALS['log_codes'], true ) && ! in_array( 'IPN_STALE_CANCEL', $GLOBALS['log_codes'], true ), 'A database error is reported as such, not as a stale cancel' );

	// Every other IPN type must come from this site's merchant too, including types that carry payment fields.
	foreach ( array( 'subscr_signup', 'subscr_payment', 'web_accept', 'subscr_eot', 'cart' ) as $type ) {
		$fields = array(
			'txn_type'       => $type,
			'business'       => 'attacker@evil.test',
			'subscr_id'      => 'I-ATTACKER',
			'payment_date'   => PAYMENT_AT,
			'payment_status' => 'Completed',
		);
		security_assert( array() === deliver_ipn( $fields ), "A foreign merchant's {$type} IPN changes nothing" );
	}

	$signup = array(
		'txn_type'  => 'subscr_signup',
		'business'  => MERCHANT,
		'subscr_id' => 'I-ATTACKER',
	);
	security_assert( array() === deliver_ipn( $signup ), 'A signup IPN does not replace the PayPal subscription on an already completed order' );
	security_assert( in_array( 'IPN_SIGNUP_NOT_PENDING', $GLOBALS['log_codes'], true ), 'A signup for a completed order is ignored' );
	security_assert( array() === deliver_ipn( $signup, PAYPAL_SUB, 'active', 1, 'pending' ), 'A pending order that is not this checkout is not bound by a signup IPN' );

	$writes = deliver_ipn(
		array_merge(
			$signup,
			array(
				'custom'    => '7-9-0-3-5',
				'subscr_id' => 'I-NEW',
			)
		),
		'',
		'pending',
		1,
		'pending'
	);
	$bound_id = '';
	foreach ( $writes as $write ) {
		if ( isset( $write[2]['subscription_id'] ) ) {
			$bound_id = $write[2]['subscription_id'];
		}
	}
	security_assert( 'I-NEW' === $bound_id, 'A pending checkout signup stores the PayPal subscription id' );

	// A signup carries no payment, so it must not settle a pending bank order or a one-time PayPal order.
	$bound_signup = array_merge(
		$signup,
		array(
			'custom'    => '7-9-0-3-5',
			'subscr_id' => 'I-ATTACKER',
		)
	);
	security_assert( array() === deliver_ipn( $bound_signup, PAYPAL_SUB, 'active', 1, 'pending', '', array( 'payment_method' => 'bank' ) ), 'A signup IPN cannot complete or rebind a pending bank-transfer order' );
	security_assert( array() === deliver_ipn( $bound_signup, '', 'pending', 1, 'pending', '', array( 'order_type' => 'paid' ) ), 'A signup IPN cannot activate a one-time plan without a payment' );

	$renewal = array(
		'txn_type'       => 'subscr_payment',
		'business'       => MERCHANT,
		'subscr_id'      => 'I-ATTACKER',
		'payment_status' => 'Completed',
		'payment_date'   => '12:00:00 Jan 01, 2035 PST',
		'mc_gross'       => '10.00',
		'mc_currency'    => 'USD',
	);
	security_assert( array() === deliver_ipn( $renewal, PAYPAL_SUB, 'active', 1, 'completed', '10.00' ), 'A later payment for a different PayPal subscription does not replace the stored id' );
	security_assert( in_array( 'IPN_SUBSCR_ID_MISMATCH', $GLOBALS['log_codes'], true ), 'A mismatched recurring payment is ignored' );
	security_assert( array() === deliver_ipn( $renewal, '', 'active', 1, 'completed', '10.00' ), 'A later payment cannot attach a PayPal subscription id when the membership has none' );
	security_assert( in_array( 'IPN_SUBSCR_ID_MISMATCH', $GLOBALS['log_codes'], true ), 'A payment with no stored PayPal subscription id is ignored' );

	$same_day      = ( new DateTime( gmdate( 'Y-m-d 12:00:00' ), new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'America/Los_Angeles' ) )->format( 'H:i:s M d, Y T' );
	$today_payment = array(
		'txn_type'       => 'subscr_payment',
		'business'       => MERCHANT,
		'subscr_id'      => 'I-ATTACKER',
		'payment_status' => 'Completed',
		'payment_date'   => $same_day,
		'mc_gross'       => '10.00',
		'mc_currency'    => 'USD',
	);
	security_assert( array() === deliver_ipn( $today_payment, PAYPAL_SUB, 'active', 1, 'completed', '10.00' ), 'A same-day payment for a different PayPal subscription is ignored' );
	security_assert( in_array( 'IPN_SUBSCR_ID_MISMATCH', $GLOBALS['log_codes'], true ), 'A same-day payment for a different PayPal subscription is reported' );
	$today_payment['subscr_id'] = PAYPAL_SUB;
	$writes                     = deliver_ipn( $today_payment, PAYPAL_SUB, 'active', 1, 'completed', '10.00' );
	$activated                  = false;
	foreach ( $writes as $write ) {
		if ( isset( $write[2]['status'] ) && 'active' === $write[2]['status'] ) {
			$activated = true;
		}
		if ( isset( $write[2]['subscription_id'] ) && PAYPAL_SUB !== $write[2]['subscription_id'] ) {
			$activated = false;
		}
	}
	security_assert( $activated, 'A same-day payment for the stored PayPal subscription still activates the membership' );

	// PayPal does not guarantee order: the first payment may land before the signup, while the checkout is pending and no id is stored yet.
	$first_payment = array_merge(
		$today_payment,
		array(
			'custom'    => '7-9-0-3-5',
			'subscr_id' => 'I-NEW',
		)
	);
	$writes        = deliver_ipn( $first_payment, '', 'pending', 1, 'pending', '10.00' );
	$bound_id      = '';
	$activated     = false;
	foreach ( $writes as $write ) {
		$activated = $activated || ( isset( $write[2]['status'] ) && 'active' === $write[2]['status'] );
		$bound_id  = $write[2]['subscription_id'] ?? $bound_id;
	}
	security_assert( $activated && 'I-NEW' === $bound_id, 'A first payment that arrives before the signup activates the membership and stores the PayPal id' );
	security_assert( array() === deliver_ipn( $first_payment, '', 'pending', 1, 'completed', '10.00' ), 'A payment with no stored id is ignored once the checkout is no longer pending' );

	// An earlier-dated payment skips the same-day branch, so a foreign one must still be stopped before it can fail the order.
	$yesterday    = ( new DateTime( gmdate( 'Y-m-d 12:00:00', time() - 86400 ), new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'America/Los_Angeles' ) )->format( 'H:i:s M d, Y T' );
	$foreign_cheap = array_merge(
		$today_payment,
		array(
			'payment_date' => $yesterday,
			'mc_gross'     => '1.00',
			'subscr_id'    => 'I-ATTACKER',
		)
	);
	security_assert( array() === deliver_ipn( $foreign_cheap, PAYPAL_SUB, 'active', 1, 'completed', '10.00' ), 'A foreign earlier-dated payment cannot mark a completed order failed' );
	security_assert( in_array( 'IPN_SUBSCR_ID_MISMATCH', $GLOBALS['log_codes'], true ), 'A foreign earlier-dated payment is reported' );
	foreach ( array( 'subscr_failed', 'subscr_eot', 'subscr_modify' ) as $type ) {
		security_assert( array() === deliver_ipn( array_merge( $foreign_cheap, array( 'txn_type' => $type ) ), PAYPAL_SUB, 'active', 1, 'completed', '10.00' ), "A foreign {$type} IPN changes nothing" );
	}

	/** Checkout only reaches the legacy flow through this router, so a saved merchant email must be enough for it. */
	function ur_is_paypal_old_installation() {
		return true; }
	eval(
		'class PaypalRouterHarness { public function get_paypal_mode_key() { return "live"; } '
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'should_fallback_to_legacy_paypal' )
		. '}'
	);
	$route = function ( $options ) {
		$GLOBALS['options'] = $options;
		$context            = array( 'paypal_options' => array() );
		return ( new PaypalRouterHarness() )->should_fallback_to_legacy_paypal( $context );
	};
	security_assert( $route( array( 'user_registration_global_paypal_live_email_address' => 'live@example.com' ) ), 'A live merchant email alone routes to the legacy checkout' );
	security_assert( $route( array( 'user_registration_global_paypal_email_address' => 'old@example.com' ) ), 'The older merchant email alone routes to the legacy checkout' );
	security_assert( $route( array( 'user_registration_global_paypal_live_admin_email' => 'wizard@example.com' ) ), 'The wizard admin email still routes to the legacy checkout' );
	security_assert( ! $route( array( 'user_registration_global_paypal_test_email_address' => 'test@example.com' ) ), 'A test email does not route a live checkout' );
	$GLOBALS['options'] = array( 'user_registration_global_paypal_live_email_address' => 'live@example.com' );
	$checkout_harness   = new WPEverest\URMembership\Admin\Services\Paypal\IpnHarness();
	security_assert( 'live@example.com' === $checkout_harness->get_merchant_email( 'production', '' ), 'Live checkout pays the live merchant email' );

	// Live mode reads the _live_ option the settings screen saves, and still honours the address older subscriptions used.
	$live               = 'live@example.com';
	$old                = 'old@example.com';
	$GLOBALS['options'] = array(
		'user_registration_global_paypal_mode' => 'production',
		'user_registration_global_paypal_live_email_address' => $live,
	);
	security_assert( 1 === count( deliver_ipn( cancel_fields( $live, PAYPAL_SUB ) ) ), 'Live mode accepts the live merchant email when it is the only one saved' );
	$GLOBALS['options']['user_registration_global_paypal_email_address'] = $old;
	security_assert( 1 === count( deliver_ipn( cancel_fields( $live, PAYPAL_SUB ) ) ), 'The live email is accepted when an older address is also saved' );
	security_assert( 1 === count( deliver_ipn( cancel_fields( strtoupper( $old ), PAYPAL_SUB ) ) ), 'A subscription signed up with the older address can still be cancelled' );
	// A checkout started before the update has no PayPal ID on record yet; it must still pass the merchant check.
	deliver_ipn( cancel_fields( $old, 'I-NOT-ON-RECORD' ) );
	security_assert( ! in_array( 'log_transaction_failure', $GLOBALS['log_codes'], true ), 'The older address passes the merchant check before a PayPal ID is on record' );
	security_assert( array() === deliver_ipn( cancel_fields( 'attacker@evil.test', PAYPAL_SUB ) ), 'Live mode still ignores a foreign merchant' );
	$GLOBALS['options']['user_registration_global_paypal_live_email_address'] = '';
	security_assert( 1 === count( deliver_ipn( cancel_fields( $old, PAYPAL_SUB ) ) ), 'A blank live field falls back to the older address' );

	// With no older site option, live mode used to bill the membership's email, so its subscriptions still name it.
	$GLOBALS['options'] = array(
		'user_registration_global_paypal_mode' => 'production',
		'user_registration_global_paypal_live_email_address' => $live,
	);
	security_assert( 1 === count( deliver_ipn( cancel_fields( MERCHANT, PAYPAL_SUB ) ) ), 'A subscription billed to the membership email can still be cancelled' );

	// A field saved blank is not an address: it falls through to the next one.
	$GLOBALS['options'] = array(
		'user_registration_global_paypal_test_email_address' => '',
		'user_registration_global_paypal_email_address'      => $old,
	);
	security_assert( $old === $checkout_harness->get_merchant_email( 'test', MERCHANT ), 'A blank test field falls back to the older address' );
	$GLOBALS['options']['user_registration_global_paypal_email_address'] = '';
	security_assert( MERCHANT === $checkout_harness->get_merchant_email( 'test', MERCHANT ), 'Blank site fields fall back to the membership email' );
	$GLOBALS['options']['user_registration_global_paypal_test_email_address'] = 'test@example.com';
	security_assert( 'test@example.com' === $checkout_harness->get_merchant_email( 'test', MERCHANT ), 'Test mode pays the test email' );

	// PayPal is only offered when the setup check agrees, so a blank mode field must fall back there too.
	function urm_is_payment_gateway_enabled() {
		return true; }
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value ) {
			return $value; }
	}
	eval( security_function( 'includes/Functions/CoreFunctions.php', 'urm_is_payment_gateway_configured' ) );
	$GLOBALS['options'] = array(
		'user_registration_global_paypal_test_email_address' => '',
		'user_registration_global_paypal_email_address'      => $old,
	);
	security_assert( urm_is_payment_gateway_configured( 'paypal' ), 'PayPal stays offered when a blank mode field has an older address behind it' );
}
