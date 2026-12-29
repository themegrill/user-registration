<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: PayPal plan changes, cancel, reactivate and webhook renewal under Renew Manually.
 *
 * Runs the real method bodies; no live site, database or PayPal account is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting, Squiz.PHP.Eval.Discouraged, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.BraceOnNewLine, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

namespace WPEverest\URMembership\Admin\Services\Paypal {
	class TableList {
		public static function subscriptions_table() {
			return 'subs'; }
	}
}

namespace WPEverest\URMembership\Admin\Services {
	class PaymentGatewayLogging {
		public static function __callStatic( $name, $args ) {}
	}
	class SubscriptionService {
		public function update_subscription_data_for_renewal( $row, $metas ) {
			$GLOBALS['extended'][] = $row['ID']; }
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	function ur_get_logger() {
		return new class() {
			public function __call( $name, $args ) {} };
	}
	function ur_is_paypal_old_installation() {
		return false; }
	function wp_json_encode( $value ) {
		return json_encode( $value ); }
	function is_wp_error() {
		return false; }
	function esc_html__( $text ) {
		return $text; }
	function urm_get_membership_process() {
		return array( 'renew' => $GLOBALS['renew'] ); }

	$service = 'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php';
	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging; use WPEverest\URMembership\Admin\Services\SubscriptionService;'
		. 'class ManualHarness { public $context, $membership_repository;'
		. 'private function prepare_paypal_context() { return $this->context; }'
		. 'private function should_fallback_to_legacy_paypal() { return false; }'
		. 'private function create_paypal_subscription_order() { return "subscription"; }'
		. 'private function create_paypal_one_time_order() { return "order"; }'
		. 'private function cancel_replaced_subscription() {}'
		. 'private function is_replaced_subscription() { return false; }'
		. security_function( $service, 'build_url' )
		. security_function( $service, 'cancel_subscription' )
		. security_function( $service, 'reactivate_subscription' )
		. security_function( $service, 'is_usable_paypal_subscription' )
		. str_replace( 'private function', 'public function', 'private function ' . substr( security_function( $service, 'process_subscription_webhook_event' ), strlen( 'function ' ) ) )
		. 'private function is_current_paypal_subscription() { return true; }'
		. str_replace( 'private function', 'public function', 'private function ' . substr( security_function( $service, 'apply_webhook_renewal' ), strlen( 'function ' ) ) )
		. '}'
	);

	$harness = new WPEverest\URMembership\Admin\Services\Paypal\ManualHarness();

	/**
	 * Which PayPal object a manual plan change creates.
	 *
	 * @param array $response_data Upgrade data.
	 */
	function change_plan( $response_data ) {
		$harness          = $GLOBALS['harness'];
		$harness->context = array(
			'response_data'                  => $response_data,
			'is_upgrading'                   => true,
			'is_subscription'                => true,
			'is_automatic'                   => false,
			'is_renewing'                    => false,
			'is_subscription_upgrade_revise' => false,
			'final_amount'                   => '10.00',
			'paypal_options'                 => array(
				'mode'       => 'test',
				'client_id'  => 'x',
				'secret_key' => 'y',
			),
			'membership_type'                => 'subscription',
			'has_team'                       => false,
		);
		return $harness->build_url( array(), 1, 'a@b.test', 3, 9 );
	}
	$GLOBALS['harness']   = $harness;
	$GLOBALS['options'] = array( 'user_registration_renewal_behaviour' => 'manual' );

	security_assert(
		'subscription' === change_plan(
			array(
				'chargeable_amount' => '5.00',
				'delayed_until'     => '2030-01-01',
			)
		),
		'A scheduled downgrade is billed later, not charged today'
	);
	security_assert( 'order' === change_plan( array( 'chargeable_amount' => '5.00' ) ), 'An upgrade is a one-time order' );

	$cancel = $harness->cancel_subscription( array(), array( 'subscription_id' => '' ) );
	security_assert( true === $cancel['status'], 'A one-time member can cancel' );

