<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Role-based login redirection pairs survive the Login Form save and are sanitized.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-ajax.php' );
security_assert( false !== strpos( $source, 'self::sanitize_role_redirection_pairs( $item[\'value\'] )' ), 'Login settings save routes role redirection arrays through the sanitizer' );
security_assert( 2 === preg_match_all( "/'user_registration_login_options_after_(login|logout)_role_based_redirection',/", $source ), 'Both login and logout role mappings are allowed array options' );

eval( 'class UR_AJAX_Under_Test {' . security_function( 'includes/class-ur-ajax.php', 'sanitize_role_redirection_pairs' ) . '}' );

$clean = ( new UR_AJAX_Under_Test() )->sanitize_role_redirection_pairs(
	array(
		array(
			'name'  => 'user_registration_after_login_role_based_redirection-subscriber',
			'value' => '2',
		),
		array(
			'name'  => '<b>user_registration_after_login_role_based_redirection-editor</b>',
			'value' => '7abc',
		),
		array(
			'name'  => 'x',
			'value' => array( 'nested' ),
		),
		'not-a-pair',
		array( 'name' => 'missing-value' ),
	)
);
security_assert( 2 === count( $clean ), 'Malformed pairs are dropped' );
security_assert( 'user_registration_after_login_role_based_redirection-subscriber' === $clean[0]['name'] && 2 === $clean[0]['value'], 'Valid pair keeps its name and an integer page ID' );
security_assert( 'user_registration_after_login_role_based_redirection-editor' === $clean[1]['name'] && 7 === $clean[1]['value'], 'Names are stripped of markup and page IDs are cast to integers' );
