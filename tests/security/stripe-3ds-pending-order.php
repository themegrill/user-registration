<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Regression for themegrill/user-registration-pro#2118:
 * 1. handle_succeeded_invoice() must complete an existing pending or failed 3DS order matched by
 *    transaction_id, activate the pending subscription, and grant any deferred membership role.
 * 2. handle_webhook() must dispatch both invoice.payment_succeeded and invoice.paid.
 * 3. Delivering invoice.payment_succeeded and invoice.paid for the same 3DS signup must be idempotent
 *    and never downgrade or modify completed/refunded orders.
 * 4. run_missed_payment_backfill() must complete pending/failed orders matched by transaction_id,
 *    activate pending subscriptions, grant pending roles, and flag failures.
 * 5. handle_failed_invoice() must keep urm_pending_login_ while an initial pending payment still has
 *    next_payment_attempt, and handle_failed_payment_intent() must never downgrade completed/refunded orders.
 * 6. create_subscription() must persist transaction_id on incomplete subscriptions even without 3DS2 source,
 *    and AJAX::confirm_payment() must allow a succeeded browser callback when the webhook already settled it.
 * 7. handle_succeeded_invoice() must call sendEmail() when it moves a pending/failed order to completed, because
 *    the later browser confirm_payment()/update_order() path returns early on already-completed orders.
 * 8. update_order() lock timeout must succeed (without sending email) when the webhook already completed this
 *    PaymentIntent, and still error when the order remains pending.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.Security.NonceVerification.Missing, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.GlobalVariablesOverride.Prohibited

namespace Stripe {
	class StripeObject {
		private $values;
		public function __construct( $values ) {
			$this->values = $values;
		}
		public function __call( $name, $arguments ) {
			return $this->values;
		}
	}

	class Event {
		public static function all( $params ) {
			return new StripeObject(
				array_map(
					function ( $invoice ) {
						return (object) array( 'data' => (object) array( 'object' => new StripeObject( $invoice + array( 'created' => 1791417600 ) ) ) );
					},
					$GLOBALS['stripe_invoices']
				)
			);
		}

		public static function retrieve( $id ) {
			return $GLOBALS['stripe_events'][ $id ] ?? array();
		}
	}

	class Invoice {
		public static function retrieve( $params ) {
			$id = is_array( $params ) ? ( $params['id'] ?? '' ) : $params;
			return new StripeObject( array( 'payments' => array( 'data' => $GLOBALS['stripe_payments'][ $id ] ?? array() ) ) );
		}
	}

	class PaymentIntent {
		public static function retrieve( $id ) {
			$row = $GLOBALS['stripe_payment_intents'][ $id ] ?? array();
			return (object) array_merge(
				array(
					'id'              => $id,
					'status'          => 'succeeded',
					'livemode'        => false,
					'amount'          => 1000,
					'amount_received' => 1000,
					'currency'        => 'gbp',
				),
				$row
			);
		}
	}

	class Stripe {
		public static function setApiKey( $key ) {}
	}
}

namespace WPEverest\URMembership\Admin\Services {
	class MembersService {
		public function maybe_grant_pending_role( $user_id ) {
			$GLOBALS['granted_roles'][] = (int) $user_id;
		}
		public function login_member( $member_id, $check_just_created, $password = '' ) {
			return true;
		}
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	const PERIOD_START = 1791417600;
	const PERIOD_END   = 1794096000;

	class PaymentGatewayLogging {
		public static function log_webhook_received( $gateway, $message, $context = array() ) {}
		public static function log_webhook_processed( $gateway, $message, $context = array() ) {
			$GLOBALS['processed_logs'][] = $message;
		}
		public static function log_general( $gateway, $message, $level = '' ) {
			$GLOBALS['general_logs'][] = $message;
		}
		public static function log_error( $gateway, $message, $context = array() ) {
			$GLOBALS['logged_errors'][] = $message;
		}
	}

	class SecurityLogger {
		public function info( $message, $context = array() ) {
			$GLOBALS['info_logs'][] = $message;
		}
		public function error( $message, $context = array() ) {
			$GLOBALS['logged_errors'][] = $message;
		}
	}

	class SubscriptionService {
		public static function get_expiry_date( $start, $period, $value ) {
			return ( new DateTime( $start ) )->modify( "+{$value} {$period}" )->format( 'Y-m-d' );
		}
		public function update_subscription_data_for_renewal( $subscription, $metas ) {}
	}

	class OrderService {
		public function prepare_orders_data( $info, $member_id, $subscription ) {
			return array( 'orders_data' => array() );
		}
	}

	class MembersOrderRepository {
		public function get_member_orders( $member_id ) {
			return $GLOBALS['latest_order'];
		}
		public function does_transaction_id_exists( $transaction_id, $exclude_id = 0 ) {
			return false;
		}
		public function update( $id, $data ) {
			return ( new OrdersRepository() )->update( $id, $data );
		}
	}

	class OrdersRepository {
		public function get_order_by_transaction_id( $tx_id ) {
			return $GLOBALS['orders_by_tx'][ $tx_id ] ?? array();
		}
		public function get_order_by_subscription( $sub_id ) {
			return $GLOBALS['unlinked_order'];
		}
		public function get_unlinked_order_by_subscription( $sub_id ) {
			return $GLOBALS['unlinked_order'];
		}
		public function create( $data ) {
			if ( isset( $GLOBALS['order_create_ok'] ) && false === $GLOBALS['order_create_ok'] ) {
				return array();
			}
			$GLOBALS['orders_created'][] = $data;
			return 999;
		}
		public function update( $id, $data ) {
			if ( false === $GLOBALS['order_update_ok'] ) {
				return false;
			}
			$GLOBALS['order_updates'][] = array( 'id' => $id, 'data' => $data );
			foreach ( $GLOBALS['orders_by_tx'] as $tx => $row ) {
				if ( (int) ( $row['ID'] ?? 0 ) === (int) $id ) {
					$GLOBALS['orders_by_tx'][ $tx ] = array_merge( $row, $data );
				}
			}
			if ( (int) ( $GLOBALS['latest_order']['ID'] ?? 0 ) === (int) $id ) {
				$GLOBALS['latest_order'] = array_merge( $GLOBALS['latest_order'], $data );
			}
			return 1;
		}
		public function complete_open_order( $order_id, $transaction_id = null ) {
			if ( false === $GLOBALS['order_update_ok'] ) {
				return false;
			}
			$row = null;
			foreach ( $GLOBALS['orders_by_tx'] as $existing ) {
				if ( (int) ( $existing['ID'] ?? 0 ) === (int) $order_id ) {
					$row = $existing;
					break;
				}
			}
			if ( null !== $row && ! in_array( $row['status'] ?? '', array( 'pending', 'failed', '' ), true ) ) {
				return 0;
			}
			$data = array( 'status' => 'completed' );
			if ( null !== $transaction_id ) {
				$data['transaction_id'] = $transaction_id;
			}
			$this->update( $order_id, $data );
			return 1;
		}
		public function mark_stripe_payment_email_due( $order_id, $kind ) {
			$GLOBALS['email_due'][ (int) $order_id ] = (string) $kind;
			return true;
		}
		public function get_stripe_payment_email_due( $order_id ) {
			return (string) ( $GLOBALS['email_due'][ (int) $order_id ] ?? '' );
		}
		public function clear_stripe_payment_email_due( $order_id ) {
			unset( $GLOBALS['email_due'][ (int) $order_id ] );
			return true;
		}
	}

