<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated security regression: only the member's own, due subscription can be renewed.
 *
 * Runs the real eligibility methods, the renew request and the renew branch of the checkout; no live site or
 * database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.Security.NonceVerification.Missing, WordPress.DateTime.RestrictedFunctions.date_date, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.CodeAnalysis.UnusedFunctionParameter, Squiz.Commenting.FunctionComment.MissingParamTag, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

require __DIR__ . '/bootstrap.php';

const MEMBER = 7;
const OTHER  = 8;
const PLAN   = 12;
const TEAM   = 90;

$GLOBALS['options']       = array();
$GLOBALS['user_meta']     = array();
$GLOBALS['post_meta']     = array();
$GLOBALS['subscriptions'] = array();
$GLOBALS['extra_rows']    = array();
$GLOBALS['plan_type']     = 'subscription';
$GLOBALS['renewals']      = 0;

function get_user_meta( $user_id, $key, $single = false ) {
	return $GLOBALS['user_meta'][ $user_id ][ $key ] ?? ''; }
function get_post_meta( $post_id, $key, $single = false ) {
	return $GLOBALS['post_meta'][ $post_id ][ $key ] ?? ''; }
function apply_filters( $hook, $value ) {
	return $value; }
function ur_string_to_bool( $value ) {
	return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
function esc_html__( $text, $domain = null ) {
	return $text; }
function get_current_user_id() {
	return MEMBER; }
function get_userdata( $user_id ) {
	return (object) array( 'ID' => $user_id ); }
function ur_membership_verify_nonce( $action ) {}

eval( security_function( 'includes/Functions/CoreFunctions.php', 'urm_get_date_at_percent_interval' ) );

const ARRAY_A = 'ARRAY_A';

/** Applies the ORDER BY of the real lookup to the fixture rows, so row selection runs without a database. */
class RowsDatabase {
	private static $args = array();

	public function prepare( $sql, ...$args ) {
		self::$args = $args;
		return vsprintf( $sql, $args );
	}

	public function get_row( $sql ) {
		list( $member_id, $membership_id ) = self::$args;
		$rows                              = $GLOBALS['extra_rows'];
		if ( isset( $GLOBALS['subscriptions'][ $member_id ][ $membership_id ] ) ) {
			$rows[] = $GLOBALS['subscriptions'][ $member_id ][ $membership_id ];
		}
		foreach ( $rows as &$row ) {
			$row['never_paid'] = (int) ( 'pending' === $row['status'] && empty( $row['paid'] ) );
		}
		unset( $row );
		$sql = preg_replace( "/\( wums\.status = 'pending' AND NOT EXISTS \( SELECT .*?o\.status = 'completed' \) \)/", "( wums.never_paid = '1' )", $sql );
		preg_match_all( "/(?:\( wums\.(ID|status|never_paid) = '?(\w+)'? \)|wums\.ID) (ASC|DESC)/", substr( $sql, (int) strpos( $sql, 'ORDER BY' ) ), $terms, PREG_SET_ORDER );
		usort(
			$rows,
			static function ( $a, $b ) use ( $terms ) {
				foreach ( $terms as $term ) {
					$column = $term[1];
					$left   = '' === $column ? $a['ID'] : (int) ( (string) $a[ $column ] === $term[2] );
					$right  = '' === $column ? $b['ID'] : (int) ( (string) $b[ $column ] === $term[2] );
					if ( $left !== $right ) {
						return 'ASC' === $term[3] ? $left <=> $right : $right <=> $left;
					}
				}
				return 0;
			}
		);
		return $rows[0] ?? null;
	}
}

eval(
	'class MembersSubscriptionRepository {
		private $users_table = "users";
		private $table = "subscriptions";
		private $orders_table = "orders";
		private function wpdb() { return new RowsDatabase(); }
		public ' . security_function( 'modules/membership/includes/Admin/Repositories/MembersSubscriptionRepository.php', 'get_subscription_data_by_member_and_membership_id' ) . '
	}'
);
class MembershipRepository {
	public function get_single_membership_by_ID( $id ) {
		return array( 'meta_value' => json_encode( array( 'type' => $GLOBALS['plan_type'] ) ) ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}
class MembersRepository {
	public function get_member_membership_by_id( $member_id ) {
		return array(); }
}
foreach ( array( 'SubscriptionRepository', 'UpgradeMembershipService', 'MembersOrderRepository', 'OrdersRepository', 'MembershipGroupRepository', 'MembershipGroupService' ) as $double ) {
	eval( "class $double {}" );
}

$service_file = 'modules/membership/includes/Admin/Services/SubscriptionService.php';
$methods      = '';
foreach ( array( 'can_member_renew', 'get_renewal_opening_date', 'has_exhausted_payment_retries', 'get_led_team_id', 'get_renewal_plan_type' ) as $method ) {
	$methods .= ' public ' . security_function( $service_file, $method );
}
eval(
	'class SubscriptionService {
		public $members_subscription_repository;
		public $membership_repository;
		public function __construct() {
			$this->members_subscription_repository = new MembersSubscriptionRepository();
			$this->membership_repository           = new MembershipRepository();
		}
		public function renew_membership() {
			++$GLOBALS["renewals"];
			throw new SecurityResponse( true, "renewed" );
		}
		' . $methods . '
	}'
);

foreach ( array( 'ur_check_module_activation' => 'true', 'get_post_type' => '"ur_membership_team"', 'get_post_status' => '"publish"' ) as $name => $value ) {
	if ( ! function_exists( $name ) ) {
		eval( "function $name() { return $value; }" );
	}
}
eval( 'class RenewRequest { public static ' . security_function( 'modules/membership/includes/AJAX.php', 'renew_membership' ) . ' private static ' . security_function( 'modules/membership/includes/AJAX.php', 'get_renewable_team_id' ) . ' }' );
eval( 'class RenewCheckout { public ' . security_function( 'modules/membership/includes/Admin/Services/MembershipService.php', 'fetch_membership_details_from_intended_actions' ) . ' public function prepare_single_membership_data( $membership ) { return $membership; } }' );

/** A subscription whose term started $elapsed days ago and lasts 100 days. */
function subscription( $elapsed, $status = 'active' ) {
	return array(
		'ID'          => 3,
		'item_id'     => PLAN,
		'status'      => $status,
		'start_date'  => date( 'Y-m-d 00:00:00', strtotime( "-$elapsed days" ) ),
		'expiry_date' => date( 'Y-m-d 00:00:00', strtotime( '+' . ( 100 - $elapsed ) . ' days' ) ),
	);
}

/** Resets to a manual-renewal site where the member's subscription is inside the renewal window. */
function reset_site() {
	$GLOBALS['options']       = array( 'user_registration_renewal_behaviour' => 'manual' );
	$GLOBALS['user_meta']     = array();
	$GLOBALS['post_meta']     = array();
	$GLOBALS['subscriptions'] = array( MEMBER => array( PLAN => subscription( 90 ) ) );
	$GLOBALS['extra_rows']    = array();
	$GLOBALS['plan_type']     = 'subscription';
}

/** A later, unpaid row for the same plan. */
function pending_row() {
	return array( 'ID' => 5 ) + subscription( 0, 'pending' );
}

function renew_request( $extra = array() ) {
	$_POST               = $extra + array(
		'selected_pg'   => 'bank',
		'membership_id' => PLAN,
	);
	$GLOBALS['renewals'] = 0;
	// An allowed request is stopped by the service double before anything is written.
	return security_response( array( 'RenewRequest', 'renew_membership' ) );
}

function assert_refused( $why, $extra = array() ) {
	$response = renew_request( $extra );
	security_assert( false === $response->success && 0 === $GLOBALS['renewals'], "The renew request is refused: $why" );
}

function assert_allowed( $why, $extra = array() ) {
	renew_request( $extra );
	security_assert( 1 === $GLOBALS['renewals'], "The renew request goes through: $why" );
}

reset_site();
assert_allowed( 'own subscription inside the renewal window' );

reset_site();
$GLOBALS['subscriptions'] = array( OTHER => array( PLAN => subscription( 90 ) ) );
assert_refused( 'the subscription belongs to someone else' );

reset_site();
$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 70 );
assert_refused( 'the renewal window is not open yet' );

