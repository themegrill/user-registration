<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test double shares this file.
/**
 * Regression: every AI ability that changes or deletes data is refused without the right permission, is hidden while
 * its area is below its level, only takes the input it declares, and waits for a confirmation when it is risky.
 * A refused call is written to the activity log. Covers the built-in areas and the Content rules module area.
 *
 * Runs the real `UR_Abilities`, `UR_Abilities_Access`, `UR_Abilities_Safety`, `UR_Abilities_Activity` and
 * `URCR_Abilities` classes with WordPress test doubles; no live site or database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

require __DIR__ . '/bootstrap.php';

require __DIR__ . '/abilities-bootstrap.php';

class UR_Abilities_Data {
	public static function __callStatic( $name, $args ) {
		return array();
	}
}

class Addon_Abilities {
	public static $runs = 0;

	public static function allowed() {
		return true;
	}

	public static function run() {
		++self::$runs;
		return array( 'ok' => true );
	}

	public static function preview() {
		return 'This would change something.';
	}
}

$registered = array();
$filters    = array();
$options    = array( 'user_registration_enable_abilities' => 'yes' );
$transients = array();
$caps       = array();
$user_id    = 7;
$counter    = 0;
$rule_posts = array();

function add_action() {}
function add_filter( $hook, $callback ) {
	$GLOBALS['filters'][ $hook ][] = $callback;
}
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function ur_option_checked( $name ) {
	return 'yes' === ( $GLOBALS['options'][ $name ] ?? 'no' );
}
function ur_check_module_activation() {
	return true;
}
function ur_get_license_plan() {
	return (object) array( 'item_plan' => 'professional' );
}
function ur_utm_url( $url ) {
	return $url;
}
function wp_json_encode( $value ) {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This is the wp_json_encode() double.
}
function get_current_user_id() {
	return $GLOBALS['user_id'];
}
function wp_generate_password() {
	return str_pad( (string) ++$GLOBALS['counter'], 32, 'a', STR_PAD_LEFT );
}
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['transients'][ $key ] = array( $value, $ttl );
}
function get_transient( $key ) {
	return $GLOBALS['transients'][ $key ][0] ?? false;
}
function delete_transient( $key ) {
	$had = isset( $GLOBALS['transients'][ $key ] );
	unset( $GLOBALS['transients'][ $key ] );

	return $had;
}
function wp_register_ability( $name, $args ) {
	$GLOBALS['registered'][ $name ] = $args;
}
function get_post( $id ) {
	return $GLOBALS['rule_posts'][ $id ] ?? null;
}
function wp_list_pluck( $items, $field ) {
	return array_map(
		function ( $item ) use ( $field ) {
			return is_array( $item ) ? ( $item[ $field ] ?? null ) : null;
		},
		(array) $items
	);
}
function urcr_is_access_rule_enabled( $rule ) {
	return isset( $rule['enabled'] ) && true === $rule['enabled'];
}

require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities.php';
require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-activity.php';
require __DIR__ . '/abilities-activity-stubs.php';
if ( ! function_exists( 'ur_string_to_bool' ) ) {
	function ur_string_to_bool( $value ) {
		return true === $value || in_array( $value, array( 'yes', '1', 1, 'true', 'on' ), true );
	}
}
require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-access.php';
require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-safety.php';
require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-abilities.php';

/**
 * Choose every module, with changes allowed or not, and register the abilities again.
 *
 * @param string $level off, read, write or delete.
 * @return array Registered abilities keyed by name.
 */
function register_at( $level ) {
	$GLOBALS['options'][ UR_Abilities_Access::MODULES_OPTION ] = 'off' === $level ? array() : array_keys( UR_Abilities::get_areas() );
	$GLOBALS['options'][ UR_Abilities_Access::WRITE_OPTION ]   = in_array( $level, array( 'write', 'delete' ), true ) ? 'yes' : 'no';
	$GLOBALS['registered'] = array();
	UR_Abilities::register_abilities();
	return $GLOBALS['registered'];
}

