<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression for CAPTCHA that is switched on without usable keys; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

function apply_filters( $hook, $value ) {
	return $GLOBALS['filters'][ $hook ] ?? $value; }
function delete_option( $key ) {
	unset( $GLOBALS['options'][ $key ] ); }
function get_posts() {
	return $GLOBALS['forms']; }
function get_post_meta( $id, $key ) {
	return isset( $GLOBALS['meta'][ $id ][ $key ] ) ? array( $GLOBALS['meta'][ $id ][ $key ] ) : array(); }
function esc_html__( $text ) {
	return esc_html( $text ); }
function esc_url( $url ) {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ); }
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path; }
function wp_kses_post( $value ) {
	return $value; }

$core = 'includes/functions-ur-core.php';
foreach ( array( 'ur_string_to_bool', 'ur_option_checked', 'ur_get_single_post_meta', 'ur_captcha_type_has_keys', 'ur_get_effective_captcha_type' ) as $function ) {
	eval( security_function( $core, $function ) );
}
$notices = 'includes/admin/notifications/class-ur-admin-notices.php';
eval(
	'class SecurityCaptchaNotice { public static ' . security_function( $notices, 'captcha_not_working_notice' )
	. ' public static ' . security_function( $notices, 'get_places_without_captcha_keys' ) . ' }'
);
eval( 'class SecurityCaptchaReset { public static ' . security_function( 'includes/class-ur-ajax.php', 'reset_captcha_keys' ) . ' }' );

const VERSION_OPTION = 'user_registration_captcha_setting_recaptcha_version';
const V2_KEYS        = array(
	'user_registration_captcha_setting_recaptcha_site_key' => 'site',
	'user_registration_captcha_setting_recaptcha_site_secret' => 'secret',
);
const V3_KEYS        = array(
	'user_registration_captcha_setting_recaptcha_site_key_v3'    => 'site',
	'user_registration_captcha_setting_recaptcha_site_secret_v3' => 'secret',
);

$enable            = 'user_registration_form_setting_enable_recaptcha_support';
$chosen            = 'user_registration_form_setting_configured_captcha_type';
$GLOBALS['forms']  = array(
	(object) array(
		'ID'         => 1,
		'post_title' => '<script>Signup</script>',
	),
	(object) array(
		'ID'         => 2,
		'post_title' => 'No captcha',
	),
);
$GLOBALS['meta']   = array(
	1 => array(
		$enable => '1',
		$chosen => 'v3',
	),
	2 => array( $enable => '' ),
);
$places_for        = function ( $options ) {
	$GLOBALS['options'] = $options;
	return SecurityCaptchaNotice::get_places_without_captcha_keys();
};
$login_on          = array( 'user_registration_login_options_enable_recaptcha' => '1' );
$lost_password_on  = 'user_registration_lost_password_options_enable_recaptcha';
$switched_on_title = array( '<script>Signup</script>' );

security_assert( $places_for( array() ) === $switched_on_title, 'Only the form with captcha on and no keys is listed' );
security_assert( $places_for( array( 'user_registration_captcha_setting_recaptcha_site_key_v3' => 'site' ) + array( VERSION_OPTION => 'v3' ) ) === $switched_on_title, 'One key of a pair is not enough' );
security_assert( array() === $places_for( V3_KEYS + array( VERSION_OPTION => 'v3' ) ), 'No warning once the keys exist' );
security_assert( array() === $places_for( V2_KEYS + array( VERSION_OPTION => 'v2' ) ), 'No warning when the site-wide type covers the form' );
security_assert(
	$places_for( V2_KEYS + array( 'user_registration_captcha_setting_invisible_recaptcha_v2' => '1' ) ) === $switched_on_title,
	'Invisible reCAPTCHA needs its own keys'
);
security_assert( array( 'Login form', '<script>Signup</script>' ) === $places_for( $login_on ), 'Login is listed when its captcha is on without keys' );
$GLOBALS['filters'] = array( $lost_password_on => true );
security_assert( in_array( 'Lost password form', $places_for( array() ), true ), 'Lost password is listed when its captcha is on without keys' );
$GLOBALS['filters'] = array();

