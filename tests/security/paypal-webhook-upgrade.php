<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a PayPal REST upgrade finishes from the subscription webhook when the buyer never returns to the site,
 * no paid checkout is fulfilled before PayPal reports a matching first payment, and an approved one-time order is captured without the buyer.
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
		public function update_subscription_data_for_renewal( $row = array(), $metas = array() ) {
			$GLOBALS['renewed'] = true;
			if ( isset( $GLOBALS['real_renewal'] ) ) {
				$GLOBALS['real_renewal']->update_subscription_data_for_renewal( $row, $metas ); } }
		public function has_clearing_paypal_payment( $id = 0, $except = '' ) {
			$GLOBALS['clearing_except'] = $except;
			return ! empty( $GLOBALS['clearing'] ); }
		public function cancel_clearing_paypal_checkouts( $id, $except = '' ) {
			$GLOBALS['checkouts_canceled'][] = $except;
			if ( isset( $GLOBALS['order_after_removal'] ) ) {
				$GLOBALS['latest_order'] = $GLOBALS['order_after_removal']; }
			$GLOBALS['clearing'] = ! empty( $GLOBALS['checkout_cancel_fails'] );
			return ! $GLOBALS['clearing']; }
		public static function clearing_cancel_failed_message() {
			return 'could not be canceled'; }
		public static function clearing_payment_message() {
			return 'Your last PayPal payment for this membership is still being processed.'; }
		public function is_user_membership_expired() {
			return ! empty( $GLOBALS['membership_expired'] ); }
		public function send_cancel_emails() {}
	}
}