	class SubscriptionRepoDouble {
		public function get_membership_by_subscription_id( $id, $secondary = false ) {
			return $GLOBALS['membership_lookup'][ $id ] ?? array();
		}
		public function get_subscription_by_subscription_id_meta( $id ) {
			return $GLOBALS['backfill_sub_lookup'][ $id ] ?? array();
		}
		public function retrieve( $id ) {
			return $GLOBALS['subscriptions_db'][ $id ] ?? array();
		}
		public function update( $id, $data ) {
			if ( false === $GLOBALS['sub_update_ok'] ) {
				return false;
			}
			$GLOBALS['sub_updates'][] = array( 'id' => $id, 'data' => $data );
			if ( isset( $GLOBALS['subscriptions_db'][ $id ] ) ) {
				$GLOBALS['subscriptions_db'][ $id ] = array_merge( $GLOBALS['subscriptions_db'][ $id ], $data );
			}
			if ( isset( $GLOBALS['membership_lookup'] ) ) {
				foreach ( $GLOBALS['membership_lookup'] as $k => $row ) {
					if ( (int) ( $row['sub_id'] ?? 0 ) === (int) $id ) {
						$GLOBALS['membership_lookup'][ $k ] = array_merge( $row, $data );
					}
				}
			}
			if ( isset( $GLOBALS['backfill_sub_lookup'] ) ) {
				foreach ( $GLOBALS['backfill_sub_lookup'] as $k => $row ) {
					if ( (int) ( $row['ID'] ?? 0 ) === (int) $id ) {
						$GLOBALS['backfill_sub_lookup'][ $k ] = array_merge( $row, $data );
					}
				}
			}
			return 1;
		}
		public function acquire_lock( $name, $timeout = 5 ) {
			$GLOBALS['locks_acquired'][] = $name;
			return $GLOBALS['lock_acquire_ok'];
		}
		public function release_lock( $name ) {
			$GLOBALS['locks_released'][] = $name;
			return 1;
		}
		public function get_subscription_data_by_member_and_membership_id( $member_id, $item_id ) {
			foreach ( $GLOBALS['subscriptions_db'] as $row ) {
				if ( (int) ( $row['user_id'] ?? 0 ) === (int) $member_id && (int) ( $row['item_id'] ?? 0 ) === (int) $item_id ) {
					return $row;
				}
			}
			return array();
		}
	}

	class MembershipRepoDouble {
		public function get_single_membership_by_ID( $id ) {
			return array(
				'post_title' => 'QA Plan',
				'meta_value' => json_encode(
					array(
						'type'         => 'subscription',
						'amount'       => 29,
						'subscription' => array(
							'duration' => 'month',
							'value'    => 1,
						),
					)
				),
			);
		}
	}

	function ur_get_membership_signup_message( $member_id, $message ) {
		return $message;
	}
	function ur_get_logger() {
		return new SecurityLogger();
	}
	function get_user_meta( $user_id, $key, $single = false ) {
		return '';
	}
	function update_user_meta( $user_id, $key, $value ) {
		return true;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['transients'][ $key ] );
		$GLOBALS['deleted_transients'][] = $key;
		return true;
	}
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
	function esc_html__( $text, $domain = null ) {
		return $text;
	}
	function wp_die() {
		throw new SecurityResponse( false, 'wp_die', 500 );
	}
	function urm_get_membership_process( $member_id ) {
		return $GLOBALS['membership_process'];
	}
	function ur_clear_pending_member_session( $user_id ) {
		$GLOBALS['cleared_pending_sessions'][] = (int) $user_id;
	}
	function ur_membership_verify_nonce( $action ) {}
	function is_user_logged_in() {
		return ! empty( $GLOBALS['logged_in'] );
	}
	function ur_get_user_login_option( $member_id ) {
		return 'payment';
	}
	function ur_string_to_bool( $val ) {
		return (bool) $val;
	}
	function apply_filters( $tag, $value ) {
		return $value;
	}

	$stripe_file = 'modules/membership/includes/Admin/Services/Stripe/StripeService.php';
	$ajax_file   = 'modules/membership/includes/AJAX.php';
	function ur_check_module_activation( $module ) {
		return false;
	}
	eval( security_function( 'modules/functions-ur-modules.php', 'urm_get_order_team_id' ) );

