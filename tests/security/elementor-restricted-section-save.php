<?php
/**
 * Isolated regressions for the restricted Elementor section filter used when Elementor saves post_content; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.PHP.Eval.Discouraged, WordPress.PHP.YodaConditions.NotYoda, Generic.Formatting.MultipleStatementAlignment

require __DIR__ . '/bootstrap.php';

function ur_string_to_bool( $value ) {
	return in_array( $value, array( true, 1, '1', 'yes', 'true', 'on' ), true ); }
eval( security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_elementor_without_restricted_sections' ) );

$text    = function ( $id, $restricted = false ) {
	return array(
		'id'       => $id,
		'elType'   => 'widget',
		'settings' => $restricted ? array( 'urcr_restrict_section' => 'yes' ) : array(),
		'elements' => array(),
	);
};
$section = function ( $id, $children, $restricted = false ) {
	return array(
		'id'       => $id,
		'elType'   => 'section',
		'settings' => $restricted ? array( 'urcr_restrict_section' => 'yes' ) : array(),
		'elements' => $children,
	);
};

$tree = array(
	$section( 'open', array( $text( 'a' ) ) ),
	$section( 'locked', array( $text( 'secret' ) ), true ),
);
$kept = urcr_elementor_without_restricted_sections( $tree );
security_assert( array( 'open' ) === array_column( $kept, 'id' ), 'A restricted section is removed with everything inside it' );
security_assert( array( 'a' ) === array_column( $kept[0]['elements'], 'id' ), 'An open section keeps its content' );

$nested = array( $section( 'outer', array( $text( 'visible' ), $section( 'inner', array( $text( 'hidden' ) ), true ) ) ) );
$kept   = urcr_elementor_without_restricted_sections( $nested );
security_assert( array( 'visible' ) === array_column( $kept[0]['elements'], 'id' ), 'A restricted element deep inside an open section is removed on its own' );

$kept = urcr_elementor_without_restricted_sections( array( $text( 'locked-widget', true ), $text( 'free-widget' ) ) );
security_assert( array( 'free-widget' ) === array_column( $kept, 'id' ), 'A restricted widget is removed too' );

$tree = array( $section( 'off', array( $text( 'x' ) ) ) );
$tree[0]['settings'] = array( 'urcr_restrict_section' => '' );
security_assert( $tree === urcr_elementor_without_restricted_sections( $tree ), 'A switched-off setting leaves the tree untouched' );
security_assert( array() === urcr_elementor_without_restricted_sections( array() ), 'An empty tree stays empty' );
