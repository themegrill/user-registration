<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated security regression fixtures; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated

require __DIR__ . '/bootstrap.php';

function delete_option( $key ) {
	$GLOBALS['writes'][ $key ] = null;
}

eval(
	'class SecurityNotices { public static function add_notice( $n ) { throw new RuntimeException( "Handler touched notices" ); } public static function remove_notice( $n ) { throw new RuntimeException( "Handler touched notices" ); } '
	. str_replace( 'UR_Admin_Notices', 'SecurityNotices', security_function( 'includes/admin/notifications/class-ur-admin-notices.php', 'user_registration_install_pages_notice' ) ) . '}'
);
eval( security_function( 'includes/functions-ur-core.php', 'ur_end_setup_wizard' ) );

$request = array(
	'end-setup-wizard' => '1',
	'activeStep'       => 'ZSEC_RECHECK',
	'_wpnonce'         => 'valid',
);

$cases = array(
	'guest'               => array( array(), $request ),
	'subscriber'          => array( array( 'read' ), $request ),
	'admin without nonce' => array( array( 'manage_options' ), array_diff_key( $request, array( '_wpnonce' => 1 ) ) ),
	'admin, forged nonce' => array( array( 'manage_options' ), array_merge( $request, array( '_wpnonce' => 'bad' ) ) ),
);
foreach ( $cases as $label => $case ) {
	$GLOBALS['caps']   = $case[0];
	$_REQUEST          = $case[1];
	$GLOBALS['writes'] = array();
	ur_end_setup_wizard();
	security_assert( empty( $GLOBALS['writes'] ), "No option writes for: $label" );
}

$GLOBALS['caps']   = array( 'manage_options' );
$_REQUEST          = $request;
$GLOBALS['writes'] = array();
ur_end_setup_wizard();
security_assert( true === $GLOBALS['writes']['user_registration_onboarding_skipped'], 'Admin with nonce still skips the wizard' );
security_assert( 'zsec_recheck' === $GLOBALS['writes']['user_registration_onboarding_skipped_step'], 'Stored step is a sanitized key' );

$GLOBALS['options'] = array(
	'user_registration_admin_notice_install' => 'x',
	'user_registration_myaccount_page_id'    => 5,
);
foreach ( array( array( 'read' ), array( 'edit_posts' ), array() ) as $caps ) {
	$GLOBALS['caps'] = $caps;
	( new SecurityNotices() )->user_registration_install_pages_notice();
	security_assert( true, 'Install notice handler leaves notices alone below manage_options' );
}
