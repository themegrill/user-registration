<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this file.
/**
 * Regression: a Number field with a decimal Step (0.5, 0.01) must not end the registration request with a
 * fatal "Modulo by zero", and the step check must count whole steps from the Minimum, without rounding
 * away valid decimals.
 *
 * Runs the real sanitizer, `validation()` and `is_valid_step()`; no live site or database is used. The
 * cases are shared with the browser check in tests/e2e/specs/number-field-step-validation.spec.ts.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

const GRID_POINTS = 1000;

function add_filter( $hook, $callback ) {
	$GLOBALS['number_field_errors'][] = $callback( '' );
}

function apply_filters( $hook, $value ) {
	return $value;
}

function ur_get_registered_form_fields() {
	return array( 'number' );
}

function security_constants( $relative ) {
	preg_match_all( '/^\s*const \w+ = [^;]+;/m', file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative ), $m );

	return implode( ' ', $m[0] );
}

eval(
	'class NumberFieldRunner {
		' . security_constants( 'includes/form/class-ur-form-field-number.php' ) . '
		public static ' . security_function( 'includes/form/class-ur-form-field-number.php', 'is_valid_step' ) . '
		public ' . security_function( 'includes/form/class-ur-form-field-number.php', 'validation' ) . '
		public static ' . security_function( 'includes/validation/class-ur-form-validation.php', 'get_sanitize_value' ) . '
	}'
);

function number_field_errors( $data, $advance_setting ) {
	$GLOBALS['number_field_errors'] = array();
	$field                          = (object) array(
		'general_setting' => (object) array( 'field_name' => 'Qty' ),
		'advance_setting' => (object) $advance_setting,
	);
	$data                           = is_object( $data ) ? $data : (object) array( 'value' => $data );
	( new NumberFieldRunner() )->validation( $field, $data, 'hook', 1 );

	return $GLOBALS['number_field_errors'];
}

/**
 * The registration request sanitizes the value before validating it, so tests of an empty field must too.
 *
 * @param string $submitted Value as the browser sends it.
 * @return object Sanitized field data.
 */
function registration_value( $submitted ) {
	$data = (object) array(
		'value'        => $submitted,
		'extra_params' => array( 'field_key' => 'number' ),
	);

	return NumberFieldRunner::get_sanitize_value( $data );
}

$fixture = json_decode( file_get_contents( __DIR__ . '/number-field-step-cases.json' ), true );

foreach ( $fixture['cases'] as $case ) {
	$found = number_field_errors(
		registration_value( $case['value'] ),
		array(
			'min'  => $case['min'],
			'step' => $case['step'],
		)
	);
	security_assert(
		( array() === $found ) === $case['valid'],
		"Min '{$case['min']}' Step '{$case['step']}' value {$case['value']} should be " . ( $case['valid'] ? 'accepted' : 'rejected' )
	);
}

// Every value on the grid is accepted and every value just off it is rejected, however large the numbers are.
foreach ( $fixture['grids'] as list( $min, $step ) ) {
	$decimals = max( strlen( (string) strrchr( $min, '.' ) ), strlen( (string) strrchr( $step, '.' ) ) );
	$decimals = max( 0, $decimals - 1 );
	$scale    = 10 ** $decimals;
	$wrong    = array();

	for ( $i = 0; $i < GRID_POINTS; $i++ ) {
		$units = (int) round( $min * $scale ) + $i * (int) round( $step * $scale );
		$on    = number_format( $units / $scale, $decimals, '.', '' );
		$off   = number_format( ( $units * 10 + 1 ) / ( $scale * 10 ), $decimals + 1, '.', '' );

		if ( ! NumberFieldRunner::is_valid_step( (float) $on, (float) $min, (float) $step ) ) {
			$wrong[] = "refused $on";
		}
		if ( NumberFieldRunner::is_valid_step( (float) $off, (float) $min, (float) $step ) ) {
			$wrong[] = "accepted $off";
		}
	}

	security_assert( array() === $wrong, "Min $min Step $step: " . count( $wrong ) . ' wrong, first ' . ( $wrong[0] ?? '' ) );
}

// An optional field left empty reaches validation as 0.0 and must not get a step error.
security_assert(
	array() === number_field_errors(
		registration_value( '' ),
		array(
			'min'  => '-3',
			'step' => '2',
		)
	),
	'An empty field with a negative Minimum gets no step error'
);
security_assert(
	array() === number_field_errors(
		'',
		array(
			'min'  => '-3',
			'step' => '2',
		)
	),
	'An empty profile field, which is not converted to a number, gets no step error'
);

$found = number_field_errors(
	'12',
	array(
		'min'  => '1.5',
		'max'  => '10.5',
		'step' => '0.5',
	)
);
security_assert( 1 === count( $found ) && 'Please enter a value less than or equal to 10.5.' === $found[0]['Qty'], 'A fractional maximum is shown in full with inclusive wording' );
$found = number_field_errors( '1', array( 'min' => '1.5' ) );
security_assert( 1 === count( $found ) && 'Please enter a value greater than or equal to 1.5.' === $found[0]['Qty'], 'A fractional minimum is shown in full with inclusive wording' );
$found = number_field_errors(
	'2.3',
	array(
		'step' => '0.5<img src=x>',
		'min'  => '2',
	)
);
security_assert( false === strpos( $found[0]['Qty'], '<img' ), 'A markup-bearing setting is escaped in the message' );
$found = number_field_errors(
	'4',
	array(
		'min'  => '1',
		'step' => '2',
	)
);
security_assert( 'Please enter a multiple of 2, counting from 1.' === $found[0]['Qty'], 'A Minimum-based step error names the number the steps count from' );
$found = number_field_errors( '3', array( 'step' => '2' ) );
security_assert( 'Please enter a multiple of 2.' === $found[0]['Qty'], 'Without a Minimum the step error keeps the plain wording' );
security_assert( array() === number_field_errors( '7', array( 'step' => 'any' ) ), 'A non-numeric step skips the step check' );
