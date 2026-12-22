<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test double class shares this fixture.
/**
 * Regression for themegrill/user-registration-pro#2366: addon install and activation honor the caller's plugin capabilities.
 *
 * @package UserRegistration/Tests
 */

// Test doubles bypass production-only conventions.
// phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.PHP.Eval.Discouraged, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

require __DIR__ . '/bootstrap.php';

define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/urm-2366-plugins' );
$plugin_dir = WP_PLUGIN_DIR . '/harmless-test';
if ( ! is_dir( $plugin_dir ) ) {
	mkdir( $plugin_dir, 0777, true );
}
file_put_contents( $plugin_dir . '/harmless-test.php', '<?php // test plugin' );
register_shutdown_function(
	function () use ( $plugin_dir ) {
		unlink( $plugin_dir . '/harmless-test.php' );
		rmdir( $plugin_dir );
	}
);

$GLOBALS['caps']      = array();
$GLOBALS['activated'] = array();
$GLOBALS['api_calls'] = 0;

function esc_html__( $s ) {
	return $s; }
function get_plugin_data() {
	return array( 'Name' => 'Harmless' ); }
function is_plugin_inactive() {
	return true; }
function is_wp_error() {
	return false; }
function activate_plugin( $plugin ) {
	$GLOBALS['activated'][] = $plugin; }
class UR_Updater_Key_API {
	public static function version() {
		++$GLOBALS['api_calls'];
		return false; }
}

$source = security_function( 'includes/RestApi/controllers/version1/class-ur-modules.php', 'ur_install_individual_addon' );
$source = preg_replace( '/^\s*(require_once|include_once) ABSPATH[^\n]*\n/m', '', $source );
eval( 'class UR_Modules { public static ' . $source . ' private static ' . security_function( 'includes/RestApi/controllers/version1/class-ur-modules.php', 'get_plugin_permission_error' ) . ' }' );

$run = function ( $plugin, $caps ) {
	$GLOBALS['caps']      = $caps;
	$GLOBALS['activated'] = array();
	$GLOBALS['api_calls'] = 0;
	return UR_Modules::ur_install_individual_addon( 'harmless', $plugin, 'Harmless', array() );
};

// Existing inactive plugin: manage_options alone must not activate it.
$denied = $run( 'harmless-test/harmless-test.php', array( 'manage_options' ) );
security_assert( false === $denied['success'] && 'plugin_permission_denied' === $denied['errorCode'], 'Activation without activate_plugin is rejected' );
security_assert( array() === $GLOBALS['activated'], 'Rejected activation does not activate the plugin' );

$allowed = $run( 'harmless-test/harmless-test.php', array( 'activate_plugin' ) );
security_assert( true === $allowed['success'], 'Activation with activate_plugin still works' );
security_assert( array( 'harmless-test/harmless-test.php' ) === $GLOBALS['activated'], 'Authorized activation activates the plugin' );

// Not installed: installing needs install_plugins and activate_plugin before the vendor API is contacted.
$no_install = $run( 'missing/missing.php', array( 'activate_plugin' ) );
security_assert( 'plugin_permission_denied' === $no_install['errorCode'] && 0 === $GLOBALS['api_calls'], 'Install without install_plugins is rejected before the vendor request' );

$no_activate = $run( 'missing/missing.php', array( 'install_plugins' ) );
security_assert( 'plugin_permission_denied' === $no_activate['errorCode'] && 0 === $GLOBALS['api_calls'], 'Install without activate_plugin is rejected before the vendor request' );

$run( 'missing/missing.php', array( 'install_plugins', 'activate_plugin' ) );
security_assert( 1 === $GLOBALS['api_calls'], 'A fully authorized install proceeds to the vendor request' );
