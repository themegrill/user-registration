<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression for which memberships drive a content drip.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter, Squiz.PHP.Eval.Discouraged, WordPress.PHP.YodaConditions.NotYoda

require __DIR__ . '/bootstrap.php';


$path    = 'modules/content-drip/includes/Frontend.php';
$methods = str_replace( 'private static', 'public static', 'private static ' . security_function( $path, 'get_drip_memberships' ) . "\n" . 'private static ' . security_function( $path, 'get_rule_plan_ids' ) );
eval( 'class Drip { ' . $methods . ' }' );

$memberships = array(
	array(
		'post_id' => '10',
		'status'  => 'active',
	),
	array(
		'post_id' => '20',
		'status'  => 'trial',
	),
);
$rule        = static function ( $gate, $value, $control = 'access' ) {
	return array(
		'logic_map' => array(
			'type'       => 'group',
			'logic_gate' => $gate,
			'conditions' => array(
				array(
					'type'  => 'membership',
					'value' => $value,
				),
			),
		),
		'actions'   => array( array( 'access_control' => $control ) ),
	);
};

security_assert( array( $memberships[1] ) === Drip::get_drip_memberships( $rule( 'AND', array( 20 ) ), $memberships ), 'Only the membership the rule grants sets the drip clock' );
$expired = array_merge(
	$memberships,
	array(
		array(
			'post_id' => '20',
			'status'  => 'expired',
		),
	)
);
security_assert( array( $memberships[1] ) === Drip::get_drip_memberships( $rule( 'AND', array( 20 ) ), $expired ), 'An expired subscription does not set the clock' );
security_assert( $memberships === Drip::get_drip_memberships( $rule( 'OR', array( 10, 20 ) ), $memberships ), 'Every granting membership still counts' );
security_assert( $memberships === Drip::get_drip_memberships( $rule( 'AND', array( 30 ) ), $memberships ), 'Access from elsewhere keeps the previous behaviour' );
security_assert( $memberships === Drip::get_drip_memberships( $rule( 'NOT', array( 20 ) ), $memberships ), 'A negated plan does not set the clock' );
security_assert( $memberships === Drip::get_drip_memberships( $rule( 'AND', array( 20 ), 'restrict' ), $memberships ), 'A restrict rule does not set the clock' );
