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
	 * Describe the form the gateway data would create, without saving anything.
	 *
	 * @since 5.3.5
	 *
	 * @param array $data Form data from the gateway.
	 * @return array|WP_Error Title and the fields that would be created.
	 */
	public static function preview( $data ) {
		$title    = isset( $data['form_title'] ) ? sanitize_text_field( $data['form_title'] ) : '';
		$left_out = isset( $data['left_out'] ) && is_array( $data['left_out'] ) ? array_map( 'sanitize_text_field', array_filter( $data['left_out'], 'is_string' ) ) : array();
		$needs    = UR_AI_Setup_Notes::clean_needs( isset( $data['needs'] ) ? $data['needs'] : array() );
		$no_logic = false;
		$rows     = self::build_rows( isset( $data['fields'] ) ? (array) $data['fields'] : array(), $left_out, $no_logic );

		if ( $no_logic ) {
			$needs[]         = array(
				'type'   => 'conditional_logic',
				'detail' => '',
			);
			$data['summary'] = __( 'Conditional logic is a Pro feature, so I could not add it. The rest of your request is done.', 'user-registration' );
		}

		if ( '' === $title || empty( $rows ) ) {
			return new WP_Error( 'ur_ai_invalid_form', __( 'The AI service returned a form that could not be used. Please try again.', 'user-registration' ) );
		}

		$fields = array();
		$labels = array();

		$flat = array();

		foreach ( $rows as $row ) {
			foreach ( $row as $column => $grid ) {
				foreach ( $grid as $item ) {
					$flat[] = array( $item, $column );
				}
			}
		}

		foreach ( $flat as $pair ) {
			$labels[ $pair[0]->general_setting->field_name ] = wp_strip_all_tags( (string) $pair[0]->general_setting->label );
		}

		foreach ( $flat as $pair ) {
			$settings = $pair[0]->general_setting;
			$field    = array(
				'type'        => $pair[0]->field_key,
				'label'       => wp_strip_all_tags( (string) $settings->label ),
				'placeholder' => isset( $settings->placeholder ) ? wp_strip_all_tags( (string) $settings->placeholder ) : '',
				'description' => isset( $settings->description ) ? wp_strip_all_tags( (string) $settings->description ) : '',
				'required'    => ur_string_to_bool( $settings->required ),
			);

			if ( isset( $settings->options ) ) {
				$field['options'] = array_map( 'wp_strip_all_tags', (array) $settings->options );
			}

			if ( $pair[1] > 0 ) {
				$field['column'] = 'right';
			}

			if ( 'membership' === $pair[0]->field_key ) {
				$field['plans'] = wp_list_pluck(
					get_posts(
						array(
							'post_type'      => 'ur_membership',
							'post_status'    => 'publish',
							'posts_per_page' => 6,
						)
					),
					'post_title'
				);
			}

			$condition = self::describe_condition( $pair[0], $labels );

			if ( $condition ) {
				$field['condition'] = $condition;
				$conditional        = true;
			}

			$fields[] = $field;
		}

		if ( ! empty( $conditional ) ) {
			$needs[] = array(
				'type'   => 'conditional_logic',
				'detail' => '',
			);
		}

		return array(
			'form_title' => $title,
			'fields'     => $fields,
			'summary'    => isset( $data['summary'] ) && is_string( $data['summary'] ) ? mb_substr( sanitize_text_field( $data['summary'] ), 0, 200 ) : '',
			'left_out'   => array_values( array_unique( $left_out ) ),
			'needs'      => $needs,
			'notes'      => UR_AI_Setup_Notes::build( $needs ),
			'pro_link'   => array(
				'url'   => UR_AI_Setup_Notes::get_pro_url(),
				'label' => defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE ? __( 'Open addons', 'user-registration' ) : __( 'Upgrade to Pro', 'user-registration' ),
			),
		);
	}

	/**
	 * Whether the AI filled a list with placeholders like "Movie 1" instead of real names.
	 *
	 * @since 5.3.5
	 *
	 * @param array $form Form from the gateway.
	 * @return bool
	 */
	public static function has_placeholder_options( $form ) {
		if ( ! isset( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return false;
		}

		foreach ( $form['fields'] as $field ) {
			if ( empty( $field['options'] ) || ! is_array( $field['options'] ) ) {
				continue;
			}

			$fake = array_filter(
				$field['options'],
				function ( $option ) {
					return is_string( $option ) && preg_match( '/^\s*(movie|film|option|item|choice|name|title|genre|answer|value|sample|example|entry|anime|show|book|song)\s*\d{1,3}\s*$/i', $option );
				}
			);

			if ( count( $field['options'] ) >= 3 && count( $fake ) * 2 >= count( $field['options'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Make sure a request about members or memberships gets the membership field.
	 *
	 * @since 5.3.5
	 *
	 * @param array  $form   Form from the gateway.
	 * @param string $prompt What the admin asked for.
	 * @return array
	 */
	public static function ensure_membership( $form, $prompt ) {
		if ( ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) || ! isset( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return $form;
		}

		if ( ! preg_match( '/\b(member|members|membership|memberships|plans?|tiers?|subscriptions?|subscribers?)\b/i', $prompt ) ) {
			return $form;
		}

		if ( in_array( 'membership', wp_list_pluck( array_filter( $form['fields'], 'is_array' ), 'type' ), true ) ) {
			return $form;
		}

		$form['fields'][] = array(
			'type'  => 'membership',
			'label' => __( 'Membership', 'user-registration' ),
		);

		return $form;
	}

	/**
	 * Create a draft form with the fields the AI chose.
	 *
	 * @since 5.3.5
	 *
	 * @param array $data Form data from the gateway, or a preview of it.
	 * @return int|WP_Error New form ID.
	 */
	public static function create( $data ) {
		$preview = self::preview( $data );

		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$title = $preview['form_title'];
		$rows  = self::build_rows( $preview['fields'] );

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

		update_post_meta( $form_id, UR_Abilities_Forms::AI_CREATED_META, gmdate( 'c' ) );

		return $form_id;
	}

	/**
	 * Turn the AI's field list into form builder rows, one field per row.
	 *
	 * @since 5.3.5
	 *
	 * @param array $fields   Fields from the gateway.
	 * @param array $left_out Names of fields this site cannot show. Dropped fields are added to it.
	 * @param bool  $no_logic Set to true when conditions were asked for but the site has no conditional logic.
	 * @return array Rows of grids of fields. Empty when email or password is missing.
	 */
	private static function build_rows( $fields, &$left_out = array(), &$no_logic = false ) {
		$list           = array();
		$taken          = array();
		$pending        = array();
		$has_membership = false;
		$required       = ur_get_required_fields();

		foreach ( $fields as $item ) {
			if ( ! is_array( $item ) || empty( $item['type'] ) ) {
				continue;
			}

			$type   = sanitize_key( $item['type'] );
			$labels = ur_get_registered_form_fields_with_default_labels();

			if ( 'membership' === $type && $has_membership ) {
				continue;
			}

			$known = in_array( $type, ur_get_registered_form_fields(), true ) || ( 'membership' === $type && function_exists( 'ur_check_module_activation' ) && ur_check_module_activation( 'membership' ) );
			$field = $known ? UR_Abilities_Forms::new_field( $type, $taken ) : null;

			if ( ! $field || is_wp_error( $field ) ) {
				$left_out[] = ! empty( $item['label'] ) && is_string( $item['label'] ) ? sanitize_text_field( $item['label'] ) : ( isset( $labels[ $type ] ) ? $labels[ $type ] : $type );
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

			if ( 'membership' === $type ) {
				$has_membership = true;

				$field->general_setting->membership_listing_option     = 'all';
				$field->general_setting->membership_group              = '0';
				$field->general_setting->membership_active_memberships = array();
			}

			$taken[] = $name;
			$list[]  = $field;

			if ( ! empty( $item['condition'] ) && is_array( $item['condition'] ) ) {
				if ( function_exists( 'URCL' ) ) {
					$pending[ count( $list ) - 1 ] = $item['condition'];
				} else {
					$no_logic = true;
				}
			}
		}

		self::apply_conditions( $list, $pending );

		if ( ! empty( array_diff( $required, $taken ) ) ) {
			return array();
		}

		return self::layout( $list );
	}

	/**
	 * Arrange fields into rows.
	 *
	 * A form with a membership field gets one row of two columns, like the default membership form:
	 * every other field stacked on the left and the membership field alone on the right. Other forms
	 * get one field per row.
	 *
	 * @since 5.3.5
	 *
	 * @param object[] $list Field objects in order.
	 * @return array Rows of grids of fields.
	 */
	private static function layout( $list ) {
		$membership = null;
		$others     = array();

		foreach ( $list as $field ) {
			if ( 'membership' === $field->field_key ) {
				$membership = $membership ? $membership : $field;
				continue;
			}

			$others[] = $field;
		}

		if ( $membership ) {
			return array( array( $others, array( $membership ) ) );
		}

		return array_map(
			function ( $field ) {
				return array( array( $field ) );
			},
			$others
		);
	}

	/**
	 * Turn the AI's show or hide rules into the Conditional Logic settings of each field.
	 *
	 * Rules that point at a missing, later or unsuitable field are dropped.
	 *
	 * @since 5.3.5
	 *
	 * @param object[] $list    Field objects in order.
	 * @param array    $pending Conditions from the AI keyed by row index.
	 * @return void
	 */
	private static function apply_conditions( $list, $pending ) {
		$operators = array( 'is', 'is_not', 'contains', 'empty', 'not_empty', 'greater_than', 'less_than' );
		$no_value  = array( 'empty', 'not_empty' );

		foreach ( $pending as $index => $condition ) {
			$field = $list[ $index ];

			if ( in_array( $field->general_setting->field_name, ur_get_required_fields(), true ) || empty( $condition['rules'] ) || ! is_array( $condition['rules'] ) ) {
				continue;
			}

			$groups = array();

			foreach ( $condition['rules'] as $rule ) {
				if ( ! is_array( $rule ) || empty( $rule['field'] ) || ! is_string( $rule['field'] ) || empty( $rule['operator'] ) || ! in_array( $rule['operator'], $operators, true ) ) {
					continue;
				}

				$trigger = null;

				for ( $i = 0; $i < $index; $i++ ) {
					if ( 0 === strcasecmp( (string) $list[ $i ]->general_setting->label, trim( $rule['field'] ) ) ) {
						$trigger = $list[ $i ];
					}
				}

				if ( ! $trigger || in_array( $trigger->general_setting->field_name, ur_get_required_fields(), true ) ) {
					continue;
				}

				$value = '';

				if ( ! in_array( $rule['operator'], $no_value, true ) ) {
					$value = isset( $rule['value'] ) && is_scalar( $rule['value'] ) ? sanitize_text_field( (string) $rule['value'] ) : '';

					if ( isset( $trigger->general_setting->options ) ) {
						$match = array_filter(
							(array) $trigger->general_setting->options,
							function ( $option ) use ( $value ) {
								return 0 === strcasecmp( $option, $value );
							}
						);
						$value = $match ? reset( $match ) : '';
					}

					if ( '' === $value ) {
						continue;
					}
				}

				$groups[] = array(
					'type'         => 'field',
					'triggerer_id' => $trigger->general_setting->field_name,
					'operator'     => $rule['operator'],
					'value'        => $value,
				);
			}

			if ( empty( $groups ) ) {
				continue;
			}

			$any    = isset( $condition['match'] ) && 'any' === $condition['match'];
			$nested = array();

			if ( $any ) {
				foreach ( $groups as $group ) {
					$nested[] = array(
						'type'       => 'group',
						'logic_gate' => '',
						'conditions' => array( $group ),
					);
				}
			} else {
				$nested[] = array(
					'type'       => 'group',
					'logic_gate' => count( $groups ) > 1 ? 'AND' : '',
					'conditions' => $groups,
				);
			}

			$field->advance_setting->enable_conditional_logic = '1';
			$field->advance_setting->cl_map                   = wp_json_encode(
				array(
					'action'    => isset( $condition['action'] ) && 'hide' === $condition['action'] ? 'hide' : 'show',
					'logic_map' => array(
						'type'       => 'group',
						'logic_gate' => 'OR',
						'conditions' => $nested,
					),
				)
			);
		}
	}

	/**
	 * Read a field's saved Conditional Logic back into a short form for the preview.
	 *
	 * @since 5.3.5
	 *
	 * @param object $field  Field object.
	 * @param array  $labels Field names mapped to their labels.
	 * @return array|null Action, match and rules with the trigger label, or null.
	 */
	private static function describe_condition( $field, $labels ) {
		if ( empty( $field->advance_setting->cl_map ) ) {
			return null;
		}

		$map = json_decode( $field->advance_setting->cl_map, true );

		if ( empty( $map['logic_map']['conditions'] ) ) {
			return null;
		}

		$rules  = array();
		$groups = $map['logic_map']['conditions'];

		foreach ( $groups as $group ) {
			foreach ( $group['conditions'] as $rule ) {
				$rules[] = array(
					'field'    => isset( $labels[ $rule['triggerer_id'] ] ) ? $labels[ $rule['triggerer_id'] ] : '',
					'operator' => $rule['operator'],
					'value'    => $rule['value'],
				);
			}
		}

		return array(
			'action' => $map['action'],
			'match'  => count( $groups ) > 1 ? 'any' : 'all',
			'rules'  => $rules,
		);
	}
}