// Every level of every area, built-in and from the Content rules module.
$levels = array();
foreach ( UR_Abilities::get_areas() as $slug => $area ) {
	foreach ( $area['abilities'] as $name => $ability ) {
		$levels[ 'user-registration/' . $name ] = array( $slug, UR_Abilities::level( $ability ), $ability );
	}
}
$changing = array_filter(
	$levels,
	function ( $entry ) {
		return 'read' !== $entry[1];
	}
);
security_assert( isset( $levels['user-registration/create-content-rule'], $levels['user-registration/update-setting'], $levels['user-registration/set-form-layout'] ), 'The new areas and abilities are part of the registration' );
security_assert( isset( $levels['user-registration/set-form-status'], $levels['user-registration/embed-form'], $levels['user-registration/set-field-conditional-logic'] ) && 'delete' === $levels['user-registration/trash-form'][1], 'Forms can be published, added to a page, given conditional logic and trashed' );

// Allow changes hides every changing ability until it is on.
$at_off    = register_at( 'off' );
$at_read   = register_at( 'read' );
$at_write  = register_at( 'write' );
$at_delete = register_at( 'delete' );
security_assert( array() === $at_off, 'No module chosen hides every ability' );
foreach ( $changing as $name => $entry ) {
	$refused = isset( $at_read[ $name ] ) ? $at_read[ $name ]['permission_callback']( array() ) : null;
	security_assert( is_wp_error( $refused ) && 'ur_abilities_changes_off' === $refused->get_error_code(), $name . ' says changes are off while they are not allowed' );
	security_assert( isset( $at_write[ $name ] ), $name . ' is there once changes are allowed' );
	security_assert( isset( $at_delete[ $name ] ), $name . ' is there once changes are allowed, deleting included' );
}

// Without the screen's permission, every changing ability is refused, and the refusal is logged.
$GLOBALS['caps'] = array();
foreach ( $changing as $name => $entry ) {
	$before  = count( ur_get_logger()->lines );
	$allowed = $at_delete[ $name ]['permission_callback'](
		array(
			'id'      => 5,
			'form_id' => 5,
		)
	);
	security_assert( true !== $allowed, $name . ' is refused for a user without the permission its screen asks for' );
	$line = end( ur_get_logger()->lines );
	security_assert( count( ur_get_logger()->lines ) === $before + 1 && 'warning' === $line[0] && false !== strpos( $line[1], 'refused' ), $name . ' writes a refused call to the activity log' );
}

// Input is strict: unknown fields are refused, and what an ability needs is declared.
foreach ( $changing as $name => $entry ) {
	$schema = $at_delete[ $name ]['input_schema'];
	security_assert( 'object' === $schema['type'] && false === $schema['additionalProperties'], $name . ' refuses input fields it does not declare' );
	foreach ( (array) $schema['required'] as $field ) {
		security_assert( isset( $schema['properties'][ $field ] ), $name . ' declares its required field ' . $field );
	}
}

// Risky abilities wait for a confirmation. Every delete is risky.
$risky = array( 'remove-form-field', 'update-form-settings', 'approve-member', 'deny-member', 'delete-member', 'assign-membership', 'extend-subscription', 'cancel-subscription', 'delete-subscription', 'delete-membership', 'delete-membership-group', 'create-membership', 'update-membership', 'create-membership-group', 'update-membership-group', 'disable-module', 'update-setting', 'create-content-rule', 'update-content-rule', 'set-content-rule-status', 'trash-content-rule' );
foreach ( $changing as $name => $entry ) {
	if ( 'delete' === $entry[1] || in_array( substr( $name, strlen( 'user-registration/' ) ), $risky, true ) ) {
		security_assert( ! empty( $entry[2]['confirm'] ) && isset( $at_delete[ $name ]['input_schema']['properties']['confirm_token'] ), $name . ' waits for a confirmation code' );
		security_assert( isset( $at_delete[ $name ]['output_schema']['oneOf'] ), $name . ' can answer with a preview instead of running' );
	}
}

