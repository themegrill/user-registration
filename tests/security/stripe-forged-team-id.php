<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this file.
/**
 * Regression: a client-supplied `team_id` must not decide the billing terms of a Stripe order. The team comes
 * from the order's own `urm_team_id` meta, and a request naming another team is rejected. A renewal may only
 * name a team the member leads for that membership.
 *
 * Runs the real helper functions; no live site, database or Stripe account is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged, WordPress.Security.NonceVerification.Missing

namespace WPEverest\URMembership\Admin\Repositories {
	class OrdersRepository {
		public function get_order_meta_by_order_id_and_meta_key( $order_id, $meta_key ) {
			$value = $GLOBALS['order_meta'][ $order_id ][ $meta_key ] ?? null;
			return null === $value ? array() : array( 'meta_value' => $value );
		}
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	function ur_check_module_activation( $module ) {
		return in_array( $module, $GLOBALS['active_modules'], true );
	}
	function get_post_type( $id ) {
		return $GLOBALS['posts'][ $id ]['type'] ?? false;
	}
	function get_post_status( $id ) {
		return $GLOBALS['posts'][ $id ]['status'] ?? 'publish';
	}
	function get_post_meta( $id, $key, $single = false ) {
		return $GLOBALS['posts'][ $id ]['meta'][ $key ] ?? '';
	}

	eval( security_function( 'modules/functions-ur-modules.php', 'urm_get_order_team_id' ) );
	eval(
		'class TeamRunner {
			' . 'public static ' . security_function( 'modules/membership/includes/AJAX.php', 'get_verified_team_id' ) . '
			' . 'public static ' . security_function( 'modules/membership/includes/AJAX.php', 'get_renewable_team_id' ) . '
		}'
	);

	const ORDER_ID   = 7;
	const OWN_TEAM   = 50;
	const OTHER_TEAM = 51;
	const MEMBER_ID  = 3;
	const MEMBERSHIP = 15;

	$GLOBALS['active_modules'] = array( 'team' );
	$GLOBALS['posts']          = array(
		OWN_TEAM   => array(
			'type'   => 'ur_membership_team',
			'status' => 'publish',
			'meta'   => array(
				'urm_team_leader_id' => MEMBER_ID,
				'urm_membership_id'  => MEMBERSHIP,
			),
		),
		OTHER_TEAM => array(
			'type' => 'ur_membership_team',
			'meta' => array(
				'urm_team_leader_id' => 99,
				'urm_membership_id'  => MEMBERSHIP,
			),
		),
	);

	function verified( $order, $requested ) {
		$_POST = null === $requested ? array() : array( 'team_id' => (string) $requested );
		return security_response(
			function () use ( $order ) {
				wp_send_json_success( TeamRunner::get_verified_team_id( $order ) );
			}
		);
	}
	function renewable( $requested ) {
		$_POST = array( 'team_id' => (string) $requested );
		return security_response(
			function () {
				wp_send_json_success( TeamRunner::get_renewable_team_id( MEMBER_ID, MEMBERSHIP ) );
			}
		);
	}

	$order = array( 'ID' => ORDER_ID );

	// Order without a team: a forged team_id is rejected, an absent one yields 0.
	$GLOBALS['order_meta'] = array();
	security_assert( false === verified( $order, OTHER_TEAM )->success, 'forged team_id on a non-team order must be rejected' );
	security_assert( 0 === verified( $order, null )->data, 'no team_id on a non-team order must yield 0' );

	// Order with its own team: that team is used, another one is rejected.
	$GLOBALS['order_meta'] = array( ORDER_ID => array( 'urm_team_id' => OWN_TEAM ) );
	security_assert( OWN_TEAM === verified( $order, OWN_TEAM )->data, 'matching team_id must resolve to the order team' );
	security_assert( OWN_TEAM === verified( $order, null )->data, 'the order team applies when the request omits team_id' );
	security_assert( false === verified( $order, OTHER_TEAM )->success, 'a different team_id than the order team must be rejected' );

	// Team module off: the stored meta is ignored, so any team_id is rejected.
	$GLOBALS['active_modules'] = array();
	security_assert( false === verified( $order, OWN_TEAM )->success, 'team_id must be rejected while the Team module is off' );
	$GLOBALS['active_modules'] = array( 'team' );

	// Renewal: only a team the member leads for this membership is accepted.
	security_assert( OWN_TEAM === renewable( OWN_TEAM )->data, 'the leader may renew their own team' );
	security_assert( false === renewable( OTHER_TEAM )->success, 'a team led by someone else must be rejected on renewal' );
	security_assert( false === renewable( 4242 )->success, 'a non-team post ID must be rejected on renewal' );
	$GLOBALS['posts'][ OWN_TEAM ]['status'] = 'trash';
	security_assert( false === renewable( OWN_TEAM )->success, 'a trashed team must be rejected on renewal' );
	$GLOBALS['posts'][ OWN_TEAM ]['status'] = 'publish';
	$GLOBALS['active_modules']              = array();
	security_assert( false === renewable( OWN_TEAM )->success, 'renewal team_id must be rejected while the Team module is off' );
}
