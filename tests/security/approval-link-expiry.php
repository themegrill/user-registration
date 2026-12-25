<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression for how long approval and denial links work.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter, Squiz.PHP.Eval.Discouraged, WordPress.PHP.YodaConditions.NotYoda

require __DIR__ . '/bootstrap.php';

define( 'WEEK_IN_SECONDS', 604800 );

function apply_filters( $hook, $value ) {
	return $GLOBALS['lifetime'] ?? $value; }

$path = 'includes/class-ur-email-approval.php';
eval( 'class Approval { public static ' . security_function( $path, 'is_token_expired' ) . ' }' );

security_assert( ! Approval::is_token_expired( array( '1', (string) time() ) ), 'A new link works' );
security_assert( Approval::is_token_expired( array( '1', (string) ( time() - 8 * 86400 ) ) ), 'A link older than a week is refused' );
security_assert( Approval::is_token_expired( array( '1' ) ), 'A token with no issue time is refused' );

$GLOBALS['lifetime'] = 0;
security_assert( ! Approval::is_token_expired( array( '1', '1' ) ), 'A site can turn expiry off' );

foreach ( array( 'approve_user_after_verification', 'deny_user_after_verification' ) as $handler ) {
	security_assert( false !== strpos( security_function( $path, $handler ), 'is_token_expired' ), $handler . ' checks the age' );
}
