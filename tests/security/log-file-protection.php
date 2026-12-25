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
eval( 'class Logs { const GUARD = ' . var_export( $guard, true ) . '; public static ' . security_function( $path, 'mask_emails' ) . ' public static ' . security_function( $path, 'protect_existing_logs' ) . ' public static ' . security_function( $path, 'move_behind_guard' ) . ' }' );

security_assert( 'to j***@example.com and a***%40mail.co.uk' === Logs::mask_emails( 'to jane.doe+x@example.com and ab%40mail.co.uk' ), 'Emails are masked' );
security_assert( 'j***%40example.com' === Logs::mask_emails( 'jane.doe%2Bx%40example.com' ), 'Encoded addresses are masked' );
security_assert( 'order 12 @ 10:00' === Logs::mask_emails( 'order 12 @ 10:00' ), 'Other text is left alone' );

$old = UR_LOG_DIR . '/urm-pg-paypal-' . str_repeat( 'a', 32 ) . '.log';
file_put_contents( $old, "old <?php broken\n" );
file_put_contents( $old . '.php', $guard . "new\n" );
Logs::protect_existing_logs();

security_assert( ! file_exists( $old ), 'The plain log is removed' );
security_assert( $guard . "new\nold <?php broken\n" === file_get_contents( $old . '.php' ), 'Old entries are appended, nothing is rewritten' );
security_assert( ! empty( $GLOBALS['writes']['user_registration_log_files_protected'] ), 'The conversion is marked done' );
security_assert( '' === (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $old . '.php' ) ), 'Running the file prints nothing' );

unlink( $old . '.php' );

security_assert( false !== strpos( (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/functions-ur-core.php' ), "'protect_existing_logs'" ), 'The conversion is hooked from a file every request loads' );

// A target that cannot be written to keeps the old file and is retried.
// The bootstrap throws on every warning, including silenced ones.
restore_error_handler();
$GLOBALS['writes'] = array();
file_put_contents( $old, "kept\n" );
mkdir( $old . '.php' );
Logs::protect_existing_logs();
security_assert( "kept\n" === file_get_contents( $old ) && empty( $GLOBALS['writes'] ), 'A failed move loses nothing and is retried' );

rmdir( $old . '.php' );
unlink( $old );
rmdir( UR_LOG_DIR );
// The silenced warning above would otherwise stop the assertion count printing.
error_clear_last();