	$methods = 'public static ' . security_function( $stripe_file, 'get_handled_webhook_events' );
	foreach ( array( 'handle_webhook', 'handle_succeeded_invoice', 'handle_failed_invoice', 'handle_failed_payment_intent', 'run_missed_payment_backfill', 'get_invoice_payment_intent_id', 'get_invoice_period', 'extract_stripe_id', 'is_renewing_membership', 'has_backfill_failure' ) as $method ) {
		$methods .= security_function( $stripe_file, $method );
	}
	eval(
		'class Stripe3dsPendingRunner {
			public $members_orders_repository;
			public $orders_repository;
			public $members_subscription_repository;
			public $membership_repository;
			private $backfill_failed = false;
			public function __construct() {
				$this->members_orders_repository       = new MembersOrderRepository();
				$this->orders_repository               = new OrdersRepository();
				$this->members_subscription_repository = new SubscriptionRepoDouble();
				$this->membership_repository           = new MembershipRepoDouble();
			}
			private function cancel_replaced_subscription_for_paid_upgrade( int $member_id, array $paid, string $sub_id ): void {
				$GLOBALS["replaced_cancel_calls"][] = $sub_id;
			}
			private function stop_replaced_subscription( $old, $new, $member_id, $status ) {}
			private function sync_local_subscription_from_stripe( $sub_id, $current, $status ) {}
			private function send_paid_upgrade_email( int $member_id, array $order, array $subscription ): void {
				$GLOBALS["emails_sent"][] = array(
					"order_id"     => $order["ID"] ?? 0,
					"member_id"    => $member_id,
					"is_upgrading" => true,
				);
			}
			public function sendEmail( $ID, $member_subscription, $membership_metas, $member_id, $response, $is_upgrading = false ) {
				$GLOBALS["emails_sent"][] = array(
					"order_id"     => $ID,
					"member_id"    => $member_id,
					"is_upgrading" => (bool) $is_upgrading,
				);
				return array( "status" => true, "message" => "ok" );
			}
			public function handle_scheduled_subscription_started( $event ) {}
			public function handle_refunded_charge( $event ) {}
			public function handle_dispute_created( $event ) {}
			public function handle_dispute_updated( $event ) {}
			public function handle_dispute_closed( $event ) {}
			' . $methods . '
		}'
	);

	// Minimal StripeService stand-in for testing AJAX::confirm_payment() race handling directly.
	eval(
		'class StripeService {
			public function update_order( $data ) {
				return array( "status" => true, "message" => "Payment already verified." );
			}
		}'
	);
	eval(
		'class MembersService {
			public function maybe_grant_pending_role( $user_id ) {
				$GLOBALS["granted_roles"][] = (int) $user_id;
			}
			public function login_member( $member_id, $check, $password = "" ) { return true; }
		}'
	);
	eval(
		'class AjaxConfirmRunner {
			public static function verify_pending_member_session( $member_id ) {
				return ! empty( $GLOBALS["valid_pending_session"] );
			}
			private static ' . security_function( $ajax_file, 'should_auto_login_after_payment' ) . '
			private static ' . security_function( $ajax_file, 'get_verified_team_id' ) . '
			public static ' . security_function( $ajax_file, 'confirm_payment' ) . '
		}'
	);

	function reset_3ds_fixtures() {
		$GLOBALS['orders_by_tx']        = array();
		$GLOBALS['unlinked_order']      = array();
		$GLOBALS['latest_order']        = array();
		$GLOBALS['orders_created']      = array();
		$GLOBALS['order_updates']       = array();
		$GLOBALS['order_update_ok']     = true;
		$GLOBALS['sub_update_ok']       = true;
		$GLOBALS['lock_acquire_ok']     = true;
		$GLOBALS['locks_acquired']      = array();
		$GLOBALS['locks_released']      = array();
		$GLOBALS['replaced_cancel_calls'] = array();
		$GLOBALS['subscriptions_db']    = array();
		$GLOBALS['membership_lookup']   = array();
		$GLOBALS['backfill_sub_lookup'] = array();
		$GLOBALS['sub_updates']         = array();
		$GLOBALS['granted_roles']       = array();
		$GLOBALS['ajax_granted_roles']  = array();
		$GLOBALS['transients']          = array();
		$GLOBALS['deleted_transients']  = array();
		$GLOBALS['logged_errors']       = array();
		$GLOBALS['general_logs']        = array();
		$GLOBALS['processed_logs']      = array();
		$GLOBALS['info_logs']           = array();
		$GLOBALS['stripe_events']       = array();
		$GLOBALS['stripe_invoices']     = array();
		$GLOBALS['stripe_payments']     = array();
		$GLOBALS['membership_process']  = array( 'renew' => array(), 'upgrade' => array(), 'multiple' => array() );
		$GLOBALS['logged_in']           = false;
		$GLOBALS['caps']                = array();
		$GLOBALS['valid_pending_session'] = false;
		$GLOBALS['emails_sent']         = array();
		$GLOBALS['email_due']           = array();
		$GLOBALS['order_create_ok']     = true;
		$GLOBALS['stripe_payment_intents'] = array();
		$GLOBALS['cleared_pending_sessions'] = array();
	}

	eval(
		'class StripeConfirmLockRunner {
			public $members_orders_repository;
			public $orders_repository;
			public $members_subscription_repository;
			public $membership_repository;
			public function __construct() {
				$this->members_orders_repository       = new MembersOrderRepository();
				$this->orders_repository               = new OrdersRepository();
				$this->members_subscription_repository = new SubscriptionRepoDouble();
				$this->membership_repository           = new MembershipRepoDouble();
			}
			public static function get_stripe_settings() {
				return array(
					"secret_key"      => "sk_test_fixture",
					"publishable_key" => "pk_test_fixture",
					"mode"            => "test",
					"is_stipe_enabled"=> "yes",
				);
			}
			private function is_amount_checked_order( $order ) {
				return false;
			}
			private ' . security_function( $stripe_file, 'update_order_error' ) . '
			public ' . security_function( $stripe_file, 'update_order' ) . '
		}'
	);

	$runner = new Stripe3dsPendingRunner();

	// 1. handle_succeeded_invoice() completes an existing pending 3DS order, activates the pending subscription, and grants pending role.
	reset_3ds_fixtures();
	$GLOBALS['orders_by_tx']['pi_3ds_1']     = array( 'ID' => 101, 'user_id' => 42, 'subscription_id' => 77, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][77]         = array( 'ID' => 77, 'user_id' => 42, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_3ds'] = array( 'user_id' => 42, 'item_id' => 12, 'sub_id' => 77, 'status' => 'pending' );
	$invoice_3ds                             = array(
		'id'     => 'in_3ds_1',
		'parent' => array( 'subscription_details' => array( 'subscription' => 'sub_3ds' ) ),
		'lines'  => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
	);
	$GLOBALS['stripe_payments']['in_3ds_1']  = array(
		array( 'status' => 'paid', 'payment' => array( 'payment_intent' => 'pi_3ds_1' ) ),
	);
	$runner->handle_succeeded_invoice( array( 'id' => 'evt_1', 'type' => 'invoice.payment_succeeded', 'data' => array( 'object' => $invoice_3ds ) ), 'sub_3ds' );
	security_assert( 'completed' === $GLOBALS['orders_by_tx']['pi_3ds_1']['status'], 'Pending 3DS order is marked completed by handle_succeeded_invoice()' );
	security_assert( array() === $GLOBALS['orders_created'], 'No duplicate order created when completing pending 3DS order' );
	security_assert( 'active' === $GLOBALS['subscriptions_db'][77]['status'], 'Pending 3DS subscription is activated by handle_succeeded_invoice()' );
	security_assert( '2026-11-08 00:00:00' === $GLOBALS['subscriptions_db'][77]['expiry_date'], 'Subscription expiry is set from invoice period' );
	security_assert( array( 42 ) === $GLOBALS['granted_roles'], 'Pending membership role is granted when 3DS invoice succeeds' );
	security_assert(
		array(
			array(
				'order_id'     => 101,
				'member_id'    => 42,
				'is_upgrading' => false,
			),
		) === $GLOBALS['emails_sent'],
		'Webhook-first pending completion sends payment emails once'
	);

	// 2. Delivering invoice.paid after invoice.payment_succeeded for the same 3DS signup is idempotent and handle_webhook() routes invoice.paid.
	$GLOBALS['stripe_events']['evt_paid'] = array(
		'id'   => 'evt_paid',
		'type' => 'invoice.paid',
		'data' => array( 'object' => $invoice_3ds ),
	);
	$GLOBALS['order_updates'] = array();
	$GLOBALS['sub_updates']   = array();
	$GLOBALS['emails_sent']   = array();
	$runner->handle_webhook( array( 'id' => 'evt_paid' ), null );
	security_assert( array() === $GLOBALS['order_updates'], 'Duplicate invoice.paid does not rewrite an already completed order' );
	security_assert( array() === $GLOBALS['sub_updates'], 'Duplicate invoice.paid does not mutate an already active subscription' );
	security_assert( array() === $GLOBALS['emails_sent'], 'Duplicate invoice.paid does not resend payment emails' );

	// 3. handle_webhook() with invoice.paid as the sole delivery completes a pending 3DS order (Basil payload).
	reset_3ds_fixtures();
	$GLOBALS['orders_by_tx']['pi_paid_only']     = array( 'ID' => 102, 'user_id' => 43, 'subscription_id' => 78, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][78]             = array( 'ID' => 78, 'user_id' => 43, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_paid']    = array( 'user_id' => 43, 'item_id' => 12, 'sub_id' => 78, 'status' => 'pending' );
	$GLOBALS['stripe_payments']['in_paid_only']  = array(
		array( 'status' => 'paid', 'payment' => array( 'payment_intent' => 'pi_paid_only' ) ),
	);
	$GLOBALS['stripe_events']['evt_paid_only']   = array(
		'id'   => 'evt_paid_only',
		'type' => 'invoice.paid',
		'data' => array(
			'object' => array(
				'id'     => 'in_paid_only',
				'parent' => array( 'subscription_details' => array( 'subscription' => 'sub_paid' ) ),
				'lines'  => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
			),
		),
	);
	$runner->handle_webhook( array( 'id' => 'evt_paid_only' ), null );
	security_assert( 'completed' === $GLOBALS['orders_by_tx']['pi_paid_only']['status'], 'invoice.paid completes a pending 3DS order' );
	security_assert( 'active' === $GLOBALS['subscriptions_db'][78]['status'], 'invoice.paid activates a pending 3DS subscription' );
	security_assert( array( 43 ) === $GLOBALS['granted_roles'], 'invoice.paid grants pending role for 3DS signup' );
	security_assert(
		array(
			array(
				'order_id'     => 102,
				'member_id'    => 43,
				'is_upgrading' => false,
			),
		) === $GLOBALS['emails_sent'],
		'invoice.paid-only webhook-first completion sends payment emails once'
	);

	// 4. handle_succeeded_invoice() recovers a failed order matched by transaction_id and never overwrites a refunded order.
	reset_3ds_fixtures();
	$GLOBALS['orders_by_tx']['pi_failed']     = array( 'ID' => 103, 'user_id' => 44, 'subscription_id' => 79, 'status' => 'failed' );
	$GLOBALS['subscriptions_db'][79]          = array( 'ID' => 79, 'user_id' => 44, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_rec']  = array( 'user_id' => 44, 'item_id' => 12, 'sub_id' => 79, 'status' => 'pending' );
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_rec',
			'type' => 'invoice.payment_succeeded',
			'data' => array(
				'object' => array(
					'id'             => 'in_rec',
					'payment_intent' => 'pi_failed',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_rec'
	);
	security_assert( 'completed' === $GLOBALS['orders_by_tx']['pi_failed']['status'], 'Failed 3DS order is recovered to completed on invoice success' );

	$GLOBALS['orders_by_tx']['pi_ref'] = array( 'ID' => 104, 'user_id' => 45, 'subscription_id' => 80, 'status' => 'refunded' );
	$GLOBALS['subscriptions_db'][80]   = array( 'ID' => 80, 'user_id' => 45, 'item_id' => 12, 'status' => 'canceled', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_ref'] = array( 'user_id' => 45, 'item_id' => 12, 'sub_id' => 80, 'status' => 'canceled' );
	$GLOBALS['order_updates'] = array();
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_ref',
			'type' => 'invoice.payment_succeeded',
			'data' => array(
				'object' => array(
					'id'             => 'in_ref',
					'payment_intent' => 'pi_ref',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_ref'
	);
	security_assert( 'refunded' === $GLOBALS['orders_by_tx']['pi_ref']['status'] && array() === $GLOBALS['order_updates'], 'Refunded order is never overwritten to completed by invoice webhook' );

	// 5. run_missed_payment_backfill() completes pending/failed orders matched by transaction_id, activates pending sub, grants role, and skips completed/refunded.
	reset_3ds_fixtures();
	$GLOBALS['backfill_sub_lookup']['sub_bf'] = array( 'ID' => 81, 'user_id' => 46, 'item_id' => 12, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][81]          = $GLOBALS['backfill_sub_lookup']['sub_bf'];
	$GLOBALS['orders_by_tx']['pi_bf_pend']    = array( 'ID' => 105, 'user_id' => 46, 'subscription_id' => 81, 'status' => 'pending' );
	$GLOBALS['stripe_invoices']               = array(
		array(
			'id'             => 'in_bf_1',
			'subscription'   => 'sub_bf',
			'payment_intent' => 'pi_bf_pend',
		),
	);
	$runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( 'completed' === $GLOBALS['orders_by_tx']['pi_bf_pend']['status'], 'Backfill completes pending order matched by transaction_id' );
	security_assert( 'active' === $GLOBALS['subscriptions_db'][81]['status'], 'Backfill activates pending subscription alongside completed order' );
	security_assert( array( 46 ) === $GLOBALS['granted_roles'], 'Backfill grants pending role after completing 3DS order' );
	security_assert( false === $runner->has_backfill_failure(), 'Successful pending order completion in backfill does not flag failure' );

	// 5b. Backfill flags failure when updating a pending order fails, and ignores completed/refunded orders.
	reset_3ds_fixtures();
	$GLOBALS['backfill_sub_lookup']['sub_bf2'] = array( 'ID' => 82, 'user_id' => 47, 'item_id' => 12, 'status' => 'pending' );
	$GLOBALS['orders_by_tx']['pi_bf_err']      = array( 'ID' => 106, 'user_id' => 47, 'subscription_id' => 82, 'status' => 'pending' );
	$GLOBALS['orders_by_tx']['pi_bf_done']     = array( 'ID' => 107, 'user_id' => 47, 'subscription_id' => 82, 'status' => 'completed' );
	$GLOBALS['orders_by_tx']['pi_bf_ref']      = array( 'ID' => 108, 'user_id' => 47, 'subscription_id' => 82, 'status' => 'refunded' );
	$GLOBALS['order_update_ok']                = false;
	$GLOBALS['stripe_invoices']                = array(
		array( 'id' => 'in_bf_e', 'subscription' => 'sub_bf2', 'payment_intent' => 'pi_bf_err' ),
		array( 'id' => 'in_bf_d', 'subscription' => 'sub_bf2', 'payment_intent' => 'pi_bf_done' ),
		array( 'id' => 'in_bf_r', 'subscription' => 'sub_bf2', 'payment_intent' => 'pi_bf_ref' ),
	);
	$fail_runner = new Stripe3dsPendingRunner();
	$fail_runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( true === $fail_runner->has_backfill_failure(), 'Failed order completion in backfill flags has_backfill_failure()' );
	security_assert( 'completed' === $GLOBALS['orders_by_tx']['pi_bf_done']['status'] && 'refunded' === $GLOBALS['orders_by_tx']['pi_bf_ref']['status'], 'Backfill leaves completed and refunded orders untouched' );

	// 5c. Backfill linking an unlinked signup order also activates a pending subscription and grants pending role.
	reset_3ds_fixtures();
	$GLOBALS['backfill_sub_lookup']['sub_unlinked'] = array( 'ID' => 84, 'user_id' => 53, 'item_id' => 12, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][84]                = $GLOBALS['backfill_sub_lookup']['sub_unlinked'];
	$GLOBALS['unlinked_order']                      = array( 'ID' => 113 );
	$GLOBALS['stripe_invoices']                     = array(
		array(
			'id'             => 'in_bf_unlinked',
			'subscription'   => 'sub_unlinked',
			'payment_intent' => 'pi_bf_unlinked',
			'billing_reason' => 'subscription_create',
		),
	);
	$runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( 'active' === $GLOBALS['subscriptions_db'][84]['status'], 'Backfill activates pending subscription when linking unlinked signup order' );
	security_assert( array( 53 ) === $GLOBALS['granted_roles'], 'Backfill grants pending role when linking unlinked signup order' );

	// 6. handle_failed_invoice() preserves urm_pending_login_ while initial pending payment has next_payment_attempt, and deletes it on final failure.
	reset_3ds_fixtures();
	$GLOBALS['transients']['urm_pending_login_48'] = 'hash_48';
	$GLOBALS['membership_lookup']['sub_3ds_try']   = array( 'user_id' => 48, 'item_id' => 12, 'sub_id' => 83, 'status' => 'pending' );
	$runner->handle_failed_invoice( array( 'id' => 'evt_f1', 'data' => array( 'object' => array( 'id' => 'in_f1', 'next_payment_attempt' => 1791500000 ) ) ), 'sub_3ds_try' );
	security_assert( isset( $GLOBALS['transients']['urm_pending_login_48'] ), 'urm_pending_login_ survives intermediate invoice.payment_failed while 3DS is in flight' );

	$runner->handle_failed_invoice( array( 'id' => 'evt_f2', 'data' => array( 'object' => array( 'id' => 'in_f2', 'next_payment_attempt' => null ) ) ), 'sub_3ds_try' );
	security_assert( ! isset( $GLOBALS['transients']['urm_pending_login_48'] ), 'urm_pending_login_ is deleted when invoice.payment_failed has no next_payment_attempt' );

	// 7. handle_failed_payment_intent() marks pending order failed, never downgrades completed/refunded orders, and handles missing orders cleanly.
	reset_3ds_fixtures();
	$GLOBALS['transients']['urm_pending_login_49'] = 'hash_49';
	$GLOBALS['orders_by_tx']['pi_f_pend']          = array( 'ID' => 109, 'user_id' => 49, 'status' => 'pending' );
	$GLOBALS['orders_by_tx']['pi_f_comp']          = array( 'ID' => 110, 'user_id' => 50, 'status' => 'completed' );
	$GLOBALS['orders_by_tx']['pi_f_ref']           = array( 'ID' => 111, 'user_id' => 51, 'status' => 'refunded' );
	$runner->handle_failed_payment_intent( array( 'id' => 'evt_pi1', 'data' => array( 'object' => array( 'id' => 'pi_f_pend' ) ) ) );
	security_assert( 'failed' === $GLOBALS['orders_by_tx']['pi_f_pend']['status'], 'handle_failed_payment_intent() marks pending order failed' );
	security_assert( ! isset( $GLOBALS['transients']['urm_pending_login_49'] ), 'handle_failed_payment_intent() deletes pending login transient for failed pending order' );

	$GLOBALS['order_updates'] = array();
	$runner->handle_failed_payment_intent( array( 'id' => 'evt_pi2', 'data' => array( 'object' => array( 'id' => 'pi_f_comp' ) ) ) );
	$runner->handle_failed_payment_intent( array( 'id' => 'evt_pi3', 'data' => array( 'object' => array( 'id' => 'pi_f_ref' ) ) ) );
	$runner->handle_failed_payment_intent( array( 'id' => 'evt_pi4', 'data' => array( 'object' => array( 'id' => 'pi_missing' ) ) ) );
	security_assert( array() === $GLOBALS['order_updates'], 'handle_failed_payment_intent() does not downgrade completed/refunded orders and handles missing orders safely' );

	// 8. AJAX::confirm_payment() lets a succeeded 3DS callback succeed when webhook already completed the order, while still rejecting failed or mismatched callbacks.
	reset_3ds_fixtures();
	$GLOBALS['valid_pending_session'] = true;
	$GLOBALS['latest_order']          = array(
		'ID'             => 112,
		'user_id'        => 52,
		'item_id'        => 12,
		'payment_method' => 'stripe',
		'status'         => 'completed',
		'transaction_id' => 'pi_race_3ds',
	);
	$_POST = array(
		'member_id'      => 52,
		'form_response'  => json_encode( array( 'form_id' => 1 ) ),
		'payment_status' => 'succeeded',
		'payment_result' => array( 'paymentIntent' => array( 'id' => 'pi_race_3ds' ) ),
		'members_data'   => json_encode( array() ),
	);
	$res_race = security_response(
		function () {
			AjaxConfirmRunner::confirm_payment();
		}
	);
	security_assert( true === $res_race->success, 'AJAX::confirm_payment() succeeds when webhook already completed the matching 3DS order' );
	security_assert( array( 52 ) === $GLOBALS['granted_roles'], 'AJAX::confirm_payment() still runs pending role grant after webhook completion' );

	$_POST['payment_result'] = array(
		'id'             => 'sub_race_3ds',
		'latest_invoice' => array(
			'payment_intent' => array(
				'id' => 'pi_race_3ds',
			),
		),
	);
	$res_sub_pi              = security_response(
		function () {
			AjaxConfirmRunner::confirm_payment();
		}
	);
	security_assert( true === $res_sub_pi->success, 'AJAX::confirm_payment() also recognizes latest_invoice.payment_intent.id when webhook already settled the 3DS subscription order' );

	$_POST['payment_result'] = array( 'paymentIntent' => array( 'id' => 'pi_wrong' ) );
	$res_wrong_pi            = security_response(
		function () {
			AjaxConfirmRunner::confirm_payment();
		}
	);
	security_assert( false === $res_wrong_pi->success, 'AJAX::confirm_payment() rejects a mismatched PaymentIntent on an already completed order' );

	$_POST['payment_status'] = 'failed';
	$_POST['payment_result'] = array( 'paymentIntent' => array( 'id' => 'pi_race_3ds' ) );
	$res_failed              = security_response(
		function () {
			AjaxConfirmRunner::confirm_payment();
		}
	);
	security_assert( false === $res_failed->success, 'AJAX::confirm_payment() rejects a failed callback on an already completed non-upgrade order' );

	// 9. Structural check: StripeService::create_subscription() saves transaction_id in the incomplete fallback branch too.
	$create_sub = security_function( $stripe_file, 'create_subscription' );
	$incomplete = substr( $create_sub, (int) strpos( $create_sub, "elseif ( 'incomplete' === \$subscription_status )" ) );
	security_assert( false !== strpos( $incomplete, "'transaction_id' => sanitize_text_field( \$pi_id )" ), 'Incomplete subscriptions without 3DS2 source still persist PaymentIntent transaction_id' );

	// 10. get_handled_webhook_events() registers both invoice.payment_succeeded and invoice.paid.
	$handled_events = Stripe3dsPendingRunner::get_handled_webhook_events();
	security_assert( in_array( 'invoice.payment_succeeded', $handled_events, true ) && in_array( 'invoice.paid', $handled_events, true ), 'get_handled_webhook_events() includes both invoice.payment_succeeded and invoice.paid' );

	// 11. Per-PaymentIntent lock in handle_succeeded_invoice() prevents concurrent duplicate writes and always releases the lock.
	reset_3ds_fixtures();
	$GLOBALS['lock_acquire_ok']              = false;
	$GLOBALS['orders_by_tx']['pi_lock_busy'] = array( 'ID' => 114, 'user_id' => 54, 'subscription_id' => 85, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][85]         = array( 'ID' => 85, 'user_id' => 54, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_lck'] = array( 'user_id' => 54, 'item_id' => 12, 'sub_id' => 85, 'status' => 'pending' );
	$res_lock                                = security_response(
		function () use ( $runner ) {
			$runner->handle_succeeded_invoice(
				array(
					'id'   => 'evt_lck',
					'type' => 'invoice.paid',
					'data' => array(
						'object' => array(
							'id'             => 'in_lck',
							'payment_intent' => 'pi_lock_busy',
							'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
						),
					),
				),
				'sub_lck'
			);
		}
	);
	security_assert( false === $res_lock->success && 500 === $res_lock->status, 'Lock contention in handle_succeeded_invoice() aborts with 500 so Stripe retries' );
	security_assert( 'pending' === $GLOBALS['subscriptions_db'][85]['status'] && array() === $GLOBALS['orders_created'], 'Lock contention prevents concurrent order creation or subscription mutation' );
	security_assert( array() === $GLOBALS['replaced_cancel_calls'], 'Replaced subscription cancellation does not run before the invoice lock is acquired' );

	// 11b. When GET_LOCK is unavailable (null), handle_succeeded_invoice() logs a warning and still completes cleanly.
	reset_3ds_fixtures();
	$GLOBALS['lock_acquire_ok']              = null;
	$GLOBALS['orders_by_tx']['pi_lock_null'] = array( 'ID' => 118, 'user_id' => 59, 'subscription_id' => 90, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][90]         = array( 'ID' => 90, 'user_id' => 59, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_ln']  = array( 'user_id' => 59, 'item_id' => 12, 'sub_id' => 90, 'status' => 'pending' );
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_ln',
			'type' => 'invoice.payment_succeeded',
			'data' => array(
				'object' => array(
					'id'             => 'in_ln',
					'payment_intent' => 'pi_lock_null',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_ln'
	);
	$warned_lock = false;
	foreach ( $GLOBALS['general_logs'] as $entry ) {
		if ( false !== strpos( $entry, 'invoice_lock_unavailable' ) ) {
			$warned_lock = true;
		}
	}
	security_assert( $warned_lock && 'active' === $GLOBALS['subscriptions_db'][90]['status'], 'Unavailable GET_LOCK logs a warning and still completes the 3DS subscription' );

	// 11c. Browser confirm waiting on the invoice lock succeeds when the webhook already completed this PaymentIntent.
	reset_3ds_fixtures();
	$confirm_runner                          = new StripeConfirmLockRunner();
	$GLOBALS['lock_acquire_ok']              = false;
	$GLOBALS['orders_by_tx']['pi_cfm_done']  = array(
		'ID'               => 201,
		'user_id'          => 71,
		'item_id'          => 12,
		'subscription_id'  => 91,
		'payment_method'   => 'stripe',
		'status'           => 'completed',
		'transaction_id'   => 'pi_cfm_done',
		'order_type'       => 'subscription',
		'total_amount'     => 10,
	);
	$GLOBALS['latest_order']                 = $GLOBALS['orders_by_tx']['pi_cfm_done'];
	$GLOBALS['subscriptions_db'][91]         = array( 'ID' => 91, 'user_id' => 71, 'item_id' => 12, 'status' => 'pending' );
	$_POST                                   = array( 'member_id' => 71 );
	$res_cfm_done                            = $confirm_runner->update_order(
		array(
			'payment_status' => 'succeeded',
			'payment_result' => array( 'paymentIntent' => array( 'id' => 'pi_cfm_done' ) ),
		)
	);
	security_assert( true === ( $res_cfm_done['status'] ?? false ), 'update_order() returns success on lock timeout when the webhook already completed this PaymentIntent' );
	security_assert( 'active' === $GLOBALS['subscriptions_db'][91]['status'], 'update_order() heals a still-pending subscription after lock timeout on a completed order' );
	security_assert( array() === $GLOBALS['emails_sent'], 'update_order() does not send payment email while the webhook still holds the invoice lock' );

	// 11d. Lock timeout still errors when the order is not yet completed for this PaymentIntent.
	reset_3ds_fixtures();
	$confirm_runner                          = new StripeConfirmLockRunner();
	$GLOBALS['lock_acquire_ok']              = false;
	$GLOBALS['orders_by_tx']['pi_cfm_wait']  = array(
		'ID'             => 202,
		'user_id'        => 72,
		'item_id'        => 12,
		'payment_method' => 'stripe',
		'status'         => 'pending',
		'transaction_id' => 'pi_cfm_wait',
		'order_type'     => 'subscription',
		'total_amount'   => 10,
	);
	$GLOBALS['latest_order']                 = $GLOBALS['orders_by_tx']['pi_cfm_wait'];
	$_POST                                   = array( 'member_id' => 72 );
	$res_cfm_wait                            = $confirm_runner->update_order(
		array(
			'payment_status' => 'succeeded',
			'payment_result' => array( 'paymentIntent' => array( 'id' => 'pi_cfm_wait' ) ),
		)
	);
	security_assert( false === ( $res_cfm_wait['status'] ?? true ), 'update_order() still errors on lock timeout when the order remains pending' );
	security_assert( false !== strpos( (string) ( $res_cfm_wait['message'] ?? '' ), 'already in progress' ), 'Lock timeout while pending surfaces the in-progress confirmation message' );

	// 12. Failed order update in handle_succeeded_invoice() aborts with 500, releases lock, and does not activate subscription or grant role.
	reset_3ds_fixtures();
	$GLOBALS['order_update_ok']              = false;
	$GLOBALS['orders_by_tx']['pi_upd_fail']  = array( 'ID' => 115, 'user_id' => 55, 'subscription_id' => 86, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][86]         = array( 'ID' => 86, 'user_id' => 55, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_uf']  = array( 'user_id' => 55, 'item_id' => 12, 'sub_id' => 86, 'status' => 'pending' );
	$res_ord_fail                            = security_response(
		function () use ( $runner ) {
			$runner->handle_succeeded_invoice(
				array(
					'id'   => 'evt_uf',
					'type' => 'invoice.payment_succeeded',
					'data' => array(
						'object' => array(
							'id'             => 'in_uf',
							'payment_intent' => 'pi_upd_fail',
							'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
						),
					),
				),
				'sub_uf'
			);
		}
	);
	security_assert( false === $res_ord_fail->success && 500 === $res_ord_fail->status, 'Failed order write in handle_succeeded_invoice() aborts with 500 for retry' );
	security_assert( 'pending' === $GLOBALS['subscriptions_db'][86]['status'] && array() === $GLOBALS['granted_roles'], 'Failed order write leaves subscription pending and skips role grant' );
	security_assert( $GLOBALS['locks_acquired'] === $GLOBALS['locks_released'] && 1 === count( $GLOBALS['locks_released'] ), 'Invoice lock is released when order write fails' );

	// 13. Failed subscription update in handle_succeeded_invoice() aborts with 500, releases lock, and skips role grant.
	reset_3ds_fixtures();
	$GLOBALS['sub_update_ok']                = false;
	$GLOBALS['orders_by_tx']['pi_sub_fail']  = array( 'ID' => 116, 'user_id' => 56, 'subscription_id' => 87, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][87]         = array( 'ID' => 87, 'user_id' => 56, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_sf']  = array( 'user_id' => 56, 'item_id' => 12, 'sub_id' => 87, 'status' => 'pending' );
	$res_sub_fail                            = security_response(
		function () use ( $runner ) {
			$runner->handle_succeeded_invoice(
				array(
					'id'   => 'evt_sf',
					'type' => 'invoice.payment_succeeded',
					'data' => array(
						'object' => array(
							'id'             => 'in_sf',
							'payment_intent' => 'pi_sub_fail',
							'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
						),
					),
				),
				'sub_sf'
			);
		}
	);
	security_assert( false === $res_sub_fail->success && 500 === $res_sub_fail->status, 'Failed subscription write in handle_succeeded_invoice() aborts with 500 for retry' );
	security_assert( array() === $GLOBALS['granted_roles'] && $GLOBALS['locks_acquired'] === $GLOBALS['locks_released'], 'Failed subscription write skips role grant and releases invoice lock' );

	// 14. Backfill creating a missing order for a pending subscription activates it, syncs billing dates, and grants pending role.
	reset_3ds_fixtures();
	$GLOBALS['backfill_sub_lookup']['sub_bf_create'] = array( 'ID' => 88, 'user_id' => 57, 'item_id' => 12, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][88]                 = $GLOBALS['backfill_sub_lookup']['sub_bf_create'];
	$GLOBALS['stripe_invoices']                      = array(
		array(
			'id'             => 'in_bf_create',
			'subscription'   => 'sub_bf_create',
			'payment_intent' => 'pi_bf_create',
			'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
		),
	);
	$create_runner = new Stripe3dsPendingRunner();
	$create_runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( 1 === count( $GLOBALS['orders_created'] ) && 'active' === $GLOBALS['subscriptions_db'][88]['status'], 'Backfill activates pending subscription after creating a missing order' );
	security_assert( '2026-11-08 00:00:00' === ( $GLOBALS['subscriptions_db'][88]['expiry_date'] ?? '' ) && '2026-11-08 00:00:00' === ( $GLOBALS['subscriptions_db'][88]['next_billing_date'] ?? '' ), 'Backfill syncs expiry_date and next_billing_date from invoice period when activating pending subscription' );
	security_assert( array( 57 ) === $GLOBALS['granted_roles'] && false === $create_runner->has_backfill_failure(), 'Backfill grants pending role after creating a missing order' );

	// 15. Backfill flags failure if pending subscription activation fails, and recovers on the next run even though the order is already completed.
	reset_3ds_fixtures();
	$GLOBALS['sub_update_ok']                       = false;
	$GLOBALS['backfill_sub_lookup']['sub_bf_retry'] = array( 'ID' => 89, 'user_id' => 58, 'item_id' => 12, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][89]                = $GLOBALS['backfill_sub_lookup']['sub_bf_retry'];
	$GLOBALS['orders_by_tx']['pi_bf_retry']         = array( 'ID' => 117, 'user_id' => 58, 'subscription_id' => 89, 'status' => 'pending' );
	$GLOBALS['stripe_invoices']                     = array(
		array( 'id' => 'in_bf_retry', 'subscription' => 'sub_bf_retry', 'payment_intent' => 'pi_bf_retry' ),
	);
	$retry_fail_runner = new Stripe3dsPendingRunner();
	$retry_fail_runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( true === $retry_fail_runner->has_backfill_failure() && array() === $GLOBALS['granted_roles'], 'Backfill flags failure and skips role grant when pending subscription activation fails' );
	security_assert( 'payment' === ( $GLOBALS['email_due'][117] ?? '' ) && array() === $GLOBALS['emails_sent'], 'Backfill marks payment email due when activation fails after completing the order' );

	$GLOBALS['sub_update_ok'] = true;
	$retry_ok_runner          = new Stripe3dsPendingRunner();
	$retry_ok_runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( 'active' === $GLOBALS['subscriptions_db'][89]['status'] && array( 58 ) === $GLOBALS['granted_roles'] && false === $retry_ok_runner->has_backfill_failure(), 'Backfill retry activates still-pending subscription when order was already completed' );
	security_assert( 1 === count( $GLOBALS['emails_sent'] ) && ! isset( $GLOBALS['email_due'][117] ), 'Backfill retry sends the payment email left due by the failed activation' );

	// 16. A cancel that lands after the pre-lock read stays canceled, and a PayPal order is not adopted.
	reset_3ds_fixtures();
	$GLOBALS['orders_by_tx']['pi_cancel_race'] = array( 'ID' => 119, 'user_id' => 60, 'subscription_id' => 91, 'status' => 'pending', 'payment_method' => 'stripe' );
	$GLOBALS['subscriptions_db'][91]           = array( 'ID' => 91, 'user_id' => 60, 'item_id' => 12, 'status' => 'canceled', 'expiry_date' => '2026-11-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_cancel_race'] = array( 'user_id' => 60, 'item_id' => 12, 'sub_id' => 91, 'status' => 'active' );
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_cancel_race',
			'type' => 'invoice.paid',
			'data' => array(
				'object' => array(
					'id'             => 'in_cancel_race',
					'payment_intent' => 'pi_cancel_race',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_cancel_race'
	);
	security_assert( 'canceled' === $GLOBALS['subscriptions_db'][91]['status'] && array() === $GLOBALS['granted_roles'], 'A subscription canceled under the invoice lock is not reactivated' );
	security_assert( 'completed' === $GLOBALS['orders_by_tx']['pi_cancel_race']['status'], 'The paid order is still completed when the subscription stays canceled' );

	reset_3ds_fixtures();
	$GLOBALS['unlinked_order'] = array(
		'ID'              => 120,
		'item_id'         => 12,
		'status'          => 'pending',
		'transaction_id'  => '',
		'trial_status'    => 'off',
		'payment_method'  => 'paypal',
	);
	$GLOBALS['subscriptions_db'][92] = array( 'ID' => 92, 'user_id' => 61, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_paypal_order'] = array( 'user_id' => 61, 'item_id' => 12, 'sub_id' => 92, 'status' => 'pending' );
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_paypal_order',
			'type' => 'invoice.paid',
			'data' => array(
				'object' => array(
					'id'             => 'in_paypal_order',
					'payment_intent' => 'pi_paypal_order',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_paypal_order'
	);
	security_assert( 1 === count( $GLOBALS['orders_created'] ), 'A Stripe invoice does not complete a pending PayPal order on the same subscription' );
	$adopted_paypal = false;
	foreach ( $GLOBALS['order_updates'] as $update ) {
		if ( 120 === (int) ( $update['id'] ?? 0 ) ) {
			$adopted_paypal = true;
		}
	}
	security_assert( false === $adopted_paypal, 'The PayPal order row is left unchanged' );

	// 17. A failed order insert aborts before the subscription is activated.
	reset_3ds_fixtures();
	$GLOBALS['order_create_ok'] = false;
	$GLOBALS['subscriptions_db'][93] = array( 'ID' => 93, 'user_id' => 62, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_create_fail'] = array( 'user_id' => 62, 'item_id' => 12, 'sub_id' => 93, 'status' => 'pending' );
	$res_create_fail = security_response(
		function () use ( $runner ) {
			$runner->handle_succeeded_invoice(
				array(
					'id'   => 'evt_create_fail',
					'type' => 'invoice.paid',
					'data' => array(
						'object' => array(
							'id'             => 'in_create_fail',
							'payment_intent' => 'pi_create_fail',
							'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
						),
					),
				),
				'sub_create_fail'
			);
		}
	);
	security_assert( false === $res_create_fail->success && 500 === $res_create_fail->status, 'A failed order insert aborts the invoice webhook for retry' );
	security_assert( 'pending' === $GLOBALS['subscriptions_db'][93]['status'] && array() === $GLOBALS['granted_roles'], 'A failed order insert does not activate the subscription' );

	// 18. Upgrade emails follow the new plan id stored under "to", and a crashed send is finished by the retry.
	reset_3ds_fixtures();
	$GLOBALS['membership_process'] = array(
		'upgrade' => array(
			99 => array(
				'from' => 99,
				'to'   => 12,
			),
		),
	);
	$GLOBALS['orders_by_tx']['pi_upgrade_to'] = array( 'ID' => 121, 'user_id' => 63, 'subscription_id' => 94, 'status' => 'pending', 'payment_method' => 'stripe' );
	$GLOBALS['subscriptions_db'][94] = array( 'ID' => 94, 'user_id' => 63, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_upgrade_to'] = array( 'user_id' => 63, 'item_id' => 12, 'sub_id' => 94, 'status' => 'pending' );
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_upgrade_to',
			'type' => 'invoice.paid',
			'data' => array(
				'object' => array(
					'id'             => 'in_upgrade_to',
					'payment_intent' => 'pi_upgrade_to',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_upgrade_to'
	);
	security_assert( true === ( $GLOBALS['emails_sent'][0]['is_upgrading'] ?? false ), 'The upgrade email matches the new plan in upgrade.to, not the old plan key' );

	reset_3ds_fixtures();
	$GLOBALS['membership_process'] = array(
		'upgrade' => array(
			12 => array(
				'from' => 12,
				'to'   => 20,
			),
		),
	);
	$GLOBALS['orders_by_tx']['pi_upgrade_key'] = array( 'ID' => 122, 'user_id' => 64, 'subscription_id' => 95, 'status' => 'pending', 'payment_method' => 'stripe' );
	$GLOBALS['subscriptions_db'][95] = array( 'ID' => 95, 'user_id' => 64, 'item_id' => 12, 'status' => 'pending', 'expiry_date' => '2026-10-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_upgrade_key'] = array( 'user_id' => 64, 'item_id' => 12, 'sub_id' => 95, 'status' => 'pending' );
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_upgrade_key',
			'type' => 'invoice.paid',
			'data' => array(
				'object' => array(
					'id'             => 'in_upgrade_key',
					'payment_intent' => 'pi_upgrade_key',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_upgrade_key'
	);
	security_assert( false === ( $GLOBALS['emails_sent'][0]['is_upgrading'] ?? true ), 'An old plan id used as the upgrade key does not select the upgrade email' );

	reset_3ds_fixtures();
	$GLOBALS['email_due'][123] = 'payment';
	$GLOBALS['orders_by_tx']['pi_email_retry'] = array( 'ID' => 123, 'user_id' => 65, 'subscription_id' => 96, 'status' => 'completed', 'payment_method' => 'stripe' );
	$GLOBALS['subscriptions_db'][96] = array( 'ID' => 96, 'user_id' => 65, 'item_id' => 12, 'status' => 'active', 'expiry_date' => '2026-11-08 00:00:00' );
	$GLOBALS['membership_lookup']['sub_email_retry'] = array( 'user_id' => 65, 'item_id' => 12, 'sub_id' => 96, 'status' => 'active' );
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_email_retry',
			'type' => 'invoice.paid',
			'data' => array(
				'object' => array(
					'id'             => 'in_email_retry',
					'payment_intent' => 'pi_email_retry',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_email_retry'
	);
	security_assert( 1 === count( $GLOBALS['emails_sent'] ) && ! isset( $GLOBALS['email_due'][123] ), 'A retry sends the payment email that the first delivery did not finish' );
	$GLOBALS['emails_sent'] = array();
	$runner->handle_succeeded_invoice(
		array(
			'id'   => 'evt_email_retry_2',
			'type' => 'invoice.paid',
			'data' => array(
				'object' => array(
					'id'             => 'in_email_retry',
					'payment_intent' => 'pi_email_retry',
					'lines'          => array( 'data' => array( array( 'period' => array( 'start' => PERIOD_START, 'end' => PERIOD_END ) ) ) ),
				),
			),
		),
		'sub_email_retry'
	);
	security_assert( array() === $GLOBALS['emails_sent'], 'The retry does not send the payment email a second time' );

	// 19. Backfill takes the same PaymentIntent lock as the webhook and emails the recovered signup.
	reset_3ds_fixtures();
	$GLOBALS['backfill_sub_lookup']['sub_bf_mail'] = array( 'ID' => 97, 'user_id' => 66, 'item_id' => 12, 'status' => 'pending' );
	$GLOBALS['subscriptions_db'][97] = $GLOBALS['backfill_sub_lookup']['sub_bf_mail'];
	$GLOBALS['orders_by_tx']['pi_bf_mail'] = array( 'ID' => 124, 'user_id' => 66, 'subscription_id' => 97, 'status' => 'pending' );
	$GLOBALS['stripe_invoices'] = array(
		array(
			'id'             => 'in_bf_mail',
			'subscription'   => 'sub_bf_mail',
			'payment_intent' => 'pi_bf_mail',
		),
	);
	$runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( in_array( 'urm_stripe_inv_' . md5( 'pi_bf_mail' ), $GLOBALS['locks_acquired'], true ) && in_array( 'urm_stripe_inv_' . md5( 'pi_bf_mail' ), $GLOBALS['locks_released'], true ), 'Backfill serializes on the same PaymentIntent lock as the invoice webhook' );
	security_assert( 'completed' === $GLOBALS['orders_by_tx']['pi_bf_mail']['status'] && 1 === count( $GLOBALS['emails_sent'] ), 'Backfill sends the payment email when it completes a pending signup order' );

	// 20. Creating a missing renewal order during backfill does not send a signup payment email.
	reset_3ds_fixtures();
	$GLOBALS['backfill_sub_lookup']['sub_bf_silent'] = array( 'ID' => 98, 'user_id' => 67, 'item_id' => 12, 'status' => 'active' );
	$GLOBALS['subscriptions_db'][98] = $GLOBALS['backfill_sub_lookup']['sub_bf_silent'];
	$GLOBALS['stripe_invoices'] = array(
		array(
			'id'             => 'in_bf_silent',
			'subscription'   => 'sub_bf_silent',
			'payment_intent' => 'pi_bf_silent',
		),
	);
	$runner->run_missed_payment_backfill( PERIOD_START );
	security_assert( 1 === count( $GLOBALS['orders_created'] ) && array() === $GLOBALS['emails_sent'], 'Backfill create path records the renewal order without a signup payment email' );
}
