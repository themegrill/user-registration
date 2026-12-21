<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression: unpublishing every plan in a content rule must not make the content public.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.GlobalVariablesOverride.Prohibited, Universal.Files.SeparateFunctionsFromOO.Mixed, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound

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

	eval( security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_is_allow_access' ) );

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
}
