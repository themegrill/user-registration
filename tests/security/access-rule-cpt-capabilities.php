<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression: the urcr_access_rule post type must not grant native post capabilities to Editors.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.FunctionComment, Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile

require __DIR__ . '/bootstrap.php';

$GLOBALS['registered_args'] = null;

function add_action() {}
function is_blog_installed() {
	return true; }
function post_type_exists() {
	return false; }
function apply_filters( $tag, $value ) {
	return $value; }
function do_action() {}
function esc_html__( $text ) {
	return $text; }
function esc_html_x( $text ) {
	return $text; }
function register_post_type( $type, $args ) {
	$GLOBALS['registered_args'] = $args; }

require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-post-types.php';

URCR_Post_Types::register_post_types();

$caps = $GLOBALS['registered_args']['capabilities'] ?? array();
$must = array(
	'edit_posts',
	'edit_others_posts',
	'edit_private_posts',
	'edit_published_posts',
	'delete_posts',
	'delete_others_posts',
	'delete_private_posts',
	'delete_published_posts',
	'publish_posts',
	'read_private_posts',
	'create_posts',
);

foreach ( $must as $cap ) {
	security_assert( ( $caps[ $cap ] ?? null ) === 'manage_options', "$cap must require manage_options" );
}
security_assert( true === $GLOBALS['registered_args']['map_meta_cap'], 'meta caps must still map to the primitives' );
