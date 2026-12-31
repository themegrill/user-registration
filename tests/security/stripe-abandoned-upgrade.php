<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Regression: an abandoned Stripe plan change before payment must leave the member Active on the old plan,
 * must not cancel the old Stripe subscription prematurely, and must clean up stale upgrade state when
 * the member returns to the site.
 *
 * Runs the real `StripeService::stripe_charge_succeeded()`, `StripeService::revert_subscription()`, and
 * `Frontend::clear_upgrade_data()` along with structural checks on `PaymentService::build_response()` and
 * `SubscriptionService::upgrade_membership_under_lock()`.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

namespace Stripe {
	class Subscription {
		public static function retrieve( $id ) {
			if ( ! empty( $GLOBALS['stripe_down'] ) ) {
				throw new \Stripe\Exception\ApiErrorException( 'down' );
			}
			if ( ! empty( $GLOBALS['stripe_sequence'][ $id ] ) ) {
				return (object) array( 'status' => array_shift( $GLOBALS['stripe_sequence'][ $id ] ) );
			}
			return $GLOBALS['stripe_subscriptions'][ $id ] ?? (object) array( 'status' => 'incomplete' );
		}
	}
	class PaymentIntent {
		public $status;
		public static function retrieve( $id ) {
			if ( ! empty( $GLOBALS['stripe_down'] ) ) {
				throw new \Stripe\Exception\ApiErrorException( 'down' );
			}
			$intent         = new self();
			$intent->status = $GLOBALS['stripe_intents'][ $id ]->status ?? 'requires_payment_method';
			return $intent;
		}
		public function cancel() {
			$GLOBALS['intent_cancels'][] = true;
		}
	}
}

namespace Stripe\Exception {
	class ApiErrorException extends \Exception {}
}

namespace WPEverest\URMembership\Admin\Database {
	class Database {
		public static function tables_available() {
			return $GLOBALS['tables_available'] ?? true;
		}
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	class_alias( 'WPEverest\URMembership\Admin\Database\Database', 'Database' );

	class PaymentGatewayLogging {
		public static function log_error( $gateway, $message, $context = array() ) {}
	}

	class SubscriptionService {
		public function cancel_subscription( $order, $subscription, $force = false ) {
			$GLOBALS['cancel_calls'][] = $subscription['subscription_id'] ?? null;
			return array( 'status' => ! empty( $GLOBALS['cancel_ok'] ) );
		}
	}

	function get_users( $args ) {
		return $GLOBALS['reconcile_users'];
	}

	class MembersService {
		public function maybe_grant_pending_role( $user_id ) {}
	}

	class OrdersRepository {
		public function retrieve( $id ) {
			return $GLOBALS['orders'][ $id ] ?? array();
		}
		public function get_order_meta_by_order_id_and_meta_key( $order_id, $meta_key ) {
			return $GLOBALS['order_meta'][ $order_id ][ $meta_key ] ?? array();
		}
		public function delete_order_meta( $conditions ) {
			$GLOBALS['deleted_order_meta'][] = $conditions;
			unset( $GLOBALS['order_meta'][ $conditions['order_id'] ][ $conditions['meta_key'] ] );
		}
		public function settle_coupon_claim( $order_id, $status ) {
			$GLOBALS['settled_claims'][] = array( $order_id, $status );
		}
		public function delete( $id ) {
			$GLOBALS['deleted_orders'][] = $id;
			unset( $GLOBALS['orders'][ $id ] );
		}
	}

	class MembersOrderRepository {
		public function get_member_orders( $member_id ) {
			return $GLOBALS['latest_order'];
		}
		public function delete_member_order( $member_id, $all = true ) {
			$GLOBALS['deleted_member_orders'][] = array( $member_id, $all );
		}
		public function update( $id, $data ) {}
	}

	class MembersSubscriptionRepository {
		public function get_member_subscription( $user_id ) {
			return $GLOBALS['local_subscription'];
		}
		public function retrieve( $id ) {
			return $GLOBALS['local_subscription'];
		}
		public function update( $id, $data ) {
			$GLOBALS['subscription_updates'][] = array( $id, $data );
		}
	}