reset_site();
$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 130, 'expired' );
assert_allowed( 'the subscription has expired' );

reset_site();
$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 90, 'canceled' );
assert_refused( 'the subscription is cancelled' );

reset_site();
$GLOBALS['user_meta'][ MEMBER ]['urm_pending_cancel_3'] = '2030-01-01';
assert_refused( 'the subscription is set to cancel' );

reset_site();
$GLOBALS['plan_type'] = 'paid';
assert_refused( 'a one-time plan has nothing to renew' );

reset_site();
$GLOBALS['options'] = array();
assert_refused( 'renewal is automatic' );

$GLOBALS['options']['user_registration_payment_retry_enabled'] = 'yes';
$GLOBALS['options']['user_registration_payment_retry_count']   = 3;
$GLOBALS['user_meta'][ MEMBER ]['urm_is_payment_retrying']     = 2;
assert_refused( 'automatic renewal is still retrying' );
$GLOBALS['user_meta'][ MEMBER ]['urm_is_payment_retrying'] = 3;
assert_allowed( 'automatic renewal has used up its retries' );

reset_site();
$GLOBALS['plan_type']                           = 'paid';
$GLOBALS['user_meta'][ MEMBER ]['urm_team_ids'] = array( TEAM );
$GLOBALS['post_meta'][ TEAM ]                   = array(
	'urm_team_leader_id'  => MEMBER,
	'urm_subscription_id' => 3,
	'urm_membership_id'   => PLAN,
	'urm_team_data'       => array( 'team_plan_type' => 'subscription' ),
);
assert_allowed( 'a team leader renews a recurring team plan' );
assert_allowed( 'a team leader names their own team', array( 'team_id' => TEAM ) );