// A per-request confirmation only stops the risky requests of an ability.
add_filter(
	'user_registration_ability_areas',
	function ( $areas ) {
		$areas['addon'] = array(
			'label'     => 'Addon',
			'abilities' => array(
				'addon-switch' => array(
					'label'       => 'Switch',
					'description' => 'Switch something on or off.',
					'level'       => 'write',
					'input'       => array( 'on' => array( 'type' => 'boolean' ) ),
					'output'      => UR_Abilities::object_schema( array( 'ok' => array( 'type' => 'boolean' ) ) ),
					'permission'  => array( 'Addon_Abilities', 'allowed' ),
					'execute'     => array( 'Addon_Abilities', 'run' ),
					'confirm'     => function ( $input ) {
						return ! empty( $input['on'] );
					},
					'preview'     => array( 'Addon_Abilities', 'preview' ),
				),
			),
		);
		return $areas;
	}
);
$switch = register_at( 'delete' )['user-registration/addon-switch']['execute_callback'];
$off    = $switch( array( 'on' => false ) );
security_assert( 1 === Addon_Abilities::$runs && true === $off['ok'], 'A request the check calls safe runs straight away' );
$on = $switch( array( 'on' => true ) );
security_assert( 1 === Addon_Abilities::$runs && true === $on['needs_confirmation'], 'A request the check calls risky only gets a preview' );
$confirmed = $switch( array( 'on' => true ) + array( 'confirm_token' => $on['confirm_token'] ) );
security_assert( 2 === Addon_Abilities::$runs && true === $confirmed['ok'], 'The risky request runs once it is confirmed' );

// Content rules ask for a confirmation by effect: when the rule is on after the change, or was on before it.
$whole_site = array( array( 'type' => 'whole_site' ) );
$one_page   = array(
	array(
		'type'   => 'wp_pages',
		'values' => array( 2 ),
	),
);
security_assert( true === URCR_Abilities::needs_confirmation( array( 'targets' => $whole_site ) ), 'A new whole-site rule needs a confirmation' );
security_assert( true === URCR_Abilities::needs_confirmation( array( 'targets' => $one_page ) ), 'A new rule for one page needs a confirmation too' );
$GLOBALS['rule_posts'][42] = (object) array(
	'post_type'    => 'urcr_access_rule',
	'post_status'  => 'publish',
	'post_content' => wp_json_encode(
		array(
			'enabled'         => false,
			'target_contents' => $whole_site,
		)
	),
);
security_assert( true === URCR_Abilities::needs_confirmation( array( 'id' => 42, 'enabled' => true ) ), 'Switching a rule on needs a confirmation' );
security_assert( false === URCR_Abilities::needs_confirmation( array( 'id' => 42, 'enabled' => false ) ), 'Switching a rule that is already off, off again, runs straight away' );
security_assert( false === URCR_Abilities::needs_confirmation( array( 'id' => 42, 'targets' => $one_page ) ), 'Changing a switched-off rule runs straight away' );
$GLOBALS['rule_posts'][43] = (object) array(
	'post_type'    => 'urcr_access_rule',
	'post_status'  => 'publish',
	'post_content' => wp_json_encode(
		array(
			'enabled'         => true,
			'target_contents' => $whole_site,
		)
	),
);
security_assert( true === URCR_Abilities::needs_confirmation( array( 'id' => 43, 'enabled' => false ) ), 'Switching a rule that is on off needs a confirmation, it can open the site up' );
security_assert( true === URCR_Abilities::needs_confirmation( array( 'id' => 43, 'targets' => $one_page ) ), 'Changing a rule that is on needs a confirmation' );

