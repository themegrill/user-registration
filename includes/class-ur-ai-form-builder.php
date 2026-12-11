<?php
/**
 * Create a registration form from the AI gateway's response.
 *
 * @package UserRegistration\AI
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Form_Builder class.
 */
class UR_AI_Form_Builder {

	/**
	 * Create a draft form with the fields the AI chose.
	 *
	 * @since 5.3.5
	 *
	 * @param array $data Form data from the gateway.
	 * @return int|WP_Error New form ID.
	 */
	public static function create( $data ) {
		$title = isset( $data['form_title'] ) ? sanitize_text_field( $data['form_title'] ) : '';
		$rows  = self::build_rows( isset( $data['fields'] ) ? (array) $data['fields'] : array() );

		if ( '' === $title || empty( $rows ) ) {
			return new WP_Error( 'ur_ai_invalid_form', __( 'The AI service returned a form that could not be used. Please try again.', 'user-registration' ) );
		}

		$form_id = UR()->form->create( $title, 'blank' );

		if ( ! $form_id || is_wp_error( $form_id ) ) {
			return new WP_Error( 'ur_ai_create_failed', __( 'Something went wrong, please try again later', 'user-registration' ) );
		}

		try {
			UR_Abilities_Common::save_without_html_filter(
				function () use ( $form_id, $title, $rows ) {
					UR_AJAX::save_form_data(
						array(
							'form_id'      => $form_id,
							'form_name'    => $title,
							'form_data'    => $rows,
							'row_ids'      => '',
							'row_data'     => '',
							'setting_data' => null,
							'post_status'  => 'draft',
						)
					);
				}
			);
		} catch ( Exception $e ) {
			wp_delete_post( $form_id, true );

			return new WP_Error( 'ur_ai_save_failed', wp_strip_all_tags( $e->getMessage() ) );
		}

		return $form_id;
	}

	/**
	 * Turn the AI's field list into form builder rows, one field per row.
	 *
	 * @since 5.3.5
	 *
	 * @param array $fields Fields from the gateway.
	 * @return array Rows of grids of fields. Empty when email or password is missing.
	 */
	private static function build_rows( $fields ) {
		$rows     = array();
		$taken    = array();
		$required = ur_get_required_fields();

		foreach ( $fields as $item ) {
			if ( ! is_array( $item ) || empty( $item['type'] ) ) {
				continue;
			}

			$field = UR_Abilities_Forms::new_field( sanitize_key( $item['type'] ), $taken );

			if ( is_wp_error( $field ) ) {
				continue;
			}

			$input = array();

			foreach ( array( 'label', 'placeholder', 'description' ) as $key ) {
				if ( ! empty( $item[ $key ] ) && is_string( $item[ $key ] ) ) {
					$input[ $key ] = $item[ $key ];
				}
			}

			if ( isset( $field->general_setting->options ) && ! empty( $item['options'] ) && is_array( $item['options'] ) ) {
				$input['options'] = array_filter( $item['options'], 'is_string' );
			}

			$name = $field->general_setting->field_name;

			if ( ! in_array( $name, $required, true ) && ! empty( $item['required'] ) ) {
				$input['required'] = true;
			}

			UR_Abilities_Forms::apply_field_changes( $field, $input );

			if ( in_array( $name, $required, true ) ) {
				$field->general_setting->required = '1';
			}

			$taken[] = $name;
			$rows[]  = array( array( $field ) );
		}

		return empty( array_diff( $required, $taken ) ) ? $rows : array();
	}
}
