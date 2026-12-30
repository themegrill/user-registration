<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: legacy PayPal Standard upgrade IPNs complete the upgrade, and only for the upgrade the site started.
 *
 * Runs the real `handle_membership_paypal_ipn()`; no live site, database or PayPal account is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.DateTime.RestrictedFunctions.date_date, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.BraceOnNewLine, PEAR.NamingConventions.ValidClassName.Invalid, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

namespace WPEverest\URMembership\Admin\Services {
	class PaymentGatewayLogging {
		public static function __callStatic( $name, $args ) {
			$GLOBALS['log_codes'][] = $args[2]['error_code'] ?? $name; }
	}
	class SubscriptionService {
		public function update_subscription_data_for_renewal( $subscription, $metas ) {
			$GLOBALS['renewed'][] = $subscription['ID']; }
	}
	class EmailService {
		public function send_email( $data, $type ) {
			$GLOBALS['emails'][]   = $type;
			$GLOBALS['sequence'][] = 'email'; }
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	const MERCHANT = 'shop@example.com';

	function is_email( $value ) {
		return false !== strpos( (string) $value, '@' ); }
	function home_url() {
		return 'https://site.test'; }
	function wp_login_url() {
		return 'https://site.test/login'; }
	function esc_html__( $s ) {
		return $s; }
	function get_user_meta( $user_id, $key ) {
		return 'ur_membership_registration_data' === $key ? array( 'member_id' => $user_id ) : ''; }
	function update_user_meta() {}
	function delete_transient() {}
	function do_action( $hook ) {
		$GLOBALS['actions'][] = $hook; }
	function urm_get_membership_process() {
		return $GLOBALS['process']; }

	$GLOBALS['options'] = array( 'user_registration_global_paypal_test_email_address' => MERCHANT );

	class DoubleRepo {
		public function __call( $name, $args ) {
			if ( 'update_if_status_matches' === $name ) {
				$GLOBALS['guarded'][] = $args[2]; }
			if ( 'update' === $name || 'update_if_status_matches' === $name ) {
				$args = array_slice( $args, 0, 2 );
				$GLOBALS['updates'][]  = $args;
				$GLOBALS['sequence'][] = isset( $args[1]['subscription_id'] ) ? 'store_id' : 'update';
				return 1; }
			if ( 'complete_pending_order' === $name ) {
				$GLOBALS['sequence'][] = 'claim'; }
			return $GLOBALS['repo'][ $name ] ?? array();
		}
	}

	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\EmailService; use WPEverest\URMembership\Admin\Services\SubscriptionService; class IpnHarness { public $members_orders_repository, $members_subscription_repository, $membership_repository, $orders_repository;'
		. 'public function validate_ipn( $mode ) { return true; }'
		. 'public function handle_upgrade_for_paypal( $member_id, $subscription_id ) { $GLOBALS["upgraded"][] = array( $member_id, $subscription_id ); $GLOBALS["sequence"][] = "upgrade"; }'
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'handle_membership_paypal_ipn' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'get_merchant_email' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'send_checkout_emails' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'is_pending_paypal_subscription_order' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/PaypalService.php', 'recurring_payment_uses_stored_paypal_id' )
		. '}'
	);

