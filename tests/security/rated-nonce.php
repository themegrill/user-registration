<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test fixture.
/**
 * Marking the plugin as rated needs a nonce.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Security.NonceVerification.Missing, WordPress.Security.EscapeOutput.OutputNotEscaped

require __DIR__ . '/bootstrap.php';
function wp_die( $message = '' ) {
	throw new SecurityResponse( true, $message ); }
eval( 'class SecurityRated { public static ' . security_function( 'includes/class-ur-ajax.php', 'rated' ) . '}' );

$GLOBALS['caps'] = array( 'manage_user_registration' );
foreach ( array( '', 'invalid', 'valid' ) as $nonce ) {
	$_POST             = array( 'security' => $nonce );
	$GLOBALS['writes'] = array();
	security_response( array( 'SecurityRated', 'rated' ) );
	security_assert( ( 'valid' === $nonce ) === isset( $GLOBALS['writes']['user_registration_admin_footer_text_rated'] ), 'Option is written only with a valid nonce' );
}
