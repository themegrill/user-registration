<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regressions for the Patchstack follow-ups: preview capability, upgrade price guard, notice shortcodes.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, Squiz.PHP.Eval.Discouraged, Squiz.Commenting.ClassComment, Squiz.Commenting.FunctionComment, Squiz.Commenting.VariableComment, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.PHP.YodaConditions.NotYoda, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.Formatting.MultipleStatementAlignment, Generic.Classes.DuplicateClassName, WordPress.Security.NonceVerification.Recommended

require __DIR__ . '/bootstrap.php';

function urm_apply_renewal_trial_rule( $details ) {
	return $details;
}

function is_user_logged_in() {
	return true; }
function is_customize_preview() {
	return false; }
function is_admin() {
	return false; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['hooks'][] = $hook; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['hooks'][] = $hook; }

$preview_file = 'includes/class-ur-preview.php';
eval(
	'class UR_Preview_Harness {
		const FORM_PREVIEW_NONCE = "ur_form_preview";
		const EMAIL_PREVIEW_NONCE = "ur_email_preview";
		public static function is_login_preview() { return false; }
		public function deny_preview_access() { throw new RuntimeException( "denied" ); }
		public function enforce_form_preview_post_type() {}
		private static ' . security_function( $preview_file, 'current_user_can_preview' ) . '
		public function edit_form_link() {}
		public function pre_get_posts() {}
		public function template_include() {}
		public function handle_login_preview() {}
		public function form_preview_title() {}
		public function form_preview_content() {}
		public function ur_form_preview_template() {}
		' . security_function( $preview_file, 'init' ) . '
		' . security_function( $preview_file, 'handle_preview' ) . '
		' . security_function( $preview_file, 'handle_email_preview' ) . '
	}'
);

// 1. A logged in visitor without the management capability cannot switch the front end into form preview.
$_GET['ur_preview']  = 'true';
$GLOBALS['caps']     = array();
$GLOBALS['hooks']    = array();
$preview             = new UR_Preview_Harness();
$preview->init();
security_assert( array( 'template_redirect' ) === $GLOBALS['hooks'], 'Only the access denial is registered without manage_user_registration' );
security_assert( ! in_array( 'pre_get_posts', $GLOBALS['hooks'], true ), 'Preview query changes are not registered without manage_user_registration' );

$GLOBALS['hooks'] = array();
$_GET['form_id']  = '1';
$preview->handle_preview();
security_assert( array() === $GLOBALS['hooks'], 'handle_preview() does nothing without manage_user_registration' );

// 2. A manager keeps the preview.
$GLOBALS['caps']  = array( 'manage_user_registration' );
$_GET['_wpnonce'] = 'valid';
$GLOBALS['hooks'] = array();
$preview->init();
security_assert( in_array( 'template_redirect', $GLOBALS['hooks'], true ), 'Managers still get the form preview hooks' );
$GLOBALS['hooks'] = array();
$preview->handle_preview();
security_assert( in_array( 'template_include', $GLOBALS['hooks'], true ), 'Managers still get the preview template' );
unset( $_GET['ur_preview'], $_GET['form_id'] );

// 2b. The email template preview needs the same capability.
$_GET['ur_email_preview'] = 'admin_email';
$GLOBALS['caps']          = array();
$GLOBALS['hooks']         = array();
$preview->init();
security_assert( ! in_array( 'template_include', $GLOBALS['hooks'], true ), 'The email preview is not registered without manage_user_registration' );
$denied = false;
try {
	$preview->handle_email_preview();
} catch ( RuntimeException $e ) {
	$denied = 'denied' === $e->getMessage();
}
security_assert( $denied, 'handle_email_preview() denies access without manage_user_registration' );
$GLOBALS['caps']  = array( 'manage_user_registration' );
$GLOBALS['hooks'] = array();
$preview->init();
security_assert( in_array( 'template_include', $GLOBALS['hooks'], true ), 'Managers still get the email preview' );
unset( $_GET['ur_email_preview'], $_GET['_wpnonce'] );

// 3. The upgrade price never comes from a missing or malformed chargeable_amount.
class MembershipRepository {
	public function get_single_membership_by_ID( $id ) {
		return array( 'meta_value' => wp_json_encode( array( 'amount' => '50', 'type' => 'subscription' ) ) ); }
}
function wp_json_encode( $data ) {
	return json_encode( $data ); }

