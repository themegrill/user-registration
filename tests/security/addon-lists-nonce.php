<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * The add-on list request requires the membership nonce and will not call an unknown function.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.Security.NonceVerification.Recommended, WordPress.WP.GlobalVariablesOverride.Prohibited

require __DIR__ . '/bootstrap.php';

eval( security_function( 'includes/Functions/CoreFunctions.php', 'ur_membership_verify_nonce' ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
eval( 'class Membership_AJAX_Addon_Lists { public static ' . security_function( 'modules/membership/includes/AJAX.php', 'addons_get_lists' ) . ' }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

/**
 * The list payload is not an error in this fixture.
 *
 * @param mixed $thing Value returned by the add-on.
 * @return bool
 */
function is_wp_error( $thing ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed
	unset( $thing );
	return false;
}

/**
 * Record a mailchimp list fetch.
 *
 * @param string $api_key Posted key.
 * @return array
 */
function ur_mailchimp_get_lists( $api_key ) {
	$GLOBALS['called'][] = array( 'lists', $api_key );
	return array( 'ok' );
}

/**
 * Record a mailchimp list render.
 *
 * @param string $api_key Posted key.
 * @return string
 */
function ur_mailchimp_render_list( $api_key ) {
	$GLOBALS['called'][] = array( 'render', $api_key );
	return '<select></select>';
}

/**
 * Set the request the handler will see.
 *
 * @param array $post Posted fields.
 * @param array $caps Capabilities granted to the current user.
 */
function addon_lists_reset( $post, $caps ) {
	$_POST                          = $post;
	$GLOBALS['caps']                = $caps;
	$GLOBALS['called']              = array();
	$GLOBALS['ajax_referer_action'] = null;
	$GLOBALS['ajax_referer_key']    = null;
}

addon_lists_reset(
	array(
		'security' => 'valid',
		'addon'    => 'mailchimp',
		'api_key'  => 'secret',
	),
	array()
);
$response = security_response(
	function () {
		Membership_AJAX_Addon_Lists::addons_get_lists();
	}
);
security_assert( false === $response->success, 'A user who cannot manage options is refused' );
security_assert( array() === $GLOBALS['called'], 'The add-on function is not called without the capability' );

addon_lists_reset(
	array(
		'addon'   => 'mailchimp',
		'api_key' => 'secret',
	),
	array( 'manage_options' )
);
$response = security_response(
	function () {
		Membership_AJAX_Addon_Lists::addons_get_lists();
	}
);
security_assert( false === $response->success, 'A missing nonce is refused' );
security_assert( array() === $GLOBALS['called'], 'The add-on function is not called without a nonce' );

addon_lists_reset(
	array(
		'security' => 'nope',
		'addon'    => 'mailchimp',
		'api_key'  => 'secret',
	),
	array( 'manage_options' )
);
$response = security_response(
	function () {
		Membership_AJAX_Addon_Lists::addons_get_lists();
	}
);
security_assert( false === $response->success, 'A bad nonce is refused' );

addon_lists_reset(
	array(
		'security' => 'valid',
		'addon'    => 'not-real',
		'api_key'  => 'secret',
	),
	array( 'manage_options' )
);
$response = security_response(
	function () {
		Membership_AJAX_Addon_Lists::addons_get_lists();
	}
);
security_assert( false === $response->success, 'An unknown add-on is refused' );
security_assert( array() === $GLOBALS['called'], 'An unknown add-on does not call the mailchimp functions' );

addon_lists_reset(
	array(
		'security' => 'valid',
		'addon'    => 'Mailchimp;phpinfo',
		'api_key'  => 'secret',
	),
	array( 'manage_options' )
);
$response = security_response(
	function () {
		Membership_AJAX_Addon_Lists::addons_get_lists();
	}
);
security_assert( false === $response->success, 'An add-on name with extra characters is refused' );
security_assert( array() === $GLOBALS['called'], 'A mangled add-on name does not call mailchimp' );

addon_lists_reset(
	array(
		'security' => 'valid',
		'addon'    => 'mailchimp',
		'api_key'  => 'secret-key',
	),
	array( 'manage_options' )
);
$response = security_response(
	function () {
		Membership_AJAX_Addon_Lists::addons_get_lists();
	}
);
security_assert( true === $response->success, 'A known add-on with a valid nonce succeeds' );
security_assert( 'ur_membership' === $GLOBALS['ajax_referer_action'], 'The membership nonce action is checked' );
security_assert( 'security' === $GLOBALS['ajax_referer_key'], 'The nonce is read from the security field' );
security_assert( array( array( 'lists', 'secret-key' ), array( 'render', 'secret-key' ) ) === $GLOBALS['called'], 'Only the named add-on functions run' );
security_assert( isset( $response->data['html'] ) && '<select></select>' === $response->data['html'], 'The rendered list is returned' );
