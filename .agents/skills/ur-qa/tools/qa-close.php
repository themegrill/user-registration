<?php
/**
 * Closes what a payment run left at PayPal: live sandbox subscriptions and the webhook. QA site only.
 * With the argument `webhook`, it removes only the webhook.
 *
 * @package UserRegistration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! file_exists( WP_CONTENT_DIR . '/ur-qa-site.json' ) ) {
	exit( 1 );
}

global $wpdb;
$qa_webhook = get_option( 'user_registration_global_paypal_test_webhook_id' );
$qa_ids     = array();
if ( 'webhook' !== ( $args[0] ?? '' ) ) {
	// A site without the plugin has no table yet.
	$wpdb->suppress_errors();
	$qa_ids = array_unique(
		array_merge(
			// Every subscription this site created, even when a renewal or upgrade replaced its ID.
			(array) get_option( 'ur_qa_created', array() ), // Sites set up earlier still hold IDs here.
			$wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'ur\_qa\_created\_%'" ),
			$wpdb->get_col( "SELECT subscription_id FROM {$wpdb->prefix}ur_membership_subscriptions WHERE subscription_id LIKE 'I-%'" ),
			// A scheduled downgrade waits here until its switch-over day.
			$wpdb->get_col( "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE 'urm\_scheduled\_paypal\_subscription\_%' AND meta_value LIKE 'I-%'" )
		)
	);
	// Earlier runs ended these, so there is no need to ask PayPal again.
	$qa_closed = (array) get_option( 'ur_qa_closed', array() );
	$qa_ids    = array_diff( $qa_ids, $qa_closed );
}
if ( ! $qa_webhook && ! $qa_ids ) {
	WP_CLI::line( '{}' );
	return;
}

$qa_api = 'https://api-m.sandbox.paypal.com';
// A test of a legacy PayPal site empties the keys on the site, so prefer the ones from the pipe.
$qa_keys  = json_decode( stream_get_contents( STDIN ), true );
$qa_login = get_option( 'user_registration_global_paypal_test_client_id' ) . ':' . get_option( 'user_registration_global_paypal_test_client_secret' );
if ( ! empty( $qa_keys['client_id'] ) && ! empty( $qa_keys['client_secret'] ) ) {
	$qa_login = $qa_keys['client_id'] . ':' . $qa_keys['client_secret'];
}
$qa_token = json_decode(
	wp_remote_retrieve_body(
		wp_remote_post(
			$qa_api . '/v1/oauth2/token',
			array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic authentication.
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $qa_login ) ),
				'body'    => 'grant_type=client_credentials',
				'timeout' => 30,
			)
		)
	),
	true
);
if ( empty( $qa_token['access_token'] ) ) {
	WP_CLI::error( 'PayPal sandbox did not accept the keys on this site.' );
}

$qa_call = static function ( $method, $path, $body = null ) use ( $qa_api, $qa_token ) {
	return wp_remote_retrieve_response_code(
		wp_remote_request(
			$qa_api . $path,
			array(
				'method'  => $method,
				'headers' => array(
					'Authorization' => 'Bearer ' . $qa_token['access_token'],
					'Content-Type'  => 'application/json',
				),
				'body'    => $body ? wp_json_encode( $body ) : null,
				'timeout' => 30,
			)
		)
	);
};

$qa_result = array();
$qa_failed = false;
foreach ( $qa_ids as $qa_id ) {
	// 204 means canceled now. 404 and 422 mean there is nothing left to cancel.
	$qa_result[ $qa_id ] = $qa_call( 'POST', '/v1/billing/subscriptions/' . rawurlencode( $qa_id ) . '/cancel', array( 'reason' => 'QA run finished' ) );
	if ( in_array( $qa_result[ $qa_id ], array( 204, 404, 422 ), true ) ) {
		$qa_closed[] = $qa_id;
		update_option( 'ur_qa_closed', $qa_closed, false );
	} else {
		$qa_failed = true;
	}
}

if ( $qa_webhook ) {
	$qa_result['webhook'] = $qa_call( 'DELETE', '/v1/notifications/webhooks/' . rawurlencode( $qa_webhook ) );
	// 400 means PayPal does not know such an ID.
	if ( in_array( $qa_result['webhook'], array( 204, 400, 404 ), true ) ) {
		delete_option( 'user_registration_global_paypal_test_webhook_id' );
	} else {
		$qa_failed = true;
	}
}
if ( $qa_failed ) {
	WP_CLI::error( 'PayPal cleanup is not finished. Run it again: ' . wp_json_encode( $qa_result ) );
}
WP_CLI::line( wp_json_encode( $qa_result ) );
