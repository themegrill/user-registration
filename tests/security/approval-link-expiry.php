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

function crypt_the_string( $value, $action ) {
	return '7_' . ( time() - 8 * 86400 ); }
function ur_get_form_id_by_userid( $id ) {
	return 1; }
function get_user_meta( $id, $key, $single ) {
	return $GLOBALS['saved_token']; }
function add_action( $hook, $callback ) {
	$GLOBALS['notices'][] = $callback[1]; }
class UR_Admin_User_Manager {
	const APPROVED = 1;
	const DENIED   = -1;
	public function __construct( $id ) {
		throw new RuntimeException( 'An expired link changed the user' ); }
}

eval( 'class Handlers { public static ' . security_function( $path, 'is_token_expired' ) . ' public static ' . security_function( $path, 'approve_user_after_verification' ) . ' public static ' . security_function( $path, 'deny_user_after_verification' ) . ' }' );

unset( $GLOBALS['lifetime'] );
$GLOBALS['caps']        = array( 'edit_users' );
$GLOBALS['saved_token'] = str_repeat( 'a', 120 );

foreach ( array(
	'ur_approval_token' => 'approve_user_after_verification',
	'ur_denial_token'   => 'deny_user_after_verification',
) as $key => $handler ) {
	$_GET               = array( $key => $GLOBALS['saved_token'] );
	$GLOBALS['notices'] = array();
	Handlers::$handler();
	security_assert( array( 'invalid_approval_token_message' ) === $GLOBALS['notices'], $handler . ' refuses an expired link and leaves the user alone' );
}
