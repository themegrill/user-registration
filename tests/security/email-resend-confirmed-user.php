<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this fixture.
/**
 * A replayed email-confirmation resend link must not reset an already confirmed user.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, WordPress.Files.FileName.InvalidClassFileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

$GLOBALS['meta']         = array();
$GLOBALS['resets']       = array();
$GLOBALS['mails']        = 0;
$GLOBALS['filters']      = array();
$GLOBALS['login_option'] = 'email_confirmation';

function add_action() {}
function add_filter( $tag, $cb ) {
	$GLOBALS['filters'][] = $cb[1]; }
function apply_filters( $tag, $value ) {
	return $value; }
function ur_string_to_bool( $v ) {
	return in_array( $v, array( 'true', '1', 1, true ), true ); }
function crypt_the_string( $v ) {
	return $v; }
function get_user_by( $field, $id ) {
	return (object) array(
		'ID'         => $id,
		'user_email' => 'a@example.com',
		'user_login' => 'a',
	); }
function ur_get_form_id_by_userid() {
	return 1; }
function ur_get_user_login_option() {
	return $GLOBALS['login_option']; }
function ur_get_user_extra_fields() {
	return array(); }
function ur_get_single_post_meta() {
	return 0; }
function get_user_meta( $id, $key ) {
	return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
class UR_Admin_User_Manager {
	const APPROVED = 1;
}
class UR_Emailer {
	public static function send_mail_to_user() {
		++$GLOBALS['mails']; }
}

$file = 'includes/class-ur-email-confirmation.php';
eval( 'class ResendUnderTest { public function ur_enqueue_script() {} public function set_email_status( $d, $f, $id ) { $GLOBALS["resets"][] = $id; } ' . security_function( $file, 'check_token_before_authenticate' ) . '}' );

$replay = function ( $confirm_meta, $login_option = 'email_confirmation' ) {
	$GLOBALS['login_option'] = $login_option;
	$GLOBALS['meta']         = array( 7 => array( 'ur_confirm_email' => $confirm_meta ) );
	$GLOBALS['resets']       = array();
	$GLOBALS['mails']        = 0;
	$GLOBALS['filters']      = array();
	$_GET                    = array(
		'ur_resend_id'    => '7_1',
		'ur_resend_token' => 'true',
	);
	$_REQUEST                = array( '_wpnonce' => 'valid' );
	( new ResendUnderTest() )->check_token_before_authenticate();
};

$replay( '1' );
security_assert( array() === $GLOBALS['resets'], 'Confirmed user is not reset by a resend link' );
security_assert( 0 === $GLOBALS['mails'], 'Confirmed user gets no resend email' );
security_assert( in_array( 'custom_resend_email_already_confirmed_message', $GLOBALS['filters'], true ), 'Confirmed user sees the already-verified notice' );

$replay( '0' );
security_assert( array( 7 ) === $GLOBALS['resets'], 'Unconfirmed user can still request a resend' );
security_assert( 1 === $GLOBALS['mails'], 'Unconfirmed user receives the resend email' );
security_assert( in_array( 'custom_resend_email_token_message', $GLOBALS['filters'], true ), 'Unconfirmed user sees the sent notice' );

$replay( '' );
security_assert( array() === $GLOBALS['resets'], 'Email-confirmation mode treats missing meta as confirmed, like its login check' );

$replay( '', 'admin_approval_after_email_confirmation' );
security_assert( array( 7 ) === $GLOBALS['resets'], 'Admin-approval mode resends when meta is missing, like its login check' );

$replay( '1', 'admin_approval_after_email_confirmation' );
security_assert( array() === $GLOBALS['resets'], 'Confirmed admin-approval user is not reset' );
security_assert( in_array( 'custom_email_confirmed_admin_await_message', $GLOBALS['filters'], true ), 'Confirmed admin-approval user is told to wait for approval' );

( function () {
	$GLOBALS['login_option'] = 'admin_approval_after_email_confirmation';
	$GLOBALS['meta']         = array(
		7 => array(
			'ur_confirm_email' => '1',
			'ur_user_status'   => 1,
		),
	);
	$GLOBALS['resets']       = array();
	$GLOBALS['filters']      = array();
	$_GET                    = array(
		'ur_resend_id'    => '7_1',
		'ur_resend_token' => 'true',
	);
	( new ResendUnderTest() )->check_token_before_authenticate();
} )();
security_assert( array() === $GLOBALS['resets'], 'Approved user is not reset' );
security_assert( in_array( 'custom_resend_email_already_confirmed_message', $GLOBALS['filters'], true ), 'Approved user is told to log in' );