	/**
	 * Member 9 upgrades row 3 from plan 7 to plan 8 through upgrade order 6; deliver one verified IPN for it.
	 *
	 * @param array $fields   IPN fields.
	 * @param array $override Order, process and plan overrides.
	 */
	function deliver_ipn( $fields, $override = array() ) {
		$order                                    = array_merge(
			array(
				'ID'              => 6,
				'status'          => 'pending',
				'user_id'         => 9,
				'subscription_id' => 3,
				'item_id'         => 8,
				'total_amount'    => '15',
				'payment_method'  => 'paypal',
				'order_type'      => 'subscription',
			),
			$override['order'] ?? array()
		);
		$GLOBALS['updates']                       = array();
		$GLOBALS['upgraded']                      = array();
		$GLOBALS['log_codes']                     = array();
		$GLOBALS['emails']                        = array();
		$GLOBALS['sequence']                      = array();
		$GLOBALS['guarded']                       = array();
		$GLOBALS['renewed']                       = array();
		$GLOBALS['actions']                       = array();
		$GLOBALS['process']                       = $override['process'] ?? array(
			'upgrade' => array(
				7 => array(
					'from'            => 7,
					'to'              => 8,
					'subscription_id' => 3,
				),
			),
		);
		$GLOBALS['repo']                          = array(
			'retrieve'                                 => $order,
			'get_member_orders'                        => $override['latest'] ?? $order,
			// False once another notice has already moved the order out of pending.
			'complete_pending_order'                   => $override['claim'] ?? 'pending' === $order['status'],
			'get_single_membership_by_ID'              => array(
				'meta_value' => json_encode(
					array(
						'type'             => $override['type'] ?? 'subscription',
						'amount'           => '20',
						'payment_gateways' => array( 'paypal' => array( 'email' => MERCHANT ) ),
					) + ( $override['metas'] ?? array() )
				),
				'post_title' => 'Gold',
			),
			'get_subscription_data_by_subscription_id' => array(
				'ID'              => 3,
				'item_id'         => $override['row_item'] ?? 7,
				'status'          => $override['row_status'] ?? 'active',
				'subscription_id' => $override['paypal_id'] ?? 'I-OLD',
			),
		);
		$harness                                  = new WPEverest\URMembership\Admin\Services\Paypal\IpnHarness();
		$harness->members_orders_repository       = new DoubleRepo();
		$harness->members_subscription_repository = new DoubleRepo();
		$harness->membership_repository           = new DoubleRepo();
		$harness->orders_repository               = new DoubleRepo();
		$harness->handle_membership_paypal_ipn( array_merge( array( 'custom' => $override['custom'] ?? '8-9-7-3-6' ), $fields ) );
		return $GLOBALS['updates'];
	}

	// PayPal stamps IPNs in Pacific time; this is noon UTC today.
	$today   = ( new DateTime( gmdate( 'Y-m-d 12:00:00' ), new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'America/Los_Angeles' ) )->format( 'H:i:s M d, Y T' );
	$signup  = array(
		'txn_type'  => 'subscr_signup',
		'business'  => MERCHANT,
		'subscr_id' => 'I-NEW',
	);
	$payment = array(
		'txn_type'       => 'subscr_payment',
		'business'       => MERCHANT,
		'subscr_id'      => 'I-NEW',
		'txn_id'         => 'TX1',
		'payment_status' => 'Completed',
		'payment_date'   => $today,
		'mc_gross'       => '15.00',
		'mc_currency'    => 'USD',
	);

	$writes = deliver_ipn( $signup );
	security_assert( ! in_array( 'IPN_CUSTOM_MISMATCH', $GLOBALS['log_codes'], true ), 'The signup IPN of an upgrade the site started is accepted' );
	security_assert( in_array( array( '3', array( 'subscription_id' => 'I-NEW' ) ), $writes, true ), 'The upgrade signup IPN stores the new PayPal subscription ID' );
	// The signup carries no payment, so with money due it only links the PayPal subscription.
	security_assert( array( array( '3', array( 'subscription_id' => 'I-NEW' ) ) ) === $writes && array( 'store_id' ) === $GLOBALS['sequence'], 'A signup with money due only stores the PayPal subscription ID' );
	security_assert( array() === $GLOBALS['upgraded'], 'The upgrade signup IPN does not switch the plan before a payment' );

	// The signup IPN already stored the new id and completed the order; the payment for that id must still be accepted.
	$writes    = deliver_ipn(
		$payment,
		array(
			'order'     => array( 'status' => 'completed' ),
			'paypal_id' => 'I-NEW',
		)
	);
	$completed = array(
		'status'         => 'completed',
		'transaction_id' => 'TX1',
	);
	security_assert( in_array( array( 6, $completed ), $writes, true ), 'The upgrade payment IPN completes the upgrade order' );
	security_assert( array( array( '9', '3' ) ) === $GLOBALS['upgraded'], 'The upgrade payment IPN moves the member to the new plan' );