// Settings and deletes live in a class that is stubbed here, so these read its source.
$data_php = abilities_data_source();
security_assert( preg_match( "/LOCKED_SETTING_TABS = array\([^)]*'payment'/", $data_php ), 'The Payment tab is never changed by AI' );
security_assert( false !== strpos( $data_php, 'return ! in_array( $id, $safe, true ) || in_array( $id, $risky, true );' ) && false === strpos( $data_php, "strpos( \$id, 'role' )" ), 'Every setting shows a preview unless it is on the harmless list, not by name' );
security_assert( preg_match( "/SAFE_SETTINGS = array\(\);/", $data_php ), 'The harmless list starts empty' );
// A form and a rule are JSON in the post content, which the HTML filter for the AI user breaks when a label holds a link.
$forms_php = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-forms.php' );
$rules_php = file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-abilities.php' );
$common    = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-common.php' );
security_assert( false !== strpos( $common, 'kses_remove_filters()' ) && false !== strpos( $common, 'kses_init_filters()' ) && false !== strpos( $common, 'finally {' ), 'The helper turns the HTML filter off for one save and always turns it back on' );
security_assert( 1 === preg_match( '/save_without_html_filter\(\s*function \(\) use \( \$form \) \{\s*UR_AJAX::save_form_data\(/', $forms_php ) && 1 === preg_match( '/save_without_html_filter\(\s*function \(\) use \( \$title, \$slug \) \{\s*return UR\(\)->form->create\(/', $forms_php ), 'Saving a form field and creating a form from a template both leave the HTML filter off' );
security_assert( false !== strpos( $rules_php, 'save_without_html_filter(' ) && false === strpos( $rules_php, 'kses_remove_filters' ), 'A content rule is saved through the same helper' );
$guard_php = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-guard.php' );
security_assert( false !== strpos( $guard_php, 'user_can( $user, ' . chr( 39 ) . 'manage_options' . chr( 39 ) . ' )' ) && false !== strpos( $guard_php, 'You cannot delete an administrator.' ) && false !== strpos( $data_php, "assert_not_protected_user( \$users[0], 'delete' )" ), 'Deleting an administrator is refused by the central guard, like approve and deny' );

// No ability may declare an admin right in its caps: the AI user is lent every declared right, so it would pass every
// per-object check, including the guards that keep plan abilities from changing roles.
foreach ( array( '/includes/class-ur-abilities.php', '/modules/content-restriction/class-urcr-abilities.php' ) as $abilities_file ) {
	preg_match_all( "/'caps'\s*=>\s*array\(([^)]*)\)/", file_get_contents( dirname( __DIR__, 2 ) . $abilities_file ), $declared );
	security_assert( ! preg_match( '/promote_users|manage_options|install_plugins/', implode( ' ', $declared[1] ) ), $abilities_file . ' declares no admin right in caps' );
}

// A plan update that fails to sync with Stripe puts the plan back. The service needs a live site, so this reads its source.
$plan_php = file_get_contents( dirname( __DIR__, 2 ) . '/modules/membership/includes/Admin/Services/MembershipService.php' );
security_assert( 2 === substr_count( $plan_php, '$this->restore_plan( $before );' ), 'Both Stripe failures, an answer without success and an exception, put the plan back' );
security_assert( 1 === preg_match( '/snapshot_plan\( \$data \);\s+\$updated_id = wp_insert_post\(/', $plan_php ), 'The plan is remembered right before it is saved' );

// The Content rules area is always listed. The rules engine and the restriction load without the module, and every
// membership keeps a rule, so a site with the module off still has rules the AI should see.
$urcr_php = file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-abilities.php' );
security_assert( false === strpos( $urcr_php, "ur_check_module_activation( 'content-restriction' )" ), 'The Content rules area does not wait for the Content Restriction module' );

