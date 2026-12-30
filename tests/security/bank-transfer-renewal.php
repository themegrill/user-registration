<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: approving a Bank Transfer renewal must extend the subscription's billing/expiry dates,
 * keep status active even for trial-enabled plans, ignore stale abandoned upgrade markers, roll back on
 * subscription write failure, refuse a replaced upgrade order, send gateways no trial on renewal, and
 * clear only the renewed plan when item_id is a string from wpdb. A new subscription must not inherit the
 * renewal marker of a deleted one.
 *
 * Runs the real `OrderService::approve_payment_status()`, `Membership\OrderService::prepare_orders_data()`,
 * `SubscriptionService::update_subscription_data_for_renewal()` and `SubscriptionRepository::create()`; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.WP.AlternativeFunctions.json_encode_json_encode

namespace {
	require __DIR__ . '/bootstrap.php';

	$GLOBALS['umeta']             = array();
	$GLOBALS['actions']           = array();
	$GLOBALS['sub_updates']       = array();
	$GLOBALS['subscriptions']     = array();
	$GLOBALS['memberships']       = array();
	$GLOBALS['order_details']     = array();
	$GLOBALS['order_updates']     = array();
	$GLOBALS['db_queries']        = array();
	$GLOBALS['fail_sub_update']   = false;
	$GLOBALS['upgrade_sub_calls'] = 0;

	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	if ( ! defined( 'UR_PRO_ACTIVE' ) ) {
		define( 'UR_PRO_ACTIVE', false );
	}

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
	function wp_get_current_user() {
		return (object) array(
			'ID'    => 11,
			'roles' => array( 'subscriber' ),
		);
	}
	function get_post( $id, $output = ARRAY_A ) {
		$membership = $GLOBALS['memberships'][ (int) $id ] ?? null;
		return $membership ? array(
			'ID'         => (int) $id,
			'post_title' => $membership['post_title'],
		) : array();
	}
	function get_post_meta( $id, $key, $single = false ) {
		if ( 'urm_team_data' === $key ) {
			return $GLOBALS['team_data'][ (int) $id ] ?? '';
		}
		if ( 'urm_subscription_id' === $key ) {
			return $GLOBALS['team_subscriptions'][ (int) $id ] ?? '';
		}
		return $GLOBALS['memberships'][ (int) $id ]['meta_value'] ?? '';
	}
	function wp_generate_uuid4() {
		return '00000000-0000-4000-8000-000000000001';
	}
	function ur_check_module_activation( $slug ) {
		return '' === $slug;
	}
	function urm_save_renewal_behaviour( $member_id, $subscription_id ) {}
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
			if ( isset( $GLOBALS['order_details'][ $order_id ] ) ) {
				$GLOBALS['order_details'][ $order_id ] = array_merge( $GLOBALS['order_details'][ $order_id ], $data );
			}
			return true;
		}
		public function get_order_by_subscription( $subscription_id, $status = '' ) {
			foreach ( $GLOBALS['order_details'] as $order ) {
				if ( (int) $order['subscription_id'] === (int) $subscription_id && ( '' === $status || $status === $order['status'] ) ) {
					return $order;
				}
			}
			return array();
		}
		public function delete_order_meta( $conditions ) {
			unset( $GLOBALS['order_meta'][ $conditions['order_id'] ][ $conditions['meta_key'] ] );
		}
		public function get_order_detail( $order_id ) {
			return $GLOBALS['order_details'][ $order_id ] ?? array();
		}
		public function get_order_meta_by_order_id_and_meta_key( $order_id, $meta_key ) {
			return $GLOBALS['order_meta'][ $order_id ][ $meta_key ] ?? null;
		}
	}

	class SubscriptionRepoDouble {
		public function update( $subscription_id, $data ) {
			if ( ! empty( $GLOBALS['fail_sub_update'] ) ) {
				return false;
			}
			if ( isset( $GLOBALS['sub_update_return'] ) ) {
				$ret = $GLOBALS['sub_update_return'];
				unset( $GLOBALS['sub_update_return'] );
				return $ret;
			}
			$GLOBALS['sub_updates'][] = array( $subscription_id, $data );
			if ( isset( $GLOBALS['subscriptions'][ $subscription_id ] ) ) {
				$GLOBALS['subscriptions'][ $subscription_id ] = array_merge( $GLOBALS['subscriptions'][ $subscription_id ], $data );
			}
			return true;
		}
	}

	class MembersSubscriptionRepository {
		public function get_subscription_data_by_member_and_membership_id( $member_id, $membership_id ) {
			foreach ( $GLOBALS['subscriptions'] as $subscription ) {
				if ( (int) $subscription['user_id'] === (int) $member_id && (int) $subscription['item_id'] === (int) $membership_id ) {
					return $subscription;
				}
			}
			return false;
		}
		public function get_subscription_data_by_subscription_id( $subscription_id ) {
			return $GLOBALS['subscriptions'][ $subscription_id ] ?? false;
		}
		public function update( $subscription_id, $data ) {
			if ( ! empty( $GLOBALS['fail_renewal_write'] ) ) {
				return false;
			}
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
		'namespace WPEverest\URMembership\Payment\Admin; class SubscriptionService { public $members_subscription_repository; public function __construct() { $this->members_subscription_repository = new MembersSubscriptionRepository(); } public function prepare_upgrade_subscription_data( $membership_id, $member_id, $extra_data ) { ++$GLOBALS["upgrade_sub_calls"]; return array( "user_id" => $member_id, "item_id" => $membership_id, "expiry_date" => "2030-01-01 00:00:00", "next_billing_date" => "2030-01-01 00:00:00", "billing_amount" => 25, "billing_cycle" => "month", "status" => "active" ); } public '
		. \security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'update_subscription_data_for_renewal' )
		. ' }'
	);

	eval(
		'namespace WPEverest\URMembership\Payment\Admin; class OrderServiceRunner { public $orders_repository; public $subscription_repository; public $response = array( "status" => true ); private '
		. \security_function( 'modules/payment-history/Admin/OrderService.php', 'abort_approval' )
		. ' private '
		. \security_function( 'modules/payment-history/Admin/OrderService.php', 'get_renewal_membership_metas' )
		. ' public '
		. \security_function( 'modules/payment-history/Admin/OrderService.php', 'approve_payment_status' )
		. ' }'
	);

	class SubscriptionInsertDouble {
		public function create( $data ) {
			if ( ! empty( $GLOBALS['fail_sub_insert'] ) ) {
				return false;
			}
			$GLOBALS['subscriptions'][ (int) $data['ID'] ] = $data;
			return $data;
		}
	}

	eval(
		'namespace WPEverest\URMembership\Payment\Admin; class SubscriptionRepository extends SubscriptionInsertDouble { public '
		. \security_function( 'modules/membership/includes/Admin/Repositories/SubscriptionRepository.php', 'create' )
		. ' }'
	);

	eval(
		'namespace WPEverest\URMembership\Payment\Admin; class PaymentDataRunner { public $payment_method = "paypal"; public '
		. \security_function( 'modules/membership/includes/Admin/Services/PaymentService.php', 'get_payment_data' )
		. ' }'
	);
}