	function wp_doing_ajax() {
		return ! empty( $GLOBALS['doing_ajax'] );
	}
	function wp_doing_cron() {
		return false;
	}
	function get_current_user_id() {
		return 42;
	}
	function get_user_meta( $user_id, $key, $single = false ) {
		return $GLOBALS['user_meta'][ $user_id ][ $key ] ?? '';
	}
	function update_user_meta( $user_id, $key, $val ) {
		$GLOBALS['user_meta'][ $user_id ][ $key ] = $val;
		return true;
	}
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['user_meta'][ $user_id ][ $key ] );
		$GLOBALS['deleted_user_meta'][] = $key;
		return true;
	}
	function urm_get_membership_process( $user_id ) {
		return $GLOBALS['user_meta'][ $user_id ]['urm_membership_process'] ?? array();
	}

	$stripe_file   = 'modules/membership/includes/Admin/Services/Stripe/StripeService.php';
	$frontend_file = 'modules/membership/includes/Frontend/Frontend.php';

	eval(
		'class StripeAbandonedRunner {
			public $members_orders_repository;
			public $members_subscription_repository;
			public $orders_repository;
			const UPGRADE_RECONCILE_BATCH = 50;
			const CHARGE_PAID = "paid";
			const CHARGE_UNPAID = "unpaid";
			const CHARGE_UNKNOWN = "unknown";
			const CANCELABLE_INTENT_STATUSES = array( "requires_payment_method", "requires_confirmation", "requires_action", "requires_capture" );
			public function cancel_subscription( $order, $subscription, $force = false ) { $GLOBALS["new_sub_cancels"][] = $subscription["subscription_id"]; return array( "status" => ! empty( $GLOBALS["cancel_ok"] ) ); }
			public function __construct() {
				$this->members_orders_repository       = new MembersOrderRepository();
				$this->members_subscription_repository = new MembersSubscriptionRepository();
				$this->orders_repository               = new OrdersRepository();
			}
			public static function get_stripe_settings() { return array(); }
			public function refund( $order, $subscription ) { $GLOBALS["refund_calls"][] = $subscription["subscription_id"] ?? null; return array( "status" => false ); }
			public function check_charge( $order, $subscription, $prev ) {
				return $this->get_upgrade_charge_state( $order, $subscription, $prev );
			}
			' . security_function( $stripe_file, 'get_upgrade_charge_state' ) . '
			' . security_function( $stripe_file, 'cancel_unpaid_upgrade_payment' ) . '
			' . security_function( $stripe_file, 'get_live_local_subscription_status' ) . '
			' . security_function( $stripe_file, 'revert_subscription' ) . '
			' . security_function( $stripe_file, 'apply_deferred_stripe_upgrade' ) . '
			' . security_function( $stripe_file, 'cancel_previous_upgrade_subscription' ) . '
			' . security_function( $stripe_file, 'retry_pending_upgrade_cancellations' ) . '
		}'
	);

	// Register StripeService alias so Frontend::clear_upgrade_data() instantiates our harness.
	class_alias( 'StripeAbandonedRunner', 'StripeService' );

	eval(
		'class FrontendAbandonedRunner {
			const UPGRADE_IN_PROGRESS_TTL = 900;
			' . security_function( $frontend_file, 'clear_upgrade_data' ) . '
			' . security_function( $frontend_file, 'release_stripe_upgrade_state' ) . '
		}'
	);

	// 1. Structural: PaymentService::build_response() defers Stripe upgrades to urm_next_subscription_data.
	$build_response = security_function( 'modules/membership/includes/Admin/Services/PaymentService.php', 'build_response' );
	security_assert( false !== strpos( $build_response, "'stripe'" ) && false !== strpos( $build_response, 'urm_next_subscription_data' ), 'PaymentService::build_response defers local subscription updates for Stripe' );

	// 2. Structural: SubscriptionService::upgrade_membership_under_lock() does not cancel Stripe subscriptions before payment.
	$upgrade_lock = security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'upgrade_membership_under_lock' );
	security_assert( false !== strpos( $upgrade_lock, "'stripe' !== \$payment_method" ), 'SubscriptionService defers cancelling the old Stripe subscription until payment succeeds' );

	// 3. stripe_charge_succeeded() must not mistake the still-active old subscription (sub_old) for a paid upgrade.
	$GLOBALS['stripe_subscriptions'] = array(
		'sub_old' => (object) array( 'status' => 'active' ),
		'sub_new' => (object) array( 'status' => 'incomplete' ),
	);
	$GLOBALS['order_meta'] = array();
	$runner = new StripeAbandonedRunner();

	$old_sub = array( 'ID' => 10, 'item_id' => 100, 'subscription_id' => 'sub_old', 'status' => 'active' );
	$order   = array( 'ID' => 55, 'order_type' => 'subscription', 'payment_method' => 'stripe', 'status' => 'pending', 'transaction_id' => 'urm_123' );
	security_assert( 'unpaid' === $runner->check_charge( $order, $old_sub, $old_sub ), 'Active sub_old is not mistaken for a succeeded upgrade charge' );

	$GLOBALS['order_meta'][55]['urm_pending_stripe_subscription_id'] = array( 'meta_value' => 'sub_new' );
	security_assert( 'unpaid' === $runner->check_charge( $order, $old_sub, $old_sub ), 'Incomplete sub_new is not treated as succeeded' );

	$GLOBALS['stripe_subscriptions']['sub_new'] = (object) array( 'status' => 'active' );
	security_assert( 'paid' === $runner->check_charge( $order, $old_sub, $old_sub ), 'Active sub_new is recognized as succeeded' );

	// 4. revert_subscription() when unpaid deletes pending order and clears all upgrade markers.
	$GLOBALS['stripe_subscriptions']['sub_new'] = (object) array( 'status' => 'incomplete' );
	$GLOBALS['local_subscription']    = $old_sub;
	$GLOBALS['latest_order']          = array( 'ID' => 99, 'order_type' => 'subscription', 'payment_method' => 'stripe', 'status' => 'completed', 'transaction_id' => 'pi_renewal' );
	$GLOBALS['orders'][55]            = $order;
	$GLOBALS['deleted_orders']        = array();
	$GLOBALS['deleted_order_meta']    = array();
	$GLOBALS['deleted_user_meta']     = array();
	$GLOBALS['subscription_updates']  = array();
	$GLOBALS['user_meta'][42]         = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 55 ) ),
		'urm_previous_order_data'        => json_encode( array( 'ID' => 12 ) ),
		'urm_pending_role'               => array( 'role' => 'new_role' ),
		'urm_membership_process'         => array( 'upgrade' => array( 100 => array( 'from' => 100, 'to' => 200 ) ) ),
	);

	$GLOBALS['refund_calls']    = array();
	$GLOBALS['new_sub_cancels'] = array();
	$GLOBALS['cancel_ok']       = true;
	$GLOBALS['settled_claims']  = array();
	$runner->revert_subscription( 42 );
	security_assert( array( 'sub_new' ) === $GLOBALS['new_sub_cancels'], 'Reverting an unpaid upgrade cancels only the new Stripe subscription, read before its marker is deleted' );
	security_assert( array() === $GLOBALS['refund_calls'], 'Reverting an unpaid upgrade never goes through refund(), which skips an unpaid invoice' );
	security_assert( array( array( 55, 'failed' ) ) === $GLOBALS['settled_claims'], 'Reverting an abandoned upgrade releases its coupon claim' );
	security_assert( ! in_array( 'sub_old', $GLOBALS['new_sub_cancels'], true ), 'Reverting an unpaid upgrade never cancels the old Stripe subscription' );
	security_assert( array( 55 ) === $GLOBALS['deleted_orders'], 'Revert deletes the upgrade\'s own pending order, not the newest order' );
	security_assert( array() === $GLOBALS['subscription_updates'], 'Revert does not overwrite a subscription row the upgrade never changed' );
	security_assert( 1 === count( $GLOBALS['deleted_order_meta'] ), 'Revert drops the pending Stripe subscription marker' );
	security_assert( in_array( 'urm_next_subscription_data', $GLOBALS['deleted_user_meta'], true ), 'urm_next_subscription_data is cleared on revert' );
	security_assert( in_array( 'urm_pending_role', $GLOBALS['deleted_user_meta'], true ), 'urm_pending_role is cleared on revert' );
	security_assert( empty( $GLOBALS['user_meta'][42]['urm_membership_process']['upgrade'][100] ), 'Upgrade process lock is released on revert' );

	// 5. Frontend::clear_upgrade_data() ignores AJAX requests and cleans abandoned pre-payment Stripe upgrades on normal page loads.
	$GLOBALS['orders'][55]        = $order;
	$GLOBALS['order_meta']        = array();
	$GLOBALS['deleted_orders']    = array();
	$GLOBALS['settled_claims']    = array();
	$GLOBALS['deleted_user_meta'] = array();
	$GLOBALS['user_meta'][42]     = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 55 ) ),
		'urm_previous_order_data'        => json_encode( array( 'ID' => 12 ) ),
		'urm_pending_role'               => array( 'role' => 'new_role' ),
		'urm_membership_process'         => array( 'upgrade' => array( 100 => array( 'from' => 100, 'to' => 200 ) ) ),
	);

	$frontend          = new FrontendAbandonedRunner();
	$GLOBALS['doing_ajax'] = true;
	$frontend->clear_upgrade_data();
	security_assert( array() === $GLOBALS['deleted_orders'], 'clear_upgrade_data() does not run during AJAX requests' );

	$GLOBALS['doing_ajax'] = false;
	$GLOBALS['tables_available'] = false;
	$frontend->clear_upgrade_data();
	security_assert( array() === $GLOBALS['deleted_orders'], 'clear_upgrade_data() skips cleanup while the membership tables are missing' );
	$GLOBALS['tables_available'] = true;
	$frontend->clear_upgrade_data();
	security_assert( array( 55 ) === $GLOBALS['deleted_orders'], 'Abandoned pre-payment Stripe pending order is deleted on frontend return' );
	security_assert( array( array( 55, 'failed' ) ) === $GLOBALS['settled_claims'], 'Coupon claim on abandoned upgrade order is released' );
	security_assert( empty( $GLOBALS['user_meta'][42]['urm_membership_process']['upgrade'][100] ), 'Upgrade process lock is released on frontend return' );

	// 6. Frontend::clear_upgrade_data() preserves completed delayed upgrades.
	$GLOBALS['orders'][66]        = array( 'ID' => 66, 'status' => 'completed', 'payment_method' => 'stripe' );
	$GLOBALS['deleted_orders']    = array();
	$GLOBALS['user_meta'][42]     = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 66, 'delayed_until' => '2026-12-30 00:00:00' ) ),
		'urm_membership_process'         => array( 'upgrade' => array( 100 => array( 'from' => 100, 'to' => 200 ) ) ),
	);
	$frontend->clear_upgrade_data();
	security_assert( array() === $GLOBALS['deleted_orders'], 'Completed delayed upgrade order is preserved' );
	security_assert( ! empty( $GLOBALS['user_meta'][42]['urm_next_subscription_data'] ), 'Scheduled delayed upgrade metadata is preserved' );
	// 7. A checkout still inside the upgrade guard window (e.g. open in another tab) is never cleaned up.
	$GLOBALS['orders'][55]    = $order;
	$GLOBALS['deleted_orders'] = array();
	$GLOBALS['user_meta'][42] = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 55 ) ),
		'urm_membership_process'         => array( 'upgrade' => array( 100 => array( 'from' => 100, 'to' => 200, 'started_at' => time() ) ) ),
	);
	$frontend->clear_upgrade_data();
	security_assert( array() === $GLOBALS['deleted_orders'], 'A fresh in-flight Stripe upgrade order is not deleted by a page load' );

	// 8. The reconcile retries a failed old-subscription cancel, keeps meta on failure, and never cancels a live plan.
	$paid_upgrade_meta = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_previous_order_data'        => json_encode( array( 'ID' => 12, 'payment_method' => 'stripe' ) ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 77 ) ),
	);
	$upgraded_sub      = array_merge( $old_sub, array( 'subscription_id' => 'sub_new', 'item_id' => 200 ) );
	$GLOBALS['reconcile_users'] = array( 42 );
	$GLOBALS['orders'][77]      = array( 'ID' => 77, 'status' => 'completed' );

	$GLOBALS['user_meta'][42]  = $paid_upgrade_meta;
	$GLOBALS['local_subscription'] = $upgraded_sub;
	$GLOBALS['cancel_calls']   = array();
	$GLOBALS['cancel_ok']      = false;
	$runner->retry_pending_upgrade_cancellations();
	security_assert( array( 'sub_old' ) === $GLOBALS['cancel_calls'], 'Reconcile retries cancelling the old subscription of a paid upgrade' );
	security_assert( ! empty( $GLOBALS['user_meta'][42]['urm_previous_subscription_data'] ), 'Upgrade meta is kept when the old subscription cancel fails' );

	$GLOBALS['cancel_ok'] = true;
	$runner->retry_pending_upgrade_cancellations();
	security_assert( empty( $GLOBALS['user_meta'][42]['urm_previous_subscription_data'] ), 'Upgrade meta is cleared once the old subscription is cancelled' );

	$GLOBALS['user_meta'][42]  = $paid_upgrade_meta;
	$GLOBALS['cancel_calls']   = array();
	$GLOBALS['orders'][77]['status'] = 'pending';
	$runner->retry_pending_upgrade_cancellations();
	security_assert( array() === $GLOBALS['cancel_calls'], 'Reconcile leaves an unpaid upgrade alone' );

	$GLOBALS['orders'][77]['status'] = 'completed';
	$GLOBALS['local_subscription']   = $old_sub;
	$runner->retry_pending_upgrade_cancellations();
	security_assert( array() === $GLOBALS['cancel_calls'], 'Reconcile never cancels a subscription the local row still points to' );

	// 9. A stale snapshot whose order is already gone is cleaned up on a page load.
	$GLOBALS['orders']        = array();
	$GLOBALS['user_meta'][42] = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 55 ) ),
		'urm_membership_process'         => array( 'upgrade' => array( 100 => array( 'from' => 100, 'to' => 200 ) ) ),
	);
	$frontend->clear_upgrade_data();
	security_assert( empty( $GLOBALS['user_meta'][42]['urm_next_subscription_data'] ), 'Upgrade meta is cleared when its order no longer exists' );

	// 10. The old subscription is never cancelled while the local row still uses it, whichever path asks.
	$GLOBALS['user_meta'][42]       = $paid_upgrade_meta;
	$GLOBALS['local_subscription']  = $old_sub;
	$GLOBALS['cancel_calls']        = array();
	$GLOBALS['cancel_ok']           = true;
	$runner->cancel_previous_upgrade_subscription( 42 );
	security_assert( array() === $GLOBALS['cancel_calls'], 'Cancel helper refuses to cancel the subscription the local row still uses' );
	security_assert( ! empty( $GLOBALS['user_meta'][42]['urm_previous_subscription_data'] ), 'Upgrade meta is kept when the cancel is refused' );

	// 11. A Stripe API error is "unknown", not "unpaid": the cleanup must leave the order, marker and upgrade meta for a later visit.
	$unpaid_meta                   = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 55 ) ),
		'urm_membership_process'         => array( 'upgrade' => array( 100 => array( 'from' => 100, 'to' => 200 ) ) ),
	);
	$GLOBALS['stripe_subscriptions']['sub_new'] = (object) array( 'status' => 'incomplete' );
	$GLOBALS['order_meta']         = array( 55 => array( 'urm_pending_stripe_subscription_id' => array( 'meta_value' => 'sub_new' ) ) );
	$GLOBALS['orders']             = array( 55 => $order );
	$GLOBALS['local_subscription'] = $old_sub;
	$GLOBALS['user_meta'][42]      = $unpaid_meta;
	$GLOBALS['deleted_orders']     = array();
	$GLOBALS['new_sub_cancels']    = array();
	$GLOBALS['stripe_down']        = true;
	security_assert( 'unknown' === $runner->check_charge( $order, $old_sub, $old_sub ), 'A Stripe API error is reported as unknown, not unpaid' );
	$runner->revert_subscription( 42 );
	$GLOBALS['stripe_down'] = false;
	security_assert( array() === $GLOBALS['deleted_orders'] && array() === $GLOBALS['new_sub_cancels'], 'An unknown payment state deletes nothing and cancels nothing' );
	security_assert( ! empty( $GLOBALS['user_meta'][42]['urm_next_subscription_data'] ), 'Upgrade meta survives an unknown payment state so a later visit can retry' );

	// 12. An unpaid upgrade cancels the new Stripe subscription (or PaymentIntent) itself, and keeps its state if Stripe refuses.
	$GLOBALS['cancel_ok'] = false;
	$runner->revert_subscription( 42 );
	security_assert( array( 'sub_new' ) === $GLOBALS['new_sub_cancels'], 'Unpaid upgrade cancels the new Stripe subscription directly' );
	security_assert( array() === $GLOBALS['deleted_orders'] && ! empty( $GLOBALS['user_meta'][42]['urm_next_subscription_data'] ), 'A refused cancel keeps the order and upgrade meta for a retry' );

	$one_time                             = array( 'ID' => 56, 'order_type' => 'paid', 'payment_method' => 'stripe', 'status' => 'pending', 'transaction_id' => 'pi_open' );
	$GLOBALS['stripe_intents']['pi_open'] = (object) array( 'status' => 'requires_action' );
	$GLOBALS['intent_cancels']            = array();
	$GLOBALS['orders'][56]                = $one_time;
	$GLOBALS['order_meta']                = array();
	$GLOBALS['user_meta'][42]             = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 56 ) ),
	);
	$runner->revert_subscription( 42 );
	security_assert( array( true ) === $GLOBALS['intent_cancels'], 'Unpaid one-time upgrade cancels its open PaymentIntent' );
	security_assert( in_array( 56, $GLOBALS['deleted_orders'], true ), 'One-time upgrade order is deleted once its PaymentIntent is cancelled' );

	// 13. Structural: the 100%-coupon schedule branch applies the deferred plan change, and a stale attempt cannot write its subscription id.
	$create_sub = security_function( $stripe_file, 'create_subscription' );
	$schedule   = substr( $create_sub, (int) strpos( $create_sub, 'Store the schedule id' ), 1800 );
	security_assert( false !== strpos( $schedule, 'apply_deferred_stripe_upgrade' ) && false !== strpos( $schedule, 'cancel_previous_upgrade_subscription' ), 'A 100% coupon plan change applies the deferred fields and cancels the previous subscription' );
	security_assert( false !== strpos( $create_sub, 'if ( ! $is_upgrading || ! empty( $upgrade_fields )' ), 'A superseded upgrade writes no subscription id onto the row' );

	// 11. If the member finishes 3DS between the payment check and the cancel, the paid subscription is kept, not cancelled.
	$GLOBALS['stripe_sequence']['sub_new'] = array( 'incomplete', 'active' );
	$GLOBALS['order_meta'][55]['urm_pending_stripe_subscription_id'] = array( 'meta_value' => 'sub_new' );
	$GLOBALS['orders'][55]           = $order;
	$GLOBALS['local_subscription']   = $old_sub;
	$GLOBALS['latest_order']         = $order;
	$GLOBALS['new_sub_cancels']      = array();
	$GLOBALS['deleted_orders']       = array();
	$GLOBALS['cancel_ok']            = true;
	$GLOBALS['user_meta'][42]        = array(
		'urm_previous_subscription_data' => json_encode( $old_sub ),
		'urm_next_subscription_data'     => json_encode( array( 'payment_method' => 'stripe', 'order_id' => 55 ) ),
	);
	$runner->revert_subscription( 42 );
	security_assert( array() === $GLOBALS['new_sub_cancels'], 'A subscription paid just before the cancel is not cancelled' );
	security_assert( array() === $GLOBALS['deleted_orders'], 'The order is kept so the next visit can complete the paid upgrade' );
}