// A custom message goes on the rule itself. The site-wide restriction message changes only when the person asks for that.
$urcr_text = str_replace( "\r\n", "\n", file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-abilities.php' ) );
$core_text = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities.php' );
security_assert( 3 === substr_count( $urcr_text, 'site-wide restriction message' ), 'The message field and both rule abilities say a custom message is the rule\'s own' );
security_assert( false !== strpos( $core_text, 'user_registration_content_restriction_message' ) && false !== strpos( $core_text, 'only change the site-wide content restriction message' ) || false !== strpos( $core_text, 'Only change the site-wide content restriction message' ), 'The setting ability says to change the site-wide message only when asked' );

// A rule whose saved content cannot be read is never rebuilt from nothing. That would wipe its conditions and targets and
// switch it off. Content saved with extra slashes is still read.
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $value ) {
		return $value;
	}
}
$whole = wp_json_encode(
	array(
		'enabled'         => true,
		'access_control'  => 'restrict',
		'target_contents' => array( array( 'type' => 'wp_pages', 'value' => array( '2' ) ) ),
		'actions'         => array( array( 'type' => 'message', 'message' => 'old', 'access_control' => 'restrict' ) ),
	)
);
$GLOBALS['rule_posts'][44] = (object) array(
	'post_type'    => 'urcr_access_rule',
	'post_status'  => 'publish',
	'post_content' => addslashes( $whole ),
);
$GLOBALS['rule_posts'][45] = (object) array(
	'post_type'    => 'urcr_access_rule',
	'post_status'  => 'publish',
	'post_content' => 'not json at all',
);
$content_for = new ReflectionMethod( 'URCR_Abilities', 'content_for' );
$content_for->setAccessible( true );
$new_action = array( 'type' => 'message', 'message' => 'Custom text' );
$kept       = $content_for->invoke( null, array( 'id' => 44, 'action' => $new_action ) );
security_assert( is_array( $kept ) && true === $kept['enabled'] && 'restrict' === $kept['access_control'] && 'wp_pages' === $kept['target_contents'][0]['type'] && 'Custom text' === $kept['actions'][0]['message'], 'A rule saved with extra slashes keeps its targets and its state when only the message changes' );
$refused = $content_for->invoke( null, array( 'id' => 45, 'action' => $new_action ) );
security_assert( is_wp_error( $refused ), 'A rule that cannot be read is refused instead of being rebuilt from an empty one' );

// A rule that cannot be read is repaired only by giving the whole rule, and it comes back switched off.
$repaired = $content_for->invoke(
	null,
	array(
		'id'         => 45,
		'access'     => 'restrict',
		'conditions' => array(),
		'targets'    => array( array( 'type' => 'wp_pages', 'values' => array( 2 ) ) ),
		'action'     => $new_action,
	)
);
security_assert( is_array( $repaired ) && false === $repaired['enabled'] && 'wp_pages' === $repaired['target_contents'][0]['type'] && 'Custom text' === $repaired['actions'][0]['message'], 'Giving the whole rule repairs one that cannot be read, and it comes back switched off' );

