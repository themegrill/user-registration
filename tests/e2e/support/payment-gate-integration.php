<?php
/**
 * Run with wp eval-file on a disposable WordPress install with the membership module on.
 *
 * @package UserRegistration/Tests
 */

// Direct inserts are deliberate disposable regression fixtures.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

use WPEverest\URMembership\TableList;

if ( '1' !== getenv( 'UR_SECURITY_DISPOSABLE' ) ) {
	throw new RuntimeException( 'Disposable install required.' );
}

global $wpdb;

require_once ABSPATH . 'wp-admin/includes/user.php';

$count = 0;
$check = function ( $value, $message ) use ( &$count ) {
	if ( ! $value ) {
		throw new RuntimeException( esc_html( $message ) );
	}
	++$count;
};

$login   = 'urgate' . wp_generate_password( 8, false );
$user_id = wp_create_user( $login, wp_generate_password(), $login . '@example.com' );
$table   = TableList::orders_table();
$wpdb->insert(
	TableList::subscriptions_table(),
	array(
		'user_id' => $user_id,
		'item_id' => 0,
		'status'  => 'active',
	)
);
$subscription_id = $wpdb->insert_id;
$add_order       = function ( $status, $created_at ) use ( $wpdb, $table, $user_id, $subscription_id ) {
	$wpdb->insert(
		$table,
		array(
			'user_id'         => $user_id,
			'item_id'         => 0,
			'created_by'      => $user_id,
			'subscription_id' => $subscription_id,
			'status'          => $status,
			'payment_method'  => 'stripe',
			'created_at'      => $created_at,
		)
	);
};
$gate            = function () use ( $user_id ) {
	return apply_filters( 'wp_authenticate_user', get_userdata( $user_id ), '' );
};
$blocked         = function () use ( $gate ) {
	$result = $gate();
	return is_wp_error( $result ) && 'user_payment_pending' === $result->get_error_code();
};

try {
	update_user_meta( $user_id, 'ur_login_option', 'default' );
	update_user_meta( $user_id, 'ur_requires_payment', 'yes' );

	$add_order( 'pending', '2026-01-01 00:00:00' );
	$check( $blocked(), 'A member who never paid must be blocked.' );

	$add_order( 'completed', '2026-01-02 00:00:00' );
	$add_order( 'failed', '2026-02-02 00:00:00' );
	$check( ! $blocked(), 'A failed renewal must not lock out a member who has paid.' );
} finally {
	$wpdb->delete( $table, array( 'user_id' => $user_id ) );
	$wpdb->delete( TableList::subscriptions_table(), array( 'user_id' => $user_id ) );
	wp_delete_user( $user_id );
}

echo (int) $count . " assertions passed\n";
