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
			return (object) array( 'amount_received' => 2900 );
		}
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
	}

	class MembershipRepoDouble {
		public function get_single_membership_by_ID( $id ) {
			return array(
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

	$methods = '';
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
			private function cancel_replaced_subscription_for_paid_upgrade( int $member_id, array $paid, string $sub_id ): void {}
			private function stop_replaced_subscription( $old, $new, $member_id, $status ) {}
			private function sync_local_subscription_from_stripe( $sub_id, $current, $status ) {}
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
	}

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

	// 2. Delivering invoice.paid after invoice.payment_succeeded for the same 3DS signup is idempotent and handle_webhook() routes invoice.paid.
	$GLOBALS['stripe_events']['evt_paid'] = array(
		'id'   => 'evt_paid',
		'type' => 'invoice.paid',
		'data' => array( 'object' => $invoice_3ds ),
	);
	$GLOBALS['order_updates'] = array();
	$GLOBALS['sub_updates']   = array();
	$runner->handle_webhook( array( 'id' => 'evt_paid' ), null );
	security_assert( array() === $GLOBALS['order_updates'], 'Duplicate invoice.paid does not rewrite an already completed order' );
	security_assert( array() === $GLOBALS['sub_updates'], 'Duplicate invoice.paid does not mutate an already active subscription' );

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
}
