<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Isolated security regression fixture.
/**
 * Isolated regression: nothing claims or sends a confirmation email while the email settings stop it.
 *
 * Runs the real login checks, resend function and message helpers; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals, WordPress.Security, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.WP.AlternativeFunctions, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting.VariableComment.Missing

require __DIR__ . '/bootstrap.php';

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code, $message ) {
		$this->code    = $code;
		$this->message = $message; }
}
class WP_User {
	public $ID         = 5;
	public $user_email = 'u@example.test';
	public $user_login = 'u';
}
class UR_Admin_User_Manager {
	const APPROVED = 1;
	const PENDING  = 0;
	const DENIED   = -1;
	public function __construct( $user ) {}
	public function get_user_status() {
		return array(
			'login_option' => $GLOBALS['login_option'],
			'user_status'  => '0',
		); }
}
class UR_Emailer {
	public static function send_mail_to_user() {
		++$GLOBALS['sent']; }
}
class UR_Email_Confirmation {
	public function set_email_status() {
		++$GLOBALS['reset']; }
}

$_SERVER += array(
	'SERVER_NAME'  => 'example.test',
	'HTTP_REFERER' => '/login/?x=1',
);

$_SERVER['REQUEST_URI'] = '/login/?x=1';

function apply_filters( $hook, $value ) {
	return $GLOBALS['filtered'][ $hook ] ?? $value; }
function do_action( $hook = '' ) {
	$GLOBALS['actions'][] = $hook; }
function esc_html__( $s, $d = null ) {
	return $s; }
function esc_url( $s ) {
	return $s; }
function get_user_meta( $id, $key ) {
	return $GLOBALS['meta'][ $key ] ?? ''; }
function get_user_by() {
	return new WP_User(); }
function ur_get_user_login_option() {
	return $GLOBALS['login_option']; }
function ur_get_form_id_by_userid() {
	return 1; }
function ur_check_module_activation() {
	return false; }
function ur_get_user_extra_fields() {
	return array(); }
function ur_get_single_post_meta() {
	return ''; }
function crypt_the_string( $value ) {
	return 'enc'; }
function wp_nonce_url( $url ) {
	return $url; }
function wp_strip_all_tags( $s ) {
	return strip_tags( $s ); }
function wp_specialchars_decode( $s, $flags ) {
	return htmlspecialchars_decode( $s, $flags ); }
function is_user_logged_in() {
	return ! empty( $GLOBALS['logged_in'] ); }

eval( security_function( 'includes/functions-ur-core.php', 'ur_string_to_bool' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_option_checked' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_resend_verification_email' ) );
// Loaded when present, so that on an older build the behaviour below fails instead of the loader.
foreach ( array( 'ur_can_send_email_confirmation', 'ur_get_email_confirmation_pending_message', 'ur_get_email_confirmation_waiting_error', 'ur_user_needs_email_confirmation', 'ur_get_membership_signup_message' ) as $helper ) {
	if ( false !== strpos( file_get_contents( dirname( __DIR__, 2 ) . '/includes/functions-ur-account.php' ), "function $helper(" ) ) {
		eval( security_function( 'includes/functions-ur-account.php', $helper ) );
	}
}
eval( 'class LoginRunner { ' . security_function( 'includes/class-ur-user-approval.php', 'check_status_on_login' ) . security_function( 'includes/class-ur-email-confirmation.php', 'check_email_status' ) . '}' );

/** Run the three login checks that stop an unconfirmed user. */
function login_errors() {
	$errors = array();
	foreach ( array( 'email_confirmation', 'admin_approval_after_email_confirmation' ) as $option ) {
		$GLOBALS['login_option'] = $option;
		$errors[ $option ]       = ( new LoginRunner() )->check_status_on_login( new WP_User(), '' );
	}
	$GLOBALS['login_option'] = 'email_confirmation';
	$errors['email_status']  = ( new LoginRunner() )->check_email_status( new WP_User(), '' );
	return $errors;
}

