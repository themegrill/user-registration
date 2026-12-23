<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this file.
/**
 * Regression: a Number field with a decimal Step (0.5, 0.01) must not end the registration request with a
 * fatal "Modulo by zero", and the step check must follow the browser: whole multiples counted from the
 * Minimum, with no integer rounding.
 *
 * Runs the real `UR_Form_Field_Number::validation()` and `is_valid_step()`; no live site or database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

function add_filter( $hook, $callback ) {
	$GLOBALS['number_field_errors'][] = $callback( '' );
}

function apply_filters( $hook, $value ) {
	return $value;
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
	}'
);


function number_field_errors( $value, $advance_setting ) {
	$GLOBALS['number_field_errors'] = array();
	$field                          = (object) array(
		'general_setting' => (object) array( 'field_name' => 'Qty' ),
		'advance_setting' => (object) $advance_setting,
	);
	( new NumberFieldRunner() )->validation( $field, (object) array( 'value' => $value ), 'hook', 1 );

	return $GLOBALS['number_field_errors'];
}

foreach ( array( '1.5', '2', '0.5', '3', '4', '5' ) as $value ) {
	security_assert( array() === number_field_errors( $value, array( 'step' => '0.5' ) ), "Step 0.5 accepts $value without a fatal error" );
}

security_assert( array() !== number_field_errors( '0.3', array( 'step' => '0.5' ) ), 'Step 0.5 rejects 0.3' );
security_assert( array() === number_field_errors( '0.3', array( 'step' => '0.1' ) ), 'Step 0.1 accepts 0.3 despite float error' );
security_assert( array() === number_field_errors( '100.07', array( 'step' => '0.01' ) ), 'Step 0.01 accepts 100.07' );
security_assert( array() === number_field_errors( '100000000.07', array( 'step' => '0.01' ) ), 'Step 0.01 accepts a large value despite float error' );
security_assert( array() !== number_field_errors( '100000000.075', array( 'step' => '0.01' ) ), 'Step 0.01 rejects a large off-grid value' );
security_assert( array() !== number_field_errors( '5.5', array( 'step' => '1' ) ), 'Step 1 rejects 5.5 instead of rounding it to 5' );
security_assert(
	array() === number_field_errors(
		'3',
		array(
			'min'  => '1',
			'step' => '2',
		)
	),
	'Min 1 Step 2 accepts 3 (steps count from the Minimum)'
);
security_assert(
	array() !== number_field_errors(
		'4',
		array(
			'min'  => '1',
			'step' => '2',
		)
	),
	'Min 1 Step 2 rejects 4'
);
security_assert( array() === number_field_errors( '7', array( 'step' => '0' ) ), 'Step 0 skips the step check' );
security_assert( array() === number_field_errors( '7', array( 'step' => 'any' ) ), 'A non-numeric step skips the step check' );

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

security_assert( array() !== number_field_errors( '10000000000.005', array( 'step' => '0.01' ) ), 'A huge step count does not make every value pass' );
$found = number_field_errors(
	'2.3',
	array(
		'step' => '0.5<img src=x>',
		'min'  => '2',
	)
);
security_assert( false === strpos( $found[0]['Qty'], '<img' ), 'A markup-bearing setting is escaped in the message' );

security_assert( array() !== number_field_errors( '1000000000.0005', array( 'step' => '1' ) ), 'A near-grid value at a large step count is still rejected' );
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
