<?php
/**
 * Isolated PHP regression tests for subscription reactivation (issue #1760).
 *
 * Covers:
 * - Stripe 404 / ApiErrorException caught cleanly without fatal error.
 * - Stripe permanently canceled subscription refused with re-purchase message.
 * - Stripe cancel_at_period_end soft-cancel still reactivates (regression).
 * - SubscriptionRepository respects gateway refusal on canceled subscriptions.
 * - Bank transfer completed/pending and active pending-cancel paths preserved.
 */

namespace {
	$GLOBALS['ur_test_user_meta'] = array();
	$GLOBALS['ur_test_filters']   = array();
	$GLOBALS['ur_test_logs']      = array();

	if ( ! function_exists( '__' ) ) {
		/**
		 * Stub translation helper.
		 *
		 * @param string $text   Text to translate.
		 * @param string $domain Text domain.
		 * @return string
		 */
		function __( $text, $domain = 'default' ) {
			return $text;
		}
	}

	if ( ! function_exists( 'esc_html__' ) ) {
		/**
		 * Stub escaped translation helper.
		 *
		 * @param string $text   Text to translate.
		 * @param string $domain Text domain.
		 * @return string
		 */
		function esc_html__( $text, $domain = 'default' ) {
			return $text;
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		/**
		 * Stub JSON encode helper.
		 *
		 * @param mixed $data    Data to encode.
		 * @param int   $options JSON options.
		 * @return string|false
		 */
		function wp_json_encode( $data, $options = 0 ) {
			return json_encode( $data, $options );
		}
	}

	if ( ! function_exists( 'get_user_meta' ) ) {
		/**
		 * Stub get_user_meta.
		 *
		 * @param int    $user_id User ID.
		 * @param string $key     Meta key.
		 * @param bool   $single  Single flag.
		 * @return mixed
		 */
		function get_user_meta( $user_id, $key, $single = false ) {
			return $GLOBALS['ur_test_user_meta'][ $user_id ][ $key ] ?? '';
		}
	}

	if ( ! function_exists( 'delete_user_meta' ) ) {
		/**
		 * Stub delete_user_meta.
		 *
		 * @param int    $user_id User ID.
		 * @param string $key     Meta key.
		 * @return bool
		 */
		function delete_user_meta( $user_id, $key ) {
			unset( $GLOBALS['ur_test_user_meta'][ $user_id ][ $key ] );
			return true;
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		/**
		 * Stub apply_filters.
		 *
		 * @param string $tag   Filter name.
		 * @param mixed  $value Filtered value.
		 * @param mixed  ...$args Extra args.
		 * @return mixed
		 */
		function apply_filters( $tag, $value, ...$args ) {
			if ( isset( $GLOBALS['ur_test_filters'][ $tag ] ) ) {
				return ( $GLOBALS['ur_test_filters'][ $tag ] )( $value, ...$args );
			}
			return $value;
		}
	}

	if ( ! function_exists( 'ur_get_logger' ) ) {
		/**
		 * Stub logger factory.
		 *
		 * @return object
		 */
		function ur_get_logger() {
			return new class() {
				/**
				 * Log notice.
				 *
				 * @param string $msg Message.
				 * @param array  $ctx Context.
				 * @return void
				 */
				public function notice( $msg, $ctx = array() ) {}
			};
		}
	}
}

namespace Stripe\Exception {
	class ApiErrorException extends \Exception {
		/**
		 * Stripe error code for the stubbed exception.
		 *
		 * @var string
		 */
		protected $stripe_code = '';

		/**
		 * Set the Stripe error code returned by getStripeCode().
		 *
		 * @param string $code Stripe error code.
		 * @return void
		 */
		public function setStripeCode( $code ) {
			$this->stripe_code = (string) $code;
		}

		/**
		 * Return the Stripe error code.
		 *
		 * @return string
		 */
		public function getStripeCode() {
			return $this->stripe_code;
		}
	}
	class InvalidRequestException extends ApiErrorException {}
}

namespace Stripe {
	class Subscription {
		public static $retrieve_handler;
		public static $update_handler;
		public static $updated_calls = array();

		/**
		 * Stub Stripe Subscription::retrieve.
		 *
		 * @param string $id Subscription ID.
		 * @return object
		 */
		public static function retrieve( $id ) {
			return ( self::$retrieve_handler )( $id );
		}

		/**
		 * Stub Stripe Subscription::update.
		 *
		 * @param string $id     Subscription ID.
		 * @param array  $params Update params.
		 * @return object
		 */
		public static function update( $id, $params ) {
			self::$updated_calls[] = array( $id, $params );
			if ( self::$update_handler ) {
				return ( self::$update_handler )( $id, $params );
			}
			return (object) array( 'id' => $id );
		}
	}
}

namespace WPEverest\URMembership\Admin\Services {
	class PaymentGatewayLogging {
		/**
		 * Record general log entries.
		 *
		 * @param string $gateway Gateway slug.
		 * @param string $message Log message.
		 * @param string $level   Log level.
		 * @return void
		 */
		public static function log_general( $gateway, $message, $level = 'info' ) {
			$GLOBALS['ur_test_logs'][] = array( 'general', $gateway, $message, $level );
		}

		/**
		 * Record error log entries.
		 *
		 * @param string $gateway Gateway slug.
		 * @param string $message Log message.
		 * @return void
		 */
		public static function log_error( $gateway, $message ) {
			$GLOBALS['ur_test_logs'][] = array( 'error', $gateway, $message );
		}
	}
}

namespace WPEverest\URMembership\Admin\Repositories {
	class BaseRepository {
		protected $table;

		/**
		 * Stub wpdb accessor.
		 *
		 * @return null
		 */
		public function wpdb() {
			return null;
		}
	}

	class OrdersRepository {
		public static $mock_order = array();

		/**
		 * Return mocked order for a subscription.
		 *
		 * @param int $id Subscription ID.
		 * @return array
		 */
		public function get_order_by_subscription( $id ) {
			return self::$mock_order;
		}
	}

	class MembersSubscriptionRepository {}
	class MembersOrderRepository {}
	class MembershipRepository {}
	class MembersRepository {}
}

namespace WPEverest\URMembership\Admin\Interfaces {
	interface SubscriptionInterface {}
}

namespace WPEverest\URMembership {
	class TableList {
		/**
		 * Return table name.
		 *
		 * @return string
		 */
		public static function subscriptions_table() {
			return 'wp_ur_membership_subscriptions';
		}
	}
}

namespace {
	$plugin_root = dirname( __DIR__, 3 );
	require_once $plugin_root . '/modules/membership/includes/Admin/Services/Stripe/StripeService.php';
	require_once $plugin_root . '/modules/membership/includes/Admin/Services/SubscriptionService.php';
	require_once $plugin_root . '/modules/membership/includes/Admin/Repositories/SubscriptionRepository.php';

	$passed   = 0;
	$failures = array();

	/**
	 * Assert condition and track counts.
	 *
	 * @param bool   $cond  Condition to assert.
	 * @param string $label Failure label.
	 * @return void
	 */
	function assert_true( $cond, $label ) {
		global $passed, $failures;
		if ( ! $cond ) {
			$failures[] = "FAIL: {$label}";
		} else {
			++$passed;
		}
	}

	$ref    = new ReflectionClass( \WPEverest\URMembership\Admin\Services\Stripe\StripeService::class );
	$stripe = $ref->newInstanceWithoutConstructor();

	// 1. Stripe 404 InvalidRequestException is caught cleanly (no uncaught exception / 500).
	$GLOBALS['ur_test_logs']                = array();
	\Stripe\Subscription::$retrieve_handler = function ( $id ) {
		throw new \Stripe\Exception\InvalidRequestException( "No such subscription: '{$id}'" );
	};
	$res = $stripe->reactivate_subscription( 'sub_missing_404' );
	assert_true( false === $res['status'], 'Stripe 404 returns status=false' );
	assert_true( ! empty( $res['message'] ), 'Stripe 404 returns non-empty error message' );
	assert_true( 1 === count( $GLOBALS['ur_test_logs'] ) && 'error' === $GLOBALS['ur_test_logs'][0][0], 'Stripe 404 logs error' );

	// 2. Stripe permanently canceled subscription returns status=false with re-purchase message.
	$GLOBALS['ur_test_logs']                = array();
	\Stripe\Subscription::$retrieve_handler = function ( $id ) {
		return (object) array(
			'id'                   => $id,
			'status'               => 'canceled',
			'cancel_at_period_end' => false,
		);
	};
	$res = $stripe->reactivate_subscription( 'sub_canceled_1' );
	assert_true( false === $res['status'], 'Stripe canceled sub returns status=false' );
	assert_true( false !== stripos( $res['message'], 'purchase the plan again' ), 'Stripe canceled sub tells member to purchase again' );
	assert_true( 1 === count( $GLOBALS['ur_test_logs'] ) && 'general' === $GLOBALS['ur_test_logs'][0][0], 'Stripe canceled sub logs not reactivable' );

	// 3. Stripe active + cancel_at_period_end=true reactivates cleanly (regression check).
	\Stripe\Subscription::$updated_calls    = array();
	\Stripe\Subscription::$update_handler   = null;
	\Stripe\Subscription::$retrieve_handler = function ( $id ) {
		return (object) array(
			'id'                   => $id,
			'status'               => 'active',
			'cancel_at_period_end' => true,
		);
	};
	$res = $stripe->reactivate_subscription( 'sub_active_pending_cancel' );
	assert_true( true === $res['status'], 'Stripe active cancel_at_period_end returns status=true' );
	assert_true( 1 === count( \Stripe\Subscription::$updated_calls ) && false === \Stripe\Subscription::$updated_calls[0][1]['cancel_at_period_end'], 'Stripe update called with cancel_at_period_end=false' );

	// 3b. Stripe trialing + cancel_at_period_end=true also reactivates cleanly.
	\Stripe\Subscription::$updated_calls    = array();
	\Stripe\Subscription::$retrieve_handler = function ( $id ) {
		return (object) array(
			'id'                   => $id,
			'status'               => 'trialing',
			'cancel_at_period_end' => true,
		);
	};
	$res = $stripe->reactivate_subscription( 'sub_trialing_pending_cancel' );
	assert_true( true === $res['status'] && 1 === count( \Stripe\Subscription::$updated_calls ), 'Stripe trialing cancel_at_period_end reactivates' );

	// 4. Stripe update() throwing a transient ApiErrorException is caught with retry copy.
	\Stripe\Subscription::$update_handler = function () {
		throw new \Stripe\Exception\ApiErrorException( 'Stripe API error on update' );
	};
	$res = $stripe->reactivate_subscription( 'sub_active_pending_cancel' );
	assert_true( false === $res['status'], 'Stripe update ApiErrorException returns status=false' );
	assert_true( false !== stripos( $res['message'], 'try again later' ), 'Transient Stripe ApiErrorException asks member to retry' );
	assert_true( false === stripos( $res['message'], 'purchase the plan again' ), 'Transient Stripe ApiErrorException does not push repurchase' );
	\Stripe\Subscription::$update_handler = null;

	// 4b. Missing Stripe subscription (resource_missing) keeps the purchase-again message.
	\Stripe\Subscription::$retrieve_handler = function () {
		$e = new \Stripe\Exception\InvalidRequestException( 'No such subscription: sub_missing' );
		$e->setStripeCode( 'resource_missing' );
		throw $e;
	};
	$res = $stripe->reactivate_subscription( 'sub_missing' );
	assert_true( false === $res['status'], 'Missing Stripe subscription returns status=false' );
	assert_true( false !== stripos( $res['message'], 'purchase the membership again' ), 'Missing Stripe subscription tells member to purchase again' );

	// 5. Empty subscription ID returns status=false immediately.
	$res = $stripe->reactivate_subscription( '' );
	assert_true( false === $res['status'] && ! empty( $res['message'] ), 'Empty Stripe subscription_id returns status=false with message' );

	/**
	 * Testable subclass of SubscriptionRepository to isolate DB reads/writes.
	 */
	class TestableSubscriptionRepository extends \WPEverest\URMembership\Admin\Repositories\SubscriptionRepository {
		public $mock_subscription = array();
		public $update_calls      = array();

		/**
		 * Initialize mocked orders repository without touching $wpdb.
		 */
		public function __construct() {
			$this->orders_repository = new \WPEverest\URMembership\Admin\Repositories\OrdersRepository();
		}

		/**
		 * Return mocked subscription row.
		 *
		 * @param int $id Subscription ID.
		 * @return array
		 */
		public function retrieve( $id ) {
			return $this->mock_subscription;
		}

		/**
		 * Record update calls instead of writing to DB.
		 *
		 * @param int   $id   Subscription ID.
		 * @param array $data Update payload.
		 * @return bool
		 */
		public function update( $id, $data ) {
			$this->update_calls[] = array( $id, $data );
			return true;
		}
	}

	// 6. Canceled subscription refused by gateway filter keeps row canceled and returns gateway message.
	$repo                    = new TestableSubscriptionRepository();
	$repo->mock_subscription = array(
		'ID'              => 101,
		'user_id'         => 5,
		'status'          => 'canceled',
		'subscription_id' => '0000000',
	);
	\WPEverest\URMembership\Admin\Repositories\OrdersRepository::$mock_order = array(
		'payment_method' => 'authorize',
		'status'         => 'completed',
	);
	$GLOBALS['ur_test_filters']['urm_reactivate_membership_subscription'] = function () {
		return array(
			'status'  => false,
			'message' => 'Could not read the current Authorize.Net subscription amount. Please try again later.',
		);
	};
	$res = $repo->reactivate_subscription_by_id( 101 );
	assert_true( false === $res['status'], 'Canceled sub with refused gateway returns status=false' );
	assert_true( 'Could not read the current Authorize.Net subscription amount. Please try again later.' === $res['message'], 'Refused gateway message is preserved' );
	assert_true( 0 === count( $repo->update_calls ), 'DB row is NOT updated when gateway refuses' );

	// 7. Canceled bank subscription with completed order reactivates to active.
	$repo->update_calls = array();
	\WPEverest\URMembership\Admin\Repositories\OrdersRepository::$mock_order = array(
		'payment_method' => 'bank',
		'status'         => 'completed',
	);
	$res = $repo->reactivate_subscription_by_id( 101 );
	assert_true( true === $res['status'], 'Canceled bank sub with completed order reactivates' );
	assert_true( 1 === count( $repo->update_calls ) && 'active' === $repo->update_calls[0][1]['status'], 'Bank completed order sets status=active' );

	// 8. Canceled bank subscription with pending order restores to pending.
	$repo->update_calls = array();
	\WPEverest\URMembership\Admin\Repositories\OrdersRepository::$mock_order = array(
		'payment_method' => 'bank',
		'status'         => 'pending',
	);
	$res = $repo->reactivate_subscription_by_id( 101 );
	assert_true( true === $res['status'] && 'pending' === $repo->update_calls[0][1]['status'], 'Bank pending order sets status=pending' );

	// 9. Active subscription with pending cancel meta clears meta and reactivates.
	$repo->update_calls                                      = array();
	$repo->mock_subscription['status']                       = 'active';
	$GLOBALS['ur_test_user_meta'][5]['urm_pending_cancel_101'] = '2027-01-01';
	\WPEverest\URMembership\Admin\Repositories\OrdersRepository::$mock_order = array(
		'payment_method' => 'bank',
		'status'         => 'completed',
	);
	$res = $repo->reactivate_subscription_by_id( 101 );
	assert_true( true === $res['status'], 'Active sub with pending cancel reactivates' );
	assert_true( empty( $GLOBALS['ur_test_user_meta'][5]['urm_pending_cancel_101'] ), 'Pending cancel meta is deleted' );

	// 9b. Soft-cancel path casts an object gateway response instead of fatalling on PHP 8.
	$repo->update_calls                                        = array();
	$repo->mock_subscription['status']                         = 'active';
	$GLOBALS['ur_test_user_meta'][5]['urm_pending_cancel_101'] = '2027-01-01';
	\WPEverest\URMembership\Admin\Repositories\OrdersRepository::$mock_order = array(
		'payment_method' => 'authorize',
		'status'         => 'completed',
	);
	$GLOBALS['ur_test_filters']['urm_reactivate_membership_subscription'] = function () {
		return (object) array(
			'status'  => false,
			'message' => 'Gateway object refusal',
		);
	};
	$res = $repo->reactivate_subscription_by_id( 101 );
	assert_true( false === $res['status'], 'Soft-cancel object gateway refusal returns status=false' );
	assert_true( ! empty( $GLOBALS['ur_test_user_meta'][5]['urm_pending_cancel_101'] ), 'Soft-cancel object refusal leaves pending cancel meta' );

	// 10. Missing subscription returns status=false cleanly.
	$repo->mock_subscription = array();
	$res                     = $repo->reactivate_subscription_by_id( 99999 );
	assert_true( false === $res['status'] && ! empty( $res['message'] ), 'Missing subscription returns status=false with message' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( "\n", $failures ) . "\n" );
		exit( 1 );
	}

	echo "{$passed} assertions passed\n";
}