	$writes = deliver_ipn( $payment );
	security_assert( array( array( '9', '3' ) ) === $GLOBALS['upgraded'], 'An upgrade payment IPN that arrives before the signup IPN also moves the plan' );
	security_assert( in_array( array( '3', array( 'status' => 'active', 'start_date' => date( 'Y-m-d 00:00:00' ), 'subscription_id' => 'I-NEW' ) ), $writes, true ), 'An upgrade payment IPN that arrives before the signup IPN stores the new PayPal subscription ID' );

	// The order is already completed and still holds the member's old id. Another subscription must not replace it or finish the upgrade.
	$foreign = array_merge(
		$payment,
		array(
			'subscr_id' => 'I-FOREIGN',
			'txn_id'    => 'TX-FOREIGN',
		)
	);
	$writes  = deliver_ipn( $foreign, array( 'order' => array( 'status' => 'completed' ) ) );
	security_assert( array() === $writes && array() === $GLOBALS['upgraded'] && in_array( 'IPN_SUBSCR_ID_MISMATCH', $GLOBALS['log_codes'], true ), 'A completed upgrade ignores a payment from a different PayPal subscription' );

	$web_accept = array_merge( $payment, array( 'txn_type' => 'web_accept' ) );
	deliver_ipn( $web_accept, array( 'type' => 'paid' ) );
	security_assert( array( array( '9', '3' ) ) === $GLOBALS['upgraded'], 'A one-time upgrade paid in full moves the member to the new plan' );

	// Renew Manually pays a subscription plan with one `_xclick`: it activates the row and keeps the stored PayPal ID.
	$writes = deliver_ipn( $web_accept );
	$active = array(
		'status'     => 'active',
		'start_date' => date( 'Y-m-d 00:00:00' ),
	);
	security_assert( in_array( array( '3', $active ), $writes, true ), 'A one-time payment activates a subscription plan without touching its PayPal ID' );

	// Anything the site did not start as this upgrade stays rejected.
	$rejected = array(
		'no upgrade started'         => array( 'process' => array( 'upgrade' => array() ) ),
		'upgrade to another plan'    => array(
			'process' => array(
				'upgrade' => array(
					7 => array(
						'from'            => 7,
						'to'              => 10,
						'subscription_id' => 3,
					),
				),
			),
		),
		'upgrade of another row'     => array(
			'process' => array(
				'upgrade' => array(
					7 => array(
						'from'            => 7,
						'to'              => 8,
						'subscription_id' => 4,
					),
				),
			),
		),
		'order for another plan'     => array( 'order' => array( 'item_id' => 7 ) ),
		'order of another member'    => array( 'order' => array( 'user_id' => 10 ) ),
		'row not on the from plan'   => array( 'row_item' => 5 ),
		'custom names another start' => array( 'custom' => '8-9-5-3-6' ),
	);
	foreach ( $rejected as $label => $override ) {
		foreach ( array( $signup, $payment ) as $fields ) {
			$writes = deliver_ipn( $fields, $override );
			security_assert( array() === $writes && array() === $GLOBALS['upgraded'] && in_array( 'IPN_CUSTOM_MISMATCH', $GLOBALS['log_codes'], true ), "Rejected ({$label}): {$fields['txn_type']}" );
		}
	}

	// A trial, a scheduled change or a full discount has nothing due, so no payment will follow to settle it.
	$nothing_due = array( 'order' => array( 'total_amount' => '0.00' ) );
	deliver_ipn( $signup, $nothing_due );
	// A payment handled in between must not find a completed order that has no id yet.
	security_assert( array( 'store_id', 'claim' ) === array_slice( $GLOBALS['sequence'], 0, 2 ), 'A signup with nothing due stores the PayPal subscription ID before it completes the order' );

	// A one-time membership bought with a recurring team plan is billed as a subscription.
	$team   = array(
		'type'      => 'paid',
		'custom'    => '7-9-0-3-6',
		'order'     => array( 'item_id' => 7 ),
		'process'   => array( 'upgrade' => array() ),
		'paypal_id' => '',
	);
	$writes = deliver_ipn( $signup, $team );
	security_assert( array( array( '3', array( 'subscription_id' => 'I-NEW' ) ) ) === $writes && array() === $GLOBALS['emails'] && array() === $GLOBALS['actions'], 'A signup alone does not settle or activate a one-time membership on a recurring team plan' );

