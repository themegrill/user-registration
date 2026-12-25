<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression for reading log files over HTTP and emails written to them.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter, Squiz.PHP.Eval.Discouraged, WordPress.PHP.YodaConditions.NotYoda, WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.PHP.DiscouragedPHPFunctions

require __DIR__ . '/bootstrap.php';

function apply_filters( $hook, $value ) {
	return $value; }
function trailingslashit( $path ) {
	return rtrim( $path, '/' ) . '/'; }
function wp_delete_file( $path ) {
	unlink( $path ); }

define( 'UR_LOG_DIR', sys_get_temp_dir() . '/ur-logs-test-' . getmypid() );
mkdir( UR_LOG_DIR );

$path  = 'includes/log-handlers/class-ur-log-handler-file.php';
$guard = "<?php exit; __halt_compiler();\n";
eval( 'class Logs { const GUARD = ' . var_export( $guard, true ) . '; public static ' . security_function( $path, 'mask_emails' ) . ' public static ' . security_function( $path, 'protect_existing_logs' ) . ' }' );

security_assert( 'to j***@example.com and a***%40mail.co.uk' === Logs::mask_emails( 'to jane.doe+x@example.com and ab%40mail.co.uk' ), 'Emails are masked' );
security_assert( 'order 12 @ 10:00' === Logs::mask_emails( 'order 12 @ 10:00' ), 'Other text is left alone' );

$old = UR_LOG_DIR . '/urm-pg-paypal-' . str_repeat( 'a', 32 ) . '.log';
file_put_contents( $old, "old <?php broken\n" );
file_put_contents( $old . '.php', $guard . "new\n" );
Logs::protect_existing_logs();

security_assert( ! file_exists( $old ), 'The plain log is removed' );
security_assert( $guard . "old <?php broken\nnew\n" === file_get_contents( $old . '.php' ), 'Old and new entries are kept behind the guard' );
security_assert( '' === (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $old . '.php' ) ), 'Running the file prints nothing' );

unlink( $old . '.php' );
rmdir( UR_LOG_DIR );
