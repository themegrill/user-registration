<?php
/**
 * Isolated security regression fixtures; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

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
