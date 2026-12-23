<?php
// phpcs:ignoreFile -- Standalone integration regression runner.
/** Real WordPress DB, plugin active. Run: wp eval-file <this file>. */
if ( 'cli' !== PHP_SAPI ) { exit; }
if ( ! defined( 'ABSPATH' ) ) {
	define( 'WP_USE_THEMES', false );
	require_once dirname( __DIR__, 5 ) . '/wp-load.php';
}
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
class_exists( 'UR_List_Table' ) || require_once dirname( __DIR__, 2 ) . '/includes/abstracts/abstract-ur-list-table.php';

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
register_shutdown_function( function () use ( $wpdb ) { $wpdb->query( 'ROLLBACK' ); } );

$fixtures = function () {
	return array(
		'user_registration_klaviyo_integration' => array( 'enabled' => '1', 'lists' => array( 'a', 'b' ), 'nested' => array( 'path' => 'C:\\x', 'q' => '"\'' ) ),
		'user_registration_plain'               => 'hello',
		'USER_REGISTRATION_other_case'          => 'must not be copied',
		'unrelated_meta'                        => 'must not be copied',
	);
};
$meta = $fixtures();

$source = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'source', 'post_status' => 'publish' ) );
$copy   = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'copy', 'post_status' => 'publish' ) );
$failures = 0;
$check    = function ( $condition, $label ) use ( &$failures ) {
	$failures += $condition ? 0 : 1;
	printf( "%s: %s\n", $condition ? 'ok' : 'FAIL', $label );
};
$check( $source > 0 && $copy > 0, 'fixture posts created' );
foreach ( $meta as $key => $value ) {
	update_post_meta( $source, $key, wp_slash( $fixtures()[ $key ] ) );
	$check( get_post_meta( $source, $key, true ) === $fixtures()[ $key ], "source stored: $key" );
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

foreach ( $meta as $key => $value ) {
	$copied = 0 === strpos( $key, 'user_registration_' );
	$check( $copied ? get_post_meta( $copy, $key, true ) === $fixtures()[ $key ] : ! metadata_exists( 'post', $copy, $key ), ( $copied ? 'copied: ' : 'not copied: ' ) . $key );
}
exit( $failures ? 1 : 0 );
