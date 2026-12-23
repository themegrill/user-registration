<?php
// phpcs:ignoreFile -- Standalone integration regression runner.
/** Real WordPress DB. Run: wp eval-file <this file> --skip-plugins --skip-themes. */
if ( 'cli' !== PHP_SAPI ) { exit; }
if ( ! defined( 'ABSPATH' ) ) {
	define( 'WP_USE_THEMES', false );
	require_once dirname( __DIR__, 5 ) . '/wp-load.php';
}
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
require_once dirname( __DIR__, 2 ) . '/includes/abstracts/abstract-ur-list-table.php';

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
register_shutdown_function( function () use ( $wpdb ) { $wpdb->query( 'ROLLBACK' ); } );

$meta = array(
	'user_registration_klaviyo_settings' => array( 'enabled' => '1', 'lists' => array( 'a', 'b' ) ),
	'user_registration_form_setting_x'   => 'back\\slash "q" \'s\'',
	'user_registration_plain'            => 'hello',
	'unrelated_meta'                     => 'must not be copied',
);

$source = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'source', 'post_status' => 'publish' ) );
$copy   = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'copy', 'post_status' => 'publish' ) );
foreach ( $meta as $key => $value ) {
	update_post_meta( $source, $key, wp_slash( $value ) );
}

$list_table = new class() extends UR_List_Table {
	public function __construct() {}
	public function prepare_items() {}
	public function get_row_actions( $post ) {}
	public function get_edit_links( $post ) {}
	public function get_duplicate_link( $post ) {}
	public function copy_meta( $from, $to ) { $this->duplicate_post_meta( $from, $to ); }
};
$list_table->copy_meta( $source, $copy );

$failures = 0;
foreach ( $meta as $key => $value ) {
	$expected = 0 === strpos( $key, 'user_registration_' ) ? get_post_meta( $source, $key, true ) : '';
	$ok       = get_post_meta( $copy, $key, true ) === $expected;
	$failures += $ok ? 0 : 1;
	printf( "%s: %s\n", $ok ? 'ok' : 'FAIL', $key );
}
exit( $failures ? 1 : 0 );