namespace WPEverest\URMembership\Admin\Services\Stripe {
	class StripeService {
		public function get_subscription_state() {
			$GLOBALS['stripe_asked'] = true;
			return $GLOBALS['stripe_state'] ?? 'live'; }
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	function wp_json_encode( $value ) {
		return json_encode( $value ); }
	function get_user_meta( $user_id, $key, $single = false ) {
		$value = $GLOBALS['user_meta'][ $key ] ?? '';
		return $single ? $value : array_filter( (array) $value ); }
	function wp_schedule_single_event( $time, $hook, $args = array() ) {
		$GLOBALS['scheduled'][] = $args ? array( $hook, $args ) : $hook; }
	function get_userdata( $user_id ) {
		return (object) array(
			'ID'         => $user_id,
			'user_login' => 'member',
			'user_email' => 'member@example.com',
		); }
	function wp_cache_delete() {}
	function do_action() {}
	function esc_url_raw( $url ) {
		return $url; }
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
		return $GLOBALS['user_meta']['urm_membership_process'] ?? $GLOBALS['process']; }
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['user_meta'][ $key ] = $value; }
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['user_meta'][ $key ] ); }
	function is_wp_error( $value ) {
		return $value instanceof WP_Error; }
	class WP_Error {
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->message = $message;
			$this->data    = $data; }
		public function get_error_message() {
			return $this->message; }
		public function get_error_data() {
			return $this->data; }
	}
	class WP_Http {
		const NOT_FOUND            = 404;
		const UNPROCESSABLE_ENTITY = 422;
	}

	// The constants come from the real service so these doubles cannot drift.
	$service_source = file_get_contents( dirname( __DIR__, 2 ) . '/modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	$constants = '';
	foreach ( array( 'SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT', 'AMOUNT_TOLERANCE', 'WHOLE_UNIT_CURRENCIES', 'TERMINAL_STATUSES', 'SETTLED_SALE_STATES', 'UNSETTLED_SALE_STATES', 'PENDING_CHECKOUT_WINDOW', 'APPROVED_CHECKOUT_WINDOW', 'HELD_CHECKOUT_HOOK', 'HELD_CHECKOUT_BATCH', 'BACKFILL_WINDOW_OVERLAP', 'CHECKOUT_STARTED_META', 'HELD_CHECKOUT_RECHECK_DELAY', 'AWAITING_PAYMENT_META_PREFIX', 'SCHEDULED_SUBSCRIPTION_META_PREFIX', 'EXPECTED_CANCEL_META_PREFIX', 'SUBSCRIPTION_ROW_LOCK_PREFIX', 'CAPTURE_REVIEW_META', 'PLAN_SWITCHED_META', 'SCHEDULED_CAPTURE_META', 'ALREADY_CAPTURED_ISSUE' ) as $name ) {
		preg_match( "/const {$name} = [^;]+;/", $service_source, $constant );
		$constants .= $constant[0];
	}
	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; class NewPaypalService { public $orders_repository; public function __construct() { $this->orders_repository = new \OrderRows(); }' . $constants
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'get_order_checkout_meta' )
		. security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'get_checkout_age' )
		. 'public ' . security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'is_checkout_approved' )
		. 'public ' . security_function( 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php', 'is_usable_paypal_subscription' )
		. 'public function resume_checkout() { return $GLOBALS["resumed"]; } public function has_rest_credentials() { return true; } public function can_stop_replaced_subscription() { return $GLOBALS["can_stop"]; } public function cancel_scheduled_subscription_on_approval() { return true; } public function get_scheduled_subscription_details() { return array( "status" => "ACTIVE" ); } public function complete_switched_order( $id ) { $GLOBALS["switched_orders"][] = (int) $id; } }'
	);

	class SubscriptionRows {
		public function acquire_lock() {
			return empty( $GLOBALS['lock_refused'] ); }
		public function release_lock() {}
		public function get_subscription_data_by_subscription_id() {
			return $GLOBALS['row']; }
		public function get_subscription_data_by_member_and_membership_id() {
			return $GLOBALS['row']; }
		public function get_member_subscription() {
			return $GLOBALS['row']; }
		public function get_member_subscriptions() {
			return $GLOBALS['subscriptions'] ?? array( $GLOBALS['row'] ); }
		public function retrieve() {
			return $GLOBALS['row']; }
		public function cancel_subscription_by_id() {
			return $GLOBALS['cancel_result'] + array( 'message' => '' ); }
		public function get_subscription_by_subscription_id_meta() {
			return $GLOBALS['row']; }
		public function update_if_subscription_id_matches( $id, $data, $expected = null ) {
			// Like SQL, an empty string does not match a NULL column.
			if ( '' === $expected && null === ( $GLOBALS['row']['subscription_id'] ?? null ) ) {
				return 0; }
			return $this->update( $id, $data ); }
		public function update( $id, $data ) {
			if ( ! empty( $GLOBALS['row_write_fails'] ) ) {
				return false; }
			$GLOBALS['row'] = array_merge( $GLOBALS['row'], $data );
			return 1; }
	}

	class OrderRows {
		public function delete( $id ) {
			$GLOBALS['deleted_order']    = $id;
			$GLOBALS['deleted_orders'][] = $id;
			return 1; }
		public function retrieve() {
			return $GLOBALS['named_order'] ?? $GLOBALS['order']; }
		public function get_order_id_by_meta( $key, $value ) {
			return ( $GLOBALS['checkout_meta'][ $key ] ?? '' ) === $value ? $GLOBALS['order']['ID'] : 0; }
		public function get_single_membership_by_ID( $id = 0 ) {
			return isset( $GLOBALS['plans'][ $id ] ) ? array( 'meta_value' => json_encode( array( 'type' => $GLOBALS['plans'][ $id ] ) ) ) : array(); }
		public function get_latest_completed_order_by_subscription_and_item() {
			return $GLOBALS['replaced_order'] ?? array(); }
		public function get_pending_paypal_orders_by_subscription() {
			return 'pending' === $GLOBALS['order']['status'] ? array( $GLOBALS['order'] ) : array(); }
		public function get_latest_gateway_order() {
			return $GLOBALS['gateway_order'] ?? array(); }
		public function get_order_by_transaction_id() {
			return array(); }
		public function get_pending_order_for_item() {
			return 'pending' === $GLOBALS['order']['status'] ? $GLOBALS['order'] : array(); }
		public function get_pending_paypal_checkout_orders( $since, $after_id, $limit ) {
			$orders = $GLOBALS['waiting_orders'] ?? array( $GLOBALS['order'] );
			return array_slice(
				array_filter(
					$orders,
					static function ( $order ) use ( $after_id ) {
						return 'pending' === $order['status'] && $order['ID'] > $after_id; }
				),
				0,
				$limit
			); }
		public function get_all_delayed_orders() {
			return array(
				array(
					'order_id' => 6,
					'sub_data' => $GLOBALS['user_meta']['urm_next_subscription_data'],
				),
			); }
		public function delete_order_meta() {}
		public function get_order_metas() {
			return array( 'meta_key' => 'delayed_until' ); }
		public function update_order_meta( $meta ) {
			$GLOBALS['checkout_meta'][ $meta['meta_key'] ] = $meta['meta_value'];
			return 1; }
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
		. 'private function get_paypal_rest_credentials() { return array( "email" => $GLOBALS["paypal_email"] ?? "" ); }'
		. 'private function get_paypal_subscription_transactions( $id = "", $options = array(), $age = 0 ) { $GLOBALS["asked_age"] = $age; return $GLOBALS["transactions"]; } private function cancel_scheduled_subscription_on_approval() { return true; }'
		. 'private function send_payment_success_email() { $GLOBALS["emails"][] = true; }'
		. 'private function cancel_replaced_subscription( $member_id, $row ) { $GLOBALS["replaced_cancels"][] = $member_id; }'
		. 'private function get_paypal_sale_details() { return $GLOBALS["sale"]; }'
		. 'private function get_paypal_order_details() { return $GLOBALS["paypal_order"]; }'
		. 'private function capture_paypal_order( $id ) { $GLOBALS["captured"][] = $id; return $GLOBALS["capture_result"]; }'
		. 'public ' . security_function( $source, 'settle_one_time_order' )
		. security_function( $source, 'settle_locked_one_time_order' )
		. security_function( $source, 'is_one_time_order_awaited' )
		. security_function( $source, 'complete_one_time_order' )
		. security_function( $source, 'is_capture_valid_for_order' )
		. 'public ' . security_function( $source, 'is_returnable_order_status' )
		. 'public ' . security_function( $source, 'handle_order_webhook_event' )
		. 'private function set_order_checkout_meta( $order_id, $key, $value ) { if ( ! empty( $GLOBALS["meta_write_fails"] ) ) { return false; } $GLOBALS["checkout_meta"][ $key ] = $value; return true; }'
		. 'public function has_rest_credentials() { return empty( $GLOBALS["no_credentials"] ); }'
		. 'private function sync_subscription_from_paypal( $id ) { $GLOBALS["synced"][] = $id; return true; }'
		. 'public ' . security_function( $source, 'settle_held_checkouts' )
		. 'public ' . security_function( $source, 'resume_checkout' )
		. security_function( $source, 'settle_held_checkout' )
		. security_function( $source, 'is_checkout_subscription' )
		. security_function( $source, 'is_order_of_event' )
		. security_function( $source, 'is_awaiting_first_payment' )
		. security_function( $source, 'finish_unbilled_checkout' )
		. security_function( $source, 'extract_paypal_approval_url' )
		. 'public ' . security_function( $source, 'run_missed_subscription_backfill' )
		. security_function( $source, 'backfill_window_start' )
		. security_function( $source, 'backfill_write_succeeded' )
		. security_function( $source, 'map_paypal_subscription_status' )
		. 'private function get_paypal_webhook_events( $type ) { return "BILLING.SUBSCRIPTION.ACTIVATED" === $type ? array( array( "event_type" => $type, "resource" => array( "id" => $GLOBALS["row"]["subscription_id"], "status" => "ACTIVE" ) ) ) : array(); }'
		. security_function( $source, 'is_checkout_awaited' )
		. security_function( $source, 'is_checkout_approved' )
		. security_function( $source, 'get_checkout_age' )
		. security_function( $source, 'is_renewal_order' )
		. security_function( $source, 'is_upgrade_order' )
		. 'private function get_paypal_subscription() { $remote = $GLOBALS["remote_status"] ?? "ACTIVE"; return is_object( $remote ) ? $remote : array( "status" => $remote, "custom_id" => "8-9-7-3-6", "links" => array( array( "rel" => "approve", "href" => "https://paypal.test/first" ) ) ); }'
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
		. 'public ' . security_function( $source, 'handle_subscription_sale_webhook_event' )
		. security_function( $source, 'get_pending_order_of_subscription' )
		. 'private function record_subscription_sale_once( $row, $transaction_id ) { $GLOBALS["recorded"][] = $transaction_id; return array( "ID" => 11 ); }'
		. security_function( $source, 'handle_subscription_webhook_event' )
		. security_function( $source, 'process_subscription_webhook_event' )
		. security_function( $source, 'is_current_paypal_subscription' )
		. security_function( $source, 'is_replaced_subscription' )
		. security_function( $source, 'is_recurring_row' )
		. security_function( $source, 'has_pending_paypal_checkout' )
		. security_function( $source, 'is_pending_upgrade' )
		. security_function( $source, 'get_order_checkout_meta' )
		. security_function( $source, 'parse_custom_id' )
		. '}'
	);

	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\SubscriptionService; use WPEverest\URMembership\Admin\Services\Stripe\StripeService; use WPEverest\URM\Mollie\Services\PaymentService as MollieService; class UpgradeHarness { public $subscription_repository, $orders_repository; const AWAITING_PAYMENT_META_PREFIX = "urm_paypal_awaiting_payment_"; const SUBSCRIPTION_ROW_LOCK_PREFIX = "urm_sub_row_"; const SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT = 5;'
		. 'private function get_paypal_rest_credentials() { return array(); }'
		. 'private function get_paypal_subscription() { return is_object( $GLOBALS["remote_status"] ) ? $GLOBALS["remote_status"] : array( "status" => $GLOBALS["remote_status"] ); }'
		. security_function( $source, 'is_paypal_subscription_stopped' )
		. 'private function cancel_scheduled_subscription_on_approval() { return true; }'
		. security_function( $source, 'handle_upgrade_for_paypal' )
		. security_function( $source, 'is_old_subscription_stopped' )
		. security_function( $source, 'get_replaced_order' )
		. security_function( $source, 'get_gateway_order' )
		. security_function( $source, 'can_stop_replaced_subscription' )
		. security_function( $source, 'bills_nothing' )
		. security_function( $source, 'get_order_checkout_meta' )
		. 'public $members_orders_repository; private function cancel_subscription( $order, $subscription ) { $GLOBALS["paypal_canceled"][] = $subscription["subscription_id"]; return $GLOBALS["cancel_result"]; } public '
		. security_function( $source, 'cancel_checkout' )
		. security_function( $source, 'cancel_one_time_checkout' )
		. security_function( $source, 'remove_canceled_checkout' )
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
		unset( $GLOBALS['meta_write_fails'], $GLOBALS['no_credentials'], $GLOBALS['renewed'], $GLOBALS['remote_status'], $GLOBALS['upgrade_fails'], $GLOBALS['order_complete_fails'], $GLOBALS['row_write_fails'], $GLOBALS['replaced_order'], $GLOBALS['gateway_order'], $GLOBALS['waiting_orders'] );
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

	// Only the PayPal subscription an unpaid order waits for may settle it, even when another one of the member is approved or paid.
	$waiting = array(
		'pending' => array(
			'status'          => 'pending',
			'subscription_id' => '',
			'item_id'         => 8,
		),
		'active'  => array( 'item_id' => 8 ),
	);
	foreach ( $waiting as $row_status => $change ) {
		foreach ( array( array(), $txn( 'COMPLETED', '20.00' ) ) as $transactions ) {
			upgrade_state(
				$paid + array(
					'process'      => array(),
					'checkout_id'  => 'I-SECOND',
					'transactions' => $transactions,
				)
			);
			$GLOBALS['row']    = array_merge( $GLOBALS['row'], $change );
			$GLOBALS['logged'] = array();
			$before            = $GLOBALS['row'];
			security_assert( true === activated() && 'pending' === $GLOBALS['order']['status'] && $before === $GLOBALS['row'] && array() === $GLOBALS['granted'], "Activation of another PayPal subscription changes nothing on a {$row_status} membership" );
			security_assert( in_array( 'log_error', $GLOBALS['logged'], true ), "Activation of another PayPal subscription on a {$row_status} membership is logged for the site owner" );
		}
	}
	upgrade_state( $paid + array( 'process' => array() ) );
	$GLOBALS['order']['user_id'] = 10;
	$before                      = $GLOBALS['row'];
	security_assert( true === activated() && 'pending' === $GLOBALS['order']['status'] && $before === $GLOBALS['row'] && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'Activation that names an unpaid order of another member changes nothing' );

	upgrade_state( $paid + array( 'process' => array() ) );
	$GLOBALS['row'] = array_merge( $GLOBALS['row'], $waiting['pending'] );
	security_assert( true === activated( '8-9-0-3-0' ) && 'pending' === $GLOBALS['order']['status'] && 'pending' === $GLOBALS['row']['status'], 'Activation that names no order does not fulfill the unpaid one' );

	// The running subscription reports in while the renewal order of the same plan is still unpaid.
	upgrade_state( $paid + array( 'process' => array( 'renew' => array( 8 ) ) ) );
	$GLOBALS['row'] = array_merge(
		$GLOBALS['row'],
		array(
			'item_id'         => 8,
			'subscription_id' => 'I-NEW',
		)
	);
	$GLOBALS['checkout_meta']['urm_paypal_subscription_paypal_id'] = 'I-RENEWAL';
	$harness = harness();
	$method  = new ReflectionMethod( $harness, 'handle_subscription_webhook_event' );
	$method->setAccessible( true );
	$GLOBALS['named_order'] = array_merge( $GLOBALS['order'], array( 'status' => 'completed' ) );
	$running                = array(
		'id'        => 'I-NEW',
		'custom_id' => '8-9-0-3-5',
	);
	security_assert( true === $method->invoke( $harness, 'BILLING.SUBSCRIPTION.UPDATED', $running ) && 'pending' === $GLOBALS['order']['status'], 'An event of the running subscription does not complete an unpaid renewal' );
	unset( $GLOBALS['named_order'] );

	// The hourly replay of PayPal events follows the same rule.
	foreach ( array(
		'I-NEW'     => 'pending',
		'I-RENEWAL' => 'active',
	) as $waits_for => $expected_row ) {
		upgrade_state( $paid + array( 'checkout_id' => $waits_for ) );
		$GLOBALS['row'] = array_merge( $GLOBALS['row'], array_merge( $waiting['pending'], array( 'subscription_id' => 'I-NEW' ) ) );
		harness()->run_missed_subscription_backfill( time() - 60, time() );
		security_assert( $expected_row === $GLOBALS['row']['status'] && 'pending' === $GLOBALS['order']['status'], "A replayed activation leaves the order unpaid and the membership {$expected_row} when the order waits for {$waits_for}" );
	}

	// PayPal reports the replaced or failed subscription as ended while the new one is being paid.
	upgrade_state( $paid );
	$GLOBALS['row']['status'] = 'canceled';
	security_assert( true === sale( '20.00' ) && 'active' === $GLOBALS['row']['status'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'A paid upgrade is applied after its old subscription was reported as ended' );
	foreach ( array(
		6  => 'completed',
		77 => 'pending',
	) as $latest_id => $expected_order ) {
		upgrade_state( $paid + array( 'process' => array() ) );
		$GLOBALS['row']          = array_merge(
			$GLOBALS['row'],
			array(
				'status'          => 'canceled',
				'item_id'         => 8,
				'subscription_id' => 'I-FAILED',
			)
		);
		$GLOBALS['latest_order'] = array(
			'ID'      => $latest_id,
			'item_id' => 8,
			'status'  => 'completed',
		);
		sale( '20.00' );
		security_assert( $expected_order === $GLOBALS['order']['status'], 'A payment for a membership ended by another PayPal subscription leaves the order ' . $expected_order . ' when ' . ( 6 === $latest_id ? 'it is the latest attempt' : 'a newer order exists' ) );
	}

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
	// An ID kept after a failed cancel is stopped through the gateway that issued it before the next upgrade goes on.
	foreach ( array(
		'I-OLD'        => array( 'paypal', false ),
		'sub_leftover' => array( 'stripe', true ),
	) as $leftover_id => list( $gateway, $finishes ) ) {
		$user_state( $stop, 'ACTIVE' );
		$previous                    = json_decode( $GLOBALS['user_meta']['urm_previous_subscription_data'], true );
		$previous['subscription_id'] = $leftover_id;
		$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode( $previous );
		$GLOBALS['replaced_order']                              = array( 'payment_method' => 'free' );
		$GLOBALS['gateway_order']                               = array( 'payment_method' => $gateway );
		security_assert( $upgrade( true ) === $finishes && $gateway === $GLOBALS['canceled_through'], "The leftover {$leftover_id} of a free plan is stopped through {$gateway}" );
	}
	$user_state( $stop, 'ACTIVE' );
	$GLOBALS['replaced_order'] = array(
		'payment_method' => 'bank',
		'order_type'     => 'paid',
	);
	security_assert( false === $upgrade( true ) && 'paypal' === $GLOBALS['canceled_through'], 'A PayPal subscription left on a plan paid another way is stopped at PayPal' );
	$user_state( 'throws', 'ACTIVE' );
	$GLOBALS['replaced_order'] = array( 'payment_method' => 'free' );
	$GLOBALS['gateway_order']  = array( 'payment_method' => 'mollie' );
	security_assert( true === $upgrade( false ), 'A leftover ID whose gateway throws does not end the request' );
	$user_state( 'throws', 'ACTIVE' );
	security_assert( false === $upgrade( true ) && isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ), 'A gateway that throws while canceling keeps the upgrade for a retry' );

	// Moving to a free plan drops the gateway ID, unless the subscription behind it could not be stopped.
	$GLOBALS['plans'] = array(
		7 => 'subscription',
		8 => 'free',
	);
	$move_to_free     = function ( $canceled, $gateway = 'free', $scheduled_id = '', $row = array() ) {
		upgrade_state();
		$GLOBALS['row'] = array_merge( $GLOBALS['row'], $row );
		$GLOBALS['user_meta']['urm_scheduled_paypal_subscription_3'] = $scheduled_id;
		$GLOBALS['cancel_result']                                    = array( 'status' => $canceled );
		$GLOBALS['user_meta']['urm_next_subscription_data']          = json_encode(
			array(
				'membership'            => 8,
				'current_membership_id' => 7,
				'member_id'             => 9,
				'subscription_id'       => 3,
				'order_id'              => 6,
				'payment_method'        => $gateway,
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
	$move_to_free( true, 'paypal', 'I-NEW' );
	security_assert( 'pending' === $GLOBALS['row']['status'] && 60 > time() - (int) ( $GLOBALS['checkout_meta']['urm_paypal_checkout_started_at'] ?? 0 ), 'A scheduled PayPal plan waits for its first payment from the day it starts' );
	$move_to_free( true, 'paypal', 'I-NEW', array( 'subscription_id' => null ) );
	security_assert( 8 === $GLOBALS['row']['item_id'], 'A member who paid once, with no stored PayPal ID, still moves on the switch date' );
	foreach ( array(
		''      => 'I-OLD',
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
	security_assert( false === harness()->settle_first_payment_on_return( $GLOBALS['order'], array(), 'I-NEW' ) && array( array( 'urm_paypal_held_checkout_check', array( 0 ) ) ) === $GLOBALS['scheduled'], 'An unpaid return asks PayPal again shortly after' );

	$payment = array(
		'id'       => 'SALE1',
		'total'    => '20.00',
		'currency' => 'USD',
	);
	upgrade_state( $paid );
	$GLOBALS['order_complete_fails'] = true;
	security_assert( false === harness()->settle_first_payment_on_return( $GLOBALS['order'], $payment, 'I-NEW' ) && array( array( 'urm_paypal_held_checkout_check', array( 0 ) ) ) === $GLOBALS['scheduled'], 'A payment that could not be recorded on return is tried again shortly after' );
	upgrade_state( $paid );
	$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;
	security_assert( true === harness()->settle_first_payment_on_return( $GLOBALS['order'], $payment, 'I-NEW' ) && array( 'I-NEW' ) === $GLOBALS['synced'] && isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A paid return leaves the awaiting marker to the sync that writes the first dates' );

	// The settlement may already have written the dates PayPal reports; the marker is cleared then too.
	eval(
		'class SyncProbe { const AWAITING_PAYMENT_META_PREFIX = "urm_paypal_awaiting_payment_"; public $members_subscription_repository; private function get_paypal_rest_credentials() { return array(); } private function get_paypal_subscription() { return array( "status" => "ACTIVE", "billing_info" => array( "next_billing_time" => "2099-01-01T10:00:00Z" ) ); } private function later_date( $a, $b ) { return max( $a, $b ); } public ' . security_function( $source, 'is_usable_paypal_subscription' ) . ' public '
		. str_replace( 'TableList::subscriptions_table()', '"subscriptions"', security_function( $source, 'sync_subscription_from_paypal' ) ) . '}'
		. 'class SyncRows { public $last_error = ""; public $row = array(); public $changed = 0; public function wpdb() { return $this; } public function prepare( $sql ) { return $sql; } public function query() { return $this->changed; }'
		. ' public function get_subscription_by_subscription_id_meta() { return array( "status" => "active" ) + $this->row; } public function get_subscription_data_by_subscription_id() { return $this->row; } }'
	);
	$sync                                  = new SyncProbe();
	$sync->members_subscription_repository = new SyncRows();
	foreach ( array(
		array( 'active', 'I-NEW', false ),
		array( 'canceled', 'I-NEW', true ),
		array( 'active', 'I-OTHER', true ),
	) as list( $row_status, $row_paypal_id, $kept ) ) {
		$sync->members_subscription_repository->row = array(
			'ID'                => 5,
			'user_id'           => 9,
			'item_id'           => 8,
			'billing_cycle'     => 'month',
			'expiry_date'       => '2099-01-01 10:00:00',
			'next_billing_date' => '2099-01-01 10:00:00',
			'status'            => $row_status,
			'subscription_id'   => $row_paypal_id,
		);

		$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;
		security_assert( true === $sync->sync_subscription_from_paypal( 'I-NEW' ) && isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ) === $kept, "A sync that changes nothing on a {$row_status} membership with {$row_paypal_id} " . ( $kept ? 'keeps' : 'clears' ) . ' the awaiting marker' );
	}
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

	// A link given out again restarts the wait, however old the order is.
	upgrade_state( $paid + array( 'transactions' => $txn( 'COMPLETED', '20.00' ) ) );
	$GLOBALS['order']['created_at']                             = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
	$GLOBALS['checkout_meta']['urm_paypal_checkout_started_at'] = (string) ( time() - 3600 );
	harness()->settle_held_checkouts();
	security_assert( 'completed' === $GLOBALS['order']['status'], 'An old order paid through a link renewed today is finished' );

	// A full batch is followed by another run that starts after it.
	upgrade_state( $paid );
	$GLOBALS['waiting_orders'] = array();
	for ( $id = 1; $id <= 26; $id++ ) {
		$GLOBALS['waiting_orders'][] = array_merge( $GLOBALS['order'], array( 'ID' => $id ) );
	}
	harness()->settle_held_checkouts();
	security_assert( array( array( 'urm_paypal_held_checkout_check', array( 25 ) ) ) === $GLOBALS['scheduled'], 'A full batch continues in another run' );
	$GLOBALS['scheduled'] = array();
	harness()->settle_held_checkouts( 25 );
	security_assert( array() === $GLOBALS['scheduled'], 'The last batch ends the check' );

	// Logging in during a checkout looks at the PayPal subscription that is already there.
	$resume = function ( $remote_status, $transactions = array(), $age = 3600 ) use ( $paid ) {
		upgrade_state( $paid + array( 'transactions' => $transactions ) );
		$GLOBALS['order']['created_at'] = gmdate( 'Y-m-d H:i:s', time() - $age );
		$GLOBALS['remote_status']       = $remote_status;
		if ( is_wp_error( $transactions ) ) {
			$GLOBALS['transactions'] = $transactions;
		}
		return harness()->resume_checkout( $GLOBALS['order'] );
	};
	$http   = function ( $status ) {
		return new WP_Error( 'paypal_rest_request_failed', '', array( 'status' => $status ) );
	};
	$open   = $resume( 'APPROVAL_PENDING' );
	security_assert( 'open' === $open['status'] && 'https://paypal.test/first' === $open['url'] && 'I-NEW' === $GLOBALS['checkout_meta']['urm_paypal_subscription_paypal_id'], 'A checkout nobody approved yet keeps its link and its PayPal subscription' );
	security_assert( ! empty( $GLOBALS['checkout_meta']['urm_paypal_checkout_started_at'] ), 'Giving the link out again restarts the wait for its payment' );
	security_assert( 'approved' === $resume( 'ACTIVE' )['status'] && 6 === $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] && 'pending' === $GLOBALS['order']['status'], 'An approved checkout without a payment is held, not replaced' );
	security_assert( 'paid' === $resume( 'ACTIVE', $txn( 'COMPLETED', '20.00' ) )['status'] && 'completed' === $GLOBALS['order']['status'], 'A checkout found paid at login is finished' );
	foreach ( array( 'CANCELLED', 'EXPIRED', 'SUSPENDED' ) as $ended ) {
		security_assert( 'none' === $resume( $ended )['status'], "A {$ended} checkout may be replaced" );
	}
	security_assert( 'none' === $resume( $http( 404 ) )['status'], 'A checkout PayPal no longer has may be replaced' );
	security_assert( 'unknown' === $resume( $http( 500 ) )['status'], 'A checkout PayPal cannot be asked about is not replaced' );
	security_assert( 'unknown' === $resume( $http( 500 ), array(), 20 * DAY_IN_SECONDS )['status'], 'An old checkout PayPal cannot be asked about is not replaced either' );
	security_assert( 'paid' === $resume( 'ACTIVE', $txn( 'COMPLETED', '20.00' ), 40 * DAY_IN_SECONDS )['status'] && 40 * DAY_IN_SECONDS <= $GLOBALS['asked_age'], 'A payment missed weeks ago is looked for from the start of its checkout' );
	security_assert( 'review' === $resume( 'ACTIVE', $txn( 'COMPLETED', '1.00' ) )['status'], 'A payment that cannot finish the order is not reported as still clearing' );
	security_assert( 'review' === $resume( 'ACTIVE', array(), 11 * DAY_IN_SECONDS )['status'], 'A checkout is not reported as still clearing forever' );
	security_assert( 'paid' === $resume( 'ACTIVE', $txn( 'PARTIALLY_REFUNDED', '20.00' ) )['status'], 'A first payment that was partly refunded since still counts' );

	security_assert( 'unknown' === $resume( 'ACTIVE', $http( 500 ) )['status'], 'An approved checkout whose payments cannot be read is not reported as clearing' );
	upgrade_state( $paid );
	$GLOBALS['no_credentials'] = true;
	security_assert( 'unknown' === harness()->resume_checkout( $GLOBALS['order'] )['status'], 'A started checkout is not replaced while the PayPal credentials are missing' );
	upgrade_state( $paid + array( 'checkout_id' => '' ) );
	$GLOBALS['meta_write_fails'] = true;
	security_assert( false === activated() && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A hold whose PayPal ID could not be stored is retried' );

	// A checkout that charges nothing up front is finished by its approval, as PayPal's own event does.
	$unbilled = function ( $order, $row = array(), $meta = array(), $checkout_meta = array() ) use ( $paid ) {
		upgrade_state( array( 'order' => $order + $paid['order'] ) + $paid );
		$GLOBALS['row']           = array_merge( $GLOBALS['row'], $row );
		$GLOBALS['user_meta']     = array_merge( $GLOBALS['user_meta'], $meta );
		$GLOBALS['checkout_meta'] = array_merge( $GLOBALS['checkout_meta'], $checkout_meta );
		return harness()->resume_checkout( $GLOBALS['order'] )['status'];
	};
	$signup   = array(
		'item_id'         => 8,
		'status'          => 'pending',
		'subscription_id' => '',
	);
	foreach ( array(
		'trial'       => array( 'trial_status' => 'on' ),
		'full coupon' => array( 'total_amount' => 0 ),
	) as $label => $order ) {
		security_assert( 'paid' === $unbilled( $order, $signup ) && 'completed' === $GLOBALS['order']['status'] && 'I-NEW' === $GLOBALS['row']['subscription_id'], "An approved {$label} signup is finished at login" );
	}
	$unbilled( array( 'trial_status' => 'on' ), $signup );
	security_assert( 'trial' === $GLOBALS['row']['status'], 'A trial finished at login is a trial' );
	security_assert( 'paid' === $unbilled( array( 'total_amount' => 0 ) ) && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'An approved upgrade with a full coupon is applied at login' );
	upgrade_state(
		array(
			'process' => array( 'upgrade' => array() ),
			'order'   => array( 'total_amount' => 0 ),
		)
	);
	security_assert( 'paid' === harness()->resume_checkout( $GLOBALS['order'] )['status'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'An approved upgrade is applied after a page load released its in-progress flag' );
	upgrade_state(
		array(
			'process' => array( 'upgrade' => array() ),
			'order'   => array( 'total_amount' => 0 ),
		)
	);
	$GLOBALS['user_meta']['urm_next_subscription_data'] = json_encode( array( 'order_id' => 77 ) );
	security_assert( 'review' === harness()->resume_checkout( $GLOBALS['order'] )['status'] && 'I-OLD' === $GLOBALS['row']['subscription_id'] && array() === $GLOBALS['upgraded'], 'An upgrade replaced by a newer one is not half applied' );
	security_assert( 'paid' === $unbilled( array( 'total_amount' => 0 ), $signup ) && array( 'I-NEW' ) === $GLOBALS['synced'] && 6 === $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'], 'A full coupon signup gets its dates from PayPal' );
	$scheduled = array( 'urm_scheduled_paypal_subscription_3' => 'I-NEW' );
	security_assert( 'paid' === $unbilled( array(), array(), $scheduled, array( 'delayed_until' => '2099-01-01' ) ) && 'pending' === $GLOBALS['order']['status'] && 'I-OLD' === $GLOBALS['row']['subscription_id'], 'An approved scheduled change does not keep the member out of the current plan' );

	// An event that names no order, about the subscription the membership already runs on, is not held back by an abandoned checkout.
	$reactivated = function ( $latest_order, $checkout_id, $row_status ) use ( $paid ) {
		upgrade_state( $paid + array( 'checkout_id' => $checkout_id ) );
		$GLOBALS['row']['subscription_id'] = 'I-NEW';
		$GLOBALS['row']['status']          = $row_status;
		$GLOBALS['latest_order']           = array_merge( $GLOBALS['order'], $latest_order );
		activated( '7-9-0-3' );
		return $GLOBALS['row']['status'];
	};
	security_assert( 'active' === $reactivated( array(), 'I-ABANDONED', 'canceled' ) && 'pending' === $GLOBALS['order']['status'], 'A resumed subscription restores access next to an abandoned checkout' );
	security_assert( 'active' === $reactivated( array( 'payment_method' => 'bank' ), '', 'canceled' ) && '' === $GLOBALS['checkout_meta']['urm_paypal_subscription_paypal_id'], 'A resumed subscription leaves an unpaid bank order alone' );
	security_assert( 'pending' === $reactivated( array(), '', 'pending' ), 'A membership that was never paid still waits for its payment' );
	upgrade_state( $paid + array( 'checkout_id' => '' ) );
	$GLOBALS['row']                     = array_merge( $GLOBALS['row'], $signup );
	$GLOBALS['order']['payment_method'] = 'bank';
	activated( '8-9-0-3' );
	security_assert( 'pending' === $GLOBALS['row']['status'] && '' === $GLOBALS['checkout_meta']['urm_paypal_subscription_paypal_id'], 'A PayPal approval does not start a membership that waits for a bank transfer' );

	// The marker of a paid order does not hold back the member's later events.
	upgrade_state( array( 'order' => array_merge( $paid['order'], array( 'status' => 'completed' ), array( 'transaction_id' => 'SALE1' ) ) ) );
	$GLOBALS['row']['subscription_id']                         = 'I-NEW';
	$GLOBALS['row']['status']                                  = 'canceled';
	$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;
	activated();
	security_assert( 'active' === $GLOBALS['row']['status'], 'A marker left on a paid order does not keep a resumed subscription from restoring access' );

	// A signup gets its first dates from PayPal, whichever way its payment is found.
	upgrade_state( $paid );
	$GLOBALS['row'] = array_merge( $GLOBALS['row'], $signup );
	security_assert( true === sale( '20.00' ) && 6 === ( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ?? 0 ), 'A paid signup asks the sync for its first dates' );
	upgrade_state( $paid );
	security_assert( true === sale( '20.00' ) && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A paid upgrade keeps the dates of the plan switch' );

	// Payments are looked for from the start of an old checkout, and never less than the waiting period back.
	eval(
		'class LookupProbe { const APPROVED_CHECKOUT_WINDOW = 10 * DAY_IN_SECONDS; private function paypal_rest_request( $method, $path ) { parse_str( (string) parse_url( $path, PHP_URL_QUERY ), $query ); return time() - strtotime( $query["start_time"] ); } public '
		. security_function( $source, 'get_paypal_subscription_transactions' ) . '}'
	);
	foreach ( array(
		0  => 11,
		40 => 41,
	) as $age => $days ) {
		security_assert( (int) round( ( new LookupProbe() )->get_paypal_subscription_transactions( 'I-NEW', array(), $age * DAY_IN_SECONDS ) / DAY_IN_SECONDS ) === $days, "A checkout of {$age} days is looked up {$days} days back" );
	}

	// No second checkout is started while the payment of an approved one is on its way.
	eval(
		'namespace WPEverest\URMembership\Admin\Services; use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService; class OrderService {} class SecondCheckout { public $orders_repository, $subscription_repository, $members_subscription_repository, $membership_repository; public $went_on = false; private function can_upgrade() { return array( "status" => true ); } public function __get( $name ) { $this->went_on = true; throw new \RuntimeException( "went on" ); } '
		. 'public ' . security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'upgrade_membership_under_lock' )
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'renew_membership' )
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'has_clearing_paypal_payment' )
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'clearing_payment_message' ) . '}'
	);
	foreach ( array( 'renewal', 'upgrade' ) as $kind ) {
		upgrade_state( $paid );
		$GLOBALS['order']['created_at']                            = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['latest_order']                                   = array(
			'ID'             => 7,
			'payment_method' => 'bank',
			'status'         => 'pending',
		);
		$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] = 6;

		$second                                  = new WPEverest\URMembership\Admin\Services\SecondCheckout();
		$second->orders_repository               = new OrderRows();
		$second->subscription_repository         = new SubscriptionRows();
		$second->members_subscription_repository = new SubscriptionRows();
		$answer                                  = 'renewal' === $kind
			? $second->renew_membership( get_userdata( 9 ), 'paypal', 7, 0 )
			: $second->upgrade_membership_under_lock( array( 'current_subscription_id' => 3 ) );
		security_assert( false === $answer['response']['status'] && false !== strpos( $answer['response']['message'], 'still being processed' ), "A {$kind} waits while the last PayPal payment is clearing" );
		security_assert( false === $second->has_clearing_paypal_payment( 3, 'I-NEW' ) && true === $second->has_clearing_paypal_payment( 3, 'I-OLD' ), 'Only a checkout for another PayPal subscription counts against a cancel' );
	}

	// A one-time order is captured by the server when the buyer approved it and never came back.
	$capture_of = function ( $status, $total = '20.00', $payee = '' ) {
		return array(
			'status'         => 'COMPLETED',
			'purchase_units' => array(
				array(
					'payee'    => array( 'email_address' => $payee ),
					'payments' => array(
						'captures' => array(
							array(
								'id'     => 'CAP1',
								'status' => $status,
								'amount' => array(
									'value'         => $total,
									'currency_code' => 'USD',
								),
							),
						),
					),
				),
			),
		);
	};
	$approved   = array( 'status' => 'APPROVED' );
	/** Member 9 buys plan 8 once through PayPal order PO-1 and never returns. */
	$one_time = function ( $remote, $captured_as, $row = array(), $order = array() ) {
		upgrade_state(
			array(
				'checkout_id' => '',
				'amount'      => '20.00',
				'process'     => array(),
				'order'       => $order + array(
					'order_type' => 'paid',
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
		$GLOBALS['row']                                  = array_merge(
			$GLOBALS['row'],
			$row + array(
				'item_id'         => 8,
				'status'          => 'pending',
				'subscription_id' => '',
			)
		);
		$GLOBALS['checkout_meta']['urm_paypal_order_id'] = 'PO-1';
		$GLOBALS['user_meta']                            = array();
		$GLOBALS['plans']                                = array( 8 => 'paid' );
		$GLOBALS['paypal_order']                         = $remote;
		$GLOBALS['capture_result']                       = $captured_as;
		$GLOBALS['captured']                             = array();
		$GLOBALS['logged']                               = array();
	};
	$settle   = function ( $unattended = true ) {
		return harness()->settle_one_time_order( $GLOBALS['order'], $unattended );
	};

	$one_time( $approved, $capture_of( 'COMPLETED' ) );
	harness()->settle_held_checkouts();
	security_assert( array( 'PO-1' ) === $GLOBALS['captured'] && 'completed' === $GLOBALS['order']['status'] && 'CAP1' === $GLOBALS['order']['transaction_id'], 'The scheduled check captures an approved one-time order' );
	security_assert( 'active' === $GLOBALS['row']['status'] && array( 9 ) === $GLOBALS['granted'] && 1 === count( $GLOBALS['emails'] ), 'The captured order activates the membership, grants the role and sends the receipt' );
	security_assert( 'paid' === $settle() && array( 'PO-1' ) === $GLOBALS['captured'] && 1 === count( $GLOBALS['emails'] ), 'An order already completed is not captured or fulfilled again' );

	foreach ( array( 'CREATED', 'PAYER_ACTION_REQUIRED', 'VOIDED' ) as $unapproved ) {
		$one_time( array( 'status' => $unapproved ), $capture_of( 'COMPLETED' ) );
		security_assert( 'none' === $settle() && array() === $GLOBALS['captured'] && 'pending' === $GLOBALS['order']['status'], "A {$unapproved} order is not captured" );
	}

	$one_time( $capture_of( 'COMPLETED' ), array() );
	security_assert( 'paid' === $settle() && array() === $GLOBALS['captured'] && 'completed' === $GLOBALS['order']['status'], 'An order captured earlier but never recorded is completed without a second capture' );

	$one_time( $capture_of( 'COMPLETED', '20.00', 'account@example.com' ), array() );
	$GLOBALS['paypal_email'] = 'settings@example.com';
	security_assert( 'paid' === $settle() && 'completed' === $GLOBALS['order']['status'], 'An earlier capture is not held back because the settings name another address' );
	unset( $GLOBALS['paypal_email'] );

	foreach ( array(
		'a newer order exists'           => array( array(), array( 'ID' => 7 ) ),
		'the membership is canceled'     => array( array( 'status' => 'canceled' ), array() ),
		'the membership is already paid' => array( array( 'status' => 'active' ), array() ),
		'another plan took its place'    => array( array( 'item_id' => 7 ), array() ),
	) as $label => list( $row, $latest ) ) {
		$one_time( $approved, $capture_of( 'COMPLETED' ), $row );
		$GLOBALS['latest_order'] = array_merge( $GLOBALS['order'], $latest );
		security_assert( 'none' === $settle() && array() === $GLOBALS['captured'] && 'pending' === $GLOBALS['order']['status'], "Nobody is charged without the buyer present when {$label}" );
		security_assert( in_array( 'log_error', $GLOBALS['logged'], true ), "The uncaptured order is logged when {$label}" );
	}
	$one_time( $approved, $capture_of( 'COMPLETED' ) );
	$GLOBALS['plans'] = array();
	security_assert( 'none' === $settle() && array() === $GLOBALS['captured'], 'Nobody is charged for a plan that no longer exists' );

	$one_time( $approved, $capture_of( 'COMPLETED' ) );
	$GLOBALS['latest_order'] = array( 'ID' => 7 );
	security_assert( 'paid' === $settle( false ) && array( 'PO-1' ) === $GLOBALS['captured'], 'The buyer on the return page is captured as before' );

	foreach ( array( 'active', 'expired' ) as $status ) {
		$one_time( $approved, $capture_of( 'COMPLETED' ), array( 'status' => $status ) );
		$GLOBALS['user_meta']['urm_membership_process'] = array( 'renew' => array( '8' ) );
		$GLOBALS['replaced_cancels'] = array();
		security_assert( 'paid' === $settle() && ! empty( $GLOBALS['renewed'] ), "A renewal of an {$status} membership is captured and extended" );
		security_assert( array( 9 ) === $GLOBALS['replaced_cancels'], "A one-time renewal of an {$status} membership stops the automatic subscription it replaces" );
	}

	// A one-time plan has no billing period, so completing its renewal leaves the billing dates alone.
	eval( 'class RealRenewal { public $members_subscription_repository; public ' . security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'update_subscription_data_for_renewal' ) . '}' );
	$dates                                    = array(
		'next_billing_date' => '2030-01-01 00:00:00',
		'expiry_date'       => '2030-01-01 00:00:00',
	);
	$renewal                                  = new RealRenewal();
	$renewal->members_subscription_repository = new SubscriptionRows();
	$running_row                              = array( 'status' => 'active' );
	foreach ( array( 'on return', 'on the scheduled check' ) as $path ) {
		$one_time( $approved, $capture_of( 'COMPLETED' ), $dates + $running_row );
		$GLOBALS['user_meta']['urm_membership_process'] = array( 'renew' => array( '8' ) );
		$GLOBALS['real_renewal']                        = $renewal;
		if ( 'on return' === $path ) {
			$settle( false );
		} else {
			harness()->settle_held_checkouts();
		}
		security_assert( 'completed' === $GLOBALS['order']['status'] && 1 === count( $GLOBALS['emails'] ), "A one-time renewal completes with one receipt {$path}" );
		security_assert( array_intersect_key( $GLOBALS['row'], $dates ) === $dates && array() === $GLOBALS['user_meta']['urm_membership_process']['renew'], "A one-time renewal keeps its dates and closes the renewal {$path}" );
	}
	$empty_period = array(
		'value'    => '',
		'duration' => '',
	);
	foreach ( array( array(), $empty_period ) as $period ) {
		upgrade_state( $paid );
		$GLOBALS['row']                                 = $dates + $GLOBALS['row'];
		$GLOBALS['user_meta']['urm_membership_process'] = array( 'renew' => array() );
		$renewal->update_subscription_data_for_renewal( $GLOBALS['row'], array_filter( array( 'subscription' => $period ) ) );
		security_assert( array_intersect_key( $GLOBALS['row'], $dates ) === $dates, 'An empty billing period changes no dates' );
	}
	$renewal->update_subscription_data_for_renewal(
		$GLOBALS['row'],
		array(
			'subscription' => array(
				'value'    => 1,
				'duration' => 'month',
			),
		)
	);
	security_assert( '2030-02-01 00:00:00' === $GLOBALS['row']['next_billing_date'] && '2030-02-01 00:00:00' === $GLOBALS['row']['expiry_date'], 'A plan with a billing period still moves its dates forward' );
	unset( $GLOBALS['real_renewal'] );

	$one_time( $approved, $capture_of( 'COMPLETED' ), array( 'status' => 'canceled' ) );
	$GLOBALS['user_meta']['urm_membership_process'] = array( 'renew' => array( '8' ) );
	security_assert( 'none' === $settle() && array() === $GLOBALS['captured'], 'A canceled membership is not charged for a renewal started earlier' );

	$one_time(
		$approved,
		$capture_of( 'COMPLETED' ),
		array(
			'item_id' => 7,
			'status'  => 'active',
		)
	);
	$GLOBALS['user_meta']['urm_next_subscription_data']     = json_encode( array( 'order_id' => 6 ) );
	$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode(
		array(
			'ID'              => 3,
			'item_id'         => 7,
			'subscription_id' => '',
		)
	);
	security_assert( 'paid' === $settle() && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'An approved one-time upgrade is captured and applied' );

	/** An open one-time upgrade from plan 7 to plan 8. */
	$one_time_upgrade = function ( $remote, $captured_as, $status = 'active' ) use ( $one_time ) {
		$one_time(
			$remote,
			$captured_as,
			array(
				'item_id' => 7,
				'status'  => $status,
			)
		);
		$GLOBALS['user_meta']['urm_next_subscription_data']     = json_encode( array( 'order_id' => 6 ) );
		$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode(
			array(
				'ID'              => 3,
				'item_id'         => 7,
				'subscription_id' => '',
			)
		);
	};

	$one_time_upgrade( $approved, $capture_of( 'COMPLETED' ), 'canceled' );
	security_assert( 'none' === $settle() && array() === $GLOBALS['captured'], 'A membership canceled while its upgrade is open is not charged' );

	$one_time_upgrade( $approved, $capture_of( 'COMPLETED' ) );
	$GLOBALS['upgrade_fails'] = true;
	security_assert( 'approved' === $settle() && 'pending' === $GLOBALS['order']['status'] && array() === $GLOBALS['emails'], 'A plan switch that fails leaves the paid order pending' );
	unset( $GLOBALS['upgrade_fails'] );
	$GLOBALS['paypal_order'] = $capture_of( 'COMPLETED' );
	harness()->settle_held_checkouts();
	security_assert( 'completed' === $GLOBALS['order']['status'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'] && array( 'PO-1' ) === $GLOBALS['captured'], 'The next scheduled check switches the plan without a second capture' );

	$one_time_upgrade( $approved, $capture_of( 'COMPLETED' ) );
	$GLOBALS['row']['subscription_id']                      = 'I-OLD';
	$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode(
		array(
			'ID'              => 3,
			'item_id'         => 7,
			'subscription_id' => 'I-OLD',
		)
	);
	$GLOBALS['order_complete_fails']                        = true;
	security_assert( 'approved' === $settle() && 'pending' === $GLOBALS['order']['status'], 'A switch from a recurring plan leaves the order pending when it cannot be saved' );
	// The real switch drops its snapshots once the old subscription is stopped.
	unset( $GLOBALS['order_complete_fails'], $GLOBALS['user_meta']['urm_next_subscription_data'], $GLOBALS['user_meta']['urm_previous_subscription_data'] );
	$GLOBALS['paypal_order']                        = $capture_of( 'COMPLETED' );
	$GLOBALS['user_meta']['urm_membership_process'] = array( 'renew' => array( '8' ) );
	// The member moved on before the retry.
	$GLOBALS['row']['item_id'] = 5;
	$GLOBALS['row']['status']  = 'expired';
	$moved_on                  = $GLOBALS['row'];
	security_assert( 'paid' === $settle() && 'completed' === $GLOBALS['order']['status'] && 1 === count( $GLOBALS['emails'] ), 'An applied switch from a recurring plan is recorded on the next run' );
	security_assert( $moved_on === $GLOBALS['row'] && empty( $GLOBALS['renewed'] ) && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'Recording an applied switch leaves the membership as it is now' );

	$capture_event = array(
		'id'                 => 'CAP1',
		'status'             => 'COMPLETED',
		'amount'             => array(
			'value'         => '20.00',
			'currency_code' => 'USD',
		),
		'supplementary_data' => array( 'related_ids' => array( 'order_id' => 'PO-1' ) ),
	);
	$one_time_upgrade( $capture_of( 'COMPLETED' ), array() );
	$delivered = harness()->handle_order_webhook_event( 'PAYMENT.CAPTURE.COMPLETED', $capture_event );
	security_assert( true === $delivered && 'completed' === $GLOBALS['order']['status'] && array( array( 9, 3 ) ) === $GLOBALS['upgraded'], 'The capture webhook applies a one-time upgrade' );
	$delivered = harness()->handle_order_webhook_event( 'PAYMENT.CAPTURE.COMPLETED', $capture_event );
	security_assert( true === $delivered && array( array( 9, 3 ) ) === $GLOBALS['upgraded'] && 1 === count( $GLOBALS['emails'] ), 'A repeated capture webhook changes nothing' );

	foreach ( array(
		'a short amount' => $capture_of( 'COMPLETED', '1.00' ),
		'another payee'  => $capture_of( 'COMPLETED', '20.00', 'other@example.com' ),
	) as $label => $captured_as ) {
		$one_time( $approved, $captured_as );
		$GLOBALS['paypal_email'] = 'seller@example.com';
		security_assert( 'review' === $settle() && 'pending' === $GLOBALS['order']['status'] && 'pending' === $GLOBALS['row']['status'] && array() === $GLOBALS['granted'], "A capture with {$label} fulfills nothing" );
		$GLOBALS['paypal_order'] = $capture_of( 'COMPLETED' );
		security_assert( 'review' === $settle() && 'pending' === $GLOBALS['order']['status'] && array() === $GLOBALS['granted'], "A capture refused for {$label} stays refused on a later read" );
		unset( $GLOBALS['paypal_email'] );
	}

	foreach ( array( 'REFUNDED', 'PARTIALLY_REFUNDED' ) as $refunded ) {
		$one_time( $capture_of( $refunded ), array() );
		security_assert( 'review' === $settle() && 'pending' === $GLOBALS['order']['status'] && array() === $GLOBALS['granted'], "A {$refunded} capture is left for review, not paid for again" );
	}

	$one_time( $capture_of( 'COMPLETED' ), array(), array( 'status' => 'canceled' ) );
	security_assert( 'review' === $settle() && 'canceled' === $GLOBALS['row']['status'] && 'pending' === $GLOBALS['order']['status'], 'A capture that clears after a cancel does not reactivate the membership' );
	$one_time_upgrade( $capture_of( 'COMPLETED' ), array(), 'canceled' );
	$GLOBALS['row']['subscription_id']                      = 'I-OLD';
	$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode(
		array(
			'ID'              => 3,
			'item_id'         => 7,
			'subscription_id' => 'I-OLD',
		)
	);
	security_assert( 'review' === $settle() && array() === $GLOBALS['upgraded'] && 'canceled' === $GLOBALS['row']['status'], 'A canceled subscription membership is not reactivated by a captured upgrade' );
	$one_time( $capture_of( 'COMPLETED', '1.00' ), array() );
	$GLOBALS['meta_write_fails'] = true;
	security_assert( 'review' === $settle() && in_array( 'log_error', $GLOBALS['logged'], true ) && 'pending' === $GLOBALS['order']['status'], 'A refusal that cannot be saved is logged' );
	unset( $GLOBALS['meta_write_fails'] );
	$one_time( $capture_of( 'COMPLETED' ), array(), array( 'item_id' => 7 ) );
	security_assert( 'review' === $settle() && 'pending' === $GLOBALS['order']['status'] && array() === $GLOBALS['emails'], 'A capture does not act on a membership that moved to another plan' );

	$one_time( $approved, $capture_of( 'PENDING' ) );
	security_assert( 'approved' === $settle() && 'pending' === $GLOBALS['order']['status'] && 6 === $GLOBALS['user_meta']['urm_paypal_awaiting_payment_PO-1'], 'A capture PayPal is still processing does not activate the membership' );
	$GLOBALS['order']['created_at'] = gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS );
	$GLOBALS['paypal_order']        = $capture_of( 'COMPLETED' );
	harness()->settle_held_checkouts();
	security_assert( 'completed' === $GLOBALS['order']['status'] && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_PO-1'] ), 'A capture that clears days later is fulfilled and no longer waited for' );

	$one_time( $approved, $capture_of( 'DECLINED' ) );
	security_assert( 'none' === $settle() && 'pending' === $GLOBALS['order']['status'], 'A declined capture leaves the member free to start again' );

	$one_time( $approved, $capture_of( 'COMPLETED' ) );
	$GLOBALS['order_complete_fails'] = true;
	security_assert( 'approved' === $settle() && 6 === $GLOBALS['user_meta']['urm_paypal_awaiting_payment_PO-1'] && array() === $GLOBALS['granted'], 'A captured order that could not be saved is waited for, not fulfilled' );

	$paypal_error = function ( $status, $issue = '' ) {
		return new WP_Error(
			'paypal_rest_request_failed',
			'',
			array(
				'status' => $status,
				'body'   => array( 'details' => array( array( 'issue' => $issue ) ) ),
			)
		);
	};
	foreach ( array(
		'an expired order'  => array( $paypal_error( 404 ), array(), 'none' ),
		'a refused capture' => array( $approved, $paypal_error( 422 ), 'none' ),
		'a repeat capture'  => array( $approved, $paypal_error( 422, 'ORDER_ALREADY_CAPTURED' ), 'unknown' ),
		'a PayPal outage'   => array( $paypal_error( 500 ), array(), 'unknown' ),
		'a lost capture'    => array( $approved, $paypal_error( 0 ), 'unknown' ),
	) as $label => list( $remote, $captured_as, $expected ) ) {
		$one_time( $remote, $captured_as );
		security_assert( $settle() === $expected && 'pending' === $GLOBALS['order']['status'], "The answer to {$label} is {$expected}" );
	}

	$one_time( $approved, $capture_of( 'COMPLETED' ) );
	$GLOBALS['order']['created_at'] = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
	harness()->settle_held_checkouts();
	security_assert( array() === $GLOBALS['captured'], 'A one-time checkout older than a day is no longer asked about' );

	$one_time( $approved, $capture_of( 'COMPLETED' ) );
	security_assert( 'paid' === harness()->resume_checkout( $GLOBALS['order'] )['status'] && 'completed' === $GLOBALS['order']['status'], 'Logging in captures the approved order instead of starting a second one' );

	$one_time( $approved, $capture_of( 'COMPLETED' ) );
	$returnable = function ( $token ) {
		return harness()->is_returnable_order_status( array( 'status' => 'completed' ) + $GLOBALS['order'], '', $token );
	};
	security_assert( true === $returnable( 'PO-1' ), 'A buyer returning after the server captured is still sent on' );
	security_assert( false === $returnable( 'PO-OTHER' ) && false === $returnable( '' ), 'A completed order is not reopened by another PayPal order' );
	unset( $GLOBALS['plans'], $GLOBALS['latest_order'] );

	// The login check itself: only a checkout that is gone gets a new link.
	eval(
		'class WP_User { public $ID = 9, $user_email = "member@example.com"; } class UR_Admin_User_Manager { public function get_user_status() { return array( "login_option" => "payment", "user_status" => 1 ); } }'
		. 'function ur_get_form_id_by_userid() { return 1; } function ur_get_user_login_option() { return "payment"; } function ur_check_module_activation() { return true; } function paypal_generate_redirect_url() { return "legacy"; } function apply_filters( $hook, $value ) { return $value; } function esc_url( $url ) { return $url; }'
		. 'class LoginPayment { public function build_response( $data ) { $GLOBALS["built"][] = $data; return array( "payment_url" => "https://paypal.test/new" ); } }'
		. 'class LoginMembers { public function get_member_membership_by_id() { return array( array( "subscription_id" => 1, "status" => "active" ), array( "subscription_id" => 3, "status" => "pending" ) ); } }'
		. 'class LoginProbe { private static ' . preg_replace( '/^.*?function/s', 'function', security_function( 'includes/class-ur-user-approval.php', 'format_pending_payment_message' ) ) . 'public '
		. str_replace(
			array( '\\WPEverest\\URMembership\\Admin\\Services\\PaymentService', '\\WPEverest\\URMembership\\Admin\\Repositories\\MembersRepository' ),
			array( 'LoginPayment', 'LoginMembers' ),
			preg_replace( '/^.*?function/s', 'function', security_function( 'includes/class-ur-user-approval.php', 'check_status_on_login' ) )
		)
		. security_function( 'includes/class-ur-user-approval.php', 'check_user_membership' )
		. security_function( 'includes/class-ur-user-approval.php', 'has_running_membership' ) . '}'
		. security_function( 'includes/functions-ur-core.php', 'ur_process_template_smart_tags' )
	);
	$login = function ( $status, $url = '', $row_status = 'pending', $expired = false ) use ( $paid ) {
		upgrade_state( $paid );
		$GLOBALS['row']['status']                           = $row_status;
		$GLOBALS['membership_expired']                      = $expired;
		$GLOBALS['user_meta']['urm_next_subscription_data'] = '';
		$GLOBALS['built']                                   = array();
		$GLOBALS['resumed']                                 = array(
			'status' => $status,
			'url'    => $url,
		);
		$result = ( new LoginProbe() )->check_status_on_login( new WP_User(), '' );
		return is_wp_error( $result ) ? $result->get_error_message() : 'logged in';
	};
	security_assert( false !== strpos( $login( 'open', 'https://paypal.test/first' ), 'href="https://paypal.test/first"' ) && array() === $GLOBALS['built'], 'Logging in during a checkout shows its own link and starts no second PayPal subscription' );
	security_assert( false !== strpos( $login( 'none' ), 'href="https://paypal.test/new"' ) && 1 === count( $GLOBALS['built'] ), 'Logging in after the checkout is gone starts a new one' );
	security_assert( 6 === $GLOBALS['built'][0]['order_id'] && 3 === $GLOBALS['built'][0]['subscription_id'], 'The new link names the unpaid order and its own membership' );
	foreach ( array( 'approved', 'unknown', 'review' ) as $state ) {
		security_assert( false === strpos( $login( $state ), 'href=' ) && array() === $GLOBALS['built'], "No link is shown while the checkout is {$state}" );
	}
	security_assert( 'logged in' === $login( 'paid' ), 'A member whose payment is found at login is let in' );
	foreach ( array( 'active', 'trial' ) as $row_status ) {
		foreach ( array( 'approved', 'open', 'unknown', 'review', 'none' ) as $state ) {
			security_assert( 'logged in' === $login( $state, 'https://paypal.test/first', $row_status ) && array() === $GLOBALS['built'], "A member with a running {$row_status} membership logs in while another checkout is {$state}" );
		}
	}
	security_assert( 'logged in' !== $login( 'approved', '', 'active', true ), 'An expired membership does not let a member in' );
	security_assert( 'logged in' !== $login( 'approved', '', 'canceled' ), 'A canceled membership does not let a member in' );
	unset( $GLOBALS['membership_expired'] );

	eval( 'namespace WPEverest\URMembership\Admin\Database; class Database { public static function tables_available() { return true; } }' );

	// The frontend cleanup keeps an upgrade that is only waiting for its payment.
	eval( 'namespace WPEverest\URMembership\Frontend; use WPEverest\URMembership\Admin\Database\Database; use WPEverest\URMembership\Admin\Repositories\MembersSubscriptionRepository; use WPEverest\URMembership\Admin\Repositories\MembersOrderRepository; use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService; class FrontendProbe {' . security_function( 'modules/membership/includes/Frontend/Frontend.php', 'clear_upgrade_data' ) . '}' );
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

	// A scheduled change to a one-time plan is paid at checkout: the old billing stops, the daily job switches on the date.
	$scheduled_methods = '';
	foreach ( array( 'settle_one_time_order', 'settle_locked_one_time_order', 'is_one_time_order_awaited', 'complete_one_time_order', 'is_capture_valid_for_order', 'handle_upgrade_for_paypal', 'cancel_scheduled_subscription_on_approval', 'get_scheduled_replacement_id', 'is_expected_scheduled_cancellation', 'get_order_checkout_meta', 'restore_row', 'is_upgrade_order', 'is_renewal_order', 'checkout_owns_row', 'is_local_order_completed', 'complete_switched_order', 'get_replaced_order', 'get_gateway_order' ) as $method ) {
		$scheduled_methods .= security_function( $source, $method );
	}
	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\MembersService; use WPEverest\URMembership\Admin\Services\SubscriptionService; use WP_Error; class ScheduledHarness { public $members_subscription_repository, $members_orders_repository, $orders_repository, $membership_repository, $subscription_repository;'
		. $constants
		. 'private function get_paypal_rest_credentials() { return array(); }'
		. 'public function has_rest_credentials() { return true; }'
		. 'private function get_paypal_order_details() { return $GLOBALS["paypal_order"]; }'
		. 'private function capture_paypal_order( $id ) { $GLOBALS["captured"][] = $id; return $GLOBALS["capture_result"]; }'
		. 'private function get_paypal_subscription() { return $GLOBALS["old_remote"] ?? array( "status" => "ACTIVE" ); }'
		. 'private function is_paypal_subscription_active() { return false; }'
		. 'private function get_scheduled_subscription_details() { return array( "status" => "APPROVAL_PENDING" ); }'
		. 'private function cancel_subscription( $order, $subscription ) { $GLOBALS["stopped"][] = $subscription["subscription_id"]; return $GLOBALS["cancel_result"]; }'
		. 'private function send_payment_success_email() { $GLOBALS["emails"][] = true; }'
		. 'private function cancel_replaced_subscription( $member_id, $row ) { $GLOBALS["replaced_cancels"][] = $member_id; }'
		. 'private function set_order_checkout_meta( $order_id, $key, $value ) { $GLOBALS["checkout_meta"][ $key ] = $value; return true; }'
		. $scheduled_methods . '}'
	);
	$scheduled_harness = function () {
		$harness                                  = new WPEverest\URMembership\Admin\Services\Paypal\ScheduledHarness();
		$harness->members_subscription_repository = new SubscriptionRows();
		$harness->members_orders_repository       = new OrderRows();
		$harness->orders_repository               = new OrderRows();
		$harness->membership_repository           = new OrderRows();
		$harness->subscription_repository         = new SubscriptionRows();

		return $harness;
	};
	/** Member 9 pays for one-time plan 8, due when the paid period of subscription I-OLD ends. */
	$scheduled_one_time = function () use ( $one_time, $approved, $capture_of ) {
		$one_time(
			$approved,
			$capture_of( 'COMPLETED' ),
			array(
				'item_id'         => 7,
				'status'          => 'active',
				'subscription_id' => 'I-OLD',
				'start_date'      => '2026-01-01 00:00:00',
			)
		);
		$GLOBALS['checkout_meta']['delayed_until'] = '2027-01-01 00:00:00';
		$GLOBALS['user_meta']                      = array(
			'urm_next_subscription_data'     => json_encode(
				array(
					'order_id'        => 6,
					'subscription_id' => 3,
					'membership'      => 8,
					'member_id'       => 9,
					'payment_method'  => 'paypal',
					'delayed_until'   => '2027-01-01 00:00:00',
				)
			),
			'urm_previous_subscription_data' => json_encode(
				array(
					'ID'              => 3,
					'item_id'         => 7,
					'subscription_id' => 'I-OLD',
				)
			),
			'urm_previous_order_data'        => json_encode( array( 'payment_method' => 'paypal' ) ),
			'urm_membership_process'         => array( 'upgrade' => array( 7 => array( 'to' => 8 ) ) ),
		);
		$GLOBALS['cancel_result']                  = array( 'status' => true );
		$GLOBALS['stopped']                        = array();
	};
	$kept_plan          = function () {
		return 7 === $GLOBALS['row']['item_id'] && 'active' === $GLOBALS['row']['status'] && '2026-01-01 00:00:00' === $GLOBALS['row']['start_date'] && 'I-OLD' === $GLOBALS['row']['subscription_id'];
	};
	foreach ( array(
		'on return'         => false,
		'without the buyer' => true,
	) as $label => $unattended ) {
		$scheduled_one_time();
		security_assert( 'paid' === $scheduled_harness()->settle_one_time_order( $GLOBALS['order'], $unattended ) && 'completed' === $GLOBALS['order']['status'] && 'CAP1' === $GLOBALS['order']['transaction_id'], "A paid scheduled one-time change completes its order {$label}" );
		security_assert( $kept_plan(), "The member keeps the current plan until the date, settled {$label}" );
		security_assert( array( 'I-OLD' ) === $GLOBALS['stopped'], "The replaced subscription is stopped from billing again, settled {$label}" );
	}
	security_assert( true === $scheduled_harness()->is_expected_scheduled_cancellation( 9, 3, 'I-OLD' ), 'The cancel of the replaced subscription is not taken for the member canceling' );

	$scheduled_one_time();
	$GLOBALS['cancel_result'] = array( 'status' => false );
	security_assert( 'approved' === $scheduled_harness()->settle_one_time_order( $GLOBALS['order'], true ) && 'pending' === $GLOBALS['order']['status'] && $kept_plan(), 'A paid change whose old subscription could not be stopped waits and keeps the plan' );
	security_assert( false === $scheduled_harness()->is_expected_scheduled_cancellation( 9, 3, 'I-OLD' ), 'A failed stop expects no cancel' );
	$GLOBALS['cancel_result'] = array( 'status' => true );
	$GLOBALS['paypal_order']  = $capture_of( 'COMPLETED' );
	security_assert( 'paid' === $scheduled_harness()->settle_one_time_order( $GLOBALS['order'], true ) && 'completed' === $GLOBALS['order']['status'], 'It is completed once the old subscription is stopped' );

	$scheduled_one_time();
	$GLOBALS['user_meta']['urm_scheduled_paypal_subscription_3'] = 'I-ABANDONED';
	security_assert( false === $scheduled_harness()->cancel_scheduled_subscription_on_approval( 9, 3 ) && array() === $GLOBALS['stopped'], 'An unpaid one-time change stops no billing' );
	$GLOBALS['order']['status'] = 'completed';
	security_assert( true === $scheduled_harness()->cancel_scheduled_subscription_on_approval( 9, 3 ) && array( 'I-OLD' ) === $GLOBALS['stopped'], 'An order completed by an earlier version still stops the old billing on its date' );

	// The daily job switches a one-time change without looking for a PayPal subscription to replace the old one.
	foreach ( array( 'completed', 'pending' ) as $order_status ) {
		$scheduled_one_time();
		$GLOBALS['order']['status']                                  = $order_status;
		$GLOBALS['user_meta']['urm_scheduled_paypal_subscription_3'] = 'I-ABANDONED';
		$GLOBALS['checkout_meta']['urm_paypal_scheduled_capture_id'] = 'CAP1';
		$job                                  = new WPEverest\URMembership\Admin\Services\DailyJob();
		$job->orders_repository               = new OrderRows();
		$job->members_orders_repository       = new OrderRows();
		$job->subscription_repository         = new SubscriptionRows();
		$job->members_subscription_repository = new SubscriptionRows();
		$GLOBALS['switched_orders']           = array();
		$job->run_daily_delayed_membership_subscriptions();
		security_assert( array( 6 ) === $GLOBALS['switched_orders'], "The daily job asks for the switched order to be recorded, order {$order_status}" );
		security_assert( 8 === $GLOBALS['row']['item_id'] && 'active' === $GLOBALS['row']['status'] && 'I-OLD' === $GLOBALS['row']['subscription_id'], "The daily job switches a paid one-time change, order {$order_status}" );
	}

	// The job can switch the plan while the paid order is still waiting, so the payment is recorded then.
	$switched_by_job = function ( $capture_id ) use ( $scheduled_one_time, $scheduled_harness ) {
		$scheduled_one_time();
		$GLOBALS['row']['item_id']                                   = 8;
		$GLOBALS['checkout_meta']['urm_paypal_scheduled_capture_id'] = $capture_id;
		$scheduled_harness()->complete_switched_order( 6 );
		return $GLOBALS['order'];
	};
	$recorded        = $switched_by_job( 'CAP1' );
	security_assert( 'completed' === $recorded['status'] && 'CAP1' === $recorded['transaction_id'] && 8 === $GLOBALS['row']['item_id'], 'A paid change the job switched is recorded with its capture' );
	security_assert( 'pending' === $switched_by_job( '' )['status'], 'An order with no captured payment is not recorded as paid' );

	// The newest order need not be the one that bills the replaced subscription.
	$scheduled_one_time();
	$GLOBALS['order']['status']                      = 'completed';
	$GLOBALS['user_meta']['urm_previous_order_data'] = json_encode( array( 'payment_method' => 'bank' ) );
	security_assert( true === $scheduled_harness()->cancel_scheduled_subscription_on_approval( 9, 3 ) && array( 'I-OLD' ) === $GLOBALS['stopped'], 'A newer order on another gateway does not leave the PayPal subscription billing' );

	// An old subscription PayPal no longer has bills nothing, as the check before payment assumed.
	foreach ( array( 404 => true, 500 => false ) as $code => $goes_on ) {
		$scheduled_one_time();
		$GLOBALS['order']['status'] = 'completed';
		$GLOBALS['old_remote']      = new WP_Error( 'x', '', array( 'status' => $code ) );
		security_assert( $goes_on === $scheduled_harness()->cancel_scheduled_subscription_on_approval( 9, 3 ) && array() === $GLOBALS['stopped'], "PayPal answering {$code} for the old subscription" );
		unset( $GLOBALS['old_remote'] );
	}

	// A payment refunded or held for review after its capture no longer pays for the change.
	$scheduled_one_time();
	$GLOBALS['checkout_meta']['urm_paypal_scheduled_capture_id'] = 'CAP1';
	$GLOBALS['order']['status']                                  = 'refunded';
	security_assert( false === $scheduled_harness()->cancel_scheduled_subscription_on_approval( 9, 3 ) && array() === $GLOBALS['stopped'], 'A refunded one-time change is not applied' );
	$GLOBALS['order']['status']                            = 'pending';
	$GLOBALS['checkout_meta']['urm_paypal_capture_review'] = 1;
	security_assert( false === $scheduled_harness()->cancel_scheduled_subscription_on_approval( 9, 3 ) && array() === $GLOBALS['stopped'], 'A one-time change held for review is not applied' );

	// A member cannot delete a scheduled change they have already paid for.
	/** Test double: the nonce check is not what these cases cover. */
	function ur_membership_verify_nonce() {}
	class_alias( 'OrderRows', 'WPEverest\URMembership\Admin\Repositories\OrdersRepository' );
	eval( 'namespace WPEverest\URMembership; use WPEverest\URMembership\Admin\Repositories\MembersOrderRepository; use WPEverest\URMembership\Admin\Repositories\OrdersRepository; use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService; use WPEverest\URMembership\Admin\Services\SubscriptionService; class CancelScheduledProbe {' . security_function( 'modules/membership/includes/AJAX.php', 'cancel_upcoming_subscription' ) . '}' );
	$cancel_scheduled = function () {
		return security_response( array( new WPEverest\URMembership\CancelScheduledProbe(), 'cancel_upcoming_subscription' ) );
	};
	$scheduled_one_time();
	$GLOBALS['deleted_orders']                                   = array();
	$GLOBALS['checkout_meta']['urm_paypal_scheduled_capture_id'] = 'CAP1';
	security_assert( false === $cancel_scheduled()->success && array() === $GLOBALS['deleted_orders'] && isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ), 'A paid scheduled change is not deleted by the member' );
	unset( $GLOBALS['checkout_meta']['urm_paypal_scheduled_capture_id'] );
	security_assert( true === $cancel_scheduled()->success && array( 6 ) === $GLOBALS['deleted_orders'] && ! isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ), 'An unpaid scheduled change can still be canceled' );
	$scheduled_one_time();
	$GLOBALS['deleted_orders']                                   = array();
	$GLOBALS['user_meta']['urm_paypal_awaiting_payment_PO-1']    = 6;
	$answer                                                      = $cancel_scheduled();
	security_assert( false === $answer->success && array() === $GLOBALS['deleted_orders'] && isset( $GLOBALS['user_meta']['urm_next_subscription_data'] ), 'A scheduled change whose payment is clearing is not deleted by the member' );

	// PayPal retries a declined first payment, so that checkout must still be there when it goes through.
	$check( 3600, false, $txn( 'DECLINED', '20.00' ) );
	security_assert( 6 === ( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ?? 0 ), 'A declined first payment stays held for the retry' );

	// A sale of the subscription the member already had does not pay an order that waits for another one.
	$old_sale = function ( $checkout_id ) use ( $paid ) {
		upgrade_state( $paid + array( 'checkout_id' => $checkout_id ) );
		$GLOBALS['row']['item_id']        = 8;
		$GLOBALS['order']['total_amount'] = 0;
		$GLOBALS['recorded']              = array();
		harness()->handle_subscription_sale_webhook_event(
			array(
				'id'                   => 'SALE9',
				'billing_agreement_id' => 'I-OLD',
				'amount'               => array(
					'total'    => '5.00',
					'currency' => 'USD',
				),
			)
		);
		return $GLOBALS['order']['status'];
	};
	security_assert( 'pending' === $old_sale( 'I-NEW' ) && array( 'SALE9' ) === $GLOBALS['recorded'], 'A sale of the old subscription is recorded as its own renewal, not against a held order' );
	security_assert( 'completed' === $old_sale( '' ) && array() === $GLOBALS['recorded'], 'An order that stored no PayPal subscription still takes the sale' );

	/** Core hooks the cancel filter itself, so this is true with every add-on off. */
	function has_filter() {
		return true; }

	// Before the member pays, the old subscription must be one that can be stopped.
	$can_stop = function ( $method, $old_id, $override = array() ) {
		upgrade_state();
		$GLOBALS['remote_status']   = $override['remote'] ?? 'ACTIVE';
		$GLOBALS['stripe_state']    = $override['stripe'] ?? 'unknown';
		$GLOBALS['stripe_asked']    = false;
		$GLOBALS['gateway_order']   = $override['gateway'] ?? array();
		$GLOBALS['replaced_order']  = array(
			'payment_method' => $method,
			'order_type'     => $override['order_type'] ?? 'subscription',
		);
		$upgrade                    = new WPEverest\URMembership\Admin\Services\Paypal\UpgradeHarness();
		$upgrade->orders_repository = new OrderRows();
		return $upgrade->can_stop_replaced_subscription(
			array(
				'ID'              => 3,
				'item_id'         => 7,
				'subscription_id' => $old_id,
			),
			array()
		);
	};
	security_assert( false === $can_stop( 'stripe', 'sub_OLD' ), 'A Stripe subscription Stripe cannot be asked about blocks the upgrade' );
	security_assert( $can_stop( 'stripe', 'sub_OLD', array( 'stripe' => 'live' ) ), 'A live Stripe subscription can be canceled' );
	security_assert( $can_stop( 'stripe', 'sub_OLD', array( 'stripe' => 'stopped' ) ), 'A Stripe subscription that is gone does not block the upgrade' );
	security_assert( $can_stop( 'stripe', 'sub_OLD', array( 'order_type' => 'paid' ) ), 'A one-time plan with a leftover ID does not block the upgrade' );
	security_assert( $can_stop( 'free', '' ) && $can_stop( 'bank', 'x' ), 'A plan nothing bills does not block the upgrade' );
	security_assert( $can_stop( 'paypal', 'I-OLD' ), 'A live PayPal subscription can be canceled' );
	security_assert( $can_stop( 'paypal', 'I-OLD', array( 'remote' => new WP_Error( 'x', '', array( 'status' => 404 ) ) ) ), 'A PayPal subscription that is gone does not block the upgrade' );
	security_assert( false === $can_stop( 'paypal', 'I-OLD', array( 'remote' => new WP_Error( 'x', '', array( 'status' => 500 ) ) ) ), 'PayPal that cannot be asked blocks the upgrade' );
	$stripe_order = array(
		'gateway' => array(
			'payment_method' => 'stripe',
			'order_type'     => 'subscription',
		),
	);
	security_assert( $can_stop( 'free', 'sub_LEFT', $stripe_order ), 'A free plan with a leftover ID does not block the upgrade' );
	security_assert( false === $can_stop( 'paypal', 'S-OLD', array( 'remote' => new WP_Error( 'x', '', array( 'status' => 404 ) ) ) ), 'An older PayPal ID that is not found blocks the upgrade before payment, as it would after' );
	security_assert( false === $can_stop( 'authorize', '123' ), 'A gateway whose add-on is off blocks the upgrade' );
	eval( 'class User_Registration_Authorize_Net_Service {}' );
	security_assert( $can_stop( 'authorize', '123' ), 'An active Authorize.Net add-on can cancel' );
	security_assert( false === $can_stop( 'mollie', 'sub_MOLLIE', array( 'stripe' => 'stopped' ) ) && false === $GLOBALS['stripe_asked'], 'A Mollie ID is not judged by asking Stripe' );
	eval( 'namespace WPEverest\\URM\\Mollie\\Services; class PaymentService {}' );
	security_assert( $can_stop( 'mollie', 'sub_MOLLIE' ), 'An active Mollie add-on can cancel' );

	// The same Stripe answer after payment means nothing is left to stop.
	$stopped = function ( $state ) {
		$GLOBALS['stripe_state']  = $state;
		$GLOBALS['cancel_result'] = array( 'status' => false );
		upgrade_state();
		$GLOBALS['replaced_order']                              = array(
			'payment_method' => 'stripe',
			'order_type'     => 'subscription',
		);
		$GLOBALS['user_meta']['urm_previous_subscription_data'] = json_encode(
			array(
				'ID'              => 3,
				'item_id'         => 7,
				'subscription_id' => 'sub_OLD',
			)
		);
		$GLOBALS['user_meta']['urm_next_subscription_data']     = json_encode(
			array(
				'order_id'   => 6,
				'membership' => 8,
				'member_id'  => 9,
			)
		);
		$upgrade                          = new WPEverest\URMembership\Admin\Services\Paypal\UpgradeHarness();
		$upgrade->orders_repository       = new OrderRows();
		$upgrade->subscription_repository = new SubscriptionRows();
		return $upgrade->handle_upgrade_for_paypal( 9, 3, true );
	};
	security_assert( true === $stopped( 'stopped' ), 'An upgrade goes on when Stripe no longer has the old subscription' );
	security_assert( false === $stopped( 'live' ), 'An upgrade waits while the old Stripe subscription still bills' );

	// Removing the unpaid order of a checkout an admin canceled.
	$close = function ( $cancel, $remote, $status = 'pending' ) {
		upgrade_state();
		$GLOBALS['cancel_result']                                      = array( 'status' => $cancel );
		$GLOBALS['remote_status']                                      = $remote;
		$GLOBALS['paypal_canceled']                                    = array();
		$GLOBALS['deleted_order']                                      = 0;
		$GLOBALS['order']['status']                                    = $status;
		$GLOBALS['checkout_meta']['urm_paypal_subscription_paypal_id'] = 'I-NEW';
		$GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW']     = 6;
		$upgrade                    = new WPEverest\URMembership\Admin\Services\Paypal\UpgradeHarness();
		$upgrade->orders_repository = new OrderRows();
		return $upgrade->cancel_checkout( $GLOBALS['order'] );
	};
	security_assert( $close( true, 'ACTIVE' ) && array( 'I-NEW' ) === $GLOBALS['paypal_canceled'] && 6 === $GLOBALS['deleted_order'] && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A canceled checkout loses its unpaid order and is no longer awaited' );
	security_assert( $close( false, 'CANCELLED' ) && 6 === $GLOBALS['deleted_order'], 'A checkout PayPal already ended is removed too' );
	security_assert( false === $close( false, 'ACTIVE' ) && 0 === $GLOBALS['deleted_order'] && isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_I-NEW'] ), 'A checkout PayPal did not cancel stays open' );
	security_assert( false === $close( true, 'ACTIVE', 'completed' ) && 0 === $GLOBALS['deleted_order'], 'An order paid in the meantime is not removed' );

	// A one-time checkout has no PayPal subscription to cancel; its order is removed under the row lock.
	$close_one_time = function ( $status = 'pending' ) {
		upgrade_state();
		$GLOBALS['paypal_canceled']                                    = array();
		$GLOBALS['deleted_order']                                      = 0;
		$GLOBALS['order']['status']                                    = $status;
		$GLOBALS['checkout_meta']['urm_paypal_subscription_paypal_id'] = '';
		$GLOBALS['checkout_meta']['urm_paypal_order_id']               = 'PPORDER1';
		$GLOBALS['user_meta']['urm_paypal_awaiting_payment_PPORDER1']  = 6;
		$upgrade                          = new WPEverest\URMembership\Admin\Services\Paypal\UpgradeHarness();
		$upgrade->orders_repository       = new OrderRows();
		$upgrade->subscription_repository = new SubscriptionRows();
		return $upgrade->cancel_checkout( $GLOBALS['order'] );
	};
	security_assert( $close_one_time() && array() === $GLOBALS['paypal_canceled'] && 6 === $GLOBALS['deleted_order'] && ! isset( $GLOBALS['user_meta']['urm_paypal_awaiting_payment_PPORDER1'] ), 'A canceled one-time checkout loses its unpaid order without asking PayPal to cancel a subscription' );
	security_assert( false === $close_one_time( 'completed' ) && 0 === $GLOBALS['deleted_order'], 'A one-time order paid in the meantime is not removed' );
	$GLOBALS['lock_refused'] = true;
	security_assert( false === $close_one_time() && 0 === $GLOBALS['deleted_order'], 'A one-time order is not removed while another run holds the membership' );
	unset( $GLOBALS['lock_refused'] );

	// The upgrade is refused before the member is sent to PayPal.
	eval( 'function get_post_meta() { throw new \RuntimeException( "went on" ); }' );
	eval(
		'namespace WPEverest\URMembership\Admin\Services; use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService; class MembershipService { public function is_valid_payment_method_for_membership() { return true; } }'
		. 'class PlanRows { public function get_single_membership_by_ID() { return array( "meta_value" => json_encode( array( "type" => $GLOBALS["plan_type"] ?? "subscription", "trial_status" => "off" ) ), "post_title" => "Plan" ); } }'
		. 'class UpfrontCheck { public $orders_repository, $subscription_repository, $membership_repository, $members_orders_repository; private function can_upgrade() { return array( "status" => true ); } private function calculate_membership_upgrade_cost() { return $GLOBALS["cost"]; } public '
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'upgrade_membership_under_lock' )
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'has_clearing_paypal_payment' )
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'release_upgrade_guard' )
		. security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'clearing_payment_message' ) . '}'
	);
	$upfront = function ( $gateway, $cost, $can_stop_old ) {
		upgrade_state();
		$GLOBALS['can_stop'] = $can_stop_old;
		$GLOBALS['cost']     = $cost + array(
			'status'            => true,
			'chargeable_amount' => 20,
			'trial_status'      => 'off',
			'delayed_until'     => '',
		);
		unset( $GLOBALS['user_meta']['urm_membership_process'] );
		$GLOBALS['process']               = array( 'upgrade' => array() );
		$probe                            = new WPEverest\URMembership\Admin\Services\UpfrontCheck();
		$probe->orders_repository         = new OrderRows();
		$probe->subscription_repository   = new SubscriptionRows();
		$probe->members_orders_repository = new OrderRows();
		$probe->membership_repository     = new WPEverest\URMembership\Admin\Services\PlanRows();
		try {
			$answer = $probe->upgrade_membership_under_lock(
				array(
					'current_subscription_id' => 3,
					'selected_membership_id'  => 8,
					'selected_pg'             => $gateway,
				)
			);
		} catch ( RuntimeException $e ) {
			return 'went on';
		}
		return $answer['response']['message'];
	};
	security_assert( false !== strpos( $upfront( 'paypal', array(), false ), 'cannot be canceled' ) && empty( $GLOBALS['user_meta']['urm_membership_process']['upgrade'] ), 'A paid upgrade is refused before payment and leaves no upgrade in progress' );
	security_assert( 'went on' === $upfront( 'paypal', array(), true ), 'A paid upgrade goes on when the old subscription can be stopped' );
	security_assert( 'went on' === $upfront( 'paypal', array( 'trial_status' => 'on' ), false ), 'A trial upgrade charges nothing and is not held up' );
	security_assert( 'went on' === $upfront( 'paypal', array( 'delayed_until' => '2099-01-01' ), false ), 'A scheduled change to a subscription is not held up' );
	$GLOBALS['plan_type'] = 'paid';
	security_assert( false !== strpos( $upfront( 'paypal', array( 'delayed_until' => '2099-01-01' ), false ), 'cannot be canceled' ), 'A scheduled change to a one-time plan is paid today, so it is refused before payment' );
	unset( $GLOBALS['plan_type'] );
	security_assert( 'went on' === $upfront( 'paypal', array( 'chargeable_amount' => 0 ), false ), 'A free change is not held up' );
	security_assert( 'went on' === $upfront( 'bank', array(), false ), 'Other gateways keep their own checks' );

	// A cancel cannot reach the new PayPal subscription while its payment clears.
	// The bootstrap turns a missing function into a failure, so the few the cancel path needs are declared here.
	eval( 'function esc_html__( $text ) { return $text; }' );
	eval(
		'namespace WPEverest\URMembership\Admin\Repositories; use WPEverest\URMembership\Admin\Services\SubscriptionService; class CancelProbe { public $orders_repository; public $updated = array(); private function retrieve() { return $GLOBALS["row"]; } private function update( $id, $data ) { $this->updated[] = $data; } private function delete() {} public '
		. security_function( 'modules/membership/includes/Admin/Repositories/SubscriptionRepository.php', 'cancel_subscription_by_id' )
		. security_function( 'modules/membership/includes/Admin/Repositories/SubscriptionRepository.php', 'delete_and_cancel_at_gateway' ) . '}'
	);
	$cancel_probe = function ( $clearing, $owner = 9, $is_admin = false ) {
		upgrade_state();
		$GLOBALS['caps']               = $is_admin ? array( 'manage_options' ) : array();
		$GLOBALS['checkouts_canceled'] = array();
		$GLOBALS['row']['user_id']     = $owner;
		$GLOBALS['clearing']           = $clearing;
		$GLOBALS['cancel_result']      = array( 'status' => true );
		$GLOBALS['canceled_through']   = '';
		$probe                         = new WPEverest\URMembership\Admin\Repositories\CancelProbe();
		$probe->orders_repository      = new OrderRows();
		return $probe;
	};
	$probe        = $cancel_probe( true );
	$answer       = $probe->cancel_subscription_by_id( 3, false );
	security_assert( false === $answer['status'] && false !== strpos( $answer['message'], 'still being processed' ) && '' === $GLOBALS['canceled_through'] && array() === $probe->updated, 'A cancel waits while the new PayPal payment is clearing' );
	$probe  = $cancel_probe( false );
	$answer = $probe->cancel_subscription_by_id( 3, false );
	security_assert( true === $answer['status'] && 'paypal' === $GLOBALS['canceled_through'], 'A cancel goes through when nothing is clearing' );
	$answer = $cancel_probe( true, 4, true )->cancel_subscription_by_id( 3, false );
	security_assert( true === $answer['status'] && array( 'I-OLD' ) === $GLOBALS['checkouts_canceled'], 'An admin cancel also ends the checkout that is still clearing' );
	$answer = $cancel_probe( true, 9, true )->cancel_subscription_by_id( 3, false );
	security_assert( true === $answer['status'], 'An admin canceling their own membership, such as a team delete, is not held up' );
	$answer = $cancel_probe( true, 4 )->cancel_subscription_by_id( 3, false );
	security_assert( true === $answer['status'], 'A scheduled job is not held up' );
	$GLOBALS['checkout_cancel_fails']  = true;
	$probe                             = $cancel_probe( true, 4, true );
	$GLOBALS['row']['subscription_id'] = '';
	security_assert( true === $probe->delete_and_cancel_at_gateway( 3 ), 'A delete from a free plan that could not end the checkout still warns' );
	$probe  = $cancel_probe( true, 4, true );
	$answer = $probe->cancel_subscription_by_id( 3, false );
	security_assert( false === $answer['status'] && '' === $GLOBALS['canceled_through'] && array() === $probe->updated, 'A cancel is not reported as done while the clearing checkout cannot be canceled' );
	security_assert( true === $cancel_probe( true, 4, true )->delete_and_cancel_at_gateway( 3 ), 'A delete that could not end the checkout tells the admin to check the gateway' );
	unset( $GLOBALS['checkout_cancel_fails'] );
	$probe                          = $cancel_probe( true, 4, true );
	$GLOBALS['order_after_removal'] = array(
		'ID'             => 5,
		'payment_method' => 'stripe',
		'order_type'     => 'subscription',
		'status'         => 'completed',
	);
	$probe->cancel_subscription_by_id( 3, false );
	security_assert( 'stripe' === $GLOBALS['canceled_through'], 'A cancel is sent to the gateway of the order left after the checkout is removed' );
	unset( $GLOBALS['order_after_removal'], $GLOBALS['latest_order'] );
	$cancel_probe( true )->cancel_subscription_by_id( 3, false );
	security_assert( array() === $GLOBALS['checkouts_canceled'], 'A member cancel does not cancel a checkout' );
	security_assert( 'I-OLD' === $GLOBALS['clearing_except'], 'The checkout the cancel reaches anyway does not count' );
	security_assert( false === $cancel_probe( true, 4, true )->delete_and_cancel_at_gateway( 3 ) && 'paypal' === $GLOBALS['canceled_through'] && array( 'I-OLD' ) === $GLOBALS['checkouts_canceled'], 'A delete cancels both subscriptions and has nothing to report' );
	security_assert( false === $cancel_probe( false )->delete_and_cancel_at_gateway( 3 ), 'A delete with nothing clearing reports nothing to check' );
	unset( $GLOBALS['clearing'], $GLOBALS['caps'] );

	// What Stripe answers about a subscription.
	eval( 'namespace Stripe\Exception; class ApiErrorException extends \Exception { public $stripe_code = ""; public function getStripeCode() { return $this->stripe_code; } }' );
	eval( 'namespace Stripe; class Subscription { public static function retrieve() { $answer = $GLOBALS["stripe_answer"]; if ( $answer instanceof \Exception ) { throw $answer; } return (object) array( "status" => $answer ); } } class SubscriptionSchedule extends Subscription {}' );
	eval( 'class StripeProbe { public ' . security_function( 'modules/membership/includes/Admin/Services/Stripe/StripeService.php', 'get_subscription_state' ) . '}' );
	$stripe_state         = function ( $answer, $id = 'sub_OLD' ) {
		$GLOBALS['stripe_answer'] = $answer;
		return ( new StripeProbe() )->get_subscription_state( $id );
	};
	$missing              = new Stripe\Exception\ApiErrorException();
	$missing->stripe_code = 'resource_missing';
	security_assert( 'stopped' === $stripe_state( $missing ), 'A subscription Stripe does not have is stopped' );
	security_assert( 'unknown' === $stripe_state( new Stripe\Exception\ApiErrorException() ), 'Any other Stripe error is unknown' );
	security_assert( 'stopped' === $stripe_state( 'canceled' ) && 'stopped' === $stripe_state( 'incomplete_expired' ) && 'stopped' === $stripe_state( 'canceled', 'sub_sched_1' ), 'A canceled subscription or schedule is stopped' );
	security_assert( 'live' === $stripe_state( 'active' ) && 'live' === $stripe_state( 'past_due' ) && 'live' === $stripe_state( 'not_started', 'sub_sched_1' ), 'A subscription that can still bill is live' );
}
