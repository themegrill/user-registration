<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression for guests storing thank you page transients.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter, Squiz.PHP.Eval.Discouraged, WordPress.PHP.YodaConditions.NotYoda, WordPress.WP.AlternativeFunctions

require __DIR__ . '/bootstrap.php';

function get_permalink( $id ) {
	return 'https://example.test/page-' . $id; }
function get_transient( $key ) {
	return 'https://example.test/from-transient'; }

$frontend = (string) file_get_contents( dirname( __DIR__, 2 ) . '/modules/membership/includes/Frontend/Frontend.php' );
security_assert( false === strpos( $frontend, 'set_thank_you_transient' ), 'No request handler stores a thank you transient' );

eval( security_function( 'includes/Functions/CoreFunctions.php', 'urm_get_thank_you_page' ) );
$GLOBALS['options']['user_registration_thank_you_page_id'] = 5;
$_GET['urm_uuid'] = 'guest';
security_assert( 'https://example.test/page-5' === urm_get_thank_you_page(), 'The configured thank you page is used' );
