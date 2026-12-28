<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: approving a Bank Transfer renewal must extend the subscription's billing/expiry dates,
 * and clearing the renewal marker must remove only the renewed plan even when item_id is a string from wpdb.
 *
 * Runs the real `OrderService::approve_payment_status()` and `SubscriptionService::update_subscription_data_for_renewal()`;
 * no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.WP.AlternativeFunctions.json_encode_json_encode

namespace {
	require __DIR__ . '/bootstrap.php';

	$GLOBALS['umeta']         = array();
	$GLOBALS['actions']       = array();
	$GLOBALS['sub_updates']   = array();
	$GLOBALS['subscriptions'] = array();
	$GLOBALS['memberships']   = array();
	$GLOBALS['order_details'] = array();
	$GLOBALS['order_updates'] = array();
	$GLOBALS['db_queries']    = array();

	function get_user_meta( $user_id, $key, $single = false ) {
		return $GLOBALS['umeta'][ $user_id ][ $key ] ?? '';
	}
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['umeta'][ $user_id ][ $key ] = $value;
		return true;
	}
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['umeta'][ $user_id ][ $key ] );
		return true;
	}
	function do_action( $hook, ...$args ) {
		$GLOBALS['actions'][] = array( $hook, $args );
	}
	function urm_get_membership_process( $user_id ) {
		$process = get_user_meta( $user_id, 'urm_membership_process', true );
		if ( ! is_array( $process ) ) {
			$process = array();
		}
		if ( ! isset( $process['renew'] ) || ! is_array( $process['renew'] ) ) {
			$process['renew'] = array();
		}
		if ( ! isset( $process['upgrade'] ) || ! is_array( $process['upgrade'] ) ) {
			$process['upgrade'] = array();
		}
		return $process;
	}
}

namespace WPEverest\URMembership\Payment\Admin {
	class WpdbDouble {
		public function query( $sql ) {
			$GLOBALS['db_queries'][] = $sql;
			return true;
		}
	}

	class OrdersRepoDouble {
		private $wpdb;
		public function __construct() {
			$this->wpdb = new WpdbDouble();
		}
		public function wpdb() {
			return $this->wpdb;
		}
		public function update( $order_id, $data ) {
			$GLOBALS['order_updates'][] = array( $order_id, $data );
			return true;
		}
		public function get_order_detail( $order_id ) {
			return $GLOBALS['order_details'][ $order_id ] ?? array();
		}
	}

	class SubscriptionRepoDouble {
		public function update( $subscription_id, $data ) {
			$GLOBALS['sub_updates'][] = array( $subscription_id, $data );
			if ( isset( $GLOBALS['subscriptions'][ $subscription_id ] ) ) {
				$GLOBALS['subscriptions'][ $subscription_id ] = array_merge( $GLOBALS['subscriptions'][ $subscription_id ], $data );
			}
			return true;
		}
	}

	class MembersSubscriptionRepository {
		public function get_subscription_data_by_subscription_id( $subscription_id ) {
			return $GLOBALS['subscriptions'][ $subscription_id ] ?? false;
		}
		public function update( $subscription_id, $data ) {
			$GLOBALS['sub_updates'][] = array( $subscription_id, $data );
			if ( isset( $GLOBALS['subscriptions'][ $subscription_id ] ) ) {
				$GLOBALS['subscriptions'][ $subscription_id ] = array_merge( $GLOBALS['subscriptions'][ $subscription_id ], $data );
			}
			return true;
		}
	}

	class MembershipRepository {
		public function get_single_membership_by_ID( $membership_id ) {
			return $GLOBALS['memberships'][ (int) $membership_id ] ?? array();
		}
	}

	class PaymentGatewayLogging {
		public static function log_general( $gateway, $message, $level, $context = array() ) {}
		public static function log_transaction_success( $gateway, $message, $context = array() ) {}
		public static function log_error( $gateway, $message, $context = array() ) {}
	}

