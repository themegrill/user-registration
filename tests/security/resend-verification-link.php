<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Isolated security regression fixture.
/**
 * Isolated regression: a Resend Verification Link expires, only acts on an unverified account, and is throttled per user.
 *
 * Runs the real `check_token_before_authenticate()`, its helpers and the real approval status methods; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting.VariableComment.Missing, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

class UR_Emailer {
	public static function send_mail_to_user( $email, $login, $id ) {
		$GLOBALS['sent'][] = $id; }
}

define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['usermeta']        = array();
$GLOBALS['transients']      = array();
$GLOBALS['sent']            = array();
$GLOBALS['filters']         = array();
$GLOBALS['options_by_user'] = array();

function crypt_the_string( $value, $mode ) {
	return 'e' === $mode ? 'enc:' . $value : ( 0 === strpos( $value, 'enc:' ) ? substr( $value, 4 ) : false ); }
function get_user_by( $field, $id ) {
	return isset( $GLOBALS['options_by_user'][ $id ] ) ? (object) array(
		'ID'         => $id,
		'user_email' => 'u@example.test',
		'user_login' => 'u',
	) : false; }
function ur_get_user_login_option( $id ) {
	return $GLOBALS['options_by_user'][ $id ] ?? 'default'; }
function get_user_meta( $id, $key, $single = false ) {
	return $GLOBALS['usermeta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) {
	$GLOBALS['usermeta'][ $id ][ $key ] = (string) $value;
	return true; }
function do_action( $hook ) {}
function is_user_logged_in() {
	return ! empty( $GLOBALS['logged_in'] ); }
function get_transient( $key ) {
	return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['transients'][ $key ] = $value;
	$GLOBALS['ttl'][ $key ]        = $ttl;
	return true; }
function ur_can_send_email_confirmation() {
	return $GLOBALS['can_send'] ?? true; }
function ur_resend_verification_email( $id ) {
	throw new RuntimeException( 'The handler must not build a second UR_Email_Confirmation instance' ); }
function ur_get_form_id_by_userid( $id ) {
	return 1; }
function ur_get_user_extra_fields( $id ) {
	return array(); }
function ur_get_single_post_meta( $form_id, $key ) {
	return ''; }
function apply_filters( $hook, $value ) {
	return $value; }
function add_action( $hook, $cb, $prio = 10 ) {}
function add_filter( $hook, $cb ) {
	$GLOBALS['filters'][ $hook ][] = $cb[1]; }
function esc_html__( $s, $d = null ) {
	return $s; }

$manager = 'includes/admin/class-ur-admin-user-manager.php';
eval( security_function( 'includes/functions-ur-core.php', 'ur_string_to_bool' ) );
eval(
	'class UR_Admin_User_Manager { const APPROVED = 1; const PENDING = 0; const DENIED = -1; private $user; private $user_status = null; public function __construct( $user ) { $this->user = $user; } '
	. security_function( $manager, 'save_status' )
	. security_function( $manager, 'get_user_status' ) . '}'
);
// The real constants, so a changed lifetime or cooldown fails here.
preg_match_all( '/^\tconst RESEND_\w+ = [^;]+;/m', file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-email-confirmation.php' ), $constants );
eval(
	'class ResendRunner { ' . implode( ' ', $constants[0] )
	. security_function( 'includes/class-ur-email-confirmation.php', 'check_token_before_authenticate' )
	. security_function( 'includes/class-ur-email-confirmation.php', 'resolve_resend_link' )
	. security_function( 'includes/class-ur-email-confirmation.php', 'show_resend_notice' )
	. security_function( 'includes/class-ur-email-confirmation.php', 'send_resend_email' ) . ' public function set_email_status( $a, $b, $id ) { $GLOBALS["reset"][] = $id; } }'
);

/**
 * Open a resend link as a guest and report which notice and how many emails resulted.
 *
 * @param int    $user_id User the link was issued for.
 * @param int    $age     Seconds since the link was issued.
 * @param string $method  Request method.
 * @param array  $query   Extra query arguments.
 * @param string $nonce   Nonce on the link.
 */
function open_resend_link( $user_id, $age, $method = 'GET', $query = array(), $nonce = 'valid' ) {
	$GLOBALS['filters']   = array();
	$GLOBALS['sent']      = array();
	$_GET                 = array(
		'ur_resend_id'    => $user_id . '_' . ( time() - $age ),
		'ur_resend_token' => 'true',
	);
	$_REQUEST             = array( '_wpnonce' => $nonce );
	$_GET['ur_resend_id'] = 'enc:' . $_GET['ur_resend_id'];
	$_GET                += $query;

	$_SERVER['REQUEST_METHOD'] = $method;
	( new ResendRunner() )->check_token_before_authenticate();
	return array( $GLOBALS['filters']['login_message'][0] ?? '', count( $GLOBALS['sent'] ) );
}

/** The meta a new, still unconfirmed account holds for each login option. */
$pending = function ( $id, $option = 'admin_approval_after_email_confirmation' ) {
	$GLOBALS['options_by_user'][ $id ] = $option;
	$GLOBALS['usermeta'][ $id ]        = array( 'ur_confirm_email' => '0' );
	if ( 'admin_approval_after_email_confirmation' === $option ) {
		$GLOBALS['usermeta'][ $id ] += array(
			'ur_admin_approval_after_email_confirmation' => 'false',
			'ur_user_status'                             => '0',
		);
	}
	unset( $GLOBALS['transients'][ 'ur_resend_verification_' . $id ] );
};

