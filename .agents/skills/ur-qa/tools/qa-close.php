<?php
/**
 * Closes what a payment run left at PayPal: live sandbox subscriptions and the webhook. QA site only.
 *
 * @package UserRegistration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! file_exists( WP_CONTENT_DIR . '/ur-qa-site.json' ) ) {
	exit( 1 );
}

$qa_api   = 'https://api-m.sandbox.paypal.com';
$qa_login = get_option( 'user_registration_global_paypal_test_client_id' ) . ':' . get_option( 'user_registration_global_paypal_test_client_secret' );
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

global $wpdb;
$qa_result = array();
$qa_ids    = $wpdb->get_col( "SELECT DISTINCT subscription_id FROM {$wpdb->prefix}ur_membership_subscriptions WHERE subscription_id LIKE 'I-%'" );
foreach ( $qa_ids as $qa_id ) {
	// 204 means canceled now. 422 means PayPal had already ended it.
	$qa_result[ $qa_id ] = $qa_call( 'POST', '/v1/billing/subscriptions/' . rawurlencode( $qa_id ) . '/cancel', array( 'reason' => 'QA run finished' ) );
}

$qa_webhook = get_option( 'user_registration_global_paypal_test_webhook_id' );
if ( $qa_webhook ) {
	$qa_result['webhook'] = $qa_call( 'DELETE', '/v1/notifications/webhooks/' . rawurlencode( $qa_webhook ) );
	delete_option( 'user_registration_global_paypal_test_webhook_id' );
}
WP_CLI::line( wp_json_encode( $qa_result ) );
