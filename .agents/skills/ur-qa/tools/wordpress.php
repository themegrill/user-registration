<?php
/**
 * Read-only snapshot for wp eval-file on an approved test installation.
 *
 * @package UserRegistration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$qa_plugins = array();
foreach ( get_plugins() as $qa_file => $qa_data ) {
	if ( 0 !== strpos( $qa_file, 'user-registration' ) && ! is_plugin_active( $qa_file ) ) {
		continue;
	}
	$qa_plugins[ $qa_file ] = array(
		'version'   => $qa_data['Version'],
		'active'    => is_plugin_active( $qa_file ),
		'network'   => is_plugin_active_for_network( $qa_file ),
		'bootstrap' => hash_file( 'sha256', WP_PLUGIN_DIR . '/' . $qa_file ),
	);
}
WP_CLI::line(
	wp_json_encode(
		array(
			'wordpress' => get_bloginfo( 'version' ),
			'php_cli'   => PHP_VERSION,
			'theme'     => get_stylesheet(),
			'locale'    => get_locale(),
			'zone'      => wp_timezone_string(),
			'multisite' => is_multisite(),
			'plugins'   => $qa_plugins,
		)
	)
);
