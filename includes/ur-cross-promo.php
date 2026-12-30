<?php
/**
 * Promotes Everest Forms through the ThemeGrill SDK.
 *
 * This file is synced to User Registration Pro, so it covers both editions.
 *
 * @package UserRegistration
 * @since   xx.xx.xx
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the promotion. The SDK decides who sees it.
 *
 * @since xx.xx.xx
 *
 * @param array $promotions Promotions, keyed by ID.
 * @return array
 */
function ur_cross_promotions( $promotions ) {
	$promotions['urm-to-evf'] = array(
		'source'      => array(
			'free' => 'user-registration',
			'pro'  => 'user-registration-pro',
		),
		'target'      => array(
			'name' => 'Everest Forms',
			'free' => 'everest-forms',
			'pro'  => 'everest-forms-pro',
			'logo' => plugins_url( 'assets/images/everest-forms-logo.svg', UR_PLUGIN_FILE ),
		),
		'triggers'    => array(
			'contact-form-7',
			'wpforms-lite',
			'wpforms',
			'fluentform',
			'ninja-forms',
			'formidable',
			'forminator',
			'sureforms',
			'gravityforms',
		),
		'texts'       => array(
			'new'     => array(
				'title'   => __( 'Need contact forms too?', 'user-registration' ),
				'message' => __( 'Try Everest Forms, from the team behind User Registration. Build contact, booking and feedback forms by drag and drop.', 'user-registration' ),
			),
			'upgrade' => array(
				'title'   => __( 'You already use two of our plugins.', 'user-registration' ),
				'message' => __( 'Everest Forms Pro adds multi-step forms, PDF copies of entries and more integrations.', 'user-registration' ),
			),
			'gift'    => array(
				'title'   => __( 'Your User Registration license includes a gift: 1 year of Everest Forms Pro', 'user-registration' ),
				'message' => __( 'Build contact, payment and multi-step forms next to your member sign-ups. <strong>Free for one year, for one site.</strong>', 'user-registration' ),
			),
		),
		// Add 'coupon' and 'claim_url' here once they are approved. See the phase 2 guide.
		'pro_url'     => 'https://everestforms.net/pricing/',
		'utm'         => array(
			'campaign' => 'cross-promo-evf',
			'medium'   => defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE ? 'urm-pro-notice' : 'urm-free-notice',
		),
		'own_screens' => 'ur_is_cross_promo_screen',
		'labels'      => array(
			'install'  => __( 'Install Free Version', 'user-registration' ),
			'try'      => __( 'Try the Free Version', 'user-registration' ),
			'activate' => __( 'Activate', 'user-registration' ),
			'pro'      => __( 'See Pro Plans', 'user-registration' ),
			'claim'    => __( 'Claim My Free Year', 'user-registration' ),
			'copy'     => __( 'Copy', 'user-registration' ),
			'copied'   => __( 'Copied!', 'user-registration' ),
			'dismiss'  => __( 'Close this notice for good', 'user-registration' ),
		),
	);

	return $promotions;
}
add_filter( 'themegrill_sdk_cross_promotions', 'ur_cross_promotions' );

/**
 * Check for a User Registration list or settings screen.
 *
 * Leaves out the form builder, the add and edit screens, the setup wizard and the Site Assistant, which hides all notices.
 *
 * @since xx.xx.xx
 *
 * @return bool
 */
function ur_is_cross_promo_screen() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
	// phpcs:enable

	if ( 0 === strpos( $action, 'add_' ) || 'edit' === $action || in_array( $page, array( 'user-registration-dashboard', 'user-registration-welcome' ), true ) ) {
		return false;
	}

	return 0 === strpos( $page, 'user-registration' ) || 'member-payment-history' === $page;
}