$invalid  = array( 'custom_resend_email_token_invalid_link_message', 0 );
$verified = array( 'custom_resend_email_already_confirmed_message', 0 );

// A fresh link for a pending user sends one email.
$pending( 5 );
security_assert( array( 'custom_resend_email_token_message', 1 ) === open_resend_link( 5, 10 ), 'Fresh link for a pending user sends the email' );
security_assert( MINUTE_IN_SECONDS === $GLOBALS['ttl']['ur_resend_verification_5'], 'The cooldown lasts a minute' );

// Replaying it straight away is throttled and sends nothing.
security_assert( array( 'custom_resend_email_token_throttled_message', 0 ) === open_resend_link( 5, 20 ), 'Replay inside the cooldown is throttled' );

// While the email cannot be sent, a fresh link sends nothing and does not claim it did.
$pending( 15 );
$GLOBALS['can_send'] = false;
security_assert( array( 'custom_resend_email_unavailable_message', 0 ) === open_resend_link( 15, 10 ), 'No email and no success notice while it cannot be sent' );
$GLOBALS['can_send'] = true;

// A link older than the lifetime does nothing, even for a pending user.
$pending( 6 );
security_assert( open_resend_link( 6, HOUR_IN_SECONDS + 1 ) === $invalid, 'Expired link is rejected' );

// A verified user is told to log in, however old the link is.
$pending( 7, 'email_confirmation' );
$GLOBALS['usermeta'][7]['ur_confirm_email'] = '1';
security_assert( open_resend_link( 7, 10 ) === $verified, 'Verified user is left alone' );
security_assert( open_resend_link( 7, HOUR_IN_SECONDS + 1 ) === $verified, 'Verified user with an old link is told to log in' );

// Approving from the Users screen leaves ur_confirm_email at 0; the account must still count as approved.
$pending( 14 );
( new UR_Admin_User_Manager( (object) array( 'ID' => 14 ) ) )->save_status( UR_Admin_User_Manager::APPROVED );
security_assert( '0' === $GLOBALS['usermeta'][14]['ur_confirm_email'], 'Users screen approval does not touch the confirmed flag' );
security_assert( open_resend_link( 14, 10 ) === $verified, 'Approved user is left alone' );

// A confirmed user still waiting for approval is told to wait, not to log in.
$pending( 15 );
$GLOBALS['usermeta'][15]['ur_confirm_email'] = '1';
security_assert( array( 'custom_email_confirmed_admin_await_message', 0 ) === open_resend_link( 15, 10 ), 'Confirmed user awaiting approval is told to wait' );

// A denied user is not put back to pending by a fresh link.
$pending( 11, 'email_confirmation' );
$GLOBALS['usermeta'][11]['ur_user_status'] = '-1';
security_assert( open_resend_link( 11, 10 ) === $invalid, 'Denied user is left alone' );

$pending( 12 );
( new UR_Admin_User_Manager( (object) array( 'ID' => 12 ) ) )->save_status( UR_Admin_User_Manager::DENIED );
security_assert( open_resend_link( 12, 10 ) === $invalid, 'User denied from the Users screen is left alone' );

// A link stamped in the future is rejected.
$pending( 13 );
security_assert( open_resend_link( 13, -600 ) === $invalid, 'Future-dated link is rejected' );

// A user whose form does not use email confirmation is rejected, as are malformed blobs.
$pending( 8, 'default' );
security_assert( open_resend_link( 8, 10 ) === $invalid, 'Non-confirmation login option is rejected' );
$pending( 9 );
$_GET               = array(
	'ur_resend_id'    => 'enc:9',
	'ur_resend_token' => 'true',
);
$GLOBALS['filters'] = array();
( new ResendRunner() )->check_token_before_authenticate();
security_assert( 'custom_resend_email_token_invalid_link_message' === $GLOBALS['filters']['login_message'][0], 'Blob without a timestamp is rejected' );

// Email-confirmation-only accounts are covered the same way.
$pending( 10, 'email_confirmation' );
security_assert( array( 'custom_resend_email_token_message', 1 ) === open_resend_link( 10, 10 ), 'Plain email confirmation still resends' );

// The login form on the page the link opens posts back to the same address, and a failed login redirects there again.
$pending( 16 );
$silent = array( '', 0 );
security_assert( open_resend_link( 16, 10, 'POST' ) === $silent, 'Submitting the login form on the link page sends nothing' );
security_assert( open_resend_link( 16, 10, 'GET', array( 'urm_error' => 'ur_login_error_x' ) ) === $silent, 'The redirect back after a failed login sends nothing' );

// A successful login also returns to the link, and the guest nonce no longer matches the signed-in visitor.
$GLOBALS['logged_in'] = true;
security_assert( open_resend_link( 16, 10 ) === $silent, 'A signed-in visitor is left on the page' );
$GLOBALS['logged_in'] = false;

// WordPress nonces run out after a day, long after the link does.
security_assert( open_resend_link( 16, 10, 'GET', array(), 'stale' ) === $invalid, 'A link with an expired nonce gets the expired-link notice' );

// Only the users that were really pending had their confirmation state reset.
security_assert( array( 5, 10 ) === $GLOBALS['reset'], 'Verified, approved, denied and expired accounts were never reset' );
