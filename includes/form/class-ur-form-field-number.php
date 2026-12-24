<?php
/**
 * UR_Form_Field_Number.
 *
 * @class    UR_Form_Field_Number
 * @since    1.0.5
 * @package  UserRegistration/Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * UR_Form_Field_Number Class
 */
class UR_Form_Field_Number extends UR_Form_Field {

	/**
	 * Absolute float tolerance, in steps, when checking a value against the step grid.
	 */
	const STEP_TOLERANCE = 1e-12;

	/**
	 * Float error grows with the size of the numbers, so the tolerance scales with it by this factor.
	 */
	const STEP_RELATIVE_TOLERANCE = 1e-14;

	/**
	 * Upper bound for the scaled tolerance, so huge numbers cannot make every value pass.
	 */
	const STEP_MAX_TOLERANCE = 1e-3;

	/**
	 * Instance Variable.
	 *
	 * @var [mixed]
	 */
	private static $_instance;

	/**
	 * Get Instance of class.
	 */
	public static function get_instance() {
		// If the single instance hasn't been set, set it now.
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {

		$this->id                       = 'user_registration_number';
		$this->form_id                  = 1;
		$this->registered_fields_config = array(
			'label' => __( 'Number', 'user-registration' ),
			'icon'  => 'ur-icon ur-icon-number',
		);

		$this->field_defaults = array(
			'default_label'      => __( 'Number', 'user-registration' ),
			'default_field_name' => 'number_box_' . ur_get_random_number(),
		);
	}

	/**
	 * Get Registered admin fields.
	 */
	public function get_registered_admin_fields() {

		return '<li id="' . esc_attr( $this->id ) . '_list " class="ur-registered-item draggable" data-field-id="' . esc_attr( $this->id ) . '"><span class="' . esc_attr( $this->registered_fields_config['icon'] ) . '"></span>' . esc_html( $this->registered_fields_config['label'] ) . '</li>';
	}

	/**
	 * Validate field.
	 *
	 * @param [object] $single_form_field Field Data.
	 * @param [object] $form_data Form Data.
	 * @param [string] $filter_hook Hook.
	 * @param [int]    $form_id Form id.
	 */
	public function validation( $single_form_field, $form_data, $filter_hook, $form_id ) {
		$label = $single_form_field->general_setting->field_name;
		$value = isset( $form_data->value ) ? $form_data->value : '';

		if ( isset( $single_form_field->advance_setting->max ) && '' !== $single_form_field->advance_setting->max ) {
			$max_value = $single_form_field->advance_setting->max;
			if ( floatval( $value ) > floatval( $max_value ) ) {
				$message = array(
					/* translators: %s - maximum value */
					$label       => sprintf( __( 'Please enter a value less than or equal to %s.', 'user-registration' ), esc_html( $max_value ) ),
					'individual' => true,
				);

				add_filter(
					$filter_hook,
					function ( $msg ) use ( $message, $form_data ) {
						$message = apply_filters( 'user_registration_modify_field_validation_response', $message, $form_data );
						return $message;
					}
				);
			}
		}

		if ( isset( $single_form_field->advance_setting->min ) && '' !== $single_form_field->advance_setting->min ) {
			$min_value = $single_form_field->advance_setting->min;

			if ( floatval( $value ) < floatval( $min_value ) ) {
				$message = array(
					/* translators: %s - minimum value */
					$label       => sprintf( __( 'Please enter a value greater than or equal to %s.', 'user-registration' ), esc_html( $min_value ) ),
					'individual' => true,
				);

				add_filter(
					$filter_hook,
					function ( $msg ) use ( $message, $form_data ) {
						$message = apply_filters( 'user_registration_modify_field_validation_response', $message, $form_data );
						return $message;
					}
				);
			}
		}

		if ( isset( $single_form_field->advance_setting->step ) && '' !== $single_form_field->advance_setting->step ) {
			$step     = floatval( $single_form_field->advance_setting->step );
			$base     = isset( $single_form_field->advance_setting->min ) && is_numeric( $single_form_field->advance_setting->min ) ? floatval( $single_form_field->advance_setting->min ) : 0.0;
			$is_empty = '' === $value || ! empty( $form_data->extra_params['is_empty'] );

			if ( $step > 0 && ! $is_empty && ! self::is_valid_step( floatval( $value ), $base, $step ) ) {
				$step_label = esc_html( $single_form_field->advance_setting->step );
				$message    = array(
					$label       => 0.0 === $base
						/* translators: %s - step value */
						? sprintf( __( 'Please enter a multiple of %s.', 'user-registration' ), $step_label )
						/* translators: 1: step value, 2: minimum value the steps start from */
						: sprintf( __( 'Please enter a multiple of %1$s, counting from %2$s.', 'user-registration' ), $step_label, esc_html( $single_form_field->advance_setting->min ) ),
					'individual' => true,
				);
				add_filter(
					$filter_hook,
					function ( $msg ) use ( $message, $form_data ) {
						$message = apply_filters( 'user_registration_modify_field_validation_response', $message, $form_data );
						return $message;
					}
				);
			}
		}
	}

	/**
	 * Check that a value sits on the step grid starting at the base.
	 *
	 * The form validator scripts (frontend and admin) use the same rule; change all three together.
	 *
	 * @since x.x.x
	 *
	 * @param float $value Submitted value.
	 * @param float $base  Grid origin (the field minimum, or 0).
	 * @param float $step  Step size, greater than zero.
	 *
	 * @return bool
	 */
	public static function is_valid_step( $value, $base, $step ) {
		$steps = ( $value - $base ) / $step;
		// Rounding error comes from the size of the numbers, not from how many steps apart they are.
		$magnitude = max( abs( $value ), abs( $base ) ) / $step;
		$tolerance = min( self::STEP_MAX_TOLERANCE, max( self::STEP_TOLERANCE, self::STEP_RELATIVE_TOLERANCE * $magnitude ) );

		return abs( $steps - round( $steps ) ) <= $tolerance;
	}
}

return UR_Form_Field_Number::get_instance();
