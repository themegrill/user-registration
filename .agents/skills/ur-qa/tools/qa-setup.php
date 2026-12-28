<?php
/**
 * Prepares the QA site for membership and PayPal tests. Running it again puts the two QA plans back as they were. Use it through site.mjs only.
 *
 * Creates the pages, a form with a membership field, two plans and a members-only page, keeps PayPal in test mode, and
 * registers the PayPal webhook while a tunnel is open.
 *
 * @package UserRegistration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! file_exists( WP_CONTENT_DIR . '/ur-qa-site.json' ) ) {
	exit( 1 );
}

$qa_page = static function ( $slug, $title, $content ) {
	$page = get_page_by_path( $slug );
	return $page ? $page->ID : wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => $slug,
			'post_title'   => $title,
			'post_content' => $content,
		)
	);
};

$qa_plan = static function ( $title, $amount, $extra = array() ) {
	$plan = get_page_by_path( sanitize_title( $title ), OBJECT, 'ur_membership' );
	$id   = $plan ? $plan->ID : wp_insert_post(
		array(
			'post_type'    => 'ur_membership',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => '{"status":true,"type":"subscription"}',
		)
	);
	$meta = array(
		'type'                => 'subscription',
		'role'                => 'subscriber',
		'subscription'        => array(
			'value'    => 1,
			'duration' => 'month',
		),
		'trial_status'        => 'off',
		'amount'              => $amount,
		'payment_gateways'    => array(
			'paypal' => array(
				'status' => 'on',
				'mode'   => 'sandbox',
			),
		),
		'cancel_subscription' => 'immediately',
		'upgrade_settings'    => array(
			'upgrade_action' => false,
			'upgrade_path'   => array(),
			'upgrade_type'   => 'full',
		),
	);
	update_post_meta( $id, 'ur_membership', wp_slash( wp_json_encode( array_merge( $meta, $extra ) ) ) );
	return $id;
};

// A new network has registration off, which hides every form.
if ( is_multisite() ) {
	update_site_option( 'registration', 'user' );
}
// A reset site has plain links, and the browser tool opens pages by name.
if ( ! get_option( 'permalink_structure' ) ) {
	global $wp_rewrite;
	$wp_rewrite->set_permalink_structure( '/%postname%/' );
	$wp_rewrite->flush_rules();
}

global $wpdb;
wp_set_current_user( 1 );
// This route overwrites a tester's settings, so it runs only on first setup or to remake a missing form or page.
$qa_ready = get_option( 'ur_qa_bootstrapped' )
	&& get_post( (int) get_option( 'user_registration_default_form_page_id' ) )
	&& 'publish' === get_post_status( (int) get_option( 'user_registration_registration_page_id' ) );
if ( ! $qa_ready ) {
	$qa_response = rest_do_request( new WP_REST_Request( 'GET', '/user-registration/v1/getting-started' ) );
	if ( $qa_response->is_error() ) {
		WP_CLI::error( $qa_response->as_error()->get_error_message() );
	}
	update_option( 'user_registration_payment_currency', 'USD' );
	update_option( 'ur_qa_bootstrapped', 1 );
}

$qa_modules = array_merge( (array) get_option( 'user_registration_enabled_features', array() ), array( 'user-registration-membership', 'user-registration-content-restriction' ) );
$qa_options = array(
	'user_registration_enabled_features'           => array_values( array_unique( $qa_modules ) ),
	'user_registration_content_restriction_enable' => 'yes',
	'user_registration_global_paypal_mode'         => 'test',
	'user_registration_thank_you_page_id'          => $qa_page( 'thank-you', 'Thank You', '[user_registration_membership_thank_you]' ),
	'users_can_register'                           => 1,
);

// PayPal tells every site that uses the same sandbox app. Separate numbers per site keep one run's events off another's members.
$wpdb->query( $wpdb->prepare( "ALTER TABLE {$wpdb->prefix}ur_membership_subscriptions AUTO_INCREMENT = %d", 100000 + crc32( ABSPATH ) % 9000000 ) );

// Keys arrive through a pipe from site.mjs. Without them, the ones already on the site are kept.
$qa_keys = json_decode( stream_get_contents( STDIN ), true );
foreach ( array( 'client_id', 'client_secret' ) as $qa_name ) {
	if ( ! empty( $qa_keys[ $qa_name ] ) ) {
		update_option( 'user_registration_global_paypal_test_' . $qa_name, sanitize_text_field( $qa_keys[ $qa_name ] ) );
	}
}

$qa_client = get_option( 'user_registration_global_paypal_test_client_id' );
$qa_secret = get_option( 'user_registration_global_paypal_test_client_secret' );
if ( $qa_client && $qa_secret ) {
	$qa_options['user_registration_paypal_enabled'] = '1';
	$qa_options['urm_paypal_connection_status']     = '1';
}
foreach ( $qa_options as $qa_name => $qa_value ) {
	update_option( $qa_name, $qa_value );
}

$qa_monthly = $qa_plan( 'QA Monthly', '10' );
$qa_trial   = $qa_plan(
	'QA Trial',
	'12',
	array(
		'trial_status' => 'on',
		'trial_data'   => array(
			'value'    => 7,
			'duration' => 'day',
		),
	)
);

$qa_form = get_post( (int) get_option( 'user_registration_default_form_page_id' ) );
if ( ! $qa_form ) {
	WP_CLI::error( 'Setup could not create the default registration form. Check that user 1 is an administrator.' );
}
if ( false === strpos( $qa_form->post_content, '"field_key":"membership"' ) ) {
	$qa_rows   = json_decode( $qa_form->post_content );
	$qa_rows[] = array(
		array(
			array(
				'field_key'       => 'membership',
				'general_setting' => array(
					'label'                     => 'Membership',
					'description'               => '',
					'hide_label'                => 'false',
					'field_name'                => 'membership_field_1',
					'membership_listing_option' => 'all',
					'membership_group'          => '0',
				),
				'advance_setting' => new stdClass(),
				'icon'            => 'ur-icon ur-icon-membership-field',
			),
		),
	);
	wp_update_post(
		array(
			'ID'           => $qa_form->ID,
			'post_content' => wp_slash( wp_json_encode( $qa_rows ) ),
		)
	);
}

$qa_members = $qa_page( 'qa-members-page', 'QA Members Page', 'SECRET-MEMBER-CONTENT' );
// Written on every setup, so it follows plans or a page that were deleted and made again.
$qa_old  = get_page_by_path( 'qa-members-only', OBJECT, 'urcr_access_rule' );
$qa_rule = array(
	'enabled'         => true,
	'access_control'  => 'access',
	'logic_map'       => array(
		'type'       => 'group',
		'id'         => 'x1',
		'logic_gate' => 'AND',
		'conditions' => array(
			array(
				'type'  => 'membership',
				'id'    => 'x2',
				'value' => array( (string) $qa_monthly, (string) $qa_trial ),
			),
		),
	),
	'target_contents' => array(
		array(
			'id'    => 'x3',
			'type'  => 'wp_pages',
			'value' => array( (string) $qa_members ),
		),
	),
	'actions'         => array(
		array(
			'id'             => 'x4',
			'type'           => 'message',
			'label'          => 'Show Message',
			'message'        => 'RESTRICTED-MSG',
			'access_control' => 'access',
		),
	),
);
wp_insert_post(
	array(
		'ID'           => $qa_old ? $qa_old->ID : 0,
		'post_type'    => 'urcr_access_rule',
		'post_status'  => 'publish',
		'post_name'    => 'qa-members-only',
		'post_title'   => 'QA members only',
		'post_content' => wp_slash( wp_json_encode( $qa_rule ) ),
	)
);

$qa_webhook = 'no tunnel open, so PayPal cannot report back';
if ( '.trycloudflare.com' === substr( (string) wp_parse_url( home_url(), PHP_URL_HOST ), -18 ) && $qa_client && $qa_secret ) {
	$qa_result = ( new WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService() )->register_or_update_webhook(
		array(
			'mode'       => 'test',
			'client_id'  => $qa_client,
			'secret_key' => $qa_secret,
		)
	);
	if ( is_wp_error( $qa_result ) ) {
		$qa_webhook = 'failed: ' . $qa_result->get_error_message();
	} else {
		update_option( 'user_registration_global_paypal_test_webhook_id', $qa_result );
		$qa_webhook = 'registered';
	}
}

WP_CLI::line(
	wp_json_encode(
		array(
			'home'         => home_url(),
			'form'         => $qa_form ? $qa_form->ID : null,
			'plans'        => array(
				'monthly' => $qa_monthly,
				'trial'   => $qa_trial,
			),
			'paypal_keys'  => $qa_client && $qa_secret ? 'present' : 'missing',
			'paypal_hook'  => $qa_webhook,
			'renewal'      => get_option( 'user_registration_renewal_behaviour', 'automatic' ),
			'members_page' => get_permalink( $qa_members ),
		)
	)
);
