<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Regression: the hourly Stripe subscription sync stores a status the membership column allows,
 * and an older event in the same window cannot overwrite a newer one.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, WordPress.Files.FileName.InvalidClassFileName, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

namespace Stripe {
	class EventList {
		private $events;
		public function __construct( $events ) {
			$this->events = $events;
		}
		public function autoPagingIterator() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Stripe SDK method name.
			return $this->events;
		}
	}
	class Event {
		public static function all( $params ) {
			return new EventList( $GLOBALS['stripe_events'] );
		}
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	class SecurityLogger {
		public function info( $message, $context = array() ) {}
	}
	/**
	 * Records every repository call. A subscription update changes the row the next event reads.
	 */
	class SecurityRepository {
		public $calls = array();
		public $row;
		public $order;
		public function __construct( $row, $order = array() ) {
			$this->row   = $row;
			$this->order = $order;
		}
		public function get_subscription_by_subscription_id_meta( $id ) {
			$this->calls[] = array( 'get_subscription_by_subscription_id_meta', array( $id ) );
			return $this->row;
		}
		public function get_order_by_subscription( $id ) {
			$this->calls[] = array( 'get_order_by_subscription', array( $id ) );
			return $this->order;
		}
		public function update( $id, $data ) {
			$this->calls[] = array( 'update', array( $id, $data ) );
			if ( isset( $this->row['ID'] ) && (int) $this->row['ID'] === (int) $id ) {
				$this->row = array_merge( $this->row, $data );
			}
			return 1;
		}
		public function calls_to( $name ) {
			return array_values(
				array_filter(
					$this->calls,
					function ( $call ) use ( $name ) {
						return $name === $call[0];
					}
				)
			);
		}
	}
	function ur_get_logger() {
		return new SecurityLogger();
	}
	function urm_get_renewal_behaviour( $member_id, $subscription_id = 0 ) {
		return 'automatic';
	}
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}

	$stripe_service = 'modules/membership/includes/Admin/Services/Stripe/StripeService.php';
	$methods        = security_function( $stripe_service, 'run_missed_subscription_backfill' ) . security_function( $stripe_service, 'get_stripe_subscription_period_end' ) . security_function( $stripe_service, 'map_stripe_subscription_status' ) . security_function( $stripe_service, 'should_apply_stripe_period_end' ) . security_function( $stripe_service, 'manual_access_outlasts_stripe' );
	eval( 'class StripeStatusHarness { public $members_subscription_repository; public $orders_repository; ' . $methods . '}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

	$event    = function ( $id, $status, $cancel_at_period_end = false, $period_end = 0 ) {
		$object = array(
			'id'                   => $id,
			'status'               => $status,
			'cancel_at_period_end' => $cancel_at_period_end,
		);
		if ( $period_end ) {
			$object['current_period_end'] = $period_end;
		}
		return (object) array(
			'data' => (object) array(
				'object' => (object) $object,
			),
		);
	};
	$row      = function ( $status, $id = 2 ) {
		return array(
			'ID'      => $id,
			'user_id' => 5,
			'status'  => $status,
		);
	};
	$run      = function ( $membership, $events, $order = array() ) {
		$GLOBALS['stripe_events']                 = $events;
		$service                                  = new StripeStatusHarness();
		$service->members_subscription_repository = new SecurityRepository( $membership );
		$service->orders_repository               = new SecurityRepository( array(), $order );
		$service->run_missed_subscription_backfill( 1759000000 );
		return $service;
	};
	$statuses = function ( $service ) {
		return array_map(
			function ( $call ) {
				return $call[1][1]['status'] ?? null;
			},
			$service->members_subscription_repository->calls_to( 'update' )
		);
	};

	// 1. A trial that Stripe still calls "trialing" must stay trial. Writing the raw word is stored as empty.
	$service = $run( $row( 'trial' ), array( $event( 'sub_trial', 'trialing' ) ) );
	security_assert( array() === $statuses( $service ), 'A trialing subscription keeps the local trial status' );
	$service = $run( $row( '' ), array( $event( 'sub_trial', 'trialing' ) ) );
	security_assert( array( 'trial' ) === $statuses( $service ), 'A blank trial row is repaired to trial' );

	// 2. Newest snapshot wins. Stripe lists events newest first; an older active snapshot must not undo a cancellation.
	$service = $run(
		$row( 'active', 1 ),
		array(
			$event( 'sub_order', 'canceled' ),
			$event( 'sub_order', 'active', false ),
		)
	);
	security_assert( array( 'canceled' ) === $statuses( $service ), 'Only the newest Stripe snapshot is written' );

	// 3. A newer trialing snapshot wins over an older canceled one, and still is not stored as "trialing".
	$service = $run(
		$row( 'trial' ),
		array(
			$event( 'sub_trial', 'trialing', true ),
			$event( 'sub_trial', 'canceled' ),
		)
	);
	security_assert( array() === $statuses( $service ), 'An older canceled snapshot does not replace a current trial' );

	// 4. past_due keeps the current status while Stripe is still retrying.
	$service = $run( $row( 'active' ), array( $event( 'sub_due', 'past_due' ) ) );
	security_assert( array() === $statuses( $service ), 'A past_due subscription keeps the local active status' );

	// 5. A blank row left by an earlier bad write is repaired while Stripe is still retrying.
	$service = $run( $row( '' ), array( $event( 'sub_blank', 'past_due' ) ) );
	security_assert( array( 'active' ) === $statuses( $service ), 'A blank status is repaired to active while Stripe is past_due' );

	// 6. unpaid and incomplete are stored as pending. incomplete_expired is stored as expired.
	$service = $run( $row( 'active' ), array( $event( 'sub_unpaid', 'unpaid' ) ) );
	security_assert( array( 'pending' ) === $statuses( $service ), 'An unpaid subscription becomes pending' );
	$service = $run( $row( 'trial' ), array( $event( 'sub_incomplete', 'incomplete' ) ) );
	security_assert( array( 'pending' ) === $statuses( $service ), 'An incomplete subscription is stored as pending' );
	$service = $run( $row( 'pending' ), array( $event( 'sub_expired', 'incomplete_expired' ) ) );
	security_assert( array( 'expired' ) === $statuses( $service ), 'An incomplete_expired subscription is stored as expired' );

	// 7. A status this plugin does not know is not written.
	$service = $run( $row( 'active' ), array( $event( 'sub_paused', 'paused' ) ) );
	security_assert( array() === $statuses( $service ), 'An unrecognised Stripe status is not written' );

	// 8. Cancel-at-period-end does not reopen a membership this site already marked canceled.
	$service = $run( $row( 'canceled' ), array( $event( 'sub_end', 'active', true ) ) );
	security_assert( array() === $statuses( $service ), 'An active cancel-at-period-end snapshot does not reopen a canceled membership' );
	$service = $run( $row( 'canceled' ), array( $event( 'sub_end', 'trialing', true ) ) );
	security_assert( array() === $statuses( $service ), 'A trialing cancel-at-period-end snapshot does not reopen a canceled membership' );

	// 9. A real reactivation still writes active, and a genuine active snapshot still completes its pending order.
	$service = $run( $row( 'canceled' ), array( $event( 'sub_back', 'active', false ) ) );
	security_assert( array( 'active' ) === $statuses( $service ), 'An active subscription without cancel-at-period-end reopens a canceled membership' );
	$service = $run(
		$row( 'pending' ),
		array( $event( 'sub_paid', 'active', false, 1766000000 ) ),
		array(
			'ID'     => 3,
			'status' => 'pending',
		)
	);
	security_assert( array( 'active' ) === $statuses( $service ), 'An active snapshot is stored as active' );
	security_assert(
		array(
			array(
				'update',
				array(
					3,
					array( 'status' => 'completed' ),
				),
			),
		) === $service->orders_repository->calls_to( 'update' ),
		'An active snapshot completes its pending order'
	);

	$payloads = function ( $service ) {
		return array_map(
			function ( $call ) {
				return $call[1][1];
			},
			$service->members_subscription_repository->calls_to( 'update' )
		);
	};
	$next     = gmdate( 'Y-m-d H:i:s', 1766000000 );

	// 10. A trial Stripe still calls trialing keeps its status and still picks up a moved period end.
	$trial                      = $row( 'trial' );
	$trial['next_billing_date'] = '2026-01-01 00:00:00';
	$trial['expiry_date']       = '2026-01-01 00:00:00';
	$service                    = $run( $trial, array( $event( 'sub_trial', 'trialing', true, 1766000000 ) ) );
	security_assert(
		array(
			array(
				'next_billing_date' => $next,
				'expiry_date'       => $next,
			),
		) === $payloads( $service ),
		'A moved trial end is stored without rewriting the status'
	);
	$trial['next_billing_date'] = $next;
	$trial['expiry_date']       = $next;
	$service                    = $run( $trial, array( $event( 'sub_trial', 'trialing', true, 1766000000 ) ) );
	security_assert( array() === $payloads( $service ), 'An unchanged trial end is not written again' );

	// 11. past_due keeps the member active and still refreshes the period end Stripe is retrying against.
	$due                      = $row( 'active' );
	$due['next_billing_date'] = '2026-01-01 00:00:00';
	$due['expiry_date']       = '2026-01-01 00:00:00';
	$service                  = $run( $due, array( $event( 'sub_due', 'past_due', false, 1766000000 ) ) );
	security_assert(
		array(
			array(
				'next_billing_date' => $next,
				'expiry_date'       => $next,
			),
		) === $payloads( $service ),
		'A past_due subscription keeps active and refreshes its billing date'
	);

	// 12. An ended or unpaid row keeps its dates; only a live row follows Stripe's period end.
	$ended                      = $row( 'canceled' );
	$ended['next_billing_date'] = '2026-01-01 00:00:00';
	$ended['expiry_date']       = '2026-01-01 00:00:00';
	$service                    = $run( $ended, array( $event( 'sub_end', 'canceled', false, 1766000000 ) ) );
	security_assert( array() === $payloads( $service ), 'A canceled row matching Stripe keeps its own expiry date' );
	$unpaid                      = $row( 'pending' );
	$unpaid['next_billing_date'] = '2026-01-01 00:00:00';
	$unpaid['expiry_date']       = '2026-01-01 00:00:00';
	$service                     = $run( $unpaid, array( $event( 'sub_unpaid', 'unpaid', false, 1766000000 ) ) );
	security_assert( array() === $payloads( $service ), 'A pending row matching Stripe keeps its own dates' );

	// 13. A row the retry path already stored as active is not flipped back to trial while Stripe says trialing.
	$service = $run( $row( 'active' ), array( $event( 'sub_trial', 'trialing' ) ) );
	security_assert( array() === $statuses( $service ), 'An active row is not flipped to trial by a trialing snapshot' );

	// 14. Repairing a blank row while Stripe is past_due must not mark its unpaid order completed.
	$service = $run(
		$row( '' ),
		array( $event( 'sub_blank', 'past_due' ) ),
		array(
			'ID'     => 4,
			'status' => 'pending',
		)
	);
	security_assert( array( 'active' ) === $statuses( $service ), 'A blank past_due row is repaired to active' );
	security_assert( array() === $service->orders_repository->calls_to( 'update' ), 'A past_due repair does not complete a pending order' );

}
