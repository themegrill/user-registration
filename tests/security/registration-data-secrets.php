<?php
/**
 * Isolated security regression fixtures; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged

require __DIR__ . '/bootstrap.php';
eval( security_function( 'includes/Functions/CoreFunctions.php', 'ur_membership_strip_registration_secrets' ) );

$data  = array(
	'username'         => 'member',
	'email'            => 'member@example.com',
	'membership'       => 12,
	'order_id'         => 34,
	'password'         => 'hunter2-plain',
	'ur_authorize_net' => array( 'card_number' => '4111111111111111' ),
);
$clean = ur_membership_strip_registration_secrets( $data );
security_assert( ! array_key_exists( 'password', $clean ), 'Stored registration payload has no password' );
security_assert( ! array_key_exists( 'ur_authorize_net', $clean ), 'Stored registration payload has no card fields' );
security_assert( array( 'username', 'email', 'membership', 'order_id' ) === array_keys( $clean ), 'Deferred email fields survive' );

$source = file_get_contents( dirname( __DIR__, 2 ) . '/modules/membership/includes/Admin.php' );
security_assert( false !== strpos( $source, "'ur_membership_registration_data', ur_membership_strip_registration_secrets( \$data )" ), 'Registration stores the stripped payload' );

$GLOBALS['meta'] = array(
	1 => array(
		'password' => 'plain',
		'username' => 'a',
	),
	2 => array( 'username' => 'b' ),
	3 => 'not-an-array',
);
$GLOBALS['writes'] = array();
function get_users() {
	return array_keys( $GLOBALS['meta'] ); }
function get_user_meta( $id ) {
	return $GLOBALS['meta'][ $id ]; }
function update_user_meta( $id, $key, $value ) {
	$GLOBALS['meta'][ $id ] = $value;
	$GLOBALS['writes'][]    = $id; }
eval( security_function( 'includes/functions-ur-update.php', 'ur_update_535_clear_registration_data_secrets' ) );
ur_update_535_clear_registration_data_secrets();
ur_update_535_clear_registration_data_secrets();
security_assert( array( 'username' => 'a' ) === $GLOBALS['meta'][1], 'Update callback strips the stored password' );
security_assert( array( 1 ) === $GLOBALS['writes'], 'Only the dirty row is written, and a rerun writes nothing' );
security_assert( 'not-an-array' === $GLOBALS['meta'][3], 'Non-array meta is left alone' );