	// The signup no longer settles the order, so a first payment handled on a later day still has to.
	$late      = array_merge( $payment, array( 'payment_date' => ( new DateTime( '-2 days', new DateTimeZone( 'America/Los_Angeles' ) ) )->format( 'H:i:s M d, Y T' ) ) );
	$writes    = deliver_ipn( $late, array( 'paypal_id' => 'I-NEW' ) + $team );
	$activated = array(
		'status'          => 'active',
		'start_date'      => date( 'Y-m-d 00:00:00' ),
		'subscription_id' => 'I-NEW',
	);
	security_assert( in_array( array( 6, $completed ), $writes, true ) && in_array( array( '3', $activated ), $writes, true ), 'A late first payment completes the pending checkout and activates the membership' );
	security_assert( array( 'payment_successful', 'payment_successful_admin' ) === $GLOBALS['emails'], 'A late first payment sends the checkout emails' );

	$writes = deliver_ipn( $late, array( 'paypal_id' => 'I-NEW', 'row_status' => 'canceled' ) + $team );
	security_assert( array() === $writes && array() === $GLOBALS['emails'], 'A late first payment does not reactivate a canceled membership' );

	// The upgrade itself cancels the old PayPal subscription before checkout, so its row reads canceled.
	$upgrade_row = array(
		'paypal_id'  => 'I-NEW',
		'row_status' => 'canceled',
	);
	$writes      = deliver_ipn( $late, $upgrade_row );
	security_assert( in_array( array( 6, $completed ), $writes, true ) && array( array( '9', '3' ) ) === $GLOBALS['upgraded'], 'A late upgrade payment completes the order although the old subscription was canceled' );
	security_assert( array( 'payment_successful', 'payment_successful_admin' ) === $GLOBALS['emails'], 'A late upgrade payment sends the checkout emails' );

	deliver_ipn( $late, array( 'paypal_id' => 'I-NEW' ) + $team );
	security_assert( array( 'active' ) === $GLOBALS['guarded'], 'A late activation applies only while the status is still the one read' );

	// The plan's duration drives the next billing date, so a renewal paid late must still move it.
	$late_renewal = array(
		'custom'  => '7-9-0-3-6',
		'order'   => array( 'item_id' => 7 ),
		'process' => array(
			'upgrade' => array(),
			'renew'   => array( 7 ),
		),
		'metas'   => array( 'subscription' => array( 'value' => 1, 'duration' => 'month' ) ),
	);
	deliver_ipn( $late, $late_renewal );
	security_assert( array( 3 ) === $GLOBALS['renewed'], 'A renewal payment that settles the checkout moves the billing dates' );

	$writes = deliver_ipn( $late, array( 'custom' => '7-9-0-3-0', 'paypal_id' => '' ) + $team );
	security_assert( in_array( array( 6, $completed ), $writes, true ), 'A late first payment from the login payment link, which names no order, still settles the checkout' );

	// Whichever notice settles the checkout sends its emails, once.
	$checkouts = array(
		'new signup' => array(
			'custom'    => '7-9-0-3-6',
			'order'     => array( 'item_id' => 7 ),
			'process'   => array( 'upgrade' => array() ),
			'paypal_id' => '',
		),
		'upgrade'    => array(),
	);
	foreach ( $checkouts as $label => $checkout ) {
		foreach ( array( $signup, $payment ) as $fields ) {
			$type = $fields['txn_type'];
			// A signup settles only a checkout with nothing due.
			$checkout['order'] = array_merge( $checkout['order'] ?? array(), array( 'total_amount' => 'subscr_signup' === $type ? '0.00' : '15' ) );
			deliver_ipn( $fields, $checkout );
			security_assert( array( 'payment_successful', 'payment_successful_admin' ) === $GLOBALS['emails'] && array( 'urm_member_registered' ) === $GLOBALS['actions'], "The first notice of a {$label} sends the checkout emails: {$type}" );

			// Both notices read the order as pending, but the other one claimed it first.
			deliver_ipn( $fields, $checkout + array( 'claim' => false ) );
			security_assert( array() === $GLOBALS['emails'] && array() === $GLOBALS['actions'], "A {$label} notice that lost the race sends nothing: {$type}" );

			$settled              = $checkout;
			$settled['order']     = array_merge( $checkout['order'] ?? array(), array( 'status' => 'completed' ) );
			$settled['paypal_id'] = 'I-NEW';
			deliver_ipn( $fields, $settled );
			security_assert( array() === $GLOBALS['emails'] && array() === $GLOBALS['actions'], "The second notice of a {$label} sends nothing again: {$type}" );
		}
	}

