<?php
/**
 * Read-only site snapshot for an approved test installation.
 *
 * Run it with wp eval-file, or place it in mu-plugins on a disposable site and open /wp-admin/?qa_snapshot=1.
 *
 * @package UserRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$qa_files_hash = static function ( $dir ) {
	$hashes = array();
	$tree   = new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		static function ( $item ) {
			return ! in_array( $item->getFilename(), array( '.git', 'node_modules', 'tests' ), true );
		}
	);
	foreach ( new RecursiveIteratorIterator( $tree ) as $item ) {
		if ( in_array( $item->getExtension(), array( 'php', 'js', 'css' ), true ) ) {
			$hashes[] = substr( $item->getPathname(), strlen( $dir ) ) . hash_file( 'sha256', $item->getPathname() );
		}
	}
	sort( $hashes );
	return hash( 'sha256', implode( "\n", $hashes ) );
};

$qa_snapshot = static function () use ( $qa_files_hash ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$plugins = array();
	foreach ( get_plugins() as $file => $data ) {
		if ( 0 !== strpos( $file, 'user-registration' ) && ! is_plugin_active( $file ) ) {
			continue;
		}
		$plugins[ $file ] = array(
			'version' => $data['Version'],
			'active'  => is_plugin_active( $file ),
			'network' => is_plugin_active_for_network( $file ),
			// One hash over all code, so two builds with the same version still differ.
			'code'    => is_plugin_active( $file ) && 0 === strpos( $file, 'user-registration' ) ? $qa_files_hash( WP_PLUGIN_DIR . '/' . dirname( $file ) ) : null,
		);
	}
	return array(
		'wordpress' => get_bloginfo( 'version' ),
		'php'       => PHP_VERSION,
		'sapi'      => PHP_SAPI,
		'theme'     => get_stylesheet(),
		'locale'    => get_locale(),
		'zone'      => wp_timezone_string(),
		'multisite' => is_multisite(),
		'modules'   => get_option( 'user_registration_enabled_features', array() ),
		'plugins'   => $plugins,
	);
};

// Under eval-file WordPress has loaded. As an mu-plugin it has not, so other wp commands stay clean.
if ( defined( 'WP_CLI' ) && WP_CLI && did_action( 'init' ) ) {
	WP_CLI::line( wp_json_encode( $qa_snapshot() ) );
	return;
}

add_action(
	'admin_init',
	static function () use ( $qa_snapshot ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only output for administrators.
		if ( isset( $_GET['qa_snapshot'] ) && current_user_can( 'manage_options' ) ) {
			wp_send_json( $qa_snapshot() );
		}
	}
);
