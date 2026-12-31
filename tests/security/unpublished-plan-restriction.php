<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression: a content rule stays enforced when its plans are unpublished or turned off.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, WordPress.WP.AlternativeFunctions.json_encode_json_encode, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.GlobalVariablesOverride.Prohibited, Universal.Files.SeparateFunctionsFromOO.Mixed, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound

namespace WPEverest\URMembership\Admin\Repositories {
	class MembersRepository {
		public function get_member_membership_by_id( $id ) {
			return $GLOBALS['memberships'];
		}
	}
}

namespace { // phpcs:ignore Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden
	require __DIR__ . '/bootstrap.php';

	function ur_check_module_activation( $module ) {
		return true;
	}
	/** No plan is published or enabled. */
	function get_active_membership_id_name() {
		return array();
	}
	function wp_get_current_user() {
		return (object) array( 'ID' => $GLOBALS['user_id'] );
	}
	function get_user_meta( $id, $key, $single = false ) {
		return '';
	}
	function apply_filters( $hook, $value ) {
		return $value;
	}
	/** The plan already has its access rule. */
	function get_posts( $args ) {
		return array(
			(object) array(
				'ID'         => 4689,
				'post_title' => 'Gold Rule',
			),
		);
	}
	/** The plan is turned off in its editor. */
	function get_post( $id ) {
		return (object) array(
			'post_title'   => 'Gold',
			'post_content' => '{"status":false}',
		);
	}
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
	function wp_slash( $value ) {
		return $value;
	}
	function wp_update_post( $post ) {
		$GLOBALS['saved_rule'] = json_decode( $post['post_content'], true );
		return $post['ID'];
	}
	function update_post_meta( $id, $key, $value ) {
		return true;
	}
	function is_wp_error( $value ) {
		return false;
	}

	eval( security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_is_allow_access' ) );
	eval( security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_is_access_rule_enabled' ) );
	eval( security_function( 'includes/functions-ur-core.php', 'ur_string_to_bool' ) );
	eval( security_function( 'includes/Functions/CoreFunctions.php', 'urcr_create_or_update_membership_rule' ) );

	function unpublished_plan_run( $user_id, $memberships, $plans, $gate = 'AND' ) {
		$GLOBALS['user_id']     = $user_id;
		$GLOBALS['memberships'] = $memberships;
		return urcr_is_allow_access(
			array(
				'type'       => 'group',
				'logic_gate' => $gate,
				'conditions' => array(
					array(
						'type'  => 'membership',
						'value' => $plans,
					),
				),
			),
			(object) array( 'ID' => 288 )
		);
	}

	/** Whether the plan's rule is still on after the plan is saved with this rule data. */
	function unpublished_plan_rule_stays_on( $access_rule_data ) {
		urcr_create_or_update_membership_rule( 4688, array( 'access_rule_data' => $access_rule_data ) );
		return urcr_is_access_rule_enabled( $GLOBALS['saved_rule'] );
	}

	$held = array(
		array(
			'post_id' => '4688',
			'status'  => 'active',
		),
	);

	security_assert( false === unpublished_plan_run( 0, array(), array( '4688', '4693' ) ), 'A guest is denied when every plan in the rule is unpublished' );
	security_assert( false === unpublished_plan_run( 7, array(), array( '4688', '4693' ) ), 'A logged in non member is denied when every plan in the rule is unpublished' );
	security_assert( true === unpublished_plan_run( 7, $held, array( '4688' ) ), 'A member who already holds the unpublished plan keeps access' );
	security_assert( false === unpublished_plan_run( 0, array(), array() ), 'A membership condition with no plan selected denies a guest' );
	security_assert( true === unpublished_plan_run( 0, array(), array( '4688' ), 'NOT' ), 'A NOT group treats a guest the same as for a published plan' );
	security_assert( true === unpublished_plan_rule_stays_on( array( 'enabled' => true ) ), 'Saving a turned off plan leaves its rule on' );
	security_assert( true === unpublished_plan_rule_stays_on( array() ), 'Rule data without an on or off value is saved as on' );
}
