<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- REST response double.
/**
 * Regression: REST addon deactivation must respect multisite plugin scope.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.ClassComment, Squiz.Commenting.VariableComment, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO

require __DIR__ . '/bootstrap.php';
require dirname( __DIR__, 2 ) . '/includes/RestApi/controllers/version1/class-ur-modules.php';

class WP_REST_Response {
	public $data;
	public $status;

	public function __construct( $data, $status ) {
		$this->data   = $data;
		$this->status = $status;
	}
}

function esc_html__( $message, $domain ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Match the WordPress signature.
	return $message;
}

function plugin_basename( $plugin ) {
	return trim( str_replace( '\\', '/', $plugin ), '/' );
}

function is_plugin_active_for_network( $plugin ) {
	return isset( $GLOBALS['network_plugins'][ $plugin ] );
}

// Model WP's null (both scopes), false (site), and true (network) behavior.
function deactivate_plugins( $plugins, $silent = false, $network_wide = null ) {
	foreach ( (array) $plugins as $plugin ) {
		$plugin                     = plugin_basename( trim( $plugin ) );
		$GLOBALS['deactivations'][] = array( $plugin, $network_wide );
		if ( false !== $network_wide ) {
			unset( $GLOBALS['network_plugins'][ $plugin ] );
		}
		if ( true !== $network_wide ) {
			$GLOBALS['options']['active_plugins'] = array_diff( $GLOBALS['options']['active_plugins'], array( $plugin ) );
		}
	}
}

function reset_plugin_state( $caps ) {
	$GLOBALS['caps']                      = $caps;
	$GLOBALS['network_plugins']           = array( 'network-plugin/network-plugin.php' => 1 );
	$GLOBALS['options']['active_plugins'] = array( 'local-plugin/local-plugin.php' );
	$GLOBALS['deactivations']             = array();
}

$network_basename = 'network-plugin/network-plugin.php';
$local_plugin     = 'local-plugin/local-plugin.php';
$site_caps        = array( 'activate_plugin', 'deactivate_plugin' );
$network_caps     = array_merge( $site_caps, array( 'manage_network_plugins' ) );
$single           = array(
	'type' => 'addon',
	'slug' => 'network-plugin',
);
$bulk             = array(
	'moduleData' => array(
		array(
			'type' => 'addon',
			'slug' => $network_basename,
		),
	),
);

reset_plugin_state( $site_caps );
$response = UR_Modules::ur_deactivate_module( $single );
security_assert( is_plugin_active_for_network( $network_basename ), 'Single REST deactivation must preserve network activation.' );
security_assert( ! $response->data['success'] && 400 === $response->status, 'Single REST deactivation must report failure.' );
security_assert( empty( $GLOBALS['deactivations'] ), 'Denied single deactivation must not invoke deactivation hooks.' );

reset_plugin_state( $site_caps );
$response = UR_Modules::ur_bulk_deactivate_modules( $bulk );
security_assert( is_plugin_active_for_network( $network_basename ), 'Bulk REST deactivation must preserve network activation.' );
security_assert( ! $response->data['success'] && 400 === $response->status, 'Bulk REST deactivation must report failure.' );
security_assert( empty( $GLOBALS['deactivations'] ), 'Denied bulk deactivation must not invoke deactivation hooks.' );

reset_plugin_state( $site_caps );
$result = UR_Modules::ur_bulk_deactivate_addon( array( $network_basename, $local_plugin ) );
security_assert( array( 1 => $local_plugin ) === $result, 'Mixed bulk selection reports only authorized successes.' );
security_assert( is_plugin_active_for_network( $network_basename ), 'Mixed selection must preserve network activation.' );
security_assert( empty( get_option( 'active_plugins' ) ), 'Authorized local plugin must be removed from this site.' );
security_assert( array( array( $local_plugin, false ) ) === $GLOBALS['deactivations'], 'Local deactivation must be explicitly site-scoped.' );

reset_plugin_state( $site_caps );
$mixed                 = $bulk;
$mixed['moduleData'][] = array(
	'type' => 'addon',
	'slug' => $local_plugin,
);
$response              = UR_Modules::ur_bulk_deactivate_modules( $mixed );
security_assert( ! $response->data['success'] && 400 === $response->status, 'Mixed REST selection reports partial failure.' );
security_assert( is_plugin_active_for_network( $network_basename ) && empty( get_option( 'active_plugins' ) ), 'Mixed REST selection changes only the permitted site plugin.' );

reset_plugin_state( $site_caps );
$GLOBALS['network_plugins'] = array();
$response                   = UR_Modules::ur_deactivate_module(
	array(
		'type' => 'addon',
		'slug' => 'local-plugin',
	)
);
security_assert( $response->data['success'] && 200 === $response->status, 'Single REST site plugin deactivation succeeds.' );
security_assert( array( array( $local_plugin, false ) ) === $GLOBALS['deactivations'] && empty( get_option( 'active_plugins' ) ), 'Site-only plugin is deactivated with explicit site scope.' );

reset_plugin_state( array( 'activate_plugin' ) );
$result = UR_Modules::ur_deactivate_addon( $local_plugin );
security_assert( ! $result['success'] && empty( $GLOBALS['deactivations'] ), 'A caller without deactivate_plugin cannot deactivate even a local plugin.' );
security_assert( array( $local_plugin ) === get_option( 'active_plugins' ), 'Denied target must remain activated.' );

reset_plugin_state( $network_caps );
$response = UR_Modules::ur_deactivate_module( $single );
security_assert( $response->data['success'] && 200 === $response->status, 'Network administrator can deactivate a network plugin.' );
security_assert( ! is_plugin_active_for_network( $network_basename ), 'Authorized network activation is removed.' );
security_assert( array( array( $network_basename, true ) ) === $GLOBALS['deactivations'], 'Authorized network deactivation must be explicitly network-scoped.' );
security_assert( array( $local_plugin ) === get_option( 'active_plugins' ), 'Network deactivation must preserve local activation of other plugins.' );

reset_plugin_state( $network_caps );
$response = UR_Modules::ur_bulk_deactivate_modules( $bulk );
security_assert( $response->data['success'] && ! is_plugin_active_for_network( $network_basename ), 'Authorized bulk network deactivation succeeds.' );
security_assert( array( array( $network_basename, true ) ) === $GLOBALS['deactivations'], 'Bulk network deactivation uses explicit network scope.' );

reset_plugin_state( $network_caps );
$GLOBALS['options']['active_plugins'][] = $network_basename;
$result                                 = UR_Modules::ur_deactivate_addon( $network_basename );
security_assert( $result['success'] && ! is_plugin_active_for_network( $network_basename ), 'Dual-activated plugin is removed from the network.' );
security_assert( array( $local_plugin ) === array_values( get_option( 'active_plugins' ) ), 'Dual-activated plugin is also removed from this site.' );
security_assert( array( array( $network_basename, true ), array( $network_basename, false ) ) === $GLOBALS['deactivations'], 'Dual-activated plugin is deactivated with explicit network then site scope.' );

reset_plugin_state( $network_caps );
foreach ( array( '', '   ', array( 'x' ), null ) as $bad_slug ) {
	security_assert( ! UR_Modules::ur_deactivate_addon( $bad_slug )['success'], 'Empty or non-string slug is rejected.' );
}
security_assert( empty( $GLOBALS['deactivations'] ), 'Rejected slugs must not invoke deactivation.' );