	$reactivate = $harness->reactivate_subscription( 'I-OLD' );
	security_assert( false === $reactivate['status'], 'Reactivate does not restart billing' );

	$harness->membership_repository = new class() {
		public function get_single_membership_by_ID() {
			return array( 'meta_value' => '{}' ); }
	};
	$row                            = array(
		'ID'      => 3,
		'user_id' => 9,
		'item_id' => 7,
	);
	$GLOBALS['extended']            = array();
	$GLOBALS['renew']               = array();
	$harness->apply_webhook_renewal( $row );
	security_assert( array() === $GLOBALS['extended'], 'A first payment does not move the dates' );
	$GLOBALS['renew'] = array( 7 );
	$harness->apply_webhook_renewal( $row );
	security_assert( array( 3 ) === $GLOBALS['extended'], 'A renewal completed by webhook moves the dates' );

	// Neither of these may reach the status write, which this harness cannot run.
	$paid_row = array(
		'ID'          => 3,
		'status'      => 'active',
		'expiry_date' => '2000-01-01',
	);
	security_assert( true === $harness->process_subscription_webhook_event( 'BILLING.SUBSCRIPTION.CREATED', 9, 3, 'I-NEW', $paid_row ), 'An unapproved checkout does not change a running plan' );
	security_assert( true === $harness->process_subscription_webhook_event( 'BILLING.SUBSCRIPTION.EXPIRED', 9, 3, 'I-NEW', $paid_row ), 'A one-cycle subscription expiring does not expire the member' );

	$spent = array(
		'status'       => 'EXPIRED',
		'billing_info' => array( 'last_payment' => array( 'amount' => array( 'value' => '5.00' ) ) ),
	);
	security_assert( true === $harness->is_usable_paypal_subscription( $spent ), 'A charged one-cycle subscription can still be switched to' );
	security_assert( false === $harness->is_usable_paypal_subscription( array( 'status' => 'EXPIRED' ) ), 'An uncharged expired subscription cannot' );

	// A downgrade switched before PayPal charged sits pending; the sale has to activate it once the one cycle is EXPIRED.
	function get_user_meta() {
		return '1'; }
	function delete_user_meta() {}

	eval(
		'namespace WPEverest\URMembership\Admin\Services\Paypal; use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging;'
		. 'class SyncHarness { const AWAITING_PAYMENT_META_PREFIX = "x_"; public $members_subscription_repository;'
		. 'private function get_paypal_rest_credentials() { return array(); }'
		. 'private function get_paypal_subscription() { return $GLOBALS["remote"]; }'
		. 'public ' . security_function( $service, 'is_usable_paypal_subscription' )
		. 'private ' . security_function( $service, 'later_date' )
		. 'public ' . security_function( $service, 'sync_subscription_from_paypal' )
		. '}'
	);
	$sync = new WPEverest\URMembership\Admin\Services\Paypal\SyncHarness();

	$sync->members_subscription_repository = new class() {
		public $query      = '';
		public $last_error = '';
		public function wpdb() {
			return $this; }
		public function get_subscription_by_subscription_id_meta() {
			return array(
				'ID'            => 3,
				'user_id'       => 9,
				'status'        => 'pending',
				'billing_cycle' => 'day',
			); }
		public function prepare( $sql ) {
			return $sql; }
		public function query( $sql ) {
			$this->query = $sql;
			return 1; }
	};
	$GLOBALS['remote'] = array(
		'status'       => 'EXPIRED',
		'billing_info' => array(
			'next_billing_time' => '2035-01-01T00:00:00Z',
			'last_payment'      => array( 'amount' => array( 'value' => '5.00' ) ),
		),
	);
	$sync->sync_subscription_from_paypal( 'I-NEW' );
	security_assert( false !== strpos( $sync->members_subscription_repository->query, "status = 'active'" ), 'A charged one-cycle downgrade is activated by its sale' );
}