// The rule is stored as JSON. The HTML filter for a user without unfiltered_html, the AI user, rewrites quotes in an HTML
// message and breaks it, so the rules API runs without that filter and the message is cleaned by wp_kses_post() instead.
$urcr_src = str_replace( "\r\n", "\n", file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-abilities.php' ) );
security_assert( false !== strpos( $urcr_src, 'UR_Abilities_Common::save_without_html_filter(' ) && false !== strpos( $urcr_src, "array( 'URCR_Content_Access_Rules', \$method )" ) && false !== strpos( file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-common.php' ), "has_filter( 'content_save_pre', 'wp_filter_post_kses' )" ), 'The rules API saves without the HTML filter, and puts it back afterwards' );
security_assert( false !== strpos( $urcr_src, "wp_kses_post( \$action['message'] ?? '' )" ), 'The message is still cleaned with wp_kses_post()' );

// Buttons in a restriction message are the existing smart tags, not links.
$urcr_tags = str_replace( "\r\n", "\n", file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-abilities.php' ) );
security_assert( 3 === substr_count( $urcr_tags, '{{sign_up}} and {{log_in}}' ) && false !== strpos( $urcr_tags, 'text="Join now"' ), 'The message field and both rule abilities point to the sign up and log in smart tags and say not to write links' );

function get_post_meta( $id, $key ) {
	return $GLOBALS['post_meta'][ $key ] ?? '';
}
function get_posts( $args = array() ) {
	$type = $args['post_type'] ?? '';
	if ( 'user_registration' === $type ) {
		return array( 2 );
	}
	return 'ur_pro_popup' === $type ? ( $GLOBALS['popups'] ?? array() ) : ( $GLOBALS['access_rules'] ?? array() );
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return (string) $value;
	}
}

// Form guards: no conditional logic on the account fields, no shortcode on builder pages, widgets count as "in use".
$forms_file   = 'includes/class-ur-abilities-forms.php';
$actions_file = 'includes/class-ur-abilities-form-actions.php';

// phpcs:ignore Squiz.PHP.Eval.Discouraged
eval(
	'class UserRegistrationConditionalLogic {}'
	. 'class Form_Guard_Harness {'
	. 'private static function form_layout() { return array( "rows" => array( array( array( (object) array( "field_key" => $GLOBALS["field_key"] ) ) ) ) ); }'
	. 'private static function find_field() { return array( 0, 0, 0 ); }'
	. 'private static function field_names() { return array( "other" ); }'
	. 'private static function form() { return (object) array( "ID" => 1, "post_status" => "publish" ); }'
	. 'private static function choices() { return $GLOBALS["choices"] ?? array(); }'
	. 'private static function shows_form( $content ) { return "" !== $content; }'
	. 'public static ' . security_function( $forms_file, 'conditional_logic_change' )
	. 'public static ' . security_function( $actions_file, 'embed_target' )
	. 'public static ' . security_function( $actions_file, 'unused_form' )
	. '}'
);

$rule = array(
	'form_id'    => 1,
	'field_name' => 'target',
	'rules'      => array(
		array(
			'field_name' => 'other',
			'operator'   => 'not_empty',
		),
	),
);
foreach ( array( 'user_email', 'user_pass', 'user_login', 'user_confirm_password' ) as $field_key ) {
	$GLOBALS['field_key'] = $field_key;
	security_assert( is_wp_error( Form_Guard_Harness::conditional_logic_change( $rule ) ), $field_key . ' takes no conditional logic' );
}
$GLOBALS['field_key'] = 'text';
security_assert( ! is_wp_error( Form_Guard_Harness::conditional_logic_change( $rule ) ), 'Another field takes conditional logic' );

$GLOBALS['choices'] = array( 'NP', 'IN' );
$country_rule       = $rule;

$country_rule['rules'][0] = array(
	'field_name' => 'other',
	'operator'   => 'is',
	'value'      => 'Nepal',
);
security_assert( is_wp_error( Form_Guard_Harness::conditional_logic_change( $country_rule ) ), 'A value the form never sends is refused' );
unset( $GLOBALS['choices'] );

$GLOBALS['rule_posts'][5] = (object) array(
	'ID'          => 5,
	'post_type'   => 'page',
	'post_status' => 'publish',
	'post_title'  => 'Join',
);
$GLOBALS['caps']          = array( 'edit_post' );
$GLOBALS['post_meta']     = array( '_elementor_edit_mode' => 'builder' );
$embed                    = array(
	'form_id' => 1,
	'page_id' => 5,
);
$refused                  = Form_Guard_Harness::embed_target( $embed );
security_assert( is_wp_error( $refused ) && 'ur_abilities_page_builder' === $refused->get_error_code(), 'A page builder page is refused' );

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.
$GLOBALS['wpdb']    = new class() {
	public $posts = 'wp_posts';
	public function __call( $name, $args ) {
		return 'get_results' === $name ? array() : $args[0];
	}
};
$GLOBALS['options'] = array( 'widget_block' => array( 2 => array( 'content' => '[user_registration_form id="1"]' ) ) );
$used               = Form_Guard_Harness::unused_form( (object) array( 'ID' => 1 ) );
security_assert( is_wp_error( $used ) && 'ur_abilities_form_in_use' === $used->get_error_code(), 'A form shown in a widget is in use' );

$GLOBALS['options'] = array();
$GLOBALS['popups']  = array(
	(object) array(
		'post_title'   => 'Join popup',
		'post_content' => '{"popup_type":"registration","popup_status":"1","form":"1"}',
	),
);
$used               = Form_Guard_Harness::unused_form( (object) array( 'ID' => 1 ) );
security_assert( is_wp_error( $used ) && 'ur_abilities_form_in_use' === $used->get_error_code(), 'A form used by a popup is in use' );
security_assert( ! is_wp_error( Form_Guard_Harness::unused_form( (object) array( 'ID' => 4 ) ) ), 'A popup for another form does not block' );

$GLOBALS['popups']  = array();
$GLOBALS['options'] = array( 'user_registration_woocommerce_settings_form' => 1 );
$used               = Form_Guard_Harness::unused_form( (object) array( 'ID' => 1 ) );
security_assert( is_wp_error( $used ), 'The WooCommerce checkout form is in use' );
$GLOBALS['options']      = array();
$GLOBALS['access_rules'] = array(
	(object) array(
		'post_title'   => 'Members only',
		'post_content' => '{"actions":[{"type":"ur-form","ur_form":"1"}]}',
	),
);
$used                    = Form_Guard_Harness::unused_form( (object) array( 'ID' => 1 ) );
security_assert( is_wp_error( $used ), 'A form shown by a content rule is in use' );

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Test double.
	}
}
eval( 'class Choices_Harness { public static ' . security_function( $forms_file, 'choices' ) . '}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Runs the real method body.
$options = array(
	(object) array(
		'label' => 'Small',
		'value' => '5',
	),
	'Plain',
);
$priced  = (object) array( 'general_setting' => (object) array( 'options' => $options ) );
security_assert( array( '5', 'Plain' ) === Choices_Harness::choices( $priced ), 'Choices are the values the form submits' );
$image = (object) array(
	'general_setting' => (object) array(
		'image_choice'  => '1',
		'image_options' => array( array( 'label' => 'Cat' ), array( 'label' => 'Dog' ) ),
	),
);
security_assert( array( '0', '1' ) === Choices_Harness::choices( $image ), 'Image choices are listed by option number' );
security_assert( array( 'checked', 'unchecked' ) === Choices_Harness::choices( (object) array( 'field_key' => 'privacy_policy' ) ), 'A consent box sends checked or unchecked' );

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
$sale = static function ( $key ) {
	return (object) array(
		'field_key'       => $key,
		'general_setting' => (object) array(
			'selling_price' => '1',
			'image_choice'  => 'multiple_choice' === $key ? '1' : '',
			'options'       => array(
				(object) array(
					'label'      => 'Gold',
					'value'      => '20',
					'sell_value' => '9.99',
				),
			),
		),
	);
};
security_assert( array( '9.99' ) === Choices_Harness::choices( $sale( 'multiple_choice' ) ), 'Priced choices list the selling price, images or not' );
security_assert( array( '9' ) === Choices_Harness::choices( $sale( 'subscription_plan' ) ), 'Subscription Plan drops the decimals' );

eval( 'class Block_Harness { public static ' . security_function( $actions_file, 'has_form_block' ) . '}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Runs the real method body.
$selector = array(
	array(
		'blockName'   => 'user-registration/form-selector',
		'attrs'       => array( 'formId' => '5' ),
		'innerBlocks' => array(),
	),
);
security_assert( Block_Harness::has_form_block( $selector, 5 ), 'The Form Selector block counts as showing the form' );

// The search itself has to return a Form Selector page, not only recognise one.
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.
$GLOBALS['wpdb']         = new class() {
	public $posts = 'wp_posts';
	public function esc_like( $text ) {
		return $text; }
	public function prepare( $sql, ...$likes ) {
		return $likes; }
	public function get_results( $likes ) {
		$content = '<!-- wp:user-registration/form-selector {"formId":"5"} /-->';

		foreach ( $likes as $like ) {
			if ( false !== strpos( $content, trim( $like, '%' ) ) ) {
				return array(
					(object) array(
						'post_title'   => 'Old page',
						'post_content' => $content,
					),
				);
			}
		}

		return array();
	}
};
$GLOBALS['options']      = array();
$GLOBALS['popups']       = array();
$GLOBALS['access_rules'] = array();
security_assert( is_wp_error( Form_Guard_Harness::unused_form( (object) array( 'ID' => 5 ) ) ), 'A Form Selector page is found' );

