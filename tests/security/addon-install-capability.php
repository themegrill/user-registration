<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test double class shares this fixture.
/**
 * Regression for themegrill/user-registration-pro#2366: addon install and activation honor the caller's plugin capabilities.
 *
 * @package UserRegistration/Tests
 */

// Test doubles bypass production-only conventions.
// phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.ClassComment.WrongStyle, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.PHP.Eval.Discouraged, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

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

$GLOBALS['caps']         = array();
$GLOBALS['activated']    = array();
$GLOBALS['api_calls']    = 0;
$GLOBALS['multisite']    = false;
$GLOBALS['network_only'] = false;

function esc_html__( $s ) {
	return $s; }
function get_plugin_data() {
	return array( 'Name' => 'Harmless' ); }
function is_multisite() {
	return $GLOBALS['multisite']; }
function is_network_only_plugin() {
	return $GLOBALS['network_only']; }
function plugin_basename( $plugin ) {
	return $plugin; }
function is_plugin_inactive() {
	return true; }
function is_wp_error() {
	return false; }
function activate_plugin( $plugin ) {
	$GLOBALS['activated'][] = $plugin; }
class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data, $status ) {
		$this->data   = $data;
		$this->status = $status; }
}
class UR_Updater_Key_API {
	public static function version() {
		++$GLOBALS['api_calls'];
		return false; }
}

$modules_file = 'includes/RestApi/controllers/version1/class-ur-modules.php';
$source       = '';
foreach ( array( 'ur_install_individual_addon', 'can_activate_installed_plugin', 'get_plugin_permission_error', 'ur_install_addons', 'ur_bulk_install_addons', 'ur_activate_module', 'ur_bulk_activate_modules' ) as $method ) {
	$source .= ' public static ' . security_function( $modules_file, $method );
}
$source = preg_replace( '/^\s*(require_once|include_once) ABSPATH[^\n]*\n/m', '', $source );
eval( 'class UR_Modules { ' . $source . ' public static function ur_bulk_enable_feature() { return array(); } }' );
eval( 'class UR_Plugin_Status { public static ' . security_function( 'includes/RestApi/controllers/version1/class-ur-plugin-status.php', 'plugin_activate' ) . ' }' );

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

// Network-only plugin on multisite: activating it reaches every site, so it needs network plugin rights.
$plugin_file             = 'harmless-test/harmless-test.php';
$GLOBALS['multisite']    = true;
$GLOBALS['network_only'] = true;
$denied                  = $run( $plugin_file, array( 'activate_plugin' ) );
security_assert( 'plugin_permission_denied' === ( $denied['errorCode'] ?? '' ) && array() === $GLOBALS['activated'], 'Network-only plugin is refused without manage_network_plugins' );

$allowed = $run( $plugin_file, array( 'activate_plugin', 'manage_network_plugins' ) );
security_assert( true === $allowed['success'] && array( $plugin_file ) === $GLOBALS['activated'], 'Network-only plugin is activated with manage_network_plugins' );

$GLOBALS['network_only'] = false;
$allowed                 = $run( $plugin_file, array( 'activate_plugin' ) );
security_assert( true === $allowed['success'], 'A normal plugin on multisite needs only activate_plugin' );

$GLOBALS['multisite']    = false;
$GLOBALS['network_only'] = true;
$allowed                 = $run( $plugin_file, array( 'activate_plugin' ) );
security_assert( true === $allowed['success'], 'The Network header does not matter on a single site' );

// Every REST route reports a refusal as 403 with the reason, and other failures stay 400.
class Addon_Request extends ArrayObject {
	public function get_param( $key ) {
		return $this[ $key ]; }
}
$addon        = array(
	'type' => 'addon',
	'slug' => 'harmless-test',
	'name' => 'Harmless',
);
$bulk_addon   = array_merge( $addon, array( 'slug' => $plugin_file ) );
$missing      = array_merge( $addon, array( 'slug' => 'missing/missing.php' ) );
$feature      = array(
	'type' => 'feature',
	'name' => 'Feature',
);
$bulk_request = function ( $modules ) {
	return UR_Modules::ur_bulk_activate_modules( new Addon_Request( array( 'moduleData' => $modules ) ) );
};
$reason       = 'You are not allowed to install or activate plugins on this site.';

$GLOBALS['caps'] = array( 'manage_options' );
$response        = UR_Plugin_Status::plugin_activate( new Addon_Request( array( 'addonData' => $addon ) ) );
security_assert( 403 === $response->status && false !== strpos( $response->data['message'], $reason ), 'plugin/activate reports a refusal as 403 with the reason' );

$response = UR_Modules::ur_activate_module( new Addon_Request( $addon ) );
security_assert( 403 === $response->status && $reason === $response->data['message'], 'modules/activate reports a refusal as 403 with the reason' );

$response = $bulk_request( array( $bulk_addon, $missing ) );
security_assert( 403 === $response->status && "Harmless, Harmless activation failed. $reason" === $response->data['message'], 'modules/bulk-activate reports a full refusal as 403 and gives the reason once' );

$response = $bulk_request(
	array(
		$bulk_addon,
		'feature' => $feature,
	)
);
security_assert( 400 === $response->status, 'A partly successful bulk request is not reported as a refusal' );

$GLOBALS['caps'] = array( 'install_plugins', 'activate_plugin' );
$response        = $bulk_request( array( $missing ) );
security_assert( 400 === $response->status && false === strpos( $response->data['message'], $reason ), 'A vendor failure in bulk stays 400 and gives its own reason' );
$response = UR_Modules::ur_activate_module( new Addon_Request( array_merge( $addon, array( 'slug' => 'missing' ) ) ) );
security_assert( 400 === $response->status, 'A vendor failure stays 400' );
