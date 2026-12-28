<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated search and feed total regressions; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting.ClassComment, Squiz.Commenting.FunctionComment, Squiz.Commenting.VariableComment, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.PHP.YodaConditions.NotYoda, Generic.Formatting.MultipleStatementAlignment, Generic.Classes.DuplicateClassName

require __DIR__ . '/bootstrap.php';

class WP_Query {
	public $posts      = array();
	public $query_vars = array();
	public $flags      = array();
	public function __construct( $args = array() ) {
		if ( ! empty( $GLOBALS['scan_throws'] ) && isset( $args['fields'] ) ) {
			throw new RuntimeException( 'scan failed' );
		}
		if ( isset( $args['fields'] ) ) {
			$GLOBALS['scans'][] = $args;
			$this->posts        = $GLOBALS['matching_posts'];
		} else {
			$this->query_vars = $args;
		}
	}
	public function is_search() {
		return ! empty( $this->flags['search'] ); }
	public function is_feed() {
		return ! empty( $this->flags['feed'] ); }
	public function is_comment_feed() {
		return ! empty( $this->flags['comment_feed'] ); }
	public function get( $var ) {
		return $this->query_vars[ $var ] ?? ''; }
	public function set( $var, $value ) {
		$this->query_vars[ $var ] = $value; }
}
function add_action( $hook, $callback ) {}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
function wp_doing_ajax() {
	return ! empty( $GLOBALS['doing_ajax'] ); }
function is_admin() {
	return ! empty( $GLOBALS['is_admin'] ); }
function get_current_user_id() {
	return 7; }
function ur_string_to_bool( $value ) {
	return (bool) $value; }
function is_super_admin() {
	return false; }
function _prime_post_caches( $ids, $terms = true, $meta = true ) {}
function wp_using_ext_object_cache() {
	return true; }
function urcr_has_restriction_source() {
	return true; }
function urcr_is_content_access_granted( $post_id ) {
	return ! in_array( (int) $post_id, $GLOBALS['restricted_posts'], true ); }

$GLOBALS['options']['user_registration_content_restriction_enable'] = true;
$GLOBALS['restricted_posts'] = array( 2, 4 );
$GLOBALS['matching_posts']   = array( 1, 2, 3, 4 );

require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-rest-restriction.php';
require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-syndication-restriction.php';

function listing( $flags, $vars = array( 's' => 'secret' ) ) {
	$query             = new WP_Query( $vars );
	$query->flags      = $flags;
	$GLOBALS['scans']  = array();
	URCR_Syndication_Restriction::exclude_restricted_posts( $query );
	return $query;
}

$query = listing( array( 'search' => true ) );
security_assert( array( 2, 4 ) === $query->get( 'post__not_in' ), 'A search query excludes restricted posts so its total cannot count them' );
security_assert( 1 === count( $GLOBALS['scans'] ) && 'secret' === $GLOBALS['scans'][0]['s'], 'The scan runs once with the visitor search' );

$query = listing( array( 'feed' => true ), array() );
security_assert( array( 2, 4 ) === $query->get( 'post__not_in' ), 'A feed query excludes restricted posts' );

$query = listing( array( 'search' => true ), array( 'post__in' => array( 1, 2 ) ) );
security_assert( array( 1 ) === $query->get( 'post__in' ), 'An include list is trimmed because post__not_in would be ignored' );

$query = listing( array() );
security_assert( ! isset( $query->query_vars['post__not_in'] ) && ! $GLOBALS['scans'], 'An archive or single query is left alone' );

$query = listing( array( 'feed' => true, 'comment_feed' => true ) );
security_assert( ! isset( $query->query_vars['post__not_in'] ) && ! $GLOBALS['scans'], 'A comment feed has its own filter and is left alone' );

$GLOBALS['is_admin'] = true;
$query               = listing( array( 'search' => true ) );
security_assert( ! isset( $query->query_vars['post__not_in'] ), 'Admin searches are left alone' );
$GLOBALS['doing_ajax'] = true;
$query                  = listing( array( 'search' => true ) );
security_assert( array( 2, 4 ) === $query->get( 'post__not_in' ), 'A search run through admin-ajax for the front end is still excluded' );
$GLOBALS['doing_ajax'] = false;
$GLOBALS['is_admin']   = false;

// A scan that throws must not leave the re-entrancy guard on, or every later search would skip the exclusion.
$GLOBALS['scan_throws'] = true;
try {
	listing( array( 'search' => true ) );
} catch ( RuntimeException $e ) {
	$GLOBALS['scan_throws'] = false;
}
$query = listing( array( 'search' => true ) );
security_assert( array( 2, 4 ) === $query->get( 'post__not_in' ), 'A failed scan does not disable the exclusion for later queries' );

define( 'REST_REQUEST', true );
$query = listing( array( 'search' => true ) );
security_assert( ! isset( $query->query_vars['post__not_in'] ) && ! $GLOBALS['scans'], 'REST queries are excluded by the REST controller, so they are not scanned twice' );
