<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated REST regressions for restricted Elementor sections; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, Squiz.Commenting.ClassComment, Squiz.Commenting.FunctionComment, Squiz.Commenting.VariableComment, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.PHP.YodaConditions.NotYoda, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.Formatting.MultipleStatementAlignment, Generic.Classes.DuplicateClassName

require __DIR__ . '/bootstrap.php';

class WP_Post {
	public $ID;
	public $post_type = 'page';
	public $post_excerpt;
	public $post_parent = 0;
	public function __construct( $id, $excerpt = '' ) {
		$this->ID           = $id;
		$this->post_excerpt = $excerpt; }
}
class WP_REST_Response {
	private $data;
	public function __construct( $data ) {
		$this->data = $data; }
	public function get_data() {
		return $this->data; }
	public function set_data( $data ) {
		$this->data = $data; }
}
class WP_REST_Request {
	private $context;
	public function __construct( $context = 'view' ) {
		$this->context = $context; }
	public function get_param( $key ) {
		return 'context' === $key ? $this->context : null; }
}
function add_action( $hook, $callback ) {}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
function get_post_types( $args ) {
	return array(); }
function apply_filters( $hook, $value, ...$args ) {
	return $value; }
function urcr_is_content_access_granted( $post ) {
	return ! in_array( $post->ID, $GLOBALS['restricted'], true ); }
function urcr_is_elementor_section_denied( $post ) {
	return in_array( $post->ID, $GLOBALS['elementor_denied'], true ); }

require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-rest-restriction.php';

$GLOBALS['restricted']       = array( 3 );
$GLOBALS['elementor_denied'] = array( 1, 2, 3 );

/** Run a post through the REST filter. */
function rest_page( $post, $context = 'view' ) {
	$data = array(
		'id'      => $post->ID,
		'title'   => array( 'rendered' => 'Public title' ),
		'content' => array(
			'rendered'  => '<p>SECRET_SECTION</p>',
			'protected' => false,
		),
		'excerpt' => array(
			'rendered'  => '<p>SECRET_SECTION</p>',
			'protected' => false,
		),
	);
	return URCR_REST_Restriction::restrict_response( new WP_REST_Response( $data ), $post, new WP_REST_Request( $context ) )->get_data(); }

// 1. A readable page with a restricted Elementor section the visitor cannot read loses its body copy.
$page = rest_page( new WP_Post( 1 ) );
security_assert( '' === $page['content']['rendered'] && true === $page['content']['protected'], 'Restricted section text is removed from content.rendered' );
security_assert( '' === $page['excerpt']['rendered'], 'Restricted section text is removed from the auto generated excerpt' );
security_assert( 'Public title' === $page['title']['rendered'] && 1 === $page['id'], 'Other fields of the page are untouched' );

// 2. A hand written excerpt is the author's choice and stays.
$page = rest_page( new WP_Post( 2, 'Hand written teaser' ) );
security_assert( '' === $page['content']['rendered'], 'The body is still removed when the excerpt is hand written' );
security_assert( '<p>SECRET_SECTION</p>' === $page['excerpt']['rendered'], 'A hand written excerpt is left as authored' );

// 3. A visitor who may read every section keeps the full response.
$GLOBALS['elementor_denied'] = array();
$page                        = rest_page( new WP_Post( 1 ) );
security_assert( '<p>SECRET_SECTION</p>' === $page['content']['rendered'] && false === $page['content']['protected'], 'Readers of the restricted section keep the content' );

// 4. The edit context needs the edit capability and the block editor reads content.raw from it.
$GLOBALS['elementor_denied'] = array( 1 );
security_assert( '<p>SECRET_SECTION</p>' === rest_page( new WP_Post( 1 ), 'edit' )['content']['rendered'], 'The edit context is not blanked' );

// 5. A fully restricted post keeps its existing redaction.
$GLOBALS['elementor_denied'] = array( 3 );
$page                        = rest_page( new WP_Post( 3 ) );
security_assert( '' === $page['content']['rendered'] && true === $page['content']['protected'] && '' === $page['excerpt']['rendered'], 'A fully restricted post is still redacted' );

// 6. A readable WooCommerce product with a denied Elementor section loses its plain string description.
$GLOBALS['elementor_denied'] = array( 9 );
$product                     = new WP_Post( 9 );
$product->post_type          = 'product';
$product->post_parent        = 0;
$response                    = URCR_REST_Restriction::restrict_response( new WP_REST_Response( array( 'id' => 9, 'description' => 'SECRET_SECTION', 'sku' => 'A1' ) ), $product, new WP_REST_Request() )->get_data();
security_assert( '' === $response['description'] && 'A1' === $response['sku'], 'A readable product loses the restricted section text but keeps its other fields' );
$GLOBALS['elementor_denied'] = array();
$response                    = URCR_REST_Restriction::restrict_response( new WP_REST_Response( array( 'id' => 9, 'description' => 'PUBLIC' ) ), $product, new WP_REST_Request() )->get_data();
security_assert( 'PUBLIC' === $response['description'], 'A product without a denied section keeps its description' );
