<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * The users CSV export excludes the password hash column by default.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

require __DIR__ . '/bootstrap.php';

function add_filter( $tag, $callback ) {
	return true; }
function remove_filter( $tag, $callback ) {
	return true; }
function apply_filters( $tag, $value ) {
	return $value; }
function ur_get_meta_key_label( $form_id ) {
	return array(
		'user_login' => 'Username',
		'user_email' => 'Email',
		'user_pass'  => 'User Password',
	); }

eval( 'class SecurityExport {' . security_function( 'includes/admin/class-ur-admin-export-users.php', 'generate_columns' ) . '}' );

$exporter = new SecurityExport();
foreach ( array( array(), array( 'user_login' ) ) as $unchecked ) {
	$columns = $exporter->generate_columns( 1, $unchecked, array( 'user_id' ) );
	security_assert( ! isset( $columns['user_pass'] ), 'Password hash column must not be exported' );
	security_assert( isset( $columns['user_email'] ), 'Other columns stay exported' );
}