$GLOBALS['options'] = V2_KEYS + array( VERSION_OPTION => 'v2' );
security_assert( 'v2' === ur_get_effective_captcha_type( 'v3' ), 'A chosen type without keys resolves to the site-wide type' );
security_assert( 'v2' === ur_get_effective_captcha_type( null ), 'An unset type resolves to the site-wide type' );
$GLOBALS['options'] = V3_KEYS + array( VERSION_OPTION => 'v2' );
security_assert( 'v3' === ur_get_effective_captcha_type( 'v3' ), 'A chosen type with keys is kept' );

$GLOBALS['options'] = array();
$GLOBALS['caps']    = array();
ob_start();
SecurityCaptchaNotice::captcha_not_working_notice();
security_assert( '' === ob_get_clean(), 'The warning needs manage_options' );
$GLOBALS['caps'] = array( 'manage_options' );
ob_start();
SecurityCaptchaNotice::captcha_not_working_notice();
$html = ob_get_clean();
security_assert( false !== strpos( $html, '&lt;script&gt;Signup' ) && false === strpos( $html, '<script>' ), 'Form titles are escaped in the warning' );

$reset = function ( $type, $options ) {
	$GLOBALS['options'] = $options;
	$GLOBALS['writes']  = array();
	$_POST              = array(
		'security'   => 'valid',
		'setting_id' => $type,
	);
	security_assert( security_response( array( 'SecurityCaptchaReset', 'reset_captcha_keys' ) )->success, 'Reset succeeds' );
	return $GLOBALS['writes'][ VERSION_OPTION ] ?? null;
};
$both  = V2_KEYS + V3_KEYS + array(
	'user_registration_captcha_setting_recaptcha_enable_v2' => true,
	'user_registration_captcha_setting_recaptcha_enable_v3' => true,
	VERSION_OPTION => 'v3',
);
security_assert( 'v2' === $reset( 'v3', $both ), 'Resetting the site-wide type moves to a provider that still has keys' );
security_assert( null === $reset( 'v2', $both ), 'Resetting another type leaves the site-wide choice alone' );
security_assert( null === $reset( 'v3', V3_KEYS + array( VERSION_OPTION => 'v3' ) ), 'Nothing to move to when no provider has keys' );

function add_action( $hook, $callback ) {
	$GLOBALS['actions'][ $hook ] = $callback; }
function add_filter( $hook, $callback ) {
	$GLOBALS['param_filters'][] = $callback; }
function wp_create_nonce() {
	return 'nonce'; }

// The front-end script must be told the same provider the server renders and checks.
$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $core );
preg_match( "/add_action\(\s*'user_registration_form_shortcode_scripts'.*?^\);/ms", $source, $shortcode_hook );
eval( $shortcode_hook[0] );
eval( 'class SecurityCaptchaScripts { public static ' . security_function( 'includes/class-ur-frontend-scripts.php', 'get_script_data' ) . ' }' );

$params_for         = function ( $form_id ) {
	$GLOBALS['param_filters'] = array();
	$GLOBALS['actions']['user_registration_form_shortcode_scripts']( array( 'id' => $form_id ) );
	$data = array();
	foreach ( $GLOBALS['param_filters'] as $filter ) {
		$data = $filter( $data );
	}
	return $data;
};
$GLOBALS['options'] = V2_KEYS + array( VERSION_OPTION => 'v2' );
$GLOBALS['meta']    = array(
	1 => array(
		$enable => '1',
		$chosen => 'hCaptcha',
	),
	2 => array(),
);
security_assert( array( 'recaptcha_type' => 'v2' ) === $params_for( 1 ), 'Registration script gets the provider that is rendered' );
security_assert( array() === $params_for( 2 ), 'A form without captcha does not override the type of another form on the page' );
$GLOBALS['options']['user_registration_login_options_configured_captcha_type'] = 'hCaptcha';
security_assert( 'v2' === SecurityCaptchaScripts::get_script_data( 'ur-login' )['recaptcha_type'], 'Login script gets the provider that is rendered' );
