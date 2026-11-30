<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test double shares this file.
/**
 * Regression: an AI ability that fails for a reason the caller can fix (unknown record, Membership turned off,
 * a result too large, a bad date range) must answer with a client-error status. WordPress turns an error with
 * no status into HTTP 500, which reads as a server fault.
 *
 * Runs the real error helpers of `UR_Abilities_Data` and checks every `WP_Error` in the file; no live site
 * or database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged

require __DIR__ . '/bootstrap.php';

require __DIR__ . '/abilities-bootstrap.php';

$functions = '';
foreach ( array( 'membership_unavailable', 'not_found', 'date_range_error' ) as $name ) {
	$functions .= 'public static ' . security_function( 'includes/class-ur-abilities-data.php', $name ) . "\n";
}
eval( 'class AbilitiesErrorRunner { ' . $functions . ' }' );

security_assert( 404 === AbilitiesErrorRunner::not_found()->status(), 'An unknown record answers 404' );
security_assert( 403 === AbilitiesErrorRunner::membership_unavailable()->status(), 'Membership turned off answers 403' );
security_assert( 400 === AbilitiesErrorRunner::date_range_error( array( 'from' => '2026-11-05', 'to' => '2026-10-01' ), 'from', 'to' )->status(), 'A start date after the end date answers 400' );
security_assert( 400 === AbilitiesErrorRunner::date_range_error( array( 'from' => 'not-a-date' ), 'from', 'to' )->status(), 'An invalid date answers 400' );
security_assert( null === AbilitiesErrorRunner::date_range_error( array( 'from' => '2026-10-01', 'to' => '2026-11-05' ), 'from', 'to' ), 'A valid date range is accepted' );

// The factory sets the code and the status together, so a caller cannot forget the status.
security_assert( 400 === UR_Abilities_Error::invalid( 'c', 'm' )->status() && 403 === UR_Abilities_Error::forbidden( 'c', 'm' )->status() && 404 === UR_Abilities_Error::not_found( 'c', 'm' )->status(), 'The factory gives 400, 403 and 404 for invalid, forbidden and not found' );
security_assert( 409 === UR_Abilities_Error::conflict( 'c', 'm' )->status() && 500 === UR_Abilities_Error::failed( 'c', 'm' )->status() && 502 === UR_Abilities_Error::make( 'c', 'm', 502 )->status(), 'The factory gives 409 for a conflict, 500 for a fault and any other status asked for' );

// No ability file builds an error by hand without a status, so every error goes through the factory or names its status.
$errors = 0;
foreach ( array_merge( glob( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities*.php' ), array( dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-abilities.php' ) ) as $file ) {
	if ( false !== strpos( $file, 'class-ur-abilities-error.php' ) || false !== strpos( $file, 'class-ur-abilities-connect.php' ) || false !== strpos( $file, 'class-ur-abilities-role.php' ) ) {
		continue;
	}

	$tokens = token_get_all( file_get_contents( $file ) );
	$total  = count( $tokens );
	for ( $i = 0; $i < $total; ++$i ) {
		if ( ! is_array( $tokens[ $i ] ) || T_NEW !== $tokens[ $i ][0] ) {
			continue;
		}
		$j = $i + 1;
		while ( is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( ! is_array( $tokens[ $j ] ) || 'WP_Error' !== $tokens[ $j ][1] ) {
			continue;
		}
		$call  = '';
		$depth = 0;
		for ( $k = $j; $k < $total; ++$k ) {
			$call .= is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
			if ( '(' === $tokens[ $k ] ) {
				++$depth;
			}
			if ( ')' === $tokens[ $k ] && 0 === --$depth ) {
				break;
			}
		}
		++$errors;
		security_assert( false !== strpos( $call, "'status'" ), basename( $file ) . ' names an HTTP status on a hand-built error: ' . substr( $call, 0, 60 ) );
	}
}
security_assert( $errors >= 2, 'The status check saw the errors that carry extra data' );

// The ability files make their errors with the factory.
security_assert( substr_count( file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-data.php' ), 'UR_Abilities_Error::' ) >= 60, 'The data class makes its errors with the factory' );