$GLOBALS['post_meta'][ TEAM ]['urm_team_leader_id'] = OTHER;
assert_refused( 'the member does not lead the team behind the plan' );

reset_site();
$GLOBALS['post_meta'][ TEAM ]['urm_team_leader_id'] = OTHER;
assert_refused( 'the posted team belongs to someone else', array( 'team_id' => TEAM ) );

reset_site();
$GLOBALS['user_meta'][ MEMBER ]['urm_team_ids'] = array( TEAM );
$GLOBALS['post_meta'][ TEAM ]                   = array(
	'urm_team_leader_id'  => MEMBER,
	'urm_subscription_id' => 3,
	'urm_membership_id'   => PLAN + 1,
	'urm_team_data'       => array( 'team_plan_type' => 'one-time' ),
);
assert_allowed( 'a team left over from an earlier plan does not decide the type' );
assert_refused( 'the posted team is from an earlier plan', array( 'team_id' => TEAM ) );

$GLOBALS['post_meta'][ TEAM ]['urm_membership_id']   = PLAN;
$GLOBALS['post_meta'][ TEAM ]['urm_subscription_id'] = 4;
$GLOBALS['post_meta'][ TEAM ]['urm_team_data']       = array( 'team_plan_type' => 'subscription' );
assert_refused( 'the posted team is behind another subscription', array( 'team_id' => TEAM ) );

$checkout = new RenewCheckout();
$intent   = array(
	'action'  => 'renew',
	'current' => PLAN,
);

reset_site();
$GLOBALS['subscriptions'] = array();
$result                   = $checkout->fetch_membership_details_from_intended_actions( $intent );
security_assert( false === $result['status'], 'The renew checkout is refused without a subscription to the plan' );

reset_site();
$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 70 );
$result                                     = $checkout->fetch_membership_details_from_intended_actions( $intent );
security_assert( false === $result['status'], 'The renew checkout is refused before the renewal window' );

$template = (string) file_get_contents( dirname( __DIR__, 2 ) . '/templates/myaccount/membership.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
security_assert( false !== strpos( $template, 'can_member_renew(' ), 'The My Account Renew button follows the same rule' );

$repository = new MembersSubscriptionRepository();

reset_site();
$GLOBALS['extra_rows'] = array( pending_row() );
assert_allowed( 'a due subscription with a later pending row' );
security_assert( 3 === $repository->get_subscription_data_by_member_and_membership_id( MEMBER, PLAN )['ID'], 'The renewal order is placed on the due row, not the pending one' );
security_assert( 5 === $repository->get_subscription_data_by_member_and_membership_id( MEMBER, PLAN, 5 )['ID'], 'A payment confirmation reads the row its order was placed for' );

$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 130, 'expired' );
assert_allowed( 'an expired subscription with a later pending row' );

$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 70 );
assert_refused( 'a subscription that is not due, with a later pending row' );

reset_site();
$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 130, 'expired' );
$GLOBALS['extra_rows']                      = array( array( 'paid' => true ) + pending_row() );
security_assert( 5 === $repository->get_subscription_data_by_member_and_membership_id( MEMBER, PLAN )['ID'], 'A paid row left pending by a failed renewal wins over an older expired one' );

reset_site();
$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 90, 'pending' );
assert_allowed( 'a plan whose only row is pending follows the dates' );
$GLOBALS['subscriptions'][ MEMBER ][ PLAN ] = subscription( 0, 'pending' );
assert_refused( 'a plan whose only row is pending and not due' );

$stripe = (string) file_get_contents( dirname( __DIR__, 2 ) . '/modules/membership/includes/Admin/Services/Stripe/StripeService.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
security_assert( 5 === preg_match_all( "/->get_subscription_data_by_member_and_membership_id\( [^;]*\['subscription_id'\] \?\? 0 \);/", $stripe ), 'Every Stripe confirmation lookup names the order\'s row' );
