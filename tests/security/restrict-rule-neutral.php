<?php
/**
 * Regression: a Restrict rule the visitor does not match must not cancel another rule on the same content, and a site
 * that may rely on the old handling keeps it until an admin switches.
 *
 * Runs the real rule decisions and the real one-time upgrade decision; no live site or database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged

require __DIR__ . '/bootstrap.php';

function urcr_is_access_rule_enabled( $rule ) {
	return $rule['enabled'];
}
function urcr_is_action_specified( $rule ) {
	return ! empty( $rule['actions'] );
}
function urcr_is_access_rule_evaluable( $rule ) {
	return ! empty( $rule['enabled'] );
}
function urcr_is_target_post() {
	return true;
}
function urcr_is_allow_access( $logic_map ) {
	return $logic_map['conditions'][0];
}
function urcr_get_published_access_rules() {
	return $GLOBALS['rules'];
}
function get_posts() {
	return $GLOBALS['rules'];
}
function wp_list_pluck( $items, $key ) {
	return array_column( $items, $key );
}
function add_option( $key, $value ) {
	$GLOBALS['options'][ $key ] = $value;
}

foreach ( array( 'urcr_is_rule_neutral', 'urcr_uses_legacy_restrict_rules', 'urcr_find_deciding_rule', 'urcr_resolve_access_rules' ) as $name ) {
	eval( security_function( 'modules/content-restriction/functions-urcr-core.php', $name ) );
}

eval( 'class RestrictRulesInstallRunner { public static ' . security_function( 'includes/class-ur-install.php', 'maybe_keep_legacy_restrict_rules' ) . ' }' );

/**
 * Load the rules under test.
 *
 * @param array $rules Each rule is array( access control, whether the visitor matches it ).
 */
function set_rules( $rules ) {
	$GLOBALS['rules'] = array();

	foreach ( $rules as $i => list( $access_control, $is_matched ) ) {
		$GLOBALS['rules'][] = (object) array(
			'ID'           => $i + 1,
			'post_content' => json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				array(
					'enabled'         => true,
					'logic_map'       => array( 'conditions' => array( $is_matched ) ),
					'target_contents' => array( array( 'type' => 'wp_pages' ) ),
					'actions'         => array( array( 'access_control' => $access_control ) ),
				)
			),
		);
	}
}

function is_blocked( $rules, $mode ) {
	set_rules( $rules );
	$GLOBALS['options'] = null === $mode ? array() : array( 'urcr_legacy_restrict_rules' => $mode );

	$page = urcr_find_deciding_rule( $GLOBALS['rules'], (object) array( 'ID' => 1 ) );
	$rest = urcr_resolve_access_rules( (object) array( 'ID' => 1 ) )['post'];

	$page_blocked = ! $page['access_granted'] && null !== $page['restriction_rule'];
	security_assert( ( ! $rest['granted'] && null !== $rest['rule'] ) === $page_blocked, 'The page and the REST API agree' );

	return $page_blocked;
}

$conflict = array( array( 'restrict', true ), array( 'restrict', false ) );

security_assert( is_blocked( $conflict, 'no' ), 'A Restrict rule that does not match no longer cancels one that does' );
security_assert( is_blocked( array_reverse( $conflict ), 'no' ), 'The order of the rules does not matter' );
security_assert( is_blocked( array( array( 'access', false ), array( 'restrict', false ) ), 'no' ), 'It does not cancel an Access rule the visitor fails either' );
security_assert( ! is_blocked( array( array( 'restrict', true ), array( 'access', true ) ), 'no' ), 'A matching Access rule still lets the visitor in' );
security_assert( ! is_blocked( array( array( 'restrict', false ) ), 'no' ), 'One Restrict rule that does not match blocks nobody' );
security_assert( ! is_blocked( $conflict, 'yes' ), 'A site on the old handling is unchanged' );
security_assert( ! is_blocked( $conflict, 'keep' ), 'A site whose admin kept the old handling is unchanged' );
security_assert( ! is_blocked( $conflict, null ), 'A site that was not decided yet is unchanged' );

function mode_after_update( $rules, $migration_version, $saved = null ) {
	set_rules( $rules );
	$GLOBALS['options'] = array_filter(
		array(
			'user_registration_migration_version' => $migration_version,
			'urcr_legacy_restrict_rules'          => $saved,
		)
	);
	RestrictRulesInstallRunner::maybe_keep_legacy_restrict_rules();
	return $GLOBALS['options']['urcr_legacy_restrict_rules'];
}

security_assert( 'yes' === mode_after_update( $conflict, '5.0' ), 'A site with a Restrict rule and another rule keeps the old handling' );
security_assert( 'yes' === mode_after_update( $conflict, '6.0' ), 'The same goes for a site that ran Pro' );
security_assert( 'no' === mode_after_update( array( array( 'restrict', true ) ), '5.0' ), 'A single rule has nothing to cancel' );
security_assert( 'no' === mode_after_update( array( array( 'access', true ), array( 'access', false ) ), '5.0' ), 'Access rules alone are not affected' );
security_assert( 'no' === mode_after_update( $conflict, '4.2.0' ), 'A site that never ran the old handling gets the fix' );
security_assert( 'no' === mode_after_update( array(), null ), 'A new install gets the fix' );
security_assert( 'no' === mode_after_update( $conflict, '5.0', 'no' ), 'A site is decided only once' );

foreach ( array( 'install', 'maybe_run_migrations' ) as $name ) {
	security_assert( false !== strpos( security_function( 'includes/class-ur-install.php', $name ), 'self::maybe_keep_legacy_restrict_rules()' ), "The decision runs in $name()" );
}
