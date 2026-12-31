<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression for registrations posted from another site.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, Squiz.PHP.Eval.Discouraged, WordPress.PHP.YodaConditions.NotYoda, WordPress.WP.AlternativeFunctions

require __DIR__ . '/bootstrap.php';

function get_allowed_http_origins() {
	return array( 'http://shop.example', 'https://shop.example', 'https://app.example' ); }
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); }

eval( security_function( 'includes/functions-ur-core.php', 'ur_is_cross_site_submission' ) );

function cross_site( $server ) {
	$_SERVER = $server + array( 'HTTP_HOST' => 'www.shop.example:8080' );
	return ur_is_cross_site_submission();
}

$server = $_SERVER;

security_assert( ! cross_site( array( 'HTTP_ORIGIN' => 'https://shop.example' ) ), 'The site itself is accepted' );
security_assert( ! cross_site( array( 'HTTP_ORIGIN' => 'http://www.shop.example:8080' ) ), 'The host being visited is accepted' );
security_assert( ! cross_site( array( 'HTTP_ORIGIN' => 'https://app.example' ) ), 'An origin added through core is accepted' );
security_assert( ! cross_site( array() ), 'A request with no origin is accepted' );
$same = array(
	'HTTP_ORIGIN'         => 'null',
	'HTTP_SEC_FETCH_SITE' => 'same-origin',
);
security_assert( ! cross_site( $same ), 'A same origin form with no referrer is accepted' );
security_assert( cross_site( array( 'HTTP_ORIGIN' => 'https://evil.example' ) ), 'Another site is refused' );
$sandboxed = array(
	'HTTP_ORIGIN'         => 'null',
	'HTTP_SEC_FETCH_SITE' => 'cross-site',
);
security_assert( cross_site( $sandboxed ), 'A sandboxed frame is refused' );
security_assert( cross_site( array( 'HTTP_SEC_FETCH_SITE' => 'cross-site' ) ), 'A cross-site request with no origin is refused' );

$_SERVER = $server;