	// The plan is switched before the emails, so a failing mail or hook cannot leave the upgrade unapplied.
	deliver_ipn( $payment );
	security_assert( array_search( 'upgrade', $GLOBALS['sequence'], true ) < array_search( 'email', $GLOBALS['sequence'], true ), 'An upgrade payment IPN switches the plan before it sends the emails' );

	// A renewal starts a new PayPal subscription on a row that still holds the old id, and the payment may arrive first.
	$renewal = array(
		'custom'  => '7-9-0-3-6',
		'order'   => array( 'item_id' => 7 ),
		'process' => array(
			'upgrade' => array(),
			'renew'   => array( 7 ),
		),
	);
	$writes  = deliver_ipn( $payment, $renewal );
	$renewed = array(
		'status'          => 'active',
		'start_date'      => date( 'Y-m-d 00:00:00' ),
		'subscription_id' => 'I-NEW',
	);
	security_assert( in_array( array( '3', $renewed ), $writes, true ), 'A renewal payment that arrives before the signup IPN activates the membership with the new PayPal subscription ID' );

	$GLOBALS['renewed'] = array();
	$writes                  = deliver_ipn( $web_accept, $renewal );
	security_assert( array( 3 ) === $GLOBALS['renewed'] && in_array( array( '3', $active ), $writes, true ), 'A one-time renewal moves the dates and reactivates an expired membership' );

	// Only the payment for the pending checkout it names may bring a new id.
	$pending_renewal = array(
		'ID'              => 6,
		'status'          => 'pending',
		'user_id'         => 9,
		'subscription_id' => 3,
		'item_id'         => 7,
		'total_amount'    => '15',
		'payment_method'  => 'paypal',
		'order_type'      => 'subscription',
	);
	$unbound         = array(
		'a payment naming a completed order' => array(
			$payment,
			array(
				'custom' => '7-9-0-3-4',
				'order'  => array(
					'ID'      => 4,
					'item_id' => 7,
					'status'  => 'completed',
				),
				'latest' => $pending_renewal,
			) + $renewal,
		),
		'a payment naming no order'          => array( $payment, array( 'custom' => '7-9-0-3' ) + $renewal ),
		'a failure notice'                   => array( array( 'txn_type' => 'subscr_failed' ) + $payment, $renewal ),
		// Only a payment may use the pending checkout exceptions.
		'a change notice during an upgrade'  => array( array( 'txn_type' => 'subscr_modify' ) + $payment, array() ),
		'a failure notice with no stored id' => array( array( 'txn_type' => 'subscr_failed' ) + $payment, array( 'paypal_id' => '' ) + $renewal ),
	);
	foreach ( $unbound as $label => $case ) {
		$writes = deliver_ipn( $case[0], $case[1] );
		security_assert( array() === $writes && array() === $GLOBALS['upgraded'] && in_array( 'IPN_SUBSCR_ID_MISMATCH', $GLOBALS['log_codes'], true ), "A different PayPal subscription is ignored: {$label}" );
	}

	// An ordinary first payment on the plan the row already carries does not run the upgrade.
	deliver_ipn(
		$payment,
		array(
			'custom'  => '7-9-0-3-6',
			'order'   => array( 'item_id' => 7 ),
			'process' => array( 'upgrade' => array() ),
		)
	);
	security_assert( ! in_array( 'IPN_CUSTOM_MISMATCH', $GLOBALS['log_codes'], true ) && array() === $GLOBALS['upgraded'], 'A first payment that is not an upgrade does not switch the plan' );
}