	eval(
		'namespace WPEverest\URMembership\Payment\Admin; class SubscriptionService { public $members_subscription_repository; public function __construct() { $this->members_subscription_repository = new MembersSubscriptionRepository(); } public '
		. \security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'update_subscription_data_for_renewal' )
		. ' }'
	);

	eval(
		'namespace WPEverest\URMembership\Payment\Admin; class OrderServiceRunner { public $orders_repository; public $subscription_repository; public $response = array( "status" => true ); public '
		. \security_function( 'modules/payment-history/Admin/OrderService.php', 'approve_payment_status' )
		. ' }'
	);
}

namespace {
	$future_next_billing = ( new DateTime( 'today' ) )->modify( '+2 days' )->format( 'Y-m-d 00:00:00' );
	$expected_extended   = ( new DateTime( $future_next_billing ) )->modify( '+1 week' )->format( 'Y-m-d 00:00:00' );

	function make_runner() {
		$runner                          = new \WPEverest\URMembership\Payment\Admin\OrderServiceRunner();
		$runner->orders_repository       = new \WPEverest\URMembership\Payment\Admin\OrdersRepoDouble();
		$runner->subscription_repository = new \WPEverest\URMembership\Payment\Admin\SubscriptionRepoDouble();
		return $runner;
	}

	$GLOBALS['memberships'][42] = array(
		'post_title' => 'Weekly Pro',
		'meta_value' => json_encode(
			array(
				'type'         => 'subscription',
				'subscription' => array(
					'value'    => 1,
					'duration' => 'week',
				),
			)
		),
	);
	$GLOBALS['memberships'][99] = array(
		'post_title' => 'Other Plan',
		'meta_value' => json_encode(
			array(
				'type'         => 'subscription',
				'subscription' => array(
					'value'    => 1,
					'duration' => 'month',
				),
			)
		),
	);
	$GLOBALS['memberships'][0]  = array(
		'post_title' => 'Invalid Plan',
		'meta_value' => json_encode(
			array(
				'type'         => 'subscription',
				'subscription' => array(
					'value'    => 1,
					'duration' => 'month',
				),
			)
		),
	);

