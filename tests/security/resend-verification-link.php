<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Isolated security regression fixture.
/**
 * Isolated regression: a Resend Verification Link expires, only acts on an unverified account, and is throttled per user.
 *
 * Runs the real `check_token_before_authenticate()` and its helpers; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting.VariableComment.Missing

require __DIR__ . '/bootstrap.php';

class UR_Admin_User_Manager {
	const DENIED = -1;
	private $id;
	public function __construct( $user ) {
		$this->id = $user->ID; }
	public function get_user_status() {
		$meta = $GLOBALS['usermeta'][ $this->id ];
		return array( 'user_status' => 'denied' === ( $meta['ur_admin_approval_after_email_confirmation'] ?? '' ) ? self::DENIED : (int) ( $meta['ur_user_status'] ?? 0 ) ); }
}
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
function get_user_meta( $id, $key, $single ) {
	return $GLOBALS['usermeta'][ $id ][ $key ] ?? ''; }
function get_transient( $key ) {
	return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['transients'][ $key ] = $value;
	return true; }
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
function ur_string_to_bool( $v ) {
	return 'true' === $v; }
function add_action( $hook, $cb, $prio = 10 ) {}
function add_filter( $hook, $cb ) {
	$GLOBALS['filters'][ $hook ][] = $cb[1]; }
function esc_html__( $s, $d = null ) {
	return $s; }

eval(
	'class ResendRunner { const RESEND_LINK_LIFETIME = HOUR_IN_SECONDS; const RESEND_COOLDOWN = MINUTE_IN_SECONDS; const RESEND_COOLDOWN_KEY_PREFIX = "ur_resend_verification_"; '
	. security_function( 'includes/class-ur-email-confirmation.php', 'check_token_before_authenticate' )
	. security_function( 'includes/class-ur-email-confirmation.php', 'get_pending_user_from_resend_blob' )
	. security_function( 'includes/class-ur-email-confirmation.php', 'show_resend_notice' )
	. security_function( 'includes/class-ur-email-confirmation.php', 'send_resend_email' ) . ' public function set_email_status( $a, $b, $id ) { $GLOBALS["reset"][] = $id; } }'
);

/**
 * Open a resend link as a guest and report which notice and how many emails resulted.
 *
 * @param int $user_id User the link was issued for.
 * @param int $age     Seconds since the link was issued.
 */
function open_resend_link( $user_id, $age ) {
	$GLOBALS['filters']   = array();
	$GLOBALS['sent']      = array();
	$_GET                 = array(
		'ur_resend_id'    => $user_id . '_' . ( time() - $age ),
		'ur_resend_token' => 'true',
	);
	$_REQUEST             = array( '_wpnonce' => 'valid' );
	$_GET['ur_resend_id'] = 'enc:' . $_GET['ur_resend_id'];
	( new ResendRunner() )->check_token_before_authenticate();
	return array( $GLOBALS['filters']['login_message'][0] ?? '', count( $GLOBALS['sent'] ) );
}

$pending = function ( $id, $option = 'admin_approval_after_email_confirmation' ) {
	$GLOBALS['options_by_user'][ $id ] = $option;
	$GLOBALS['usermeta'][ $id ]        = array( 'ur_confirm_email' => '0' );
	unset( $GLOBALS['transients'][ 'ur_resend_verification_' . $id ] );
};

// A fresh link for a pending user sends one email.
$pending( 5 );
security_assert( array( 'custom_resend_email_token_message', 1 ) === open_resend_link( 5, 10 ), 'Fresh link for a pending user sends the email' );

// Replaying it straight away is throttled and sends nothing.
security_assert( array( 'custom_resend_email_token_throttled_message', 0 ) === open_resend_link( 5, 20 ), 'Replay inside the cooldown is throttled' );

// A link older than the lifetime does nothing, even for a pending user.
$pending( 6 );
security_assert( array( 'custom_resend_email_token_invalid_link_message', 0 ) === open_resend_link( 6, HOUR_IN_SECONDS + 1 ), 'Expired link is rejected' );

// A verified or approved user is not reset to pending by a fresh link.
$pending( 7 );
$GLOBALS['usermeta'][7]['ur_confirm_email'] = '1';
security_assert( array( 'custom_resend_email_token_invalid_link_message', 0 ) === open_resend_link( 7, 10 ), 'Verified user is left alone' );
security_assert( '1' === $GLOBALS['usermeta'][7]['ur_confirm_email'], 'Verified flag is untouched' );

// A denied user is not put back to pending by a fresh link.
$pending( 11 );
$GLOBALS['usermeta'][11]['ur_user_status'] = -1;
security_assert( array( 'custom_resend_email_token_invalid_link_message', 0 ) === open_resend_link( 11, 10 ), 'Denied user is left alone' );

// A user denied through the approval-after-confirmation flag is left alone too.
$pending( 12 );
$GLOBALS['usermeta'][12]['ur_admin_approval_after_email_confirmation'] = 'denied';
security_assert( array( 'custom_resend_email_token_invalid_link_message', 0 ) === open_resend_link( 12, 10 ), 'User denied by the approval flag is left alone' );

// A link stamped in the future is rejected.
$pending( 13 );
security_assert( array( 'custom_resend_email_token_invalid_link_message', 0 ) === open_resend_link( 13, -600 ), 'Future-dated link is rejected' );

// A user whose form does not use email confirmation is rejected, as are malformed blobs.
$pending( 8, 'default' );
security_assert( array( 'custom_resend_email_token_invalid_link_message', 0 ) === open_resend_link( 8, 10 ), 'Non-confirmation login option is rejected' );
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

// Only the users that were really pending had their confirmation state reset.
security_assert( array( 5, 10 ) === $GLOBALS['reset'], 'Verified, denied and expired accounts were never reset' );
