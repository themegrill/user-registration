<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a PayPal REST upgrade finishes from the subscription webhook when the buyer never returns to the site,
 * and no paid checkout is fulfilled before PayPal reports a matching first payment.
 *
 * Runs the real subscription webhook handler; no live site, database or PayPal account is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.BraceOnNewLine, PEAR.NamingConventions.ValidClassName.Invalid, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

namespace WPEverest\URMembership\Admin\Services {
	class PaymentGatewayLogging {
		public static function __callStatic( $name, $args ) {
			$GLOBALS['logged'][] = $name; }
	}
	class MembersService {
		public function maybe_grant_pending_role( $user_id ) {
			$GLOBALS['granted'][] = $user_id; }
	}
	class SubscriptionService {
		public function cancel_subscription( $order ) {
			$GLOBALS['canceled_through'] = $order['payment_method'] ?? '';
			if ( 'throws' === $GLOBALS['cancel_result'] ) {
				throw new \Exception( 'Gateway SDK error' ); }
			return $GLOBALS['cancel_result']; }
		public function prepare_upgrade_subscription_data() {
			return array( 'item_id' => 8 ); }
		public function update_subscription_data_for_renewal() {
			$GLOBALS['renewed'] = true; }
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	function wp_json_encode( $value ) {
		return json_encode( $value ); }
	function get_user_meta( $user_id, $key ) {
		return $GLOBALS['user_meta'][ $key ] ?? ''; }
	function wp_schedule_single_event( $time, $hook ) {
		$GLOBALS['scheduled'][] = $hook; }
	function get_userdata( $user_id ) {
		return (object) array(
			'ID'         => $user_id,
			'user_login' => 'member',
			'user_email' => 'member@example.com',
		); }
	function wp_cache_delete() {}
	function current_time() {
		return gmdate( 'Y-m-d H:i:s' ); }
	function ur_get_logger() {
		return new class() {
			public function __call( $name, $args ) {}
		}; }
	function wp_doing_ajax() {
		return false; }
	function wp_doing_cron() {
		return false; }
	function get_current_user_id() {
		return 9; }
	function urm_get_membership_process() {
		return $GLOBALS['process']; }
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['user_meta'][ $key ] = $value; }
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['user_meta'][ $key ] ); }
	function is_wp_error( $value ) {
		return $value instanceof WP_Error; }
	class WP_Error {
		private $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->data = $data; }
		public function get_error_data() {
			return $this->data; }
	}
	class WP_Http {
		const NOT_FOUND = 404;
	}

	// The constants come from the real service so these doubles cannot drift.
	$service_source = file_get_contents( dirname( __DIR__, 2 ) . '/modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'DAY_IN_SECONDS', 86400 );
	$constants = '';
	foreach ( array( 'SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT', 'AMOUNT_TOLERANCE', 'WHOLE_UNIT_CURRENCIES', 'TERMINAL_STATUSES', 'SETTLED_SALE_STATES', 'UNSETTLED_SALE_STATES', 'PENDING_CHECKOUT_WINDOW', 'APPROVED_CHECKOUT_WINDOW', 'HELD_CHECKOUT_HOOK', 'HELD_CHECKOUT_RECHECK_DELAY', 'AWAITING_PAYMENT_META_PREFIX', 'SCHEDULED_SUBSCRIPTION_META_PREFIX', 'EXPECTED_CANCEL_META_PREFIX', 'SUBSCRIPTION_ROW_LOCK_PREFIX' ) as $name ) {
		preg_match( "/const {$name} = [^;]+;/", $service_source, $constant );
		$constants .= $constant[0];
	}
	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; class NewPaypalService { public $orders_repository; public function __construct() { $this->orders_repository = new \OrderRows(); }' . $constants
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'get_order_checkout_meta' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'get_checkout_age' )
		. 'public ' . security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'is_checkout_approved' ) . '}'
	);

	class SubscriptionRows {
		public function acquire_lock() {
			return true; }
		public function release_lock() {}
		public function get_subscription_data_by_subscription_id() {
			return $GLOBALS['row']; }
		public function get_member_subscription() {
			return $GLOBALS['row']; }
		public function retrieve() {
			return $GLOBALS['row']; }
		public function cancel_subscription_by_id() {
			return $GLOBALS['cancel_result'] + array( 'message' => '' ); }
		public function update_if_subscription_id_matches( $id, $data ) {
			return $this->update( $id, $data ); }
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
		public function get_single_membership_by_ID( $id = 0 ) {
			return isset( $GLOBALS['plans'][ $id ] ) ? array( 'meta_value' => json_encode( array( 'type' => $GLOBALS['plans'][ $id ] ) ) ) : array(); }
		public function get_latest_completed_order_by_subscription_and_item() {
			return $GLOBALS['replaced_order'] ?? array(); }
		public function get_pending_paypal_subscription_orders() {
			return 'pending' === $GLOBALS['order']['status'] ? array( $GLOBALS['order'] ) : array(); }
		public function get_all_delayed_orders() {
			return array(
				array(
					'order_id' => 6,
					'sub_data' => $GLOBALS['user_meta']['urm_next_subscription_data'],
				),
			); }
		public function delete_order_meta() {}
		public function get_member_orders() {
			return $GLOBALS['order']; }
		public function get_order_by_subscription() {
			return $GLOBALS['latest_order'] ?? $GLOBALS['order']; }
		public function get_order_meta_by_order_id_and_meta_key( $order_id, $key ) {
			return array( 'meta_value' => $GLOBALS['checkout_meta'][ $key ] ?? '' ); }
		public function complete_pending_order( $order_id, $transaction_id ) {
			if ( 'pending' !== $GLOBALS['order']['status'] || ! empty( $GLOBALS['order_complete_fails'] ) ) {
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
	class_alias( 'OrderRows', 'WPEverest\URMembership\Admin\Repositories\MembersOrderRepository' );
	class_alias( 'SubscriptionRows', 'WPEverest\URMembership\Admin\Repositories\MembersSubscriptionRepository' );
	class_alias( 'SubscriptionRows', 'WPEverest\URMembership\Admin\Repositories\SubscriptionRepository' );
	class_alias( 'OrderRows', 'WPEverest\URMembership\Admin\Repositories\MembershipRepository' );

	$source = 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php';
	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\MembersService; use WPEverest\URMembership\Admin\Services\SubscriptionService; use WP_Error; class WebhookHarness { public $members_subscription_repository, $members_orders_repository, $orders_repository, $membership_repository;'
		. $constants
		. 'public function handle_upgrade_for_paypal( $member_id, $row_id ) { if ( ! empty( $GLOBALS["upgrade_fails"] ) ) { return false; } $GLOBALS["upgraded"][] = array( $member_id, $row_id ); $GLOBALS["row"]["item_id"] = 8; $GLOBALS["process"] = array( "upgrade" => array() ); return true; }'
		. 'private function get_paypal_rest_credentials() { return array(); }'
		. 'private function get_paypal_subscription_transactions() { return $GLOBALS["transactions"]; }'
		. 'private function send_payment_success_email() { $GLOBALS["emails"][] = true; }'
		. 'private function get_paypal_sale_details() { return $GLOBALS["sale"]; }'
		. 'private function set_order_checkout_meta( $order_id, $key, $value ) { $GLOBALS["checkout_meta"][ $key ] = $value; return true; }'
		. 'public function has_rest_credentials() { return true; }'
		. 'private function sync_subscription_from_paypal( $id ) { $GLOBALS["synced"][] = $id; return true; }'
		. 'public ' . security_function( $source, 'settle_held_checkouts' )
		. security_function( $source, 'is_checkout_awaited' )
		. security_function( $source, 'is_checkout_approved' )
		. security_function( $source, 'get_checkout_age' )
		. security_function( $source, 'is_renewal_order' )
		. security_function( $source, 'is_upgrade_order' )
		. 'private function get_paypal_subscription() { return array( "status" => $GLOBALS["remote_status"] ?? "ACTIVE" ); }'
		. security_function( $source, 'is_paypal_subscription_stopped' )
		. 'public ' . security_function( $source, 'settle_first_payment_on_return' )
		. security_function( $source, 'restore_row' )
		. security_function( $source, 'is_first_payment_due' )
		. security_function( $source, 'hold_checkout' )
		. security_function( $source, 'hold_checkout_locked' )
		. security_function( $source, 'checkout_owns_row' )
		. security_function( $source, 'get_expected_first_charge' )
		. security_function( $source, 'fulfill_locked_checkout' )
		. security_function( $source, 'is_local_order_completed' )
		. security_function( $source, 'covers_first_charge' )
		. security_function( $source, 'find_first_payment' )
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

	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\SubscriptionService; class UpgradeHarness { public $subscription_repository, $orders_repository;'
		. 'private function get_paypal_rest_credentials() { return array(); }'
		. 'private function get_paypal_subscription() { return is_object( $GLOBALS["remote_status"] ) ? $GLOBALS["remote_status"] : array( "status" => $GLOBALS["remote_status"] ); }'
		. security_function( $source, 'is_paypal_subscription_stopped' )
		. 'private function cancel_scheduled_subscription_on_approval() { return true; }'
		. security_function( $source, 'handle_upgrade_for_paypal' )
		. security_function( $source, 'is_old_subscription_stopped' )
		. security_function( $source, 'get_replaced_order' )
		. '}'
	);

	// The two ways a member moves to a free plan: at checkout, and by the daily job once a paid period ends.
	eval(
		'namespace WPEverest\URMembership\Admin\Services; use WPEverest\URMembership\Admin\Repositories\MembershipRepository; use WPEverest\URMembership\Admin\Repositories\SubscriptionRepository;'
		. 'class EmailService { public function send_email() {} }'
		. 'class PaymentService { public $payment_method = "free"; private function get_payment_data( $data ) { return $data; }'
		. security_function( 'modules/membership/includes/Admin/Services/PaymentService.php', 'build_response' )
		. security_function( 'modules/membership/includes/Admin/Services/PaymentService.php', 'is_paid_to_free_change' )
		. 'private function build_free_upgrade_response() { return array(); } }'
	);
	eval(
		'namespace WPEverest\URMembership\Admin\Services; use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService;'
		. 'class DailyJob extends SubscriptionService { public $orders_repository, $subscription_repository, $members_subscription_repository, $members_orders_repository; public '
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'run_daily_delayed_membership_subscriptions' ) . '}'
	);

	/**
	 * Member 9 upgrades row 3 from plan 7 to plan 8 through order 6 and never returns from PayPal.
	 *
	 * @param array $override State overrides.
	 */
	function upgrade_state( $override = array() ) {
		unset( $GLOBALS['renewed'], $GLOBALS['remote_status'], $GLOBALS['upgrade_fails'], $GLOBALS['order_complete_fails'], $GLOBALS['row_write_fails'], $GLOBALS['replaced_order'] );
		$GLOBALS['scheduled']    = array();
		$GLOBALS['synced']       = array();
		$GLOBALS['upgraded']     = array();
		$GLOBALS['granted']      = array();
		$GLOBALS['emails']       = array();
		$GLOBALS['sale']         = array( 'state' => 'completed' );
		$GLOBALS['transactions'] = array( 'transactions' => $override['transactions'] ?? array() );
		$GLOBALS['row']          = array(
			'ID'              => 3,
			'user_id'         => 9,
			'item_id'         => 7,
			'status'          => 'active',
			'billing_cycle'   => 'month',
			'subscription_id' => 'I-OLD',
		);
		$GLOBALS['order']        = array_merge(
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
		$GLOBALS['user_meta']    = array(
			'urm_paypal_subscription_paypal_id' => 'I-NEW',
			'urm_next_subscription_data'        => json_encode( array( 'order_id' => 6 ) ),
			'urm_previous_subscription_data'    => json_encode(
				array(
					'ID'              => 3,
					'item_id'         => 7,
					'subscription_id' => 'I-OLD',
				)
			),
		);
		unset( $GLOBALS['latest_order'] );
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
		security_assert( 6 === ( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ?? 0 ), "Activation with {$label} holds the checkout" );
	}

	upgrade_state( $paid );
	security_assert( is_wp_error( sale( '1.00' ) ) && 'pending' === $GLOBALS['order']['status'], 'A short sale does not fulfill the waiting checkout' );
	$GLOBALS['row_write_fails'] = true;
	security_assert( false === sale( '20.00' ) && 'pending' === $GLOBALS['order']['status'], 'A failed write leaves the order pending so the sale is retried' );
	$GLOBALS['row_write_fails'] = false;
	$GLOBALS['upgrade_fails']   = true;
	security_assert( false === sale( '20.00' ) && 'pending' === $GLOBALS['order']['status'] && array() === $GLOBALS['upgraded'], 'A failed plan switch leaves the order pending so the sale is retried' );
	$GLOBALS['upgrade_fails'] = false;
	security_assert( true === sale( '20.00' ), 'The first sale fulfills the waiting checkout' );
	security_assert( 'completed' === $GLOBALS['order']['status'] && 'SALE1' === $GLOBALS['order']['transaction_id'], 'The order records the sale' );
	security_assert( 'active' === $GLOBALS['row']['status'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'The paid upgrade is applied' );
	security_assert( array( 9 ) === $GLOBALS['granted'] && 1 === count( $GLOBALS['emails'] ), 'The role and receipt follow the payment' );
	security_assert( null === sale( '20.00' ), 'A fulfilled checkout is not fulfilled twice' );

	upgrade_state( $paid + array( 'transactions' => $txn( 'COMPLETED', '20.00' ) ) );
	activated();
	security_assert( 'completed' === $GLOBALS['order']['status'] && 'SALE1' === $GLOBALS['order']['transaction_id'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'A completed first payment found on activation fulfills the checkout with its real sale ID' );
	security_assert( array( 'I-NEW' ) === $GLOBALS['synced'], 'Activation with a payment syncs the billing dates' );
	security_assert( array( 9 ) === $GLOBALS['granted'] && 1 === count( $GLOBALS['emails'] ), 'Activation with a payment grants the role and sends the receipt' );

	// A new signup: the order write fails after the row was activated, so the row goes back.
	$signup = $paid + array( 'process' => array() );
	upgrade_state( $signup );
	$GLOBALS['row']                  = array_merge(
		$GLOBALS['row'],
		array(
			'status'          => 'pending',
			'subscription_id' => '',
			'item_id'         => 8,
		)
	);
	$GLOBALS['order_complete_fails'] = true;
	security_assert( false === sale( '20.00' ) && 'pending' === $GLOBALS['row']['status'] && '' === $GLOBALS['row']['subscription_id'], 'A failed order write puts the membership back to pending' );

	// A late sale of a superseded checkout never changes the membership of a newer one.
	$stale = array(
		'a canceled membership'        => array(
			'status'          => 'canceled',
			'subscription_id' => 'I-NEW',
			'item_id'         => 8,
		),
		'a newer PayPal subscription'  => array(
			'subscription_id' => 'I-DIFFERENT',
			'item_id'         => 10,
		),
		'a membership of another plan' => array( 'item_id' => 10 ),
	);
	foreach ( $stale as $label => $change ) {
		upgrade_state( $paid + array( 'process' => array() ) );
		$GLOBALS['row'] = array_merge( $GLOBALS['row'], $change );
		$before         = $GLOBALS['row'];
		security_assert( is_wp_error( sale( '20.00' ) ) && $before === $GLOBALS['row'] && 'pending' === $GLOBALS['order']['status'], "A late sale for {$label} changes nothing" );
	}

	// A checkout that never stored its amount is held to the order's own total.
	upgrade_state( array( 'order' => array( 'total_amount' => '20.00' ) ) );
	security_assert( is_wp_error( sale( '1.00' ) ) && 'pending' === $GLOBALS['order']['status'], 'A short sale for a checkout without a stored amount is refused' );
	security_assert( true === sale( '20.00' ), 'A full sale for a checkout without a stored amount is accepted' );

	// Scheduled downgrades are billed later and keep their own flow.
	upgrade_state( array( 'order' => array( 'total_amount' => '20.00' ) ) );
	$GLOBALS['checkout_meta']['delayed_until'] = '2027-01-01 00:00:00';
	security_assert( null === sale( '20.00' ), 'A scheduled downgrade is left to its own flow' );

	// A sale replayed from history is confirmed with PayPal first.
	upgrade_state( $paid );
	$GLOBALS['sale'] = array( 'state' => 'refunded' );
	$harness         = harness();
	$method          = new ReflectionMethod( $harness, 'fulfill_awaited_checkout' );
	$method->setAccessible( true );
	$replay = array(
		'total'    => '20.00',
		'currency' => 'USD',
	);
	security_assert( is_wp_error( $method->invoke( $harness, 'I-NEW', 'SALE1', $replay, true ) ) && 'pending' === $GLOBALS['order']['status'], 'A refunded sale replayed from history does not fulfill the checkout' );
	$GLOBALS['sale'] = array( 'state' => 'completed' );
	security_assert( true === $method->invoke( $harness, 'I-NEW', 'SALE1', $replay, true ) && 'completed' === $GLOBALS['order']['status'], 'A still completed sale replayed from history fulfills the checkout' );

	// A hold never overwrites a checkout the sale already finished.
	upgrade_state(
		array(
			'order'  => array(
				'total_amount' => '20.00',
				'status'       => 'completed',
			),
			'amount' => '20.00',
		)
	);
	$harness = harness();
	$method  = new ReflectionMethod( $harness, 'hold_checkout' );
	$method->setAccessible( true );
	security_assert( null === $method->invoke( $harness, 6, 'I-NEW' ) && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A hold does not land on a completed order' );

	// R1: only the checkout the member's upgrade data names may switch the plan.
	upgrade_state( $paid );
	$GLOBALS['user_meta']['urm_next_subscription_data'] = json_encode( array( 'order_id' => 99 ) );
	$before = $GLOBALS['row'];
	security_assert( is_wp_error( sale( '20.00' ) ) && $before === $GLOBALS['row'] && array() === $GLOBALS['upgraded'] && 'pending' === $GLOBALS['order']['status'], 'A sale of a superseded upgrade checkout changes nothing' );
	upgrade_state( $paid );
	$GLOBALS['latest_order'] = array(
		'ID'      => 77,
		'item_id' => 10,
		'status'  => 'pending',
	);
	security_assert( is_wp_error( sale( '20.00' ) ) && 'pending' === $GLOBALS['order']['status'], 'A sale for a checkout with a newer pending order for another plan is left alone' );
	$GLOBALS['latest_order']['item_id'] = 8;
	security_assert( true === sale( '20.00' ) && 'completed' === $GLOBALS['order']['status'], 'A paid checkout is not lost to an unpaid retry of the same plan' );

	// The in-progress flag may be released by any page load; the stored upgrade data still finishes a paid upgrade.
	upgrade_state( $paid + array( 'process' => array() ) );
	security_assert( true === sale( '20.00' ) && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'A payment that arrives after the upgrade flag was released still switches the plan' );
	upgrade_state( $paid );
	$GLOBALS['row']['subscription_id'] = 'I-RENEWED';
	security_assert( is_wp_error( sale( '20.00' ) ) && 'I-RENEWED' === $GLOBALS['row']['subscription_id'], 'An upgrade does not replace a subscription started after it' );

	// Paying again after an earlier attempt was never paid; an active membership on another subscription is left alone.
	foreach ( array(
		'pending' => 'completed',
		'active'  => 'pending',
	) as $row_status => $expected_order ) {
		upgrade_state( $signup );
		$GLOBALS['row'] = array_merge(
			$GLOBALS['row'],
			array(
				'status'          => $row_status,
				'subscription_id' => 'I-UNPAID',
				'item_id'         => 8,
			)
		);
		sale( '20.00' );
		security_assert( $expected_order === $GLOBALS['order']['status'], "A payment for a {$row_status} membership that carries another PayPal subscription leaves the order {$expected_order}" );
	}

	// A renewal moves the same plan to a new PayPal subscription; plan IDs are stored as numbers there.
	upgrade_state( $paid + array( 'process' => array( 'renew' => array( 8 ) ) ) );
	$GLOBALS['order']['item_id'] = '8';
	$GLOBALS['row']['item_id']   = '8';
	security_assert( true === sale( '20.00' ) && ! empty( $GLOBALS['renewed'] ) && 'I-NEW' === $GLOBALS['row']['subscription_id'], 'A paid renewal extends the membership' );

	// A coupon use is kept once the order it was claimed for is paid.
	eval(
		'class CouponOrders { public $table = "orders"; public $rows = 1; public function wpdb() { return $this; } public function prepare( $sql ) { return $sql; } public function query() { return $this->rows; } '
		. str_replace( 'new OrdersRepository()', 'new CouponClaims()', security_function( 'modules/membership/includes/Admin/Repositories/MembersOrderRepository.php', 'complete_pending_order' ) ) . '}'
		. 'class CouponClaims { public function settle_coupon_claim( $id, $status ) { $GLOBALS["claims"][] = array( $id, $status ); } }'
	);
	$GLOBALS['claims']   = array();
	$coupon_orders       = new CouponOrders();
	$coupon_orders->rows = 0;
	security_assert( false === $coupon_orders->complete_pending_order( 6, 'SALE1' ) && array() === $GLOBALS['claims'], 'An order somebody else completed leaves the coupon claim alone' );
	$coupon_orders->rows = 1;
	security_assert( true === $coupon_orders->complete_pending_order( 6, 'SALE1' ) && array( array( 6, 'completed' ) ) === $GLOBALS['claims'], 'Completing a paid order settles its coupon use' );

	// The stored charge uses the tax rate PayPal is sent, which has two decimals.
	eval(
		'class ChargeProbe { public $meta = array(); private function has_priced_first_cycle() { return true; } private function set_order_checkout_meta( $id, $key, $value ) { $this->meta[ $key ] = $value; } public '
		. security_function( $source, 'store_first_charge' ) . '}'
	);
	$charge = new ChargeProbe();
	$charge->store_first_charge(
		array(
			'is_upgrading'   => false,
			'pre_tax_amount' => 1000,
			'team_quantity'  => 1,
			'tax_rate'       => 8.875,
			'member_id'      => 9,
			'currency'       => 'USD',
			'response_data'  => array( 'order_id' => 6 ),
		)
	);
	security_assert( '1088.80' === $charge->meta['urm_paypal_order_amount'], 'The expected first charge uses the tax rate PayPal is sent' );

	// R2: a failed plan switch puts the membership back.
	upgrade_state( $paid );
	$GLOBALS['upgrade_fails'] = true;
	security_assert( false === sale( '20.00' ) && 'active' === $GLOBALS['row']['status'] && 'I-OLD' === $GLOBALS['row']['subscription_id'] && 7 === $GLOBALS['row']['item_id'], 'A failed plan switch restores the previous membership row' );

	// R3: an order whose PayPal ID was never stored is held, never activated without a payment.
	upgrade_state( $paid + array( 'checkout_id' => '' ) );
	security_assert( true === activated() && 'pending' === $GLOBALS['order']['status'] && array() === $GLOBALS['upgraded'] && 'I-NEW' === $GLOBALS['checkout_meta']['urm_paypal_subscription_paypal_id'], 'Activation of an order without a stored PayPal ID is held and the ID recorded' );

	// R4: an unknown or unpaid live sale state never fulfills a checkout.
	$harness = harness();
	$method  = new ReflectionMethod( $harness, 'fulfill_awaited_checkout' );
	$method->setAccessible( true );
	foreach ( array( 'reversed', 'refunded', 'pending', 'denied' ) as $state ) {
		upgrade_state( $paid );
		$GLOBALS['sale'] = array( 'state' => $state );
		security_assert( is_wp_error( $method->invoke( $harness, 'I-NEW', 'SALE1', $replay, true ) ) && 'pending' === $GLOBALS['order']['status'], "A {$state} sale is not fulfilled from history" );
	}
	foreach ( array( 'unrecognized', '' ) as $state ) {
		upgrade_state( $paid );
		$GLOBALS['sale'] = array( 'state' => $state );
		security_assert( false === $method->invoke( $harness, 'I-NEW', 'SALE1', $replay, true ) && 'pending' === $GLOBALS['order']['status'], "An unknown sale state '{$state}' fails closed and is retried" );
	}

	// R5/R7: the real upgrade handler.
	$user_state = function ( $cancel, $remote_status ) {
		upgrade_state();
		$GLOBALS['cancel_result'] = $cancel;
		$GLOBALS['remote_status'] = $remote_status;
		$GLOBALS['user_meta']     = array(
			'urm_previous_subscription_data' => json_encode(
				array(
					'ID'              => 3,
					'item_id'         => 7,
					'subscription_id' => 'I-OLD',
				)
			),
			'urm_previous_order_data'        => json_encode( array( 'payment_method' => 'paypal' ) ),
			'urm_next_subscription_data'     => json_encode(
				array(
					'membership' => 8,
					'member_id'  => 9,
					'order_id'   => 6,
				)
			),
		);
	};
	$upgrade    = function ( $strict ) {
		$harness                          = new WPEverest\URMembership\Admin\Services\Paypal\UpgradeHarness();
		$harness->subscription_repository = new SubscriptionRows();
		$harness->orders_repository       = new OrderRows();
		return $harness->handle_upgrade_for_paypal( 9, 3, $strict );
	};
	$stop       = array( 'status' => false );
	$user_state( $stop, 'ACTIVE' );
	security_assert( false === $upgrade( true ) && isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ) && 7 === $GLOBALS['row']['item_id'], 'A previous subscription that cannot be stopped keeps the upgrade for a retry' );
	$user_state( $stop, 'CANCELLED' );
	security_assert( true === $upgrade( true ) && 8 === $GLOBALS['row']['item_id'] && ! isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ), 'A retry after the previous subscription was already stopped completes the upgrade' );
	foreach ( array(
		404 => true,
		500 => false,
	) as $http_status => $finishes ) {
		$user_state( $stop, new WP_Error( 'paypal_rest_request_failed', '', array( 'status' => $http_status ) ) );
		security_assert( $upgrade( true ) === $finishes, "A previous subscription PayPal answers {$http_status} for " . ( $finishes ? 'has nothing left to stop' : 'is not taken as stopped' ) );
	}
	$user_state( $stop, 'ACTIVE' );
	security_assert( true === $upgrade( false ), 'Other callers still switch the plan when stopping the old subscription fails' );
	$user_state( array( 'status' => true ), 'ACTIVE' );
	$GLOBALS['row_write_fails'] = true;
	security_assert( false === $upgrade( true ) && isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ), 'A failed plan write keeps the upgrade for a retry' );

	// Which order paid for the replaced plan decides whether anything is left to stop.
	$leftovers = array(
		'a free plan'                                => array(
			'payment_method' => 'free',
			'order_type'     => 'free',
		),
		'a plan without a payment method'            => array(
			'payment_method' => '',
			'order_type'     => 'subscription',
		),
		'a one-time plan with another gateway\'s ID' => array(
			'payment_method' => 'paypal',
			'order_type'     => 'paid',
		),
	);
	foreach ( $leftovers as $label => $previous_order ) {
		$user_state( $stop, 'ACTIVE' );
		$previous                    = json_decode( $GLOBALS['user_meta']['urm_previous_subscription_data'], true );
		$previous['subscription_id'] = 'sub_leftover';
		$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode( $previous );
		$GLOBALS['replaced_order']                              = $previous_order;
		security_assert( true === $upgrade( true ) && 8 === $GLOBALS['row']['item_id'], "A paid upgrade from {$label} is not blocked by a leftover gateway ID" );
	}
	$user_state( $stop, 'ACTIVE' );
	$previous                    = json_decode( $GLOBALS['user_meta']['urm_previous_subscription_data'], true );
	$previous['subscription_id'] = 'sub_live';
	$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode( $previous );
	$GLOBALS['replaced_order']                              = array(
		'payment_method' => 'stripe',
		'order_type'     => 'subscription',
	);
	security_assert( false === $upgrade( true ) && 'stripe' === $GLOBALS['canceled_through'], 'A live subscription is stopped through its own gateway, not the one of a newer abandoned order, and still blocks when that fails' );
	$user_state( 'throws', 'ACTIVE' );
	security_assert( false === $upgrade( true ) && isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ), 'A gateway that throws while canceling keeps the upgrade for a retry' );

	// Moving to a free plan drops the gateway ID, unless the subscription behind it could not be stopped.
	$GLOBALS['plans'] = array(
		7 => 'subscription',
		8 => 'free',
	);
	$move_to_free     = function ( $canceled ) {
		upgrade_state();
		$GLOBALS['cancel_result']                           = array( 'status' => $canceled );
		$GLOBALS['user_meta']['urm_next_subscription_data'] = json_encode(
			array(
				'membership'            => 8,
				'current_membership_id' => 7,
				'member_id'             => 9,
				'subscription_id'       => 3,
				'order_id'              => 6,
				'payment_method'        => 'free',
			)
		);
		$job                                  = new WPEverest\URMembership\Admin\Services\DailyJob();
		$job->orders_repository               = new OrderRows();
		$job->members_orders_repository       = new OrderRows();
		$job->subscription_repository         = new SubscriptionRows();
		$job->members_subscription_repository = new SubscriptionRows();
		$job->run_daily_delayed_membership_subscriptions();
	};
	$move_to_free( true );
	security_assert( 8 === $GLOBALS['row']['item_id'] && '' === $GLOBALS['row']['subscription_id'], 'A scheduled move to a free plan drops the stopped gateway subscription' );
	$move_to_free( false );
	security_assert( 8 === $GLOBALS['row']['item_id'] && 'I-OLD' === $GLOBALS['row']['subscription_id'], 'A subscription that could not be stopped stays linked after the move' );
	foreach ( array(
		''      => '',
		'month' => 'I-OLD',
	) as $billing_cycle => $expected_id ) {
		upgrade_state();
		$GLOBALS['row']['billing_cycle'] = $billing_cycle;
		( new WPEverest\URMembership\Admin\Services\PaymentService() )->build_response(
			array(
				'upgrade'               => true,
				'member_id'             => 9,
				'membership'            => 8,
				'current_membership_id' => 7,
				'subscription_id'       => 3,
				'subscription_data'     => $GLOBALS['row'],
			)
		);
		security_assert( 8 === $GLOBALS['row']['item_id'] && $expected_id === $GLOBALS['row']['subscription_id'], "An immediate move to a free plan from billing cycle '{$billing_cycle}' leaves the gateway ID '{$expected_id}'" );
	}
	unset( $GLOBALS['plans'] );

	// The direct check of waiting checkouts, which needs no webhook.
	$check   = function ( $age, $approved, $transactions ) use ( $paid ) {
		upgrade_state( $paid + array( 'transactions' => $transactions ) );
		$GLOBALS['order']['created_at'] = gmdate( 'Y-m-d H:i:s', time() - $age );
		if ( $approved ) {
			$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;
		}
		harness()->settle_held_checkouts();
		return $GLOBALS['order']['status'];
	};
	$renewal = array_merge( $txn( 'COMPLETED', '20.00' ), $txn( 'COMPLETED', '20.00' ) );

	$renewal[0]['id']   = 'SALE2';
	$renewal[0]['time'] = '2026-12-02T00:00:00Z';
	$renewal[1]['time'] = '2026-12-01T00:00:00Z';

	security_assert( 'completed' === $check( 3600, false, $txn( 'COMPLETED', '20.00' ) ) && array( array( 9, 3 ) ) === $GLOBALS['upgraded'] && array( 'I-NEW' ) === $GLOBALS['synced'], 'A paid checkout is finished without a webhook' );
	security_assert( 'completed' === $check( 5 * DAY_IN_SECONDS, true, $txn( 'COMPLETED', '20.00' ) ), 'A payment that cleared days after approval still finishes the upgrade' );
	security_assert( 'pending' === $check( 5 * DAY_IN_SECONDS, false, $txn( 'COMPLETED', '20.00' ) ), 'A checkout nobody approved is given up after a day' );
	security_assert( 'pending' === $check( 11 * DAY_IN_SECONDS, true, $txn( 'COMPLETED', '20.00' ) ), 'An approved checkout is not waited for forever' );
	security_assert( 'pending' === $check( 3600, false, array() ) && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A checkout without any payment stays pending' );
	security_assert( 'pending' === $check( 3600, false, $txn( 'PENDING', '20.00' ) ) && 6 === $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'], 'A payment that is still clearing marks the checkout as approved' );
	security_assert( 'pending' === $check( 3600, false, $txn( 'COMPLETED', '1.00' ) ), 'A short payment found by the check fulfills nothing' );
	$check( 3600, true, $renewal );
	security_assert( 'SALE1' === $GLOBALS['order']['transaction_id'], 'The oldest payment is the first charge when a renewal is listed before it' );
	foreach ( array(
		404 => 0,
		500 => 1,
	) as $http_status => $errors ) {
		upgrade_state( $paid );
		$GLOBALS['transactions']        = new WP_Error( 'paypal_rest_request_failed', '', array( 'status' => $http_status ) );
		$GLOBALS['order']['created_at'] = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['logged']              = array();
		harness()->settle_held_checkouts();
		security_assert( 'pending' === $GLOBALS['order']['status'] && count( $GLOBALS['logged'] ) === $errors, "A lookup PayPal answers with {$http_status} leaves the checkout for the next run and logs {$errors} errors" );
	}
	upgrade_state( $paid );
	security_assert( false === harness()->settle_first_payment_on_return( $GLOBALS['order'], array(), 'I-NEW' ) && array( 'urm_paypal_held_checkout_check' ) === $GLOBALS['scheduled'], 'An unpaid return asks PayPal again shortly after' );

	$payment = array(
		'id'       => 'SALE1',
		'total'    => '20.00',
		'currency' => 'USD',
	);
	upgrade_state( $paid );
	$GLOBALS['order_complete_fails'] = true;
	security_assert( false === harness()->settle_first_payment_on_return( $GLOBALS['order'], $payment, 'I-NEW' ) && array( 'urm_paypal_held_checkout_check' ) === $GLOBALS['scheduled'], 'A payment that could not be recorded on return is tried again shortly after' );
	upgrade_state( $paid );
	$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;
	security_assert( true === harness()->settle_first_payment_on_return( $GLOBALS['order'], $payment, 'I-NEW' ) && array( 'I-NEW' ) === $GLOBALS['synced'] && isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A paid return leaves the awaiting marker to the sync that writes the first dates' );
	foreach ( array(
		'CANCELLED' => false,
		'ACTIVE'    => true,
	) as $ended_status => $kept ) {
		upgrade_state( $paid );
		$GLOBALS['order']['created_at']                            = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['remote_status']                                  = $ended_status;
		$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;
		harness()->settle_held_checkouts();
		security_assert( isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ) === $kept, "An unpaid checkout whose subscription is {$ended_status} " . ( $kept ? 'keeps waiting' : 'stops blocking the member' ) );
	}

	// The frontend cleanup keeps an upgrade that is only waiting for its payment.
	eval( 'namespace WPEverest\URMembership\Frontend; use WPEverest\URMembership\Admin\Repositories\MembersSubscriptionRepository; use WPEverest\URMembership\Admin\Repositories\MembersOrderRepository; use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService; class FrontendProbe {' . security_function( 'modules/membership/includes/Frontend/Frontend.php', 'clear_upgrade_data' ) . '}' );
	foreach ( array( true, false ) as $waiting ) {
		upgrade_state( $paid );
		$GLOBALS['user_meta']['urm_next_subscription_data']     = json_encode(
			array(
				'payment_method' => 'paypal',
				'order_id'       => 6,
			)
		);
		$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode(
			array(
				'status'  => 'active',
				'item_id' => 7,
			)
		);
		$GLOBALS['order']['created_at']                         = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		if ( $waiting ) {
			$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;
		}
		unset( $GLOBALS['user_meta']['urm_membership_process'] );
		( new WPEverest\URMembership\Frontend\FrontendProbe() )->clear_upgrade_data();
		$kept = ! isset( $GLOBALS['user_meta']['urm_membership_process'] );
		security_assert( $waiting ? $kept : ( ! $kept && ! isset( $GLOBALS['user_meta']['urm_membership_process']['upgrade'][7] ) ), $waiting ? 'An approved upgrade is kept while its payment clears' : 'An upgrade nobody approved no longer blocks the member' );
	}
}