$waiting = 'Your account is waiting for the site administrator to verify it.';
$off     = array(
	'email confirmation off' => array( 'user_registration_enable_email_confirmation' => 'no' ),
	'all emails off'         => array( 'user_registration_email_setting_disable_email' => 'yes' ),
);

$GLOBALS['meta']     = array( 'ur_confirm_email' => '0' );
$GLOBALS['filtered'] = array();

foreach ( $off as $case => $options ) {
	$GLOBALS['options'] = $options;

	foreach ( login_errors() as $path => $error ) {
		security_assert( 'user_email_not_verified' === $error->code, "$case/$path: login stays blocked" );
		security_assert( false !== strpos( $error->message, $waiting ), "$case/$path: shows the waiting message" );
		security_assert( false === strpos( $error->message, 'resend-email' ), "$case/$path: offers no Resend link" );
	}

	$GLOBALS['sent']  = 0;
	$GLOBALS['reset'] = 0;
	security_assert( false === ur_resend_verification_email( 5 ), "$case: resend reports that nothing was sent" );
	security_assert( 0 === $GLOBALS['sent'] && 0 === $GLOBALS['reset'], "$case: resend neither sends nor resets the account" );
	security_assert( ! ur_can_send_email_confirmation(), "$case: the shared check says no" );
}

// Both switches on: the Resend link and the custom success message are back.
$GLOBALS['options'] = array( 'user_registration_successful_form_submission_message_email_confirmation' => '<b>Check</b> your inbox &amp; spam.' );
foreach ( login_errors() as $path => $error ) {
	security_assert( false !== strpos( $error->message, 'resend-email' ), "$path: offers the Resend link when the email can be sent" );
}
$GLOBALS['sent']  = 0;
$GLOBALS['reset'] = 0;
security_assert( true === ur_resend_verification_email( 5 ) && 1 === $GLOBALS['sent'], 'Resend sends when the email can be sent' );
security_assert( '<b>Check</b> your inbox &amp; spam.' === ur_get_email_confirmation_pending_message(), 'The custom success message is used' );

// Membership toast: plain text, and only for a member who still has to confirm.
$GLOBALS['login_option'] = 'email_confirmation';
security_assert( 'Check your inbox & spam.' === ur_get_membership_signup_message( 5, 'Created.' ), 'Unconfirmed member gets the pending message as text' );
$GLOBALS['meta'] = array( 'ur_confirm_email' => '1' );
security_assert( 'Created.' === ur_get_membership_signup_message( 5, 'Created.' ), 'Confirmed member keeps the usual message' );
$GLOBALS['meta']         = array( 'ur_confirm_email' => '0' );
$GLOBALS['login_option'] = 'default';
security_assert( 'Created.' === ur_get_membership_signup_message( 5, 'Created.' ), 'Other login options keep the usual message' );

// A site that sends its own email answers yes through the filter.
$GLOBALS['options']  = $off['all emails off'];
$GLOBALS['filtered'] = array( 'user_registration_can_send_email_confirmation' => true );
security_assert( ur_can_send_email_confirmation(), 'The filter can answer yes' );
$GLOBALS['actions'] = array();
ur_resend_verification_email( 5 );
security_assert( in_array( 'user_registration_resend_email_confirmation', $GLOBALS['actions'], true ), 'Resend tells the site to send its own email' );

// Thank You page line: needs the cookie and a logged-out visitor.
$GLOBALS['filtered'] = array();
eval(
	'class ThankYouRunner { const PENDING_COOKIE = "urm_email_pending"; public static '
	. security_function( 'includes/class-ur-email-confirmation.php', 'get_thank_you_pending_message' ) . '}'
);
$_GET = array( 'username' => 'u' );
security_assert( '' === ThankYouRunner::get_thank_you_pending_message(), 'No cookie, no line, whatever the URL says' );
$_COOKIE['urm_email_pending'] = '1';
security_assert( ThankYouRunner::get_thank_you_pending_message() === $waiting, 'Cookie adds the pending line' );
$GLOBALS['logged_in'] = true;
security_assert( '' === ThankYouRunner::get_thank_you_pending_message(), 'Logged-in visitors do not see it' );