	// Case 1: Bank Transfer renewal where $order matches OrdersRepository::get_order_detail() (post_id, no item_id).
	$GLOBALS['umeta']              = array(
		7 => array(
			'urm_membership_process'  => array(
				'renew'   => array( 42 ),
				'upgrade' => array(),
			),
			'urm_is_payment_retrying' => 2,
		),
	);
	$GLOBALS['actions']            = array();
	$GLOBALS['subscriptions'][101] = array(
		'ID'                => '101',
		'user_id'           => '7',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][501] = array(
		'order_id'        => '501',
		'post_id'         => '42',
		'user_id'         => '7',
		'subscription_id' => '101',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	$result = make_runner()->approve_payment_status( $GLOBALS['order_details'][501], '101' );
	security_assert( true === $result['status'], 'Approving a bank transfer renewal succeeds (got: ' . ( $result['message'] ?? '' ) . ')' );
	security_assert( $expected_extended === $GLOBALS['subscriptions'][101]['next_billing_date'], 'Approving a bank transfer renewal advances next_billing_date by one billing period' );
	security_assert( $expected_extended === $GLOBALS['subscriptions'][101]['expiry_date'], 'Approving a bank transfer renewal advances expiry_date by one billing period' );
	security_assert( 'active' === $GLOBALS['subscriptions'][101]['status'], 'Approved renewal subscription remains active' );
	security_assert( array() === $GLOBALS['umeta'][7]['urm_membership_process']['renew'], 'Approving a bank transfer renewal clears the renewed plan from urm_membership_process[renew]' );
	security_assert( ! isset( $GLOBALS['umeta'][7]['urm_is_payment_retrying'] ), 'Approving a bank transfer renewal clears the retry counter' );
	security_assert( 1 === count( $GLOBALS['actions'] ) && 'user_registration_membership_renewed' === $GLOBALS['actions'][0][0], 'Approving a bank transfer renewal fires user_registration_membership_renewed' );

	// Case 2: Multiple/duplicate plans in renew — renewing plan '42' (string from wpdb) removes all 42 entries and keeps 10.
	$GLOBALS['umeta']              = array(
		8 => array(
			'urm_membership_process' => array(
				'renew'   => array( 10, 42, 42 ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['subscriptions'][102] = array(
		'ID'                => '102',
		'user_id'           => '8',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][502] = array(
		'order_id'        => '502',
		'post_id'         => '42',
		'user_id'         => '8',
		'subscription_id' => '102',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	make_runner()->approve_payment_status( $GLOBALS['order_details'][502], '102' );
	security_assert( array( 10 ) === $GLOBALS['umeta'][8]['urm_membership_process']['renew'], 'Renewing the second plan removes only that plan and keeps the other plan pending renewal' );

	// Case 3: Approving a different plan (99) while plan 42 is renewing must not extend plan 99 or clear plan 42.
	$GLOBALS['umeta']              = array(
		9 => array(
			'urm_membership_process' => array(
				'renew'   => array( 42 ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['actions']            = array();
	$GLOBALS['subscriptions'][103] = array(
		'ID'                => '103',
		'user_id'           => '9',
		'item_id'           => '99',
		'status'            => 'pending',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][503] = array(
		'order_id'        => '503',
		'post_id'         => '99',
		'user_id'         => '9',
		'subscription_id' => '103',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '25.00',
	);

	make_runner()->approve_payment_status( $GLOBALS['order_details'][503], '103' );
	security_assert( $future_next_billing === $GLOBALS['subscriptions'][103]['next_billing_date'], 'Approving a non-renewing plan does not advance next_billing_date' );
	security_assert( array( 42 ) === $GLOBALS['umeta'][9]['urm_membership_process']['renew'], 'Approving a non-renewing plan leaves the other plan in urm_membership_process[renew]' );
	security_assert( 0 === count( $GLOBALS['actions'] ), 'Approving a non-renewing plan does not fire user_registration_membership_renewed' );

	// Case 4: Invalid post_id / item_id (0) must never match 0 or non-numeric entries in renew.
	$GLOBALS['umeta']              = array(
		10 => array(
			'urm_membership_process' => array(
				'renew'   => array( 0, 'invalid' ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['actions']            = array();
	$GLOBALS['subscriptions'][104] = array(
		'ID'                => '104',
		'user_id'           => '10',
		'item_id'           => '0',
		'status'            => 'pending',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][504] = array(
		'order_id'        => '504',
		'post_id'         => '0',
		'user_id'         => '10',
		'subscription_id' => '104',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	make_runner()->approve_payment_status( $GLOBALS['order_details'][504], '104' );
	security_assert( $future_next_billing === $GLOBALS['subscriptions'][104]['next_billing_date'], 'Invalid post_id (0) does not trigger renewal extension' );
	security_assert( 0 === count( $GLOBALS['actions'] ), 'Invalid post_id (0) does not fire user_registration_membership_renewed' );

	$sub_service = new \WPEverest\URMembership\Payment\Admin\SubscriptionService();
	$sub_service->update_subscription_data_for_renewal(
		$GLOBALS['subscriptions'][104],
		json_decode( $GLOBALS['memberships'][0]['meta_value'], true )
	);
	security_assert( array( 0, 'invalid' ) === $GLOBALS['umeta'][10]['urm_membership_process']['renew'], 'Invalid item_id (0) does not mutate urm_membership_process[renew]' );
	security_assert( 0 === count( $GLOBALS['actions'] ), 'Invalid item_id (0) in update_subscription_data_for_renewal does not fire user_registration_membership_renewed' );
}