namespace WPEverest\URMembership\Admin\Services {
	eval(
		'namespace WPEverest\URMembership\Admin\Services; class OrderPrepRunner { public '
		. \security_function( 'modules/membership/includes/Admin/Services/OrderService.php', 'prepare_orders_data' )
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
				'amount'       => '10',
				'trial_status' => 'off',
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
				'amount'       => '25',
				'trial_status' => 'off',
				'subscription' => array(
					'value'    => 1,
					'duration' => 'month',
				),
			)
		),
	);
	$GLOBALS['memberships'][77] = array(
		'post_title' => 'Trial Weekly Plan',
		'meta_value' => json_encode(
			array(
				'type'         => 'subscription',
				'amount'       => '10',
				'trial_status' => 'on',
				'subscription' => array(
					'value'    => 1,
					'duration' => 'week',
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

	// Case 5: Bank Transfer renewal of a trial-enabled plan keeps subscription status active even if the order still has trial_status=on.
	$GLOBALS['umeta']              = array(
		11 => array(
			'urm_membership_process' => array(
				'renew'   => array( 77 ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['subscriptions'][105] = array(
		'ID'                => '105',
		'user_id'           => '11',
		'item_id'           => '77',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][505] = array(
		'order_id'        => '505',
		'post_id'         => '77',
		'user_id'         => '11',
		'subscription_id' => '105',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'on',
		'total_amount'    => '0.00',
	);

	make_runner()->approve_payment_status( $GLOBALS['order_details'][505], '105' );
	security_assert( 'active' === $GLOBALS['subscriptions'][105]['status'], 'Renewing a trial-enabled plan sets subscription status to active instead of trial' );
	security_assert( $expected_extended === $GLOBALS['subscriptions'][105]['next_billing_date'], 'Renewing a trial-enabled plan still advances next_billing_date' );

	// Case 6: prepare_orders_data() charges full recurring price and sets trial_status=off on renewals of trial-enabled plans.
	$prep_runner   = new \WPEverest\URMembership\Admin\Services\OrderPrepRunner();
	$renewal_order = $prep_runner->prepare_orders_data(
		array(
			'context'         => 'frontend',
			'membership_data' => array(
				'membership'     => 77,
				'payment_method' => 'bank',
			),
		),
		11,
		array( 'ID' => 105 ),
		array(),
		true
	);
	$signup_order  = $prep_runner->prepare_orders_data(
		array(
			'context'         => 'frontend',
			'membership_data' => array(
				'membership'     => 77,
				'payment_method' => 'bank',
			),
		),
		11,
		array( 'ID' => 105 ),
		array(),
		false
	);
	security_assert( '10.00' === $renewal_order['orders_data']['total_amount'], 'Renewal order for a trial-enabled plan charges the full recurring price' );
	security_assert( 'off' === $renewal_order['orders_data']['trial_status'], 'Renewal order for a trial-enabled plan sets trial_status to off' );
	security_assert( '0.00' === $signup_order['orders_data']['total_amount'] && 'on' === $signup_order['orders_data']['trial_status'], 'Initial signup order for a trial-enabled plan keeps trial pricing and trial_status=on' );

	security_assert( '1' === array_column( $renewal_order['orders_meta_data'], 'meta_value', 'meta_key' )['is_renewal'], 'A renewal order is tagged as a renewal' );
	security_assert( '0' === array_column( $signup_order['orders_meta_data'], 'meta_value', 'meta_key' )['is_renewal'], 'A first order is tagged as not a renewal' );

	// Case 7: Stale abandoned upgrade marker must not hijack a Bank Transfer renewal or wipe upgrade meta.
	$GLOBALS['upgrade_sub_calls']  = 0;
	$GLOBALS['umeta']              = array(
		12 => array(
			'urm_membership_process'         => array(
				'renew'   => array( 42 ),
				'upgrade' => array( 42 => array( 'to' => 99 ) ),
			),
			'urm_previous_subscription_data' => json_encode( array( 'item_id' => 42 ) ),
			'urm_next_subscription_data'     => json_encode(
				array(
					'membership' => 99,
					'member_id'  => 12,
				)
			),
		),
	);
	$GLOBALS['subscriptions'][106] = array(
		'ID'                => '106',
		'user_id'           => '12',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][506] = array(
		'order_id'        => '506',
		'post_id'         => '42',
		'user_id'         => '12',
		'subscription_id' => '106',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	make_runner()->approve_payment_status( $GLOBALS['order_details'][506], '106' );
	security_assert( 0 === $GLOBALS['upgrade_sub_calls'], 'Stale upgrade marker does not run upgrade preparation during a renewal' );
	security_assert( '42' === $GLOBALS['subscriptions'][106]['item_id'], 'Stale upgrade marker does not overwrite the renewed plan ID' );
	security_assert( $expected_extended === $GLOBALS['subscriptions'][106]['next_billing_date'], 'Stale upgrade marker does not overwrite the extended next_billing_date' );
	security_assert( isset( $GLOBALS['umeta'][12]['urm_membership_process']['upgrade'][42] ) && isset( $GLOBALS['umeta'][12]['urm_next_subscription_data'] ), 'Renewal approval leaves unrelated pending upgrade metadata intact' );

	// Case 8: Legitimate upgrade order matching the pending target still runs upgrade preparation and clears upgrade meta.
	$GLOBALS['upgrade_sub_calls']  = 0;
	$GLOBALS['umeta']              = array(
		13 => array(
			'urm_membership_process'         => array(
				'renew'   => array(),
				'upgrade' => array( 42 => array( 'to' => 99 ) ),
			),
			'urm_previous_subscription_data' => json_encode( array( 'item_id' => 42 ) ),
			'urm_next_subscription_data'     => json_encode(
				array(
					'membership' => 99,
					'member_id'  => 13,
				)
			),
		),
	);
	$GLOBALS['subscriptions'][107] = array(
		'ID'                => '107',
		'user_id'           => '13',
		'item_id'           => '42',
		'status'            => 'pending',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][507] = array(
		'order_id'        => '507',
		'post_id'         => '99',
		'user_id'         => '13',
		'subscription_id' => '107',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '25.00',
	);

	make_runner()->approve_payment_status( $GLOBALS['order_details'][507], '107' );
	security_assert( 1 === $GLOBALS['upgrade_sub_calls'] && 99 === $GLOBALS['subscriptions'][107]['item_id'], 'Legitimate upgrade matching the pending target still updates the subscription plan' );
	security_assert( empty( $GLOBALS['umeta'][13]['urm_membership_process']['upgrade'] ) && ! isset( $GLOBALS['umeta'][13]['urm_next_subscription_data'] ), 'Legitimate upgrade clears upgrade process metadata after approval' );

	// Case 9: Subscription DB update failure rolls back before clearing renew or firing user_registration_membership_renewed.
	$GLOBALS['fail_sub_update']    = true;
	$GLOBALS['db_queries']         = array();
	$GLOBALS['actions']            = array();
	$GLOBALS['umeta']              = array(
		14 => array(
			'urm_membership_process' => array(
				'renew'   => array( 42 ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['subscriptions'][108] = array(
		'ID'                => '108',
		'user_id'           => '14',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][508] = array(
		'order_id'        => '508',
		'post_id'         => '42',
		'user_id'         => '14',
		'subscription_id' => '108',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	$fail_result                = make_runner()->approve_payment_status( $GLOBALS['order_details'][508], '108' );
	$GLOBALS['fail_sub_update'] = false;
	security_assert( false === $fail_result['status'] && in_array( 'ROLLBACK', $GLOBALS['db_queries'], true ), 'Subscription update failure rolls back and returns false' );
	security_assert( array( 42 ) === $GLOBALS['umeta'][14]['urm_membership_process']['renew'] && 0 === count( $GLOBALS['actions'] ), 'Subscription update failure does not clear renew or fire user_registration_membership_renewed' );

	// Case 10: Stale abandoned renew marker for Plan 99 must not block a legitimate Bank Transfer upgrade 42 -> 99.
	$GLOBALS['upgrade_sub_calls']  = 0;
	$GLOBALS['actions']            = array();
	$GLOBALS['umeta']              = array(
		15 => array(
			'urm_membership_process'         => array(
				'renew'   => array( 99 ),
				'upgrade' => array( 42 => array( 'to' => 99 ) ),
			),
			'urm_previous_subscription_data' => json_encode( array( 'item_id' => 42 ) ),
			'urm_next_subscription_data'     => json_encode(
				array(
					'membership' => 99,
					'member_id'  => 15,
					'order_id'   => 509,
				)
			),
		),
	);
	$GLOBALS['subscriptions'][109] = array(
		'ID'                => '109',
		'user_id'           => '15',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][509] = array(
		'order_id'        => '509',
		'post_id'         => '99',
		'user_id'         => '15',
		'subscription_id' => '109',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '25.00',
	);

	make_runner()->approve_payment_status( $GLOBALS['order_details'][509], '109' );
	security_assert( 1 === $GLOBALS['upgrade_sub_calls'] && 99 === $GLOBALS['subscriptions'][109]['item_id'], 'Stale renew marker for target plan does not block a legitimate upgrade' );
	security_assert( empty( $GLOBALS['umeta'][15]['urm_membership_process']['upgrade'] ) && ! isset( $GLOBALS['umeta'][15]['urm_next_subscription_data'] ), 'Upgrade with stale renew marker still clears upgrade process metadata' );
	security_assert( 0 === count( $GLOBALS['actions'] ), 'Upgrade with stale renew marker does not fire user_registration_membership_renewed' );

	// Case 11: Stale upgrade 42 -> 99 (order 500) must not block a genuine renewal of Plan 99 (order 510).
	$GLOBALS['upgrade_sub_calls']  = 0;
	$GLOBALS['actions']            = array();
	$GLOBALS['umeta']              = array(
		16 => array(
			'urm_membership_process'         => array(
				'renew'   => array( 99 ),
				'upgrade' => array( 42 => array( 'to' => 99 ) ),
			),
			'urm_previous_subscription_data' => json_encode( array( 'item_id' => 42 ) ),
			'urm_next_subscription_data'     => json_encode(
				array(
					'membership' => 99,
					'member_id'  => 16,
					'order_id'   => 500,
				)
			),
		),
	);
	$GLOBALS['subscriptions'][110] = array(
		'ID'                => '110',
		'user_id'           => '16',
		'item_id'           => '99',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][510] = array(
		'order_id'        => '510',
		'post_id'         => '99',
		'user_id'         => '16',
		'subscription_id' => '110',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '25.00',
	);
	$expected_month_extended       = ( new DateTime( $future_next_billing ) )->modify( '+1 month' )->format( 'Y-m-d 00:00:00' );

	make_runner()->approve_payment_status( $GLOBALS['order_details'][510], '110' );
	security_assert( 0 === $GLOBALS['upgrade_sub_calls'] && $expected_month_extended === $GLOBALS['subscriptions'][110]['next_billing_date'], 'Stale upgrade with a different order_id does not hijack a genuine renewal of the same target plan' );
	security_assert( array() === $GLOBALS['umeta'][16]['urm_membership_process']['renew'], 'Genuine renewal clears its plan from renew even when a stale upgrade shares the plan ID' );

	// Case 12: Zero-row no-op update (0, not false) on a same-day renewal still commits and extends dates.
	$GLOBALS['sub_update_return']  = 0;
	$GLOBALS['db_queries']         = array();
	$GLOBALS['umeta']              = array(
		17 => array(
			'urm_membership_process' => array(
				'renew'   => array( 42 ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['subscriptions'][111] = array(
		'ID'                => '111',
		'user_id'           => '17',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][511] = array(
		'order_id'        => '511',
		'post_id'         => '42',
		'user_id'         => '17',
		'subscription_id' => '111',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	$noop_result = make_runner()->approve_payment_status( $GLOBALS['order_details'][511], '111' );
	security_assert( true === $noop_result['status'] && in_array( 'COMMIT', $GLOBALS['db_queries'], true ), 'Zero-row subscription update does not roll back a valid renewal' );
	security_assert( $expected_extended === $GLOBALS['subscriptions'][111]['next_billing_date'], 'Zero-row subscription update still advances next_billing_date' );

	// Case 13: A newer upgrade to another plan replaced this order, so approval is refused and nothing changes.
	$GLOBALS['upgrade_sub_calls']  = 0;
	$GLOBALS['actions']            = array();
	$GLOBALS['db_queries']         = array();
	$GLOBALS['sub_updates']        = array();
	$GLOBALS['umeta']              = array(
		18 => array(
			'urm_membership_process'         => array(
				'renew'   => array(),
				'upgrade' => array( 42 => array( 'to' => 77 ) ),
			),
			'urm_previous_subscription_data' => json_encode( array( 'item_id' => 42 ) ),
			'urm_next_subscription_data'     => json_encode(
				array(
					'membership'      => 77,
					'member_id'       => 18,
					'order_id'        => 520,
					'subscription_id' => 112,
				)
			),
		),
	);
	$GLOBALS['subscriptions'][112] = array(
		'ID'                => '112',
		'user_id'           => '18',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][512] = array(
		'order_id'        => '512',
		'post_id'         => '99',
		'user_id'         => '18',
		'subscription_id' => '112',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '25.00',
	);

	$superseded = make_runner()->approve_payment_status( $GLOBALS['order_details'][512], '112' );
	security_assert( false === $superseded['status'] && false !== strpos( $superseded['message'], '#520' ), 'A replaced upgrade order is refused and names the newer order' );
	security_assert( in_array( 'ROLLBACK', $GLOBALS['db_queries'], true ) && array() === $GLOBALS['sub_updates'] && isset( $GLOBALS['umeta'][18]['urm_next_subscription_data'] ), 'A refused upgrade order rolls back and keeps the newer upgrade pending' );

	// Case 14: An older order for the same target plan still applies the upgrade it paid for.
	$GLOBALS['order_details'][512]['post_id'] = '77';
	$same_plan                                = make_runner()->approve_payment_status( $GLOBALS['order_details'][512], '112' );
	security_assert( true === $same_plan['status'] && 1 === $GLOBALS['upgrade_sub_calls'] && 77 === $GLOBALS['subscriptions'][112]['item_id'], 'An older order for the same target plan still upgrades the member' );

	// Case 15: A failed renewal date write rolls back and leaves the renewal pending.
	$GLOBALS['fail_renewal_write'] = true;
	$GLOBALS['actions']            = array();
	$GLOBALS['db_queries']         = array();
	$GLOBALS['umeta']              = array(
		19 => array(
			'urm_membership_process' => array(
				'renew'   => array( 42 ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['subscriptions'][113] = array(
		'ID'                => '113',
		'user_id'           => '19',
		'item_id'           => '42',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][513] = array(
		'order_id'        => '513',
		'post_id'         => '42',
		'user_id'         => '19',
		'subscription_id' => '113',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	$date_failure                  = make_runner()->approve_payment_status( $GLOBALS['order_details'][513], '113' );
	$GLOBALS['fail_renewal_write'] = false;
	security_assert( false === $date_failure['status'] && in_array( 'ROLLBACK', $GLOBALS['db_queries'], true ), 'A failed renewal date write rolls the approval back' );
	security_assert( array( 42 ) === $GLOBALS['umeta'][19]['urm_membership_process']['renew'] && 0 === count( $GLOBALS['actions'] ), 'A failed renewal date write keeps the renewal marker and fires no renewed hook' );

	// Case 16: No gateway gets the plan's trial on a renewal; a first purchase still does.
	$payment_data    = new \WPEverest\URMembership\Payment\Admin\PaymentDataRunner();
	$renewal_data    = $payment_data->get_payment_data(
		array(
			'membership' => 77,
			'renewal'    => true,
		)
	);
	$first_data      = $payment_data->get_payment_data( array( 'membership' => 77 ) );
	$renew_source    = security_function( 'modules/membership/includes/Admin/Services/SubscriptionService.php', 'renew_membership' );
	$checkout_source = security_function( 'modules/membership/includes/Admin/Services/Stripe/StripeService.php', 'create_subscription' );
	security_assert( 'off' === $renewal_data['trial_status'], 'A renewal sends gateways no free trial' );
	security_assert( 'on' === $first_data['trial_status'], 'A first purchase keeps the plan free trial' );
	security_assert( false !== strpos( $renew_source, "'renewal'           => true" ), 'renew_membership() marks its payment data as a renewal' );
	security_assert( false !== strpos( $checkout_source, '&& ! $is_renewal_order' ), 'create_subscription() sets no trial_end on a renewal order' );

	// Case 17: Mollie keeps the plan's trial flag, because the add-on grants the trial from the plan on return.
	$payment_data->payment_method = 'mollie';
	$mollie_data                  = $payment_data->get_payment_data(
		array(
			'membership' => 77,
			'renewal'    => true,
		)
	);
	security_assert( 'on' === $mollie_data['trial_status'], 'A Mollie renewal keeps matching what the add-on charges' );

	// Case 18: A team renewal is extended by the team's billing period, and is refused when no period exists.
	$GLOBALS['memberships'][55]    = array(
		'post_title' => 'Team Plan',
		'meta_value' => json_encode( array( 'type' => 'paid' ) ),
	);
	$GLOBALS['team_data'][600]     = array(
		'team_duration_value'  => 2,
		'team_duration_period' => 'month',
	);
	$GLOBALS['umeta']              = array(
		20 => array(
			'urm_membership_process' => array(
				'renew'   => array( 55 ),
				'upgrade' => array(),
			),
		),
	);
	$GLOBALS['subscriptions'][114] = array(
		'ID'                => '114',
		'user_id'           => '20',
		'item_id'           => '55',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][514] = array(
		'order_id'        => '514',
		'post_id'         => '55',
		'user_id'         => '20',
		'subscription_id' => '114',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	$no_period = make_runner()->approve_payment_status( $GLOBALS['order_details'][514], '114' );
	security_assert( false === $no_period['status'] && array( 55 ) === $GLOBALS['umeta'][20]['urm_membership_process']['renew'], 'A renewal with no billing period is refused instead of crashing' );

	$GLOBALS['team_data'][601]                 = array(
		'team_duration_value'  => 5,
		'team_duration_period' => 'year',
	);
	$GLOBALS['team_subscriptions']             = array(
		600 => '114',
		601 => '999',
	);
	$GLOBALS['order_meta'][514]['urm_team_id'] = array( 'meta_value' => '601' );
	$other_team                                = make_runner()->approve_payment_status( $GLOBALS['order_details'][514], '114' );
	security_assert( false === $other_team['status'] && $future_next_billing === $GLOBALS['subscriptions'][114]['next_billing_date'], 'Only the team of the renewed subscription sets the billing period' );

	$GLOBALS['order_meta'][514]['urm_team_id'] = array( 'meta_value' => '600' );
	$team_result                               = make_runner()->approve_payment_status( $GLOBALS['order_details'][514], '114' );
	$expected_team_date                        = ( new DateTime( $future_next_billing ) )->modify( '+2 month' )->format( 'Y-m-d 00:00:00' );
	security_assert( true === $team_result['status'] && $expected_team_date === $GLOBALS['subscriptions'][114]['next_billing_date'], 'A team renewal is extended by the team billing period' );

	// Case 19: A renewal marker left by a deleted subscription must not turn the first order of a new one into a renewal.
	$subscription_repo             = new \WPEverest\URMembership\Payment\Admin\SubscriptionRepository();
	$new_subscription              = array(
		'ID'                => '115',
		'user_id'           => '21',
		'item_id'           => '42',
		'status'            => 'pending',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['umeta']              = array(
		21 => array(
			'urm_membership_process' => array(
				'renew'   => array( 10, '42' ),
				'upgrade' => array( 10 => array( 'to' => 99 ) ),
			),
		),
	);
	$GLOBALS['order_details'][515] = array(
		'order_id'        => '515',
		'post_id'         => '42',
		'user_id'         => '21',
		'subscription_id' => '115',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '10.00',
	);

	$subscription_repo->create( $new_subscription );
	security_assert( array( 10 ) === $GLOBALS['umeta'][21]['urm_membership_process']['renew'], 'A new subscription clears the leftover renewal marker of its own plan only' );
	security_assert( isset( $GLOBALS['umeta'][21]['urm_membership_process']['upgrade'][10] ), 'Clearing a leftover renewal marker keeps a pending upgrade' );

	$first_order = make_runner()->approve_payment_status( $GLOBALS['order_details'][515], '115' );
	security_assert( true === $first_order['status'] && 'active' === $GLOBALS['subscriptions'][115]['status'] && $future_next_billing === $GLOBALS['subscriptions'][115]['expiry_date'], 'Approving the first order of a new subscription gives one billing period' );

	// Case 20: The marker stays when the member already has a subscription to the plan, because that one may be waiting for its renewal.
	$GLOBALS['umeta'][21]['urm_membership_process']['renew'] = array( 42 );
	$subscription_repo->create( array_merge( $new_subscription, array( 'ID' => '116' ) ) );
	security_assert( array( 42 ) === $GLOBALS['umeta'][21]['urm_membership_process']['renew'], 'A second subscription to the same plan keeps the pending renewal of the first' );

	$GLOBALS['order_details'][516]            = array_merge(
		$GLOBALS['order_details'][515],
		array(
			'order_id'        => '516',
			'subscription_id' => '116',
		)
	);
	$GLOBALS['order_meta'][516]['is_renewal'] = array( 'meta_value' => '0' );
	$second_order                             = make_runner()->approve_payment_status( $GLOBALS['order_details'][516], '116' );
	security_assert( true === $second_order['status'] && 'active' === $GLOBALS['subscriptions'][116]['status'] && $future_next_billing === $GLOBALS['subscriptions'][116]['expiry_date'], 'Approving the first order of a pending second subscription gives one billing period' );
	security_assert( array( 42 ) === $GLOBALS['umeta'][21]['urm_membership_process']['renew'], 'Approving that first order does not use up the pending renewal of the other subscription' );

	// The Add Subscription screen can create the subscription as active, so its first order is known by its admin tag.
	$GLOBALS['order_meta'][516]['is_admin_created'] = array( 'meta_value' => '1' );
	make_runner()->approve_payment_status( $GLOBALS['order_details'][516], '116' );
	security_assert( $future_next_billing === $GLOBALS['subscriptions'][116]['expiry_date'], 'Approving the first order of an active subscription added by an admin gives no extra period' );

	// A failed gateway payment can put a paid subscription back to pending, and its renewal must still extend it.
	$GLOBALS['subscriptions'][115]['status']        = 'pending';
	$GLOBALS['order_meta'][515]['is_admin_created'] = array( 'meta_value' => '' );
	$GLOBALS['order_meta'][515]['is_renewal']       = array( 'meta_value' => '1' );
	make_runner()->approve_payment_status( $GLOBALS['order_details'][515], '115' );
	security_assert( $expected_extended === $GLOBALS['subscriptions'][115]['expiry_date'] && array() === $GLOBALS['umeta'][21]['urm_membership_process']['renew'], 'The renewal of a subscription that went back to pending still extends it' );

	// A renewal order saved before orders were tagged is still recognised by the marker alone.
	unset( $GLOBALS['order_meta'][515]['is_renewal'] );
	$GLOBALS['order_details'][515]['status']                 = 'pending';
	$GLOBALS['order_details'][517]                           = array_merge(
		$GLOBALS['order_details'][515],
		array(
			'order_id' => '517',
			'status'   => 'completed',
		)
	);
	$GLOBALS['subscriptions'][115]                           = array_merge( $new_subscription, array( 'status' => 'pending' ) );
	$GLOBALS['umeta'][21]['urm_membership_process']['renew'] = array( 42 );
	make_runner()->approve_payment_status( $GLOBALS['order_details'][515], '115' );
	security_assert( $expected_extended === $GLOBALS['subscriptions'][115]['expiry_date'], 'An untagged older renewal order still extends the subscription' );

	// Case 21: A subscription that could not be saved leaves the marker alone.
	$GLOBALS['fail_sub_insert'] = true;
	$GLOBALS['umeta'][22]       = array( 'urm_membership_process' => array( 'renew' => array( 42 ) ) );
	$subscription_repo->create(
		array_merge(
			$new_subscription,
			array(
				'ID'      => '117',
				'user_id' => '22',
			)
		)
	);
	security_assert( array( 42 ) === $GLOBALS['umeta'][22]['urm_membership_process']['renew'], 'A failed insert keeps the renewal marker' );

	// Case 22: Renewing a subscription drops the change that was scheduled for the end of its paid period.
	$GLOBALS['memberships'][88]                  = array(
		'post_title' => 'Free Plan',
		'meta_value' => json_encode( array( 'type' => 'free' ) ),
	);
	$scheduled_change                            = array(
		'membership'      => 88,
		'member_id'       => 23,
		'order_id'        => '620',
		'subscription_id' => '120',
		'delayed_until'   => $future_next_billing,
		'payment_method'  => 'free',
	);
	$GLOBALS['umeta'][23]                        = array(
		'urm_membership_process'     => array( 'renew' => array( 99 ) ),
		'urm_next_subscription_data' => json_encode( $scheduled_change ),
	);
	$GLOBALS['order_meta'][620]['delayed_until'] = array( 'meta_value' => $future_next_billing );
	$GLOBALS['subscriptions'][120]               = array(
		'ID'                => '120',
		'user_id'           => '23',
		'item_id'           => '99',
		'status'            => 'active',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$renewal_order_detail                        = array(
		'order_id'        => '621',
		'post_id'         => '99',
		'user_id'         => '23',
		'subscription_id' => '120',
		'payment_method'  => 'bank',
		'status'          => 'pending',
		'trial_status'    => 'off',
		'total_amount'    => '25.00',
	);
	$GLOBALS['order_details'][621]               = $renewal_order_detail;
	make_runner()->approve_payment_status( $renewal_order_detail, '120' );
	security_assert( $expected_month_extended === $GLOBALS['subscriptions'][120]['expiry_date'], 'A renewal with a scheduled change still extends the paid plan' );
	security_assert( ! isset( $GLOBALS['umeta'][23]['urm_next_subscription_data'] ), 'A renewal drops the scheduled change of its subscription' );
	security_assert( ! isset( $GLOBALS['order_meta'][620]['delayed_until'] ), 'The order of a dropped change is no longer scheduled' );

	// Case 23: A change scheduled for another subscription stays.
	$GLOBALS['umeta'][23]['urm_membership_process']     = array( 'renew' => array( 99 ) );
	$GLOBALS['umeta'][23]['urm_next_subscription_data'] = json_encode( array_merge( $scheduled_change, array( 'subscription_id' => '999' ) ) );
	$GLOBALS['order_details'][622]                      = array_merge( $renewal_order_detail, array( 'order_id' => '622' ) );
	make_runner()->approve_payment_status( $GLOBALS['order_details'][622], '120' );
	security_assert( isset( $GLOBALS['umeta'][23]['urm_next_subscription_data'] ), 'A renewal keeps the scheduled change of another subscription' );

	// Case 24: A pending paid upgrade keeps its data through a renewal and can be approved afterwards.
	$GLOBALS['upgrade_sub_calls']  = 0;
	$GLOBALS['umeta'][23]          = array(
		'urm_membership_process'         => array(
			'renew'   => array( 99 ),
			'upgrade' => array( 99 => array( 'to' => 77 ) ),
		),
		'urm_previous_subscription_data' => json_encode( array( 'item_id' => 99 ) ),
		'urm_next_subscription_data'     => json_encode(
			array(
				'membership'      => 77,
				'member_id'       => 23,
				'order_id'        => '624',
				'subscription_id' => '120',
			)
		),
	);
	$GLOBALS['order_details'][623] = array_merge( $renewal_order_detail, array( 'order_id' => '623' ) );
	$GLOBALS['order_details'][624] = array_merge(
		$renewal_order_detail,
		array(
			'order_id' => '624',
			'post_id'  => '77',
		)
	);
	make_runner()->approve_payment_status( $GLOBALS['order_details'][623], '120' );
	security_assert( 0 === $GLOBALS['upgrade_sub_calls'] && isset( $GLOBALS['umeta'][23]['urm_next_subscription_data'] ), 'A renewal neither applies nor drops a pending upgrade' );
	make_runner()->approve_payment_status( $GLOBALS['order_details'][624], '120' );
	security_assert( 1 === $GLOBALS['upgrade_sub_calls'] && 77 === $GLOBALS['subscriptions'][120]['item_id'], 'The pending upgrade can still be approved after the renewal' );

	// A paid delayed change keeps its data and marker through a renewal, and can still be approved.
	$GLOBALS['upgrade_sub_calls']  = 0;
	$paid_change                   = array_merge(
		$scheduled_change,
		array(
			'membership'      => 42,
			'member_id'       => 25,
			'order_id'        => '631',
			'subscription_id' => '122',
			'payment_method'  => 'bank',
		)
	);
	$paid_process                  = array(
		'renew'   => array( 99 ),
		'upgrade' => array( 99 => array( 'to' => 42 ) ),
	);
	$GLOBALS['umeta'][25]          = array(
		'urm_membership_process'         => $paid_process,
		'urm_previous_subscription_data' => json_encode( array( 'item_id' => 99 ) ),
		'urm_next_subscription_data'     => json_encode( $paid_change ),
	);
	$GLOBALS['subscriptions'][122] = array_merge(
		$GLOBALS['subscriptions'][120],
		array(
			'ID'      => '122',
			'user_id' => '25',
			'item_id' => '99',
		)
	);
	$paid_order                    = array_merge(
		$renewal_order_detail,
		array(
			'user_id'         => '25',
			'subscription_id' => '122',
		)
	);
	$GLOBALS['order_details'][630] = array_merge( $paid_order, array( 'order_id' => '630' ) );
	$GLOBALS['order_details'][631] = array_merge(
		$paid_order,
		array(
			'order_id' => '631',
			'post_id'  => '42',
		)
	);
	$GLOBALS['order_meta'][631]    = array( 'delayed_until' => array( 'meta_value' => $future_next_billing ) );
	make_runner()->approve_payment_status( $GLOBALS['order_details'][630], '122' );
	security_assert( json_encode( $paid_change ) === $GLOBALS['umeta'][25]['urm_next_subscription_data'] && isset( $GLOBALS['order_meta'][631]['delayed_until'] ), 'A renewal keeps a paid delayed change' );
	security_assert( isset( $GLOBALS['umeta'][25]['urm_membership_process']['upgrade'][99] ), 'A renewal keeps the marker of a paid delayed change' );
	make_runner()->approve_payment_status( $GLOBALS['order_details'][631], '122' );
	security_assert( 1 === $GLOBALS['upgrade_sub_calls'] && 42 === $GLOBALS['subscriptions'][122]['item_id'], 'A paid delayed change can still be approved after the renewal' );

	// A paid plan zeroed by a coupon is stored as a free payment, but it is not a change to Free.
	$GLOBALS['umeta'][25]          = array(
		'urm_membership_process'     => array( 'renew' => array( 42 ) ),
		'urm_next_subscription_data' => json_encode( array_merge( $paid_change, array( 'payment_method' => 'free' ) ) ),
	);
	$GLOBALS['order_details'][632] = array_merge(
		$paid_order,
		array(
			'order_id' => '632',
			'post_id'  => '42',
		)
	);
	make_runner()->approve_payment_status( $GLOBALS['order_details'][632], '122' );
	security_assert( isset( $GLOBALS['umeta'][25]['urm_next_subscription_data'] ), 'A renewal keeps a delayed change to a paid plan' );

	// Case 25: An untagged first order of a never-active subscription gets one period, whatever the old marker says.
	$GLOBALS['actions']            = array();
	$GLOBALS['umeta'][24]          = array( 'urm_membership_process' => array( 'renew' => array( 10, 99 ) ) );
	$GLOBALS['subscriptions'][121] = array(
		'ID'                => '121',
		'user_id'           => '24',
		'item_id'           => '99',
		'status'            => 'pending',
		'next_billing_date' => $future_next_billing,
		'expiry_date'       => $future_next_billing,
	);
	$GLOBALS['order_details'][625] = array_merge(
		$renewal_order_detail,
		array(
			'order_id'        => '625',
			'user_id'         => '24',
			'subscription_id' => '121',
		)
	);
	make_runner()->approve_payment_status( $GLOBALS['order_details'][625], '121' );
	security_assert( 'active' === $GLOBALS['subscriptions'][121]['status'] && $future_next_billing === $GLOBALS['subscriptions'][121]['expiry_date'], 'An untagged first order gives one billing period' );
	security_assert( array( 10 ) === $GLOBALS['umeta'][24]['urm_membership_process']['renew'] && array() === $GLOBALS['actions'], 'The leftover marker is cleared without reporting a renewal' );

	// Case 26: An untagged renewal waiting at update time, and one for a paid subscription back to pending, add one month.
	foreach ( array( 'active', 'pending' ) as $subscription_status ) {
		$GLOBALS['umeta'][24]          = array( 'urm_membership_process' => array( 'renew' => array( 99 ) ) );
		$GLOBALS['subscriptions'][121] = array_merge(
			$GLOBALS['subscriptions'][121],
			array(
				'status'            => $subscription_status,
				'next_billing_date' => $future_next_billing,
				'expiry_date'       => $future_next_billing,
			)
		);
		// Order 625 above is now the earlier completed payment.
		$GLOBALS['order_details'][626] = array_merge( $GLOBALS['order_details'][625], array( 'order_id' => '626' ), array( 'status' => 'pending' ) );
		make_runner()->approve_payment_status( $GLOBALS['order_details'][626], '121' );
		security_assert( $expected_month_extended === $GLOBALS['subscriptions'][121]['expiry_date'], "An untagged renewal of a paid $subscription_status subscription adds one month" );
	}
}
