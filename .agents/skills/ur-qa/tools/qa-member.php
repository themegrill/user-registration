<?php
/**
 * Prints one member's role, subscriptions and orders. Add "due" to make the subscription due in two days. QA site only.
 *
 * @package UserRegistration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! file_exists( WP_CONTENT_DIR . '/ur-qa-site.json' ) ) {
	exit( 1 );
}

global $wpdb;
$qa_user = get_user_by( 'login', $args[0] ?? '' );
if ( ! $qa_user ) {
	WP_CLI::line( wp_json_encode( array( 'user' => 'does not exist' ) ) );
	return;
}

$qa_subscriptions = $wpdb->prefix . 'ur_membership_subscriptions';
if ( 'due' === ( $args[1] ?? '' ) ) {
	$qa_due = gmdate( 'Y-m-d 00:00:00', time() + 2 * DAY_IN_SECONDS );
	$wpdb->update(
		$qa_subscriptions,
		array(
			'start_date'        => gmdate( 'Y-m-d 00:00:00', time() - 28 * DAY_IN_SECONDS ),
			'expiry_date'       => $qa_due,
			'next_billing_date' => $qa_due,
		),
		array( 'user_id' => $qa_user->ID )
	);
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from the database prefix.
$qa_state = array(
	'roles'         => $qa_user->roles,
	'subscriptions' => $wpdb->get_results( $wpdb->prepare( "SELECT ID, item_id AS plan, status, start_date, expiry_date, next_billing_date, trial_end_date, billing_amount, subscription_id FROM {$qa_subscriptions} WHERE user_id = %d", $qa_user->ID ), ARRAY_A ),
	'orders'        => $wpdb->get_results( $wpdb->prepare( "SELECT ID, item_id AS plan, status, total_amount, payment_method, order_type, transaction_id FROM {$wpdb->prefix}ur_membership_orders WHERE user_id = %d", $qa_user->ID ), ARRAY_A ),
);
// phpcs:enable
WP_CLI::line( wp_json_encode( $qa_state ) );