$payment_file = 'modules/membership/includes/Admin/Services/PaymentService.php';
eval( 'class Payment_Service_Harness { ' . security_function( $payment_file, 'get_payment_data' ) . ' }' );
$payment = new Payment_Service_Harness();

$base = array(
	'membership'                   => 5,
	'upgrade'                      => true,
	'remaining_subscription_value' => 3,
);

security_assert( '12.50' === $payment->get_payment_data( $base + array( 'chargeable_amount' => '12.50' ) )['amount'], 'A server computed upgrade amount is used as given' );
security_assert( '0' === $payment->get_payment_data( $base + array( 'chargeable_amount' => '0' ) )['amount'], 'A fully credited upgrade keeps its zero amount' );
foreach ( array( 'missing' => null, 'negative' => '-5', 'text' => 'abc', 'array' => array( '1' ), 'empty' => '', 'infinite' => '1e309' ) as $label => $bad ) {
	$data = $base;
	if ( null !== $bad ) {
		$data['chargeable_amount'] = $bad; }
	security_assert( '50' === $payment->get_payment_data( $data )['amount'], 'A ' . $label . ' chargeable_amount falls back to the plan price' );
}
$no_credit = $base;
unset( $no_credit['remaining_subscription_value'] );
security_assert( 0 === $payment->get_payment_data( $no_credit + array( 'chargeable_amount' => '10' ) )['remaining_subscription_value'], 'A missing remaining_subscription_value defaults without a notice' );
security_assert( '50' === $payment->get_payment_data( array( 'membership' => 5, 'chargeable_amount' => '1' ) )['amount'], 'Without upgrade the client amount is never read' );

// 4. The logged-in notice passes the display name through ur_escape_shortcodes() before escaping it.
$shortcodes = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-shortcodes.php' );
security_assert( false !== strpos( $shortcodes, '$display_name = ur_escape_shortcodes( ! empty( $user->data->display_name )' ), 'The display name is shortcode escaped before it is printed' );
$ajax_notice = file_get_contents( dirname( __DIR__, 2 ) . '/includes/functions-ur-core.php' );
security_assert( false !== strpos( $ajax_notice, '$display_name = ur_escape_shortcodes( ! empty( $user->data->display_name )' ), 'The AJAX logged-in notice shortcode-escapes the display name' );
$divi_notice = file_get_contents( dirname( __DIR__, 2 ) . '/includes/3rd-party/DiviBuilder/D5/Modules/RegistrationFormModule/RegistrationFormModule.php' );
security_assert( false !== strpos( $divi_notice, '$display_name = ur_escape_shortcodes( ! empty( $user->data->display_name )' ), 'The Divi logged-in notice shortcode-escapes the display name' );
eval( security_function( 'includes/functions-ur-core.php', 'ur_escape_shortcodes' ) );
security_assert( '&#91;urcr_restrict&#93;secret&#91;/urcr_restrict&#93;' === ur_escape_shortcodes( '[urcr_restrict]secret[/urcr_restrict]' ), 'Shortcode brackets in a display name become entities' );

// 5. The tooltip sanitizer ships as its own script so admin my-account can load it without the frontend bundle.
$tooltip_sanitize = dirname( __DIR__, 2 ) . '/assets/js/frontend/ur-tooltip-sanitize.js';
security_assert( is_file( $tooltip_sanitize ), 'ur-tooltip-sanitize.js exists for shared tooltip sanitization' );
security_assert( false !== strpos( file_get_contents( $tooltip_sanitize ), 'function ur_sanitize_tooltip_html' ), 'The shared script defines ur_sanitize_tooltip_html' );
$admin_assets = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ur-admin-assets.php' );
security_assert( false !== strpos( $admin_assets, "wp_register_script( 'ur-tooltip-sanitize'" ), 'Admin registers ur-tooltip-sanitize' );
security_assert( false !== strpos( $admin_assets, "array( 'jquery', 'ur-tooltip-sanitize' )" ), 'Admin ur-my-account depends on ur-tooltip-sanitize' );
$frontend_scripts = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-frontend-scripts.php' );
security_assert( false !== strpos( $frontend_scripts, "'ur-tooltip-sanitize'" ), 'Frontend registers ur-tooltip-sanitize' );
security_assert( false !== strpos( $frontend_scripts, "'sweetalert2', 'ur-tooltip-sanitize'" ), 'Frontend ur-my-account depends on ur-tooltip-sanitize' );
