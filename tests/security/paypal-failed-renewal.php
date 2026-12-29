<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a declined PayPal renewal follows "User Status During Retry" while PayPal is still retrying it.
 *
 * Runs the real webhook handler, expiry cron, retry job and subscription backfill; no live site, database or PayPal account is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.WP.AlternativeFunctions.json_encode_json_encode, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.BraceOnNewLine, PEAR.NamingConventions.ValidClassName.Invalid, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.Files.SeparateFunctionsFromOO.Mixed, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

namespace WPEverest\URMembership\Admin\Services {
	class PaymentGatewayLogging {
		public static function __callStatic( $name, $args ) {}
	}
	class EmailService {
		public function send_email( $data, $type ) {
			$GLOBALS['mails'][] = $type; }
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';
	define( 'DAY_IN_SECONDS', 86400 );

	function wp_json_encode( $value ) {
		return json_encode( $value ); }
	function get_user_meta( $user_id, $key ) {
		return $GLOBALS['user_meta'][ $key ] ?? ''; }
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['user_meta'][ $key ] = $value; }
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['user_meta'][ $key ] ); }
	function ur_string_to_bool( $value ) {
		return 'yes' === $value; }
	function is_wp_error( $value ) {
		return $value instanceof WP_Error; }
	function ur_get_logger() {
		return new class() {
			public function __call( $name, $args ) {}
		};
	}
	function do_action( $hook, $payload = array() ) {
		$GLOBALS['events'][] = $payload['event_type'] ?? $hook; }
	function apply_filters( $hook, $value ) {
		return $value; }
	class WP_Error {
		private $status;
		public function __construct( $status = 0 ) {
			$this->status = $status; }
		public function get_error_message() {
			return 'unreachable'; }
		public function get_error_data() {
			return array( 'status' => $this->status ); }
	}

	class Rows {
		public function acquire_lock() {
			return true; }
		public function release_lock() {}
		public function get_subscription_data_by_subscription_id() {
			return $GLOBALS['row']; }
		public function get_subscription_by_subscription_id_meta() {
			return $GLOBALS['row']; }
		public function update( $id, $data ) {
			if ( ! empty( $GLOBALS['write_fails'] ) ) {
				return false; }
			if ( 50 === $id ) {
				$GLOBALS['order'] = array_merge( $GLOBALS['order'], $data );
				return 1; }
			$GLOBALS['row'] = array_merge( $GLOBALS['row'], $data );
			return 1; }
		public function update_if_subscription_id_matches( $id, $data ) {
			return $this->update( $id, $data ); }
		public function get_subscriptions_to_expire() {
			return 'active' === $GLOBALS['row']['status'] ? array(
				array(
					'subscription_id'         => 3,
					'member_id'               => 9,
					'username'                => 'member',
					'gateway_subscription_id' => 'I-SUB',
				),
			) : array(); }
		public function get_expired_subscriptions( $check_date ) {
			$GLOBALS['check_date'] = $check_date;
			return array(
				array(
					'subscription_id'         => 3,
					'member_id'               => 9,
					'expiry_date'             => $GLOBALS['row']['expiry_date'],
					'gateway_subscription_id' => $GLOBALS['row']['subscription_id'],
				),
			); }
		public function get_order_by_subscription() {
			return array(
				'order_type'     => 'subscription',
				'payment_method' => 'paypal',
			); }
		public function wpdb() {
			return new class() {
				public $last_error = '';
				public function prepare( $sql, ...$values ) {
					return array( $sql, $values ); }
				public function query( $query ) {
					if ( false !== strpos( $query[0], "status = 'active'" ) ) {
						$GLOBALS['row']['status'] = 'active'; }
					$GLOBALS['row']['expiry_date'] = $query[1][0];
					return 1; }
			};
		}
		public function retrieve() {
			return $GLOBALS['row']; }
		public function get_member_orders() {
			return $GLOBALS['order']; }
		public function get_pending_order_for_item() {
			return $GLOBALS['order']; }
		public function get_single_membership_by_ID() {
			return false; }
	}

	$paypal = 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php';
	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\EmailService; use WPEverest\URMembership\Admin\Services\CronHarness as SubscriptionService; class TableList { public static function subscriptions_table() { return "subscriptions"; } } class PaypalHarness { public $members_subscription_repository, $members_orders_repository, $orders_repository, $membership_repository; private $backfill_failed = false;'
		. 'const SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT = 10; const TERMINAL_STATUSES = array( "canceled", "expired" ); const SCHEDULED_SUBSCRIPTION_META_PREFIX = "urm_scheduled_paypal_subscription_"; const AWAITING_PAYMENT_META_PREFIX = "urm_paypal_awaiting_payment_"; const SUBSCRIPTION_ROW_LOCK_PREFIX = "urm_paypal_subscription_webhook_"; const FAILED_NOTICE_META_PREFIX = "urm_paypal_failed_notice_";'
		. 'public function __construct() { $this->members_subscription_repository = $this->members_orders_repository = $this->orders_repository = $this->membership_repository = new \Rows(); }'
		. 'public function cancel_suspended_subscription() {} private function get_paypal_rest_credentials() { return array(); } private function get_paypal_subscription() { ++$GLOBALS["lookups"]; return $GLOBALS["remote"]; } private function has_rest_credentials() { return $GLOBALS["credentials"]; } public function retry_subscription() {} private function backfill_window_start() { return 0; }'
		. 'private function get_paypal_webhook_events( $type ) { return $type === $GLOBALS["listed"][0] ? array( array( "event_type" => $type, "resource" => array( "id" => "I-SUB", "status" => $GLOBALS["listed"][1], "billing_info" => array( "failed_payments_count" => 3, "next_billing_time" => "2099-01-01T00:00:00Z" ) ) ) ) : array(); }'
		. security_function( $paypal, 'handle_subscription_webhook_event' )
		. security_function( $paypal, 'process_subscription_webhook_event' )
		. security_function( $paypal, 'is_current_paypal_subscription' )
		. security_function( $paypal, 'is_recurring_row' )
		. security_function( $paypal, 'has_pending_paypal_checkout' )
		. security_function( $paypal, 'parse_custom_id' )
		. security_function( $paypal, 'is_retrying_payment' )
		. security_function( $paypal, 'has_unpaid_decline' )
		. security_function( $paypal, 'get_retrying_billing_info' )
		. security_function( $paypal, 'get_unpaid_activation_status' )
		. security_function( $paypal, 'sync_subscription_from_paypal' )
		. security_function( $paypal, 'count_completed_cycles' )
		. security_function( $paypal, 'renewal_min_completed_cycles' )
		. security_function( $paypal, 'later_date' )
		. security_constant( $paypal, 'RENEWAL_MIN_COMPLETED_CYCLES' )
		. security_function( $paypal, 'is_retried_renewal' )
		. security_function( $paypal, 'handle_failed_renewal' )
		. security_function( $paypal, 'send_payment_retry_email' )
		. security_function( $paypal, 'maybe_send_final_notice' )
		. security_function( $paypal, 'get_live_local_status' )
		. security_function( $paypal, 'backfill_write_succeeded' )
		. security_function( $paypal, 'has_backfill_failure' )
		. security_function( $paypal, 'run_missed_subscription_backfill' )
		. security_function( $paypal, 'map_paypal_subscription_status' )
		. '}'
	);
	$service = 'modules/membership/includes/Admin/Services/SubscriptionService.php';
	eval(
		'namespace WPEverest\URMembership\Admin\Services; use WPEverest\URMembership\Admin\Services\Paypal\PaypalHarness as NewPaypalService; class CronHarness { public $members_subscription_repository, $orders_repository; private $paypal_retrying = array();'
		. security_constant( $service, 'PAYPAL_RETRY_WINDOW_DAYS' )
		. 'public function __construct() { $this->members_subscription_repository = $this->orders_repository = new \Rows(); }'
		. 'public function run_daily_delayed_membership_subscriptions() {}'
		. security_function( $service, 'daily_membership_expiration_check' )
		. security_function( $service, 'is_held_for_paypal_retry' )
		. security_function( $service, 'is_paypal_retry_open' )
		. security_function( $service, 'get_reactivated_status' )
		. security_function( $service, 'is_within_paypal_retry_window' )
		. security_function( $service, 'failed_payment_retry_callback' )
		. security_function( $service, 'daily_membership_ended_check' )
		. '}'
	);

	/** The named class constant as declared in a production file, so the case follows its value. */
	function security_constant( $relative, $name ) {
		preg_match( '/const ' . $name . ' = [^;]+;/', file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative ), $found );
		return $found[0]; }

	function days_ago( $days ) {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ); }

	/** Member 9 pays for row 3 through PayPal; PayPal has declined one renewal and will retry it. */
	function state( $status = 'active', $user_status = 'active', $enabled = 'yes' ) {
		$GLOBALS['mails']       = array();
		$GLOBALS['user_meta']   = array();
		$GLOBALS['write_fails'] = false;
		$GLOBALS['events']      = array();
		$GLOBALS['lookups']     = 0;
		$GLOBALS['order']       = array();
		$GLOBALS['credentials'] = true;
		$GLOBALS['listed']      = array( 'BILLING.SUBSCRIPTION.UPDATED', 'ACTIVE' );
		$GLOBALS['options']     = array(
			'user_registration_payment_retry_enabled'     => $enabled,
			'user_registration_payment_retry_user_status' => $user_status,
		);
		$GLOBALS['row']         = array(
			'ID'              => 3,
			'user_id'         => 9,
			'item_id'         => 7,
			'status'          => $status,
			'billing_cycle'   => 'month',
			'subscription_id' => 'I-SUB',
			'expiry_date'     => days_ago( 1 ),
		);
		$GLOBALS['remote']      = array(
			'status'       => 'ACTIVE',
			'billing_info' => array( 'failed_payments_count' => 1 ),
		);
	}

	function webhook( $type = 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', $billing_info = array(
		'failed_payments_count' => 1,
		'last_payment'          => array( 'time' => '2026-01-01T00:00:00Z' ),
	) ) {
		$method = new ReflectionMethod( 'WPEverest\URMembership\Admin\Services\Paypal\PaypalHarness', 'handle_subscription_webhook_event' );
		$method->setAccessible( true );
		return $method->invoke(
			new WPEverest\URMembership\Admin\Services\Paypal\PaypalHarness(),
			$type,
			array(
				'id'           => 'I-SUB',
				'custom_id'    => '7-9-0-3-6',
				'billing_info' => $billing_info,
			)
		);
	}

	function row_status() {
		return $GLOBALS['row']['status']; }

	state();
	security_assert( true === webhook() && 'active' === row_status(), 'A failed renewal keeps the member active while PayPal retries' );
	security_assert( array( 'payment_retry_failed' ) === $GLOBALS['mails'], 'The member is told the payment failed' );

	state( 'active', 'expired' );
	webhook();
	security_assert( 'expired' === row_status(), 'The "Expired" setting is applied' );
	security_assert( array( 'expired' ) === $GLOBALS['events'], 'The expiry is announced like any other' );
	webhook();
	security_assert( 'expired' === row_status() && 2 === count( $GLOBALS['mails'] ), 'A later attempt keeps the status and emails again' );

	$declined = array(
		'failed_payments_count' => 1,
		'last_payment'          => array( 'time' => '2026-01-01T00:00:00Z' ),
		'last_failed_payment'   => array( 'time' => '2026-02-01T00:00:00Z' ),
	);
	state();
	webhook( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', $declined );
	webhook( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', $declined );
	security_assert( 1 === count( $GLOBALS['mails'] ), 'A redelivered failure is announced once' );
	$declined['last_failed_payment']['time'] = '2026-02-06T00:00:00Z';
	webhook( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', $declined );
	security_assert( 2 === count( $GLOBALS['mails'] ), 'The next decline is announced' );

	// PayPal may count the failure only after the cycle's last retry.
	$uncounted = array(
		'failed_payments_count' => 0,
		'last_payment'          => array( 'time' => '2026-01-01T00:00:00Z' ),
		'last_failed_payment'   => array( 'time' => '2026-02-01T00:00:00Z' ),
	);
	state( 'active', 'expired' );
	$GLOBALS['remote']['billing_info'] = $uncounted;
	webhook( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', $uncounted );
	security_assert( 'expired' === row_status() && array( 'payment_retry_failed' ) === $GLOBALS['mails'], 'A first decline PayPal has not counted yet is not ignored' );

	// The retry succeeded before this older failure was delivered.
	state( 'active', 'expired' );
	$GLOBALS['remote']['billing_info']['failed_payments_count'] = 0;
	security_assert( true === webhook() && 'active' === row_status() && array() === $GLOBALS['mails'], 'A late failure does not undo a payment that has since succeeded' );
	state( 'active', 'expired' );
	$GLOBALS['remote'] = new WP_Error( 500 );
	security_assert( false === webhook() && 'active' === row_status(), 'Without an answer from PayPal nothing changes and the event is redelivered' );

	state( 'expired' );
	webhook();
	security_assert( 'expired' === row_status(), 'A failed payment never restores lost access' );

	state( 'canceled' );
	webhook();
	security_assert( 'canceled' === row_status() && array() === $GLOBALS['mails'], 'A canceled membership is left alone' );

	// Everything that is not a retried renewal of a paid membership keeps the old "pending" result.
	state( 'pending' );
	webhook();
	security_assert( 'pending' === row_status(), 'A never-activated membership gains nothing' );
	state();
	webhook( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', array( 'failed_payments_count' => 1 ) );
	security_assert( 'pending' === row_status(), 'A first payment that fails grants no access' );
	state( 'trial' );
	webhook();
	security_assert( 'pending' === row_status(), 'A trial whose first charge fails is not kept' );
	state( 'active', 'active', 'no' );
	webhook();
	security_assert( 'pending' === row_status() && array() === $GLOBALS['mails'], 'With Payment Retry off nothing changes' );

	state( 'active', 'expired' );
	$GLOBALS['write_fails'] = true;
	security_assert( false === webhook(), 'A failed status write asks PayPal to deliver again' );

	// PayPal gives up.
	state();
	webhook( 'BILLING.SUBSCRIPTION.SUSPENDED' );
	security_assert( 'canceled' === row_status() && array( 'payment_retry_cancel' ) === $GLOBALS['mails'], 'Suspension after failed payments cancels and sends the final notice' );
	state();
	webhook( 'BILLING.SUBSCRIPTION.SUSPENDED', array() );
	security_assert( array() === $GLOBALS['mails'], 'A suspension without failed payments sends no failure notice' );
	state();
	$GLOBALS['user_meta']['urm_pending_cancel_3'] = '1';
	webhook( 'BILLING.SUBSCRIPTION.SUSPENDED' );
	security_assert( array() === $GLOBALS['mails'], 'A member who cancelled gets no failure notice' );

	$cron = new WPEverest\URMembership\Admin\Services\CronHarness();

	state();
	$cron->daily_membership_expiration_check();
	security_assert( 'active' === row_status(), 'Expiry is held while PayPal retries' );
	foreach ( array(
		10 => 'active',
		12 => 'expired',
	) as $days => $expected ) {
		state();
		$GLOBALS['row']['expiry_date'] = days_ago( $days );
		$cron->daily_membership_expiration_check();
		security_assert( row_status() === $expected, "{$days} days after the billing date the membership is {$expected}" );
	}
	foreach ( array(
		'the setting is "Expired"'   => array( 'options', 'user_registration_payment_retry_user_status', 'expired' ),
		'Payment Retry is off'       => array( 'options', 'user_registration_payment_retry_enabled', 'no' ),
		'PayPal suspended it'        => array( 'remote', 'status', 'SUSPENDED' ),
		'no payment has failed'      => array( 'remote', 'billing_info', array( 'failed_payments_count' => 0 ) ),
		'the member asked to cancel' => array( 'user_meta', 'urm_pending_cancel_3', '1' ),
	) as $label => $change ) {
		state();
		$GLOBALS[ $change[0] ][ $change[1] ] = $change[2];
		$cron->daily_membership_expiration_check();
		security_assert( 'active' !== row_status(), "Expiry is not held when {$label}" );
	}
	state();
	$GLOBALS['remote'] = new WP_Error();
	$cron->daily_membership_expiration_check();
	security_assert( 'expired' === row_status(), 'An unreachable PayPal does not hold expiry' );
	foreach ( array(
		'this billing date' => array( 0, 'active' ),
		'an earlier cycle'  => array( 30, 'expired' ),
	) as $label => $case ) {
		state();
		$GLOBALS['user_meta']['urm_paypal_failed_notice_3'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - ( 1 + $case[0] ) * DAY_IN_SECONDS );
		$GLOBALS['remote']                                  = new WP_Error( 500 );
		$cron->daily_membership_expiration_check();
		security_assert( row_status() === $case[1], "PayPal unreachable, decline recorded for {$label}: {$case[1]}" );
	}

	// My Account keeps Cancel while PayPal will still charge the member.
	state( 'expired', 'expired' );
	security_assert( $cron->is_paypal_retry_open( 3 ), 'An expired member PayPal is retrying can still cancel' );
	$GLOBALS['remote']['status'] = 'SUSPENDED';
	security_assert( ! $cron->is_paypal_retry_open( 3 ), 'Nothing is left to cancel once PayPal has given up' );

	state( 'expired', 'expired' );
	$cron->failed_payment_retry_callback(
		array(
			'payment_method' => 'paypal',
			'sub_id'         => 'I-SUB',
			'member_id'      => 9,
		)
	);
	security_assert( ! isset( $GLOBALS['user_meta']['urm_is_payment_retrying'] ), 'The retry job does not count against a payment PayPal is retrying' );

	// The retry query returns one row per order, whichever gateway took it.
	state( 'expired', 'expired' );
	$job = new WPEverest\URMembership\Admin\Services\CronHarness();
	foreach ( array( 'paypal', 'stripe', 'bank' ) as $gateway ) {
		$job->failed_payment_retry_callback(
			array(
				'payment_method' => $gateway,
				'sub_id'         => 'I-SUB',
				'member_id'      => 9,
			)
		);
	}
	security_assert( ! isset( $GLOBALS['user_meta']['urm_is_payment_retrying'] ), 'An older order from another gateway does not get a retried PayPal subscription counted' );
	security_assert( 1 === $GLOBALS['lookups'], 'PayPal is asked once per subscription, not once per order' );

	$backfill = new WPEverest\URMembership\Admin\Services\Paypal\PaypalHarness();
	foreach ( array( 'expired', 'active' ) as $user_status ) {
		// With "Active" the row is "expired" only once the hold has run out.
		state( 'expired', $user_status );
		$backfill->run_missed_subscription_backfill( 0, 1 );
		security_assert( 'expired' === row_status(), "The backfill does not restore access while PayPal retries (setting: {$user_status})" );
	}
	state( 'expired', 'expired' );
	$GLOBALS['remote']['billing_info']['failed_payments_count'] = 0;
	$backfill->run_missed_subscription_backfill( 0, 1 );
	security_assert( 'active' === row_status(), 'The backfill restores the member once PayPal has collected' );

	// Only PayPal saying "unknown subscription" (404) is a clear "not retrying"; an outage is not.
	$retry_row = array(
		'payment_method' => 'paypal',
		'sub_id'         => 'I-SUB',
		'member_id'      => 9,
	);
	foreach ( array(
		array( 500, false, 'an outage does not count against the member' ),
		array( 404, true, 'a subscription PayPal does not know is still counted' ),
	) as $case ) {
		state( 'expired' );
		$GLOBALS['remote'] = new WP_Error( $case[0] );
		( new WPEverest\URMembership\Admin\Services\CronHarness() )->failed_payment_retry_callback( $retry_row );
		security_assert( isset( $GLOBALS['user_meta']['urm_is_payment_retrying'] ) === $case[1], 'Retry job: ' . $case[2] );
	}
	state( 'expired' );
	$GLOBALS['credentials'] = false;
	$GLOBALS['remote']      = new WP_Error();
	( new WPEverest\URMembership\Admin\Services\CronHarness() )->failed_payment_retry_callback( $retry_row );
	security_assert( isset( $GLOBALS['user_meta']['urm_is_payment_retrying'] ), 'A site without REST credentials keeps its retry job' );

	state( 'expired', 'expired' );
	$GLOBALS['remote'] = new WP_Error( 500 );
	$backfill->run_missed_subscription_backfill( 0, 1 );
	security_assert( 'expired' === row_status(), 'The backfill does not restore access when PayPal cannot be asked' );
	security_assert( $backfill->has_backfill_failure(), 'The window is searched again after an outage' );

	state( 'expired', 'expired' );
	$cron->daily_membership_ended_check();
	security_assert( array() === $GLOBALS['mails'], 'No "membership ended" email while PayPal retries' );
	security_assert( strtotime( $GLOBALS['check_date'] . ' UTC' ) < time() - 17 * DAY_IN_SECONDS, 'The ended check looks back past the retry window' );
	state( 'expired', 'expired' );
	$GLOBALS['row']['expiry_date'] = days_ago( 12 );
	$cron->daily_membership_ended_check();
	security_assert( array( 'membership_ended' ) === $GLOBALS['mails'], 'The ended email is due once the retry window has passed' );
	state( 'expired', 'expired', 'no' );
	$cron->daily_membership_ended_check();
	security_assert( strtotime( $GLOBALS['check_date'] . ' UTC' ) > time() - 8 * DAY_IN_SECONDS, 'With Payment Retry off the lookback is unchanged' );
	state( 'expired', 'expired' );
	$GLOBALS['remote']['status'] = 'SUSPENDED';
	$cron->daily_membership_ended_check();
	security_assert( array( 'membership_ended' ) === $GLOBALS['mails'], 'The ended email goes out once PayPal has given up' );
	state( 'expired', 'expired' );
	$GLOBALS['remote'] = new WP_Error( 401 );
	$cron->daily_membership_ended_check();
	security_assert( array( 'membership_ended' ) === $GLOBALS['mails'], 'A PayPal error does not suppress the ended email' );

	// The SUSPENDED webhook was missed and the backfill finds it.
	state();
	$GLOBALS['listed']           = array( 'BILLING.SUBSCRIPTION.SUSPENDED', 'SUSPENDED' );
	$GLOBALS['remote']['status'] = 'SUSPENDED';
	$backfill->run_missed_subscription_backfill( 0, 1 );
	security_assert( 'canceled' === row_status() && array( 'payment_retry_cancel' ) === $GLOBALS['mails'], 'The backfill sends the final notice too' );

	// A redelivered sale re-syncs the row; an older payment must not undo a later decline.
	$sync    = static function () {
		$method = new ReflectionMethod( 'WPEverest\URMembership\Admin\Services\Paypal\PaypalHarness', 'sync_subscription_from_paypal' );
		$method->setAccessible( true );
		return $method->invoke( new WPEverest\URMembership\Admin\Services\Paypal\PaypalHarness(), 'I-SUB' );
	};
	$renewal = static function ( $paid, $declined ) {
		return array(
			'status'       => 'ACTIVE',
			'billing_info' => array(
				'last_payment'        => array( 'time' => $paid ),
				'last_failed_payment' => array( 'time' => $declined ),
				'next_billing_time'   => gmdate( 'Y-m-d\TH:i:s\Z', time() + 5 * DAY_IN_SECONDS ),
				'cycle_executions'    => array(
					array(
						'tenure_type'      => 'REGULAR',
						'cycles_completed' => 2,
					),
				),
			),
		);
	};
	foreach ( array( 'expired', 'active' ) as $status ) {
		state( $status, $status );
		$due               = $GLOBALS['row']['expiry_date'];
		$GLOBALS['remote'] = $renewal( '2026-01-01T00:00:00Z', '2026-02-01T00:00:00Z' );
		security_assert( true === $sync() && row_status() === $status && $GLOBALS['row']['expiry_date'] === $due, "A replayed sale changes nothing while a later renewal is declined ({$status})" );
	}
	state( 'expired', 'expired' );
	$GLOBALS['remote'] = $renewal( '2026-02-06T00:00:00Z', '2026-02-01T00:00:00Z' );
	security_assert( true === $sync() && 'active' === row_status(), 'A payment collected after the decline restores access' );
	state( 'expired', 'expired', 'no' );
	$GLOBALS['remote'] = $renewal( '2026-01-01T00:00:00Z', '2026-02-01T00:00:00Z' );
	security_assert( true === $sync() && 'active' === row_status(), 'With Payment Retry off the sale sync is unchanged' );

	// A redelivered activation is the other way back in.
	state( 'expired', 'expired' );
	security_assert( true === webhook( 'BILLING.SUBSCRIPTION.ACTIVATED' ) && 'expired' === row_status(), 'A redelivered activation does not undo a decline' );
	state( 'expired', 'expired' );
	$GLOBALS['remote'] = new WP_Error( 500 );
	security_assert( false === webhook( 'BILLING.SUBSCRIPTION.ACTIVATED' ) && 'expired' === row_status(), 'An activation is redelivered when PayPal cannot be asked' );
	state( 'expired', 'expired' );
	$GLOBALS['remote']['billing_info']['failed_payments_count'] = 0;
	security_assert( true === webhook( 'BILLING.SUBSCRIPTION.ACTIVATED' ) && 'active' === row_status(), 'An activation with nothing declined still activates' );

	// Resuming a cancelled subscription collects nothing, so an open decline still limits access.
	$resumed = static function ( $days ) {
		return array(
			'subscription_id' => 'I-SUB',
			'expiry_date'     => days_ago( $days ),
		);
	};
	foreach ( array(
		array( 'expired', 1, null, 'expired' ),
		array( 'active', 1, null, 'active' ),
		array( 'active', 12, null, 'expired' ),
		array( 'expired', 1, 0, 'active' ),
		array( 'expired', -5, 500, 'active' ),
		array( 'expired', 1, 500, 'expired' ),
	) as $case ) {
		list( $setting, $days, $change, $expected ) = $case;
		state( 'canceled', $setting );
		if ( 0 === $change ) {
			$GLOBALS['remote']['billing_info']['failed_payments_count'] = 0;
		} elseif ( $change ) {
			$GLOBALS['remote'] = new WP_Error( $change );
		}
		security_assert( $cron->get_reactivated_status( $resumed( $days ) ) === $expected, "Reactivated as {$expected}: setting {$setting}, {$days} days past billing, PayPal case " . (int) $change );
	}

	// Late events can leave the row canceled or pending by the time PayPal reports the subscription active.
	$paid_before = array(
		'failed_payments_count' => 1,
		'last_payment'          => array( 'time' => '2026-01-01T00:00:00Z' ),
	);
	$signals     = array(
		'webhook'  => static function () {
			return webhook( 'BILLING.SUBSCRIPTION.ACTIVATED' ); },
		'backfill' => static function () use ( $backfill ) {
			$GLOBALS['listed'] = array( 'BILLING.SUBSCRIPTION.ACTIVATED', 'ACTIVE' );
			$backfill->run_missed_subscription_backfill( 0, 1 ); },
	);
	$late        = static function ( $status, $setting, $days, $billing_info ) {
		state( $status, $setting );
		$GLOBALS['row']['expiry_date']     = days_ago( $days );
		$GLOBALS['remote']['billing_info'] = $billing_info;
		$GLOBALS['order']                  = array(
			'ID'             => 50,
			'item_id'        => 7,
			'payment_method' => 'paypal',
			'status'         => 'pending',
			'total_amount'   => 10,
		);
	};
	foreach ( $signals as $source => $signal ) {
		foreach ( array( 'canceled', 'pending' ) as $status ) {
			foreach ( array(
				array( 'expired', 1, 'expired' ),
				array( 'active', 1, 'active' ),
				array( 'active', 12, 'expired' ),
			) as $case ) {
				list( $setting, $days, $expected ) = $case;
				$late( $status, $setting, $days, $paid_before );
				$due = $GLOBALS['row']['expiry_date'];
				$signal();
				security_assert( row_status() === $expected && $GLOBALS['row']['expiry_date'] === $due && 'pending' === $GLOBALS['order']['status'], "Unpaid {$status} row, {$source}, setting {$setting}, day {$days}: {$expected}, nothing marked paid" );
			}
		}
		$late( 'pending', 'expired', 1, array( 'failed_payments_count' => 1 ) );
		$signal();
		security_assert( 'active' === row_status(), "A first payment that fails is handled as before ({$source})" );
		$late( 'pending', 'expired', 1, array( 'failed_payments_count' => 0 ) );
		$signal();
		security_assert( 'active' === row_status(), "With nothing declined the activation still applies ({$source})" );
		$late( 'pending', 'expired', 1, $paid_before );
		$GLOBALS['remote'] = new WP_Error( 500 );
		$signal();
		security_assert( 'pending' === row_status(), "Nothing is activated while PayPal cannot be asked ({$source})" );
	}

	// The row can already read "active", and a further report must still not mark the open order paid.
	foreach ( array( 'BILLING.SUBSCRIPTION.ACTIVATED', 'BILLING.SUBSCRIPTION.UPDATED' ) as $type ) {
		$late( 'active', 'active', 1, $paid_before );
		security_assert( true === webhook( $type ) && 'pending' === $GLOBALS['order']['status'], "{$type} on an active row marks nothing paid while a renewal is declined" );
	}
	$late( 'active', 'active', 1, $paid_before );
	$GLOBALS['remote'] = new WP_Error( 500 );
	security_assert( false === webhook( 'BILLING.SUBSCRIPTION.ACTIVATED' ) && 'pending' === $GLOBALS['order']['status'], 'An open order waits while PayPal cannot be asked' );
	$late( 'pending', 'active', 1, array( 'failed_payments_count' => 1 ) );
	webhook( 'BILLING.SUBSCRIPTION.ACTIVATED' );
	security_assert( 'completed' === $GLOBALS['order']['status'], 'A first checkout order is completed as before' );

	// A trial plan's renewal order looks free to the backfill.
	foreach ( array(
		array( $paid_before, 'pending' ),
		array( array( 'failed_payments_count' => 0 ), 'completed' ),
	) as $case ) {
		$late( 'canceled', 'active', 1, $case[0] );
		$GLOBALS['order']['trial_status'] = 'on';
		$signals['backfill']();
		security_assert( 'active' === row_status() && $GLOBALS['order']['status'] === $case[1], "Backfill leaves a trial plan's order {$case[1]}" );
	}
}
