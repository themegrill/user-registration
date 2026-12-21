<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a PayPal REST upgrade finishes from the subscription webhook when the buyer never returns to the site,
 * and no paid checkout is fulfilled before PayPal reports its first payment.
 *
 * Runs the real subscription webhook handler; no live site, database or PayPal account is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.BraceOnNewLine, PEAR.NamingConventions.ValidClassName.Invalid, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

namespace WPEverest\URMembership\Admin\Services {
	class PaymentGatewayLogging {
		public static function __callStatic( $name, $args ) {}
	}
	class MembersService {
		public function maybe_grant_pending_role( $user_id ) {
			$GLOBALS['granted'][] = $user_id; }
	}
	class SubscriptionService {}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	function wp_json_encode( $value ) {
		return json_encode( $value ); }
	function get_user_meta( $user_id, $key ) {
		return $GLOBALS['user_meta'][ $key ] ?? ''; }
	function urm_get_membership_process() {
		return $GLOBALS['process']; }
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['user_meta'][ $key ] = $value; }
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['user_meta'][ $key ] ); }
	function is_wp_error( $value ) {
		return $value instanceof WP_Error; }
	class WP_Error {
		public function __construct( $code = '' ) {} }

	class SubscriptionRows {
		public function acquire_lock() {
			return true; }
		public function release_lock() {}
		public function get_subscription_data_by_subscription_id() {
			return $GLOBALS['row']; }
		public function update( $id, $data ) {
			if ( ! empty( $GLOBALS['row_write_fails'] ) ) {
				return false; }
			$GLOBALS['row'] = array_merge( $GLOBALS['row'], $data );
			return 1; }
	}

	class OrderRows {
		public function retrieve() {
			return $GLOBALS['order']; }
		public function get_order_id_by_meta( $key, $value ) {
			return ( $GLOBALS['checkout_meta'][ $key ] ?? '' ) === $value ? $GLOBALS['order']['ID'] : 0; }
		public function get_single_membership_by_ID() {
			return array(); }
		public function get_member_orders() {
			return $GLOBALS['order']; }
		public function get_order_by_subscription() {
			return $GLOBALS['order']; }
		public function get_order_meta_by_order_id_and_meta_key( $order_id, $key ) {
			return array( 'meta_value' => $GLOBALS['checkout_meta'][ $key ] ?? '' ); }
		public function complete_pending_order( $order_id, $transaction_id ) {
			if ( 'pending' !== $GLOBALS['order']['status'] ) {
				return false; }
			$GLOBALS['order'] = array_merge(
				$GLOBALS['order'],
				array(
					'status'         => 'completed',
					'transaction_id' => $transaction_id,
				)
			);
			return true; }
		public function update( $id, $data ) {
			$GLOBALS['order'] = array_merge( $GLOBALS['order'], $data );
			return 1; }
	}

	$source = 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php';
	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\MembersService; use WPEverest\URMembership\Admin\Services\SubscriptionService; use WP_Error; class WebhookHarness { public $members_subscription_repository, $members_orders_repository, $orders_repository, $membership_repository;'
		. 'const SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT = 10; const AMOUNT_TOLERANCE = 0.01; const WHOLE_UNIT_CURRENCIES = array( "JPY" ); const TERMINAL_STATUSES = array( "canceled", "expired" ); const SCHEDULED_SUBSCRIPTION_META_PREFIX = "urm_scheduled_paypal_subscription_"; const AWAITING_PAYMENT_META_PREFIX = "urm_paypal_awaiting_payment_"; const SUBSCRIPTION_ROW_LOCK_PREFIX = "urm_paypal_subscription_webhook_";'
		. 'public function handle_upgrade_for_paypal( $member_id, $row_id ) { $GLOBALS["upgraded"][] = array( $member_id, $row_id ); $GLOBALS["row"]["item_id"] = 8; $GLOBALS["process"] = array( "upgrade" => array() ); }'
		. 'private function get_paypal_rest_credentials() { return array(); }'
		. 'private function get_paypal_subscription_transactions() { return $GLOBALS["transactions"]; }'
		. 'private function send_payment_success_email() { $GLOBALS["emails"][] = true; }'
		. 'private function set_order_checkout_meta( $order_id, $key, $value ) { $GLOBALS["checkout_meta"][ $key ] = $value; }'
		. security_function( $source, 'is_first_payment_due' )
		. security_function( $source, 'hold_checkout' )
		. security_function( $source, 'fulfill_locked_checkout' )
		. security_function( $source, 'is_local_order_completed' )
		. security_function( $source, 'covers_first_charge' )
		. security_function( $source, 'find_first_payment_id' )
		. security_function( $source, 'fulfill_awaited_checkout' )
		. security_function( $source, 'handle_subscription_webhook_event' )
		. security_function( $source, 'process_subscription_webhook_event' )
		. security_function( $source, 'is_current_paypal_subscription' )
		. security_function( $source, 'is_recurring_row' )
		. security_function( $source, 'has_pending_paypal_checkout' )
		. security_function( $source, 'is_pending_upgrade' )
		. security_function( $source, 'get_order_checkout_meta' )
		. security_function( $source, 'parse_custom_id' )
		. '}'
	);

	/**
	 * Member 9 upgrades row 3 from plan 7 to plan 8 through order 6 and never returns from PayPal.
	 *
	 * @param array $override State overrides.
	 */
	function upgrade_state( $override = array() ) {
		$GLOBALS['upgraded']      = array();
		$GLOBALS['granted']       = array();
		$GLOBALS['emails']        = array();
		$GLOBALS['transactions']  = array( 'transactions' => $override['transactions'] ?? array() );
		$GLOBALS['row']           = array(
			'ID'              => 3,
			'user_id'         => 9,
			'item_id'         => 7,
			'status'          => 'active',
			'billing_cycle'   => 'month',
			'subscription_id' => 'I-OLD',
		);
		$GLOBALS['order']         = array_merge(
			array(
				'ID'              => 6,
				'user_id'         => 9,
				'subscription_id' => 3,
				'item_id'         => 8,
				'payment_method'  => 'paypal',
				'status'          => 'pending',
				'order_type'      => 'subscription',
				'transaction_id'  => '',
			),
			$override['order'] ?? array()
		);
		$GLOBALS['user_meta']     = array( 'urm_paypal_subscription_paypal_id' => 'I-NEW' );
		$GLOBALS['checkout_meta'] = array(
			'urm_paypal_subscription_paypal_id' => $override['checkout_id'] ?? 'I-NEW',
			'urm_paypal_order_amount'           => $override['amount'] ?? '',
			'urm_paypal_order_currency'         => 'USD',
		);
		$GLOBALS['process']       = $override['process'] ?? array(
			'upgrade' => array(
				7 => array(
					'from'            => 7,
					'to'              => 8,
					'subscription_id' => 3,
				),
			),
		);
	}

	/** Real handlers over the in-memory rows. */
	function harness() {
		$harness                                  = new WPEverest\URMembership\Admin\Services\Paypal\WebhookHarness();
		$harness->members_subscription_repository = new SubscriptionRows();
		$harness->members_orders_repository       = new OrderRows();
		$harness->orders_repository               = new OrderRows();
		$harness->membership_repository           = new OrderRows();

		return $harness;
	}

	/** Deliver the first sale of I-NEW for the given amount. */
	function sale( $total, $currency = 'USD' ) {
		$harness = harness();
		$method  = new ReflectionMethod( $harness, 'fulfill_awaited_checkout' );
		$method->setAccessible( true );
		return $method->invoke(
			$harness,
			'I-NEW',
			'SALE1',
			array(
				'total'    => $total,
				'currency' => $currency,
			)
		);
	}

	function activated( $custom_id = '8-9-7-3-6' ) {
		$harness = harness();
		$method  = new ReflectionMethod( $harness, 'handle_subscription_webhook_event' );
		$method->setAccessible( true );
		return $method->invoke(
			$harness,
			'BILLING.SUBSCRIPTION.ACTIVATED',
			array(
				'id'        => 'I-NEW',
				'custom_id' => $custom_id,
			)
		);
	}

	upgrade_state();
	security_assert( true === activated(), 'The activation webhook of an upgrade succeeds' );
	security_assert( array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'The activation webhook moves the member to the new plan when the buyer never returned' );
	security_assert( 'completed' === $GLOBALS['order']['status'] && 'I-NEW' === $GLOBALS['order']['transaction_id'], 'The upgrade order is completed with the new PayPal subscription' );
	security_assert( 'I-NEW' === $GLOBALS['row']['subscription_id'] && 8 === $GLOBALS['row']['item_id'], 'The membership carries the new PayPal subscription on the new plan' );

	$GLOBALS['upgraded'] = array();
	activated();
	security_assert( array() === $GLOBALS['upgraded'], 'A repeated activation webhook does not run the upgrade twice' );

	// Anything that is not this upgrade's own checkout leaves the plan alone.
	$untouched = array(
		'the return already completed the order' => array( 'order' => array( 'status' => 'completed' ) ),
		'a different PayPal subscription'        => array( 'checkout_id' => 'I-OTHER' ),
		'no upgrade in progress'                 => array( 'process' => array( 'upgrade' => array() ) ),
		'an order of another member'             => array( 'order' => array( 'user_id' => 10 ) ),
		'an order of another membership row'     => array( 'order' => array( 'subscription_id' => 4 ) ),
		'an upgrade to another plan'             => array(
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
	);
	foreach ( $untouched as $label => $override ) {
		upgrade_state( $override );
		activated();
		security_assert( array() === $GLOBALS['upgraded'], "No upgrade for {$label}" );
	}

	upgrade_state();
	activated( '8-9-5-3-6' );
	security_assert( array() === $GLOBALS['upgraded'] && 'pending' === $GLOBALS['order']['status'], 'A custom_id naming another starting plan does not finish the upgrade' );

	// A paid checkout is ACTIVE at PayPal once approved, before any money moved.
	$paid  = array(
		'order'  => array( 'total_amount' => '20.00' ),
		'amount' => '20.00',
	);
	$txn   = function ( $status, $value, $currency = 'USD' ) {
		return array(
			array(
				'id'                    => 'SALE1',
				'status'                => $status,
				'amount_with_breakdown' => array(
					'gross_amount' => array(
						'value'         => $value,
						'currency_code' => $currency,
					),
				),
			),
		);
	};
	$short = array(
		'no payment yet'     => array(),
		'a pending payment'  => $txn( 'PENDING', '20.00' ),
		'a declined payment' => $txn( 'DECLINED', '20.00' ),
		'a short payment'    => $txn( 'COMPLETED', '1.00' ),
		'another currency'   => $txn( 'COMPLETED', '20.00', 'JPY' ),
	);
	foreach ( $short as $label => $transactions ) {
		upgrade_state( $paid + array( 'transactions' => $transactions ) );
		security_assert( true === activated(), "Activation with {$label} is acknowledged" );
		security_assert( 'pending' === $GLOBALS['order']['status'] && 'I-OLD' === $GLOBALS['row']['subscription_id'] && array() === $GLOBALS['upgraded'], "Activation with {$label} fulfills nothing" );
	}

	security_assert( is_wp_error( sale( '1.00' ) ) && 'pending' === $GLOBALS['order']['status'], 'A short sale does not fulfill the waiting checkout' );
	$GLOBALS['row_write_fails'] = true;
	security_assert( false === sale( '20.00' ) && 'pending' === $GLOBALS['order']['status'], 'A failed write leaves the order pending so the sale is retried' );
	$GLOBALS['row_write_fails'] = false;
	security_assert( true === sale( '20.00' ), 'The first sale fulfills the waiting checkout' );
	security_assert( 'completed' === $GLOBALS['order']['status'] && 'SALE1' === $GLOBALS['order']['transaction_id'], 'The order records the sale' );
	security_assert( 'active' === $GLOBALS['row']['status'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'The paid upgrade is applied' );
	security_assert( array( 9 ) === $GLOBALS['granted'] && 1 === count( $GLOBALS['emails'] ) && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'The role and receipt follow the payment' );
	security_assert( null === sale( '20.00' ), 'A fulfilled checkout is not fulfilled twice' );

	upgrade_state( $paid + array( 'transactions' => $txn( 'COMPLETED', '20.00' ) ) );
	activated();
	security_assert( 'completed' === $GLOBALS['order']['status'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'A completed first payment fulfills the checkout on activation' );

	upgrade_state( array( 'order' => array( 'total_amount' => '20.00' ) ) );
	$GLOBALS['checkout_meta']['urm_paypal_first_payment_held'] = 1;
	security_assert( true === sale( '20.00' ), 'A held checkout that predates the stored amount is still fulfilled' );

	upgrade_state( array( 'order' => array( 'total_amount' => '20.00' ) ) );
	security_assert( null === sale( '20.00' ), 'A checkout that charges later, such as a scheduled downgrade, is left to its own flow' );
}
