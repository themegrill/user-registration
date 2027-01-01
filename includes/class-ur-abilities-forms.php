<?php
/**
 * Ability callbacks for registration forms: the forms, their templates, fields and settings.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Ability callbacks for registration forms: the forms, their templates, fields and settings. */
class UR_Abilities_Forms {
	/** Form meta that marks a form an AI assistant created, holding the UTC time it was made. */
	const AI_CREATED_META = '_ur_created_by_ai';

	/**
	 * List a bounded page of forms.
	 *
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function list_forms( $input ) {
		$page             = UR_Abilities_Common::page( $input );
		$query            = new WP_Query(
			array(
				'post_type'      => 'user_registration',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => $page['per_page'] + 1,
				'offset'         => ( $page['page'] - 1 ) * $page['per_page'],
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$page['has_more'] = count( $query->posts ) > $page['per_page'];
		foreach ( array_slice( $query->posts, 0, $page['per_page'] ) as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$page['items'][] = self::form( $post );
			}
		}
		return $page;
	}

	/**
	 * Read field definitions, never arbitrary field settings or defaults.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function get_form( $input ) {
		$post = get_post( $input['id'] );
		if ( ! $post || 'user_registration' !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return UR_Abilities_Common::not_found();
		}
		$result           = self::form( $post );
		$result['fields'] = array();
		foreach ( ur_get_form_fields( $post->ID ) as $name => $field ) {
			$settings           = isset( $field->general_setting ) ? $field->general_setting : new stdClass();
			$result['fields'][] = array(
				'name'              => (string) $name,
				'type'              => isset( $field->field_key ) ? (string) $field->field_key : '',
				'label'             => isset( $settings->label ) ? wp_strip_all_tags( (string) $settings->label ) : '',
				'required'          => isset( $settings->required ) && ur_string_to_bool( $settings->required ),
				'choices'           => self::choices( $field ),
				'conditional_logic' => self::conditional_logic( $field ),
			);
		}
		// Rows of columns of field names, as the form builder lays them out.
		$result['layout'] = array();
		$rows             = json_decode( $post->post_content );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$columns = array();
			foreach ( (array) $row as $column ) {
				$names = array();
				foreach ( (array) $column as $field ) {
					if ( isset( $field->general_setting->field_name ) ) {
						$names[] = (string) $field->general_setting->field_name;
					}
				}
				$columns[] = $names;
			}
			$result['layout'][] = $columns;
		}
		return $result;
	}

	/**
	 * Lay a form's fields out in rows and columns and save it through the same code as the form builder.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function set_form_layout( $input ) {
		$form = self::form_layout( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		// Row settings such as repeater rows or row conditions are tied to row numbers, which a new layout changes.
		$row_data = json_decode( $form['row_data'], true );

		if ( ! empty( $row_data ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_invalid_form', __( 'This form has rows with their own settings, such as repeater rows or row conditions. Change its layout in the form builder.', 'user-registration' ) );
		}

		$fields = array();

		foreach ( $form['rows'] as $row ) {
			foreach ( (array) $row as $column ) {
				foreach ( (array) $column as $field ) {
					if ( isset( $field->general_setting->field_name ) ) {
						$fields[ $field->general_setting->field_name ] = $field;
					}
				}
			}
		}

		$rows   = array();
		$placed = array();

		foreach ( $input['rows'] as $row ) {
			$columns = array();

			foreach ( $row as $column ) {
				$list = array();

				foreach ( $column as $name ) {
					if ( ! isset( $fields[ $name ] ) ) {
						return self::field_not_found();
					}

					if ( isset( $placed[ $name ] ) ) {
						/* translators: %s: field name. */
						return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', sprintf( __( 'The %s field is placed more than once. Each field goes in one place.', 'user-registration' ), $name ) );
					}

					$placed[ $name ] = true;
					$list[]          = $fields[ $name ];
				}

				$columns[] = $list;
			}

			$rows[] = $columns;
		}

		$missing = array_diff( array_keys( $fields ), array_keys( $placed ) );

		if ( $missing ) {
			/* translators: %s: list of field names. */
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', sprintf( __( 'Place every field of the form. Missing: %s. To drop a field, remove it first.', 'user-registration' ), implode( ', ', $missing ) ) );
		}

		$form['rows']    = $rows;
		$form['row_ids'] = wp_json_encode( array_map( 'strval', array_keys( $rows ) ) );

		return self::save_form_layout( $form );
	}

	/**
	 * Serialize non-sensitive form identity.
	 *
	 * @param WP_Post $post Form.
	 * @return array
	 */
	private static function form( $post ) {
		return array(
			'id'     => (int) $post->ID,
			'title'  => wp_strip_all_tags( $post->post_title ),
			'status' => $post->post_status,
		);
	}

	/**
	 * List the form templates a new form can start from, as on the Add New form screen.
	 *
	 * @since 5.3.4
	 *
	 * @return array
	 */
	public static function list_form_templates() {
		$items = array();

		foreach ( self::form_templates() as $template ) {
			$items[] = array(
				'slug'      => (string) $template->slug,
				'title'     => wp_strip_all_tags( (string) ( $template->title ?? $template->slug ) ),
				'pro'       => ! empty( $template->isPro ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Remote template data.
				'plans'     => array_values( array_map( 'strval', (array) ( $template->plan ?? array() ) ) ),
				'addons'    => array_values( array_map( 'wp_strip_all_tags', (array) ( $template->addons ?? array() ) ) ),
				'available' => self::template_available( $template ),
			);
		}

		return array(
			'items'           => $items,
			'can_create_form' => ur_can_create_registration_form(),
		);
	}

	/**
	 * Create a draft form from a template through the same code as the Add New form screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function create_form( $input ) {
		if ( ! ur_can_create_registration_form() ) {
			return UR_Abilities_Error::forbidden( 'ur_abilities_forbidden', __( 'Multiple registration forms cannot be created. Turn on the Multiple Registration module first.', 'user-registration' ) );
		}

		$slug     = isset( $input['template'] ) ? $input['template'] : 'blank';
		$template = null;

		foreach ( self::form_templates() as $item ) {
			if ( $slug === $item->slug ) {
				$template = $item;
			}
		}

		if ( ! $template ) {
			return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'Form template not found. List the templates to see the slugs.', 'user-registration' ) );
		}

		if ( ! self::template_available( $template ) ) {
			return UR_Abilities_Error::forbidden( 'ur_ability_plan_required', __( 'This template needs a higher plan. Pick a template marked as available.', 'user-registration' ) );
		}

		// The template is saved as JSON in the post content, which the HTML filter for the AI user would break.
		$title   = sanitize_text_field( $input['title'] );
		$form_id = UR_Abilities_Common::save_without_html_filter(
			function () use ( $title, $slug ) {
				return UR()->form->create( $title, $slug );
			}
		);

		if ( ! $form_id || is_wp_error( $form_id ) ) {
			return UR_Abilities_Error::failed( 'ur_abilities_create_failed', __( 'Something went wrong, please try again later', 'user-registration' ) );
		}

		// The admin opens a new form in the builder; an AI-made form waits as a draft, with the asked title, for the admin to publish.
		wp_update_post(
			array(
				'ID'          => $form_id,
				'post_title'  => sanitize_text_field( $input['title'] ),
				'post_status' => 'draft',
			)
		);

		// Mark the form as made by AI, so usage statistics can count AI-made forms even after the admin edits them.
		update_post_meta( $form_id, self::AI_CREATED_META, gmdate( 'c' ) );
		update_post_meta( $form_id, self::AI_CREATED_META . '_app', UR_Abilities_Activity::app_name() );
		update_post_meta( $form_id, self::AI_CREATED_META . '_user', get_current_user_id() );

		return self::get_form( array( 'id' => $form_id ) );
	}

	/**
	 * Add a field to a form and save it through the same code as the form builder.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function add_form_field( $input ) {
		$form = self::form_layout( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		if ( 'invite_code' === $input['type'] && ! function_exists( 'ur_register_invite_code_field' ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_addon_inactive', __( 'The Invite Codes addon is not active. Turn on user-registration-invite-codes before adding this field.', 'user-registration' ) );
		}

		if ( ! in_array( $input['type'], self::field_types(), true ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_type', __( 'This field type is not available here. Pro fields need Pro, and password fields cannot be added.', 'user-registration' ) );
		}

		if ( 'invite_code' === $input['type'] ) {
			// Only check now. The code is moved to the form after the field is saved, so a refused field leaves it where it was.
			$ready = self::prepare_invite_field( (int) $input['form_id'], isset( $input['code'] ) ? (string) $input['code'] : '', false );

			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
		}

		$field = self::new_field( $input['type'], self::field_names( $form['rows'] ) );

		if ( is_wp_error( $field ) ) {
			return $field;
		}

		$error = self::apply_field_changes( $field, $input );

		if ( is_wp_error( $error ) ) {
			return $error;
		}

		$after = isset( $input['after_field'] ) ? self::find_field( $form['rows'], $input['after_field'] ) : null;

		if ( isset( $input['after_field'] ) && ! $after ) {
			return self::field_not_found();
		}

		if ( $after ) {
			array_splice( $form['rows'][ $after[0] ][ $after[1] ], $after[2] + 1, 0, array( $field ) );
		} else {
			// Like a field dropped at the end of the form: the last column of the last row.
			$row  = count( $form['rows'] ) - 1;
			$grid = count( $form['rows'][ $row ] ) - 1;

			$form['rows'][ $row ][ $grid ][] = $field;
		}

		$saved = self::save_form_layout( $form );

		if ( ! is_wp_error( $saved ) && 'invite_code' === $input['type'] && ! empty( $input['code'] ) ) {
			self::link_code( (string) $input['code'], (int) $input['form_id'] );
		}

		return $saved;
	}

	/**
	 * Build a new field of a type with the form builder's defaults.
	 *
	 * @since 5.3.5
	 *
	 * @param string $type  Field type.
	 * @param array  $taken Field names already used on the form.
	 * @return object|WP_Error
	 */
	public static function new_field( $type, $taken ) {
		$class = ur_load_form_field_class( $type );

		if ( ! $class || ! class_exists( $class ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_type', __( 'This field type is not available here.', 'user-registration' ) );
		}

		$field_class = $class::get_instance();

		// Same naming as the form builder: WordPress user fields are named after the field, the rest get the class default.
		$field_name = in_array( $type, ur_get_fields_without_prefix(), true )
			? trim( str_replace( 'user_registration_', '', $field_class->id ) )
			: (string) $field_class->get_general_setting_data( 'field_name' );

		if ( in_array( $field_name, $taken, true ) ) {
			if ( ! preg_match( '/_\d+$/', $field_name ) ) {
				/* translators: %s: field type. */
				return UR_Abilities_Error::conflict( 'ur_abilities_no_change', sprintf( __( 'This form already has a %s field.', 'user-registration' ), $type ) );
			}

			$base = preg_replace( '/_\d+$/', '', $field_name );
			$n    = time();

			while ( in_array( $base . '_' . $n, $taken, true ) ) {
				++$n;
			}

			$field_name = $base . '_' . $n;
		}

		$field = (object) array(
			'field_key'       => $type,
			'general_setting' => (object) array(
				'label'       => (string) $field_class->get_general_setting_data( 'label' ),
				'description' => '',
				'placeholder' => '',
				'required'    => 'false',
				'hide_label'  => 'false',
				'field_name'  => $field_name,
			),
			'advance_setting' => (object) array( 'custom_class' => '' ),
			'icon'            => (string) ( $field_class->registered_fields_config['icon'] ?? '' ),
		);

		if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
			$field->general_setting->options = array( __( 'First Choice', 'user-registration' ), __( 'Second Choice', 'user-registration' ), __( 'Third Choice', 'user-registration' ) );
		}

		return $field;
	}

	/**
	 * Change a field's label, required setting, placeholder, description or choices.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function update_form_field( $input ) {
		$form = self::form_layout( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$at = self::find_field( $form['rows'], $input['field_name'] );

		if ( ! $at ) {
			return self::field_not_found();
		}

		$error = self::apply_field_changes( $form['rows'][ $at[0] ][ $at[1] ][ $at[2] ], $input );

		return is_wp_error( $error ) ? $error : self::save_form_layout( $form );
	}

	/**
	 * Describe what removing a field would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_remove_form_field( $input ) {
		$form = self::form_layout( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$at = self::find_field( $form['rows'], $input['field_name'] );

		if ( ! $at ) {
			return self::field_not_found();
		}

		$field   = $form['rows'][ $at[0] ][ $at[1] ][ $at[2] ];
		$blocked = self::required_field_removal_error( $field, $form['post']->ID );

		if ( is_wp_error( $blocked ) ) {
			return $blocked;
		}

		return sprintf(
			/* translators: 1: field label, 2: field name, 3: form title. */
			__( 'Remove the "%1$s" field (%2$s) from the %3$s form, like deleting it in the form builder. New sign-ups will not be asked for it. Answers members already gave stay in their profiles.', 'user-registration' ),
			$field->general_setting->label ?? '',
			$input['field_name'],
			$form['post']->post_title
		);
	}

	/**
	 * Remove a field and save the form through the same code as the form builder.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function remove_form_field( $input ) {
		$form = self::form_layout( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$at = self::find_field( $form['rows'], $input['field_name'] );

		if ( ! $at ) {
			return self::field_not_found();
		}

		$blocked = self::required_field_removal_error( $form['rows'][ $at[0] ][ $at[1] ][ $at[2] ], $form['post']->ID );

		if ( is_wp_error( $blocked ) ) {
			return $blocked;
		}

		array_splice( $form['rows'][ $at[0] ][ $at[1] ], $at[2], 1 );

		return self::save_form_layout( $form );
	}

	/**
	 * Say what a conditional logic change would do.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_set_field_conditional_logic( $input ) {
		$change = self::conditional_logic_change( $input );

		if ( is_wp_error( $change ) ) {
			return $change;
		}

		return sprintf(
			/* translators: 1: field name, 2: form title. */
			__( 'Change the conditional logic of the %1$s field on the published %2$s form. It applies to new sign-ups at once and replaces any rules the field has now.', 'user-registration' ),
			$input['field_name'],
			$change['form']['post']->post_title
		);
	}

	/**
	 * Show or hide a field depending on other fields, or turn that off.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function set_field_conditional_logic( $input ) {
		$change = self::conditional_logic_change( $input );

		if ( is_wp_error( $change ) ) {
			return $change;
		}

		$field   = $change['field'];
		$setting = isset( $field->advance_setting ) ? $field->advance_setting : new stdClass();

		if ( $change['rules'] ) {
			$gate   = isset( $input['match'] ) && 'any' === $input['match'] ? 'OR' : 'AND';
			$cl_map = array(
				'action'    => isset( $input['action'] ) && 'hide' === $input['action'] ? 'hide' : 'show',
				'logic_map' => array(
					'type'       => 'group',
					'logic_gate' => $gate,
					'conditions' => array(
						array(
							'type'       => 'group',
							'logic_gate' => $gate,
							'conditions' => $change['rules'],
						),
					),
				),
			);

			$setting->enable_conditional_logic = '1';
			$setting->cl_map                   = wp_json_encode( $cl_map );
		} else {
			$setting->enable_conditional_logic = '';
		}

		$field->advance_setting = $setting;

		return self::save_form_layout( $change['form'] );
	}

	/**
	 * Check a conditional logic request.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error form, field and rules.
	 */
	private static function conditional_logic_change( $input ) {
		if ( ! class_exists( 'UserRegistrationConditionalLogic' ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_addon_inactive', __( 'Conditional logic is not active on this site. It needs a paid plan with the Conditional Logic addon turned on.', 'user-registration' ) );
		}

		$form = self::form_layout( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$at = self::find_field( $form['rows'], $input['field_name'] );

		if ( ! $at ) {
			return self::field_not_found();
		}

		$field = $form['rows'][ $at[0] ][ $at[1] ][ $at[2] ];
		$key   = isset( $field->field_key ) ? (string) $field->field_key : '';

		// The builder never offers logic on the account fields, and a hidden one stops people signing up.
		if ( $input['rules'] && in_array( $key, array( 'user_login', 'user_email', 'user_confirm_email', 'user_pass', 'user_confirm_password' ), true ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'The username, email and password fields always have to be shown, so they cannot have conditional logic.', 'user-registration' ) );
		}

		$names = self::field_names( $form['rows'] );
		$rules = array();

		foreach ( $input['rules'] as $rule ) {
			$name     = (string) ( $rule['field_name'] ?? '' );
			$operator = (string) ( $rule['operator'] ?? '' );
			$value    = sanitize_text_field( $rule['value'] ?? '' );

			if ( $name === $input['field_name'] || ! in_array( $name, $names, true ) ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'Each rule must use another field of this form.', 'user-registration' ) );
			}

			$trigger = self::find_field( $form['rows'], $name );

			$source = $form['rows'][ $trigger[0] ][ $trigger[1] ][ $trigger[2] ];

			// The same types the builder leaves out of its trigger list.
			if ( in_array( $source->field_key ?? '', array( 'phone', 'file', 'profile_picture', 'single_item', 'section_title', 'html', 'wysiwyg', 'hidden', 'billing_address_title', 'shipping_address_title' ), true ) ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'The form builder does not offer this kind of field for rules, so a rule cannot use it.', 'user-registration' ) );
			}

			if ( '' === $value && ! in_array( $operator, array( 'empty', 'not_empty' ), true ) ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'This operator needs a value.', 'user-registration' ) );
			}

			$choices = self::choices( $source );

			if ( $choices && ! in_array( $operator, array( 'empty', 'not_empty' ), true ) && ! in_array( $value, $choices, true ) ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'Use one of the choices that get-form lists for that field.', 'user-registration' ) );
			}

			$rules[] = array(
				'type'         => 'field',
				'triggerer_id' => $name,
				'operator'     => $operator,
				'value'        => $value,
			);
		}

		return array(
			'form'  => $form,
			'field' => $field,
			'rules' => $rules,
		);
	}

	/**
	 * The values a choice field submits.
	 *
	 * @param object $field Field.
	 * @return array
	 */
	private static function choices( $field ) {
		$key = isset( $field->field_key ) ? (string) $field->field_key : '';

		// These send something other than what the field shows, and rules compare against what is sent.
		if ( in_array( $key, array( 'privacy_policy', 'mailchimp', 'separate_shipping' ), true ) ) {
			return array( 'checked', 'unchecked' );
		}

		if ( in_array( $key, array( 'country', 'billing_country', 'shipping_country' ), true ) ) {
			$class = ur_load_form_field_class( 'country' );
			return array_keys( $class::get_instance()->get_country() );
		}

		// The membership field sends the plan's ID.
		if ( 'membership' === $key ) {
			$service = '\WPEverest\URMembership\Admin\Services\MembershipService';
			$plans   = class_exists( $service ) ? ( new $service() )->list_active_memberships() : array();
			return array_map( 'strval', array_column( (array) $plans, 'ID' ) );
		}

		// Multiple Choice sends the price even when it shows images.
		if ( 'multiple_choice' !== $key && ! empty( $field->general_setting->image_choice ) && ur_string_to_bool( $field->general_setting->image_choice ) ) {
			return array_map( 'strval', array_keys( (array) ( $field->general_setting->image_options ?? array() ) ) );
		}

		$selling = ! empty( $field->general_setting->selling_price ) && ur_string_to_bool( $field->general_setting->selling_price );
		$choices = array();

		foreach ( (array) ( $field->general_setting->options ?? array() ) as $option ) {
			// Multiple Choice saves a label with a price, and the price is what gets submitted.
			if ( is_object( $option ) || is_array( $option ) ) {
				$option = (array) $option;
				$option = $selling ? ( $option['sell_value'] ?? '' ) : ( $option['value'] ?? '' );
				// The form sends a price as a plain number, so 10.00 arrives as 10.
				$option = is_numeric( $option ) ? abs( $option + 0 ) : $option;
				// Subscription Plan drops the decimals of a selling price.
				$option = $selling && 'subscription_plan' === $key ? absint( $option ) : $option;
			}

			if ( is_scalar( $option ) && '' !== (string) $option ) {
				$choices[] = wp_strip_all_tags( (string) $option );
			}
		}

		return $choices;
	}

	/**
	 * Read a field's conditional logic, keeping how its rules are grouped.
	 *
	 * @param object $field Field.
	 * @return array
	 */
	private static function conditional_logic( $field ) {
		$setting = isset( $field->advance_setting ) ? $field->advance_setting : new stdClass();
		$result  = array(
			'enabled' => isset( $setting->enable_conditional_logic ) && ur_string_to_bool( $setting->enable_conditional_logic ),
			'action'  => '',
			'match'   => '',
			'rules'   => array(),
		);

		if ( ! $result['enabled'] ) {
			return $result;
		}

		// Rules saved by older versions are converted the way the addon converts them.
		if ( ! isset( $setting->cl_map ) && class_exists( 'URCL_Field_Settings' ) ) {
			$setting = URCL_Field_Settings::migrate_to_logic_map_schema( (object) array( 'advance_setting' => clone $setting ) )->advance_setting;
		}

		$map = isset( $setting->cl_map ) ? json_decode( is_string( $setting->cl_map ) ? $setting->cl_map : wp_json_encode( $setting->cl_map ), true ) : null;

		if ( empty( $map['logic_map']['conditions'] ) ) {
			return $result;
		}

		$root = $map['logic_map'];

		// The builder wraps a plain list of rules in one extra group.
		if ( 1 === count( $root['conditions'] ) && isset( $root['conditions'][0]['conditions'] ) ) {
			$root = $root['conditions'][0];
		}

		$group            = self::conditional_logic_group( $root );
		$result['action'] = (string) ( $map['action'] ?? '' );
		$result['match']  = $group['match'];
		$result['rules']  = $group['rules'];

		return $result;
	}

	/**
	 * Read one group of conditional logic rules.
	 *
	 * @param array $group Group from the logic map.
	 * @return array match, and rules that are each a field rule or another group.
	 */
	private static function conditional_logic_group( $group ) {
		$rules = array();

		foreach ( (array) ( $group['conditions'] ?? array() ) as $rule ) {
			if ( isset( $rule['conditions'] ) ) {
				$rules[] = self::conditional_logic_group( $rule );
				continue;
			}

			$value   = $rule['value'] ?? '';
			$rules[] = array(
				'field_name' => (string) ( $rule['triggerer_id'] ?? '' ),
				'operator'   => (string) ( $rule['operator'] ?? '' ),
				'value'      => wp_strip_all_tags( is_array( $value ) ? implode( ', ', $value ) : (string) $value ),
			);
		}

		return array(
			'match' => 'AND' === ( $group['logic_gate'] ?? '' ) ? 'all' : 'any',
			'rules' => $rules,
		);
	}

	/**
	 * Move a field after another field, or to the top of the form.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function move_form_field( $input ) {
		$form = self::form_layout( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$at = self::find_field( $form['rows'], $input['field_name'] );

		if ( ! $at || ( isset( $input['after_field'] ) && ( $input['after_field'] === $input['field_name'] || ! self::find_field( $form['rows'], $input['after_field'] ) ) ) ) {
			return self::field_not_found();
		}

		$field = array_splice( $form['rows'][ $at[0] ][ $at[1] ], $at[2], 1 );

		if ( isset( $input['after_field'] ) ) {
			$after = self::find_field( $form['rows'], $input['after_field'] );
			array_splice( $form['rows'][ $after[0] ][ $after[1] ], $after[2] + 1, 0, $field );
		} else {
			array_unshift( $form['rows'][0][0], $field[0] );
		}

		return self::save_form_layout( $form );
	}

	/**
	 * Read the form settings AI assistants may change, with the shortcode that places the form.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function get_form_settings( $input ) {
		$post = self::form_post( $input['id'] );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$current  = array();
		$settings = array();

		foreach ( ur_admin_form_settings_fields( $post->ID ) as $field ) {
			if ( ! empty( $field['id'] ) ) {
				$current[ $field['id'] ] = $field['default'] ?? '';
			}
		}

		foreach ( self::form_setting_ids() as $key => $setting_id ) {
			$value            = $current[ $setting_id ] ?? '';
			$settings[ $key ] = in_array( $key, array( 'redirect_page_id', 'redirect_delay', 'success_message_position' ), true ) ? (int) $value : (string) $value;
		}

		return array(
			'id'        => (int) $post->ID,
			'title'     => wp_strip_all_tags( $post->post_title ),
			'status'    => $post->post_status,
			'shortcode' => '[user_registration_form id="' . (int) $post->ID . '"]',
			'settings'  => $settings,
			'choices'   => array(
				'login_option' => array_keys( ur_login_option() ),
				'default_role' => self::allowed_roles(),
			),
		);
	}

	/**
	 * Describe what changing form settings would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_update_form_settings( $input ) {
		$values = self::form_setting_values( $input );

		if ( is_wp_error( $values ) ) {
			return $values;
		}

		$labels = array();

		foreach ( $input['settings'] as $key => $value ) {
			$labels[] = $key . ' = ' . ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : $value );
		}

		return sprintf(
			/* translators: 1: form title, 2: list of changes. */
			__( 'Change these settings of the %1$s form, like saving them in the form builder: %2$s. Other settings stay as they are.', 'user-registration' ),
			$values['post']->post_title,
			implode( '; ', $labels )
		);
	}

	/**
	 * Change form settings through the same code as the form builder.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function update_form_settings( $input ) {
		$values = self::form_setting_values( $input );

		if ( is_wp_error( $values ) ) {
			return $values;
		}

		include_once UR_ABSPATH . 'includes/admin/functions-ur-admin.php';
		ur_update_form_setting_values( $values['post']->ID, $values['values'] );

		return self::get_form_settings( array( 'id' => $values['post']->ID ) );
	}

	/**
	 * Templates the form create code can use: the first section of the Add New form screen's list.
	 *
	 * @return array
	 */
	private static function form_templates() {
		$sections = UR_Admin_Form_Templates::get_template_data();

		return is_array( $sections ) && isset( $sections[0]->templates ) && is_array( $sections[0]->templates ) ? array_filter(
			$sections[0]->templates,
			function ( $template ) {
				return isset( $template->slug );
			}
		) : array();
	}

	/**
	 * Whether this site's edition and plan include a template, the way the template screen locks them.
	 *
	 * @param object $template Template.
	 * @return bool
	 */
	private static function template_available( $template ) {
		if ( empty( $template->isPro ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Remote template data.
			return true;
		}

		if ( ! UR_PRO_ACTIVE ) {
			return false;
		}

		$license = ur_get_license_plan();
		$site    = ! empty( $license->item_plan ) ? trim( strtolower( $license->item_plan ) ) : '';

		// Same ladder as the template screen: a Personal template works on every paid plan, a Plus one from Plus up.
		$ladder = array(
			UR_Abilities::PLAN_PERSONAL => array( UR_Abilities::PLAN_PERSONAL, UR_Abilities::PLAN_PLUS, UR_Abilities::PLAN_PROFESSIONAL, UR_Abilities::LICENSE_AGENCY ),
			UR_Abilities::PLAN_PLUS     => array( UR_Abilities::PLAN_PLUS, UR_Abilities::PLAN_PROFESSIONAL, UR_Abilities::LICENSE_AGENCY ),
		);

		foreach ( (array) ( $template->plan ?? array() ) as $plan ) {
			if ( in_array( $site, $ladder[ $plan ] ?? array( $plan ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Field types AI assistants may add: the types this site registers, without password fields.
	 *
	 * @return array
	 */
	private static function field_types() {
		return array_values( array_diff( ur_get_registered_form_fields(), array( 'user_pass', 'user_confirm_password', 'password' ) ) );
	}

	/**
	 * Find a form and read its fields and layout the way the form builder stores them.
	 *
	 * @param int $id Form ID.
	 * @return array|WP_Error Post, rows, row IDs and row details.
	 */
	private static function form_layout( $id ) {
		$post = self::form_post( $id );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$rows = json_decode( $post->post_content );

		if ( ! is_array( $rows ) || empty( $rows ) || ! is_array( $rows[0] ) || empty( $rows[0] ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_invalid_form', __( 'This form has no fields layout to change. Open it in the form builder first.', 'user-registration' ) );
		}

		return array(
			'post'     => $post,
			'rows'     => $rows,
			'row_ids'  => (string) get_post_meta( $post->ID, 'user_registration_form_row_ids', true ),
			'row_data' => (string) get_post_meta( $post->ID, 'user_registration_form_row_data', true ),
		);
	}

	/**
	 * Find a registration form the current user may edit.
	 *
	 * @param int $id Form ID.
	 * @return WP_Post|WP_Error
	 */
	private static function form_post( $id ) {
		$post = get_post( $id );

		return $post && 'user_registration' === $post->post_type && 'trash' !== $post->post_status ? $post : UR_Abilities_Common::not_found();
	}

	/**
	 * Save changed fields through the form builder's save, keeping the form's status and settings as they are.
	 *
	 * @param array $form Form from form_layout().
	 * @return array|WP_Error
	 */
	private static function save_form_layout( $form ) {
		try {
			// The form is saved as JSON in the post content. An existing label can hold HTML, such as a link in a Terms
			// checkbox, and the HTML filter for the AI user would rewrite its quotes and break the form. The fields the AI
			// sends were cleaned when they were set.
			UR_Abilities_Common::save_without_html_filter(
				function () use ( $form ) {
					UR_AJAX::save_form_data(
						array(
							'form_id'      => $form['post']->ID,
							'form_name'    => $form['post']->post_title,
							'form_data'    => $form['rows'],
							'row_ids'      => $form['row_ids'],
							'row_data'     => $form['row_data'],
							'setting_data' => null,
							'post_status'  => $form['post']->post_status,
						)
					);
				}
			);
		} catch ( Exception $e ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_form', wp_strip_all_tags( $e->getMessage() ) );
		}

		return self::get_form( array( 'id' => $form['post']->ID ) );
	}

	/**
	 * Refuse to remove a field the registration form must keep, before a preview promises the removal.
	 *
	 * Email and password are required. Password can go when the form creates the password itself.
	 *
	 * @param object $field   Field from the form layout.
	 * @param int    $form_id Form ID.
	 * @return WP_Error|null
	 */
	private static function required_field_removal_error( $field, $form_id ) {
		$key      = isset( $field->field_key ) ? (string) $field->field_key : '';
		$required = ur_get_required_fields();

		if ( ur_string_to_bool( get_post_meta( $form_id, 'user_registration_pro_auto_password_activate', true ) ) ) {
			$required = array_values( array_diff( $required, array( 'user_pass' ) ) );
		}

		if ( '' === $key || ! in_array( $key, $required, true ) ) {
			return null;
		}

		$label = wp_strip_all_tags( (string) ( $field->general_setting->label ?? $key ) );

		return UR_Abilities_Error::conflict(
			'ur_abilities_field_required',
			sprintf(
				/* translators: %s: field label. */
				__( 'The "%s" field is required on a registration form, so it cannot be removed.', 'user-registration' ),
				str_replace( '%', '%%', $label )
			)
		);
	}

	/**
	 * Apply the asked changes to a field's general settings.
	 *
	 * @since 5.3.5
	 *
	 * @param object $field Field from the form layout.
	 * @param array  $input Validated input.
	 * @return true|WP_Error
	 */
	public static function apply_field_changes( $field, $input ) {
		$settings = $field->general_setting;

		if ( isset( $input['required'] ) && in_array( $settings->field_name ?? '', ur_get_required_fields(), true ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'This field is always required.', 'user-registration' ) );
		}

		if ( isset( $input['options'] ) && ! isset( $settings->options ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'Only dropdown, radio and checkbox fields have choices.', 'user-registration' ) );
		}

		foreach ( array( 'label', 'placeholder', 'description' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$settings->$key = sanitize_text_field( $input[ $key ] );
			}
		}

		if ( isset( $input['required'] ) ) {
			$settings->required = $input['required'] ? '1' : 'false';
		}

		if ( isset( $input['options'] ) ) {
			$settings->options = array_values( array_filter( array_map( 'sanitize_text_field', $input['options'] ), 'strlen' ) );
		}

		return true;
	}

	/**
	 * Find a field by its field name.
	 *
	 * @param array  $rows       Rows of grids of fields.
	 * @param string $field_name Field name.
	 * @return array|null Row, grid and position, or null.
	 */
	private static function find_field( $rows, $field_name ) {
		foreach ( $rows as $r => $grids ) {
			foreach ( (array) $grids as $g => $fields ) {
				foreach ( (array) $fields as $i => $field ) {
					if ( isset( $field->general_setting->field_name ) && $field_name === $field->general_setting->field_name ) {
						return array( $r, $g, $i );
					}
				}
			}
		}

		return null;
	}

	/**
	 * List every field name used in a form.
	 *
	 * @param array $rows Rows of grids of fields.
	 * @return array
	 */
	private static function field_names( $rows ) {
		$names = array();

		foreach ( $rows as $grids ) {
			foreach ( (array) $grids as $fields ) {
				foreach ( (array) $fields as $field ) {
					if ( isset( $field->general_setting->field_name ) ) {
						$names[] = $field->general_setting->field_name;
					}
				}
			}
		}

		return $names;
	}

	/**
	 * Return a uniform missing-field error.
	 *
	 * @return WP_Error
	 */
	private static function field_not_found() {
		return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'Field not found in this form. Read the form to see its field names.', 'user-registration' ) );
	}

	/**
	 * Form settings AI assistants may change, keyed by the name the ability uses.
	 *
	 * @return array
	 */
	private static function form_setting_ids() {
		return array(
			'login_option'                => 'user_registration_form_setting_login_options',
			'default_role'                => 'user_registration_form_setting_default_user_role',
			'redirect_after_registration' => 'user_registration_form_setting_redirect_after_registration',
			'redirect_page_id'            => 'user_registration_form_setting_redirect_page',
			'redirect_url'                => 'user_registration_form_setting_redirect_options',
			'redirect_delay'              => 'user_registration_form_setting_redirect_after',
			'submit_label'                => 'user_registration_form_setting_form_submit_label',
			'success_message_position'    => 'user_registration_form_setting_success_message_position',
		);
	}

	/**
	 * Roles new members may get from a form: every known role that cannot manage the site.
	 *
	 * @return array
	 */
	private static function allowed_roles() {
		return array_values(
			array_filter(
				array_keys( ur_get_default_admin_roles() ),
				function ( $role ) {
					return UR_Abilities_Guard::role_allowed( $role );
				}
			)
		);
	}

	/**
	 * Check asked setting changes and turn them into setting IDs and values.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error Form post and values keyed by setting ID.
	 */
	private static function form_setting_values( $input ) {
		$post = self::form_post( $input['form_id'] );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$settings = (array) $input['settings'];

		if ( empty( $settings ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_no_change', __( 'Give at least one setting to change.', 'user-registration' ) );
		}

		$invalid = function ( $message ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', $message );
		};

		if ( isset( $settings['login_option'] ) && ! array_key_exists( $settings['login_option'], ur_login_option() ) ) {
			return $invalid( __( 'Unknown login option.', 'user-registration' ) );
		}

		if ( isset( $settings['default_role'] ) && ! in_array( $settings['default_role'], self::allowed_roles(), true ) ) {
			return $invalid( __( 'New members cannot get this role. Admin-level roles are never allowed.', 'user-registration' ) );
		}

		if ( ! empty( $settings['redirect_page_id'] ) && 'publish' !== get_post_status( $settings['redirect_page_id'] ) ) {
			return $invalid( __( 'The redirect page must be a published page.', 'user-registration' ) );
		}

		if ( isset( $settings['redirect_url'] ) && ! wp_http_validate_url( $settings['redirect_url'] ) ) {
			return $invalid( __( 'The redirect URL must be a full web address.', 'user-registration' ) );
		}

		$values = array();

		foreach ( self::form_setting_ids() as $key => $setting_id ) {
			if ( isset( $settings[ $key ] ) ) {
				$values[ $setting_id ] = 'redirect_url' === $key ? esc_url_raw( $settings[ $key ] ) : sanitize_text_field( (string) $settings[ $key ] );
			}
		}

		return array(
			'post'   => $post,
			'values' => $values,
		);
	}

	/**
	 * List invite codes, including a raw list, the way the Invite Codes screen does.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function list_invite_codes( $input ) {
		$missing = self::invite_addon_missing();

		if ( is_wp_error( $missing ) ) {
			return $missing;
		}

		$rows  = self::invite_rows( isset( $input['form_id'] ) ? (int) $input['form_id'] : 0 );
		$page  = UR_Abilities_Common::page( $input );
		$slice = array_slice( $rows, ( $page['page'] - 1 ) * $page['per_page'], $page['per_page'] );

		$page['has_more'] = count( $rows ) > $page['page'] * $page['per_page'];
		$page['items']    = $slice;
		$page['raw']      = implode( "\n", array_column( $rows, 'code' ) );

		return $page;
	}

	/**
	 * Add one invite code for a form, like Add New on the Invite Codes screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function create_invite_code( $input ) {
		$ready = self::invite_form( (int) $input['form_id'] );

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$code = self::clean_invite_code( $input['code'] ?? '' );

		if ( '' === $code ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'An invite code can use letters, numbers, hyphens and underscores.', 'user-registration' ) );
		}

		$codes = self::invite_codes();

		if ( isset( $codes[ $code ] ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'That invite code already exists. Change it with update-invite-code, or choose another code.', 'user-registration' ) );
		}

		$details = self::invite_limits( $input );

		if ( is_wp_error( $details ) ) {
			return $details;
		}

		$row = self::with_invite_role( self::new_invite_row( (int) $input['form_id'], $details, 'manual' ), $input );

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$codes[ $code ] = $row;
		self::save_invite_codes( $codes );

		return self::invite_output( $code, $codes[ $code ] );
	}

	/**
	 * Generate random invite codes for a form, like Generate Random Codes.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function generate_invite_codes( $input ) {
		$ready = self::invite_form( (int) $input['form_id'] );

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$prefix = isset( $input['prefix'] ) ? self::clean_invite_code( $input['prefix'] ) : '';

		if ( isset( $input['prefix'] ) && '' === $prefix ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'A code prefix can use letters, numbers, hyphens and underscores.', 'user-registration' ) );
		}

		$details = self::invite_limits( $input );

		if ( is_wp_error( $details ) ) {
			return $details;
		}

		$sample = self::with_invite_role( self::new_invite_row( (int) $input['form_id'], $details, 'random' ), $input );

		if ( is_wp_error( $sample ) ) {
			return $sample;
		}

		$codes   = self::invite_codes();
		$created = array();
		$count   = (int) $input['count'];

		for ( $n = 0; $n < $count; $n++ ) {
			$made = self::random_invite_code( $prefix, $codes );

			if ( '' === $made ) {
				return UR_Abilities_Error::failed( 'ur_abilities_create_failed', __( 'A unique invite code could not be generated. Try a different prefix.', 'user-registration' ) );
			}

			$codes[ $made ] = $sample;
			$created[]      = self::invite_output( $made, $codes[ $made ] );
		}

		self::save_invite_codes( $codes );

		return array(
			'items' => $created,
			'raw'   => implode( "\n", array_column( $created, 'code' ) ),
		);
	}

	/**
	 * Point an existing invite code at a form, like Select Form on the Invite Codes screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function link_invite_code( $input ) {
		$ready = self::invite_form( (int) $input['form_id'] );

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		return self::link_code( (string) $input['code'], (int) $input['form_id'] );
	}

	/**
	 * Change an invite code, like Edit on the Invite Codes screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function update_invite_code( $input ) {
		$missing = self::invite_addon_missing();

		if ( is_wp_error( $missing ) ) {
			return $missing;
		}

		$code  = self::clean_invite_code( $input['code'] ?? '' );
		$codes = self::invite_codes();

		if ( '' === $code || ! isset( $codes[ $code ] ) || ! is_array( $codes[ $code ] ) ) {
			return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'That invite code does not exist. List them, or create a new one.', 'user-registration' ) );
		}

		$row     = $codes[ $code ];
		$target  = $code;
		$allowed = self::assert_invite_row_allowed( $row );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( isset( $input['new_code'] ) ) {
			$target = self::clean_invite_code( $input['new_code'] );

			if ( '' === $target ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'An invite code can use letters, numbers, hyphens and underscores.', 'user-registration' ) );
			}

			if ( $target !== $code && isset( $codes[ $target ] ) ) {
				return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'That invite code already exists. Choose another code.', 'user-registration' ) );
			}
		}

		if ( isset( $input['form_id'] ) ) {
			$ready = self::invite_form( (int) $input['form_id'] );

			if ( is_wp_error( $ready ) ) {
				return $ready;
			}

			$row['form'] = (string) (int) $input['form_id'];
		}

		if ( array_key_exists( 'user_limit', $input ) ) {
			$row['user_limit'] = self::clean_user_limit( $input['user_limit'] );
		}

		if ( array_key_exists( 'expiry_date', $input ) ) {
			$expiry = self::clean_expiry( $input['expiry_date'] );

			if ( null === $expiry ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'The expiry date must be a date like 2026-12-31, or left empty.', 'user-registration' ) );
			}

			$row['expiry_date'] = $expiry;
		}

		$row = self::with_invite_role( $row, $input );

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		if ( $target !== $code ) {
			unset( $codes[ $code ] );
		}

		$codes[ $target ] = $row;
		self::save_invite_codes( $codes );

		return self::invite_output( $target, $row );
	}

	/**
	 * Say which invite codes would be deleted.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_delete_invite_codes( $input ) {
		$picked = self::pick_invite_codes( $input['codes'] ?? array() );

		if ( is_wp_error( $picked ) ) {
			return $picked;
		}

		return sprintf(
			/* translators: %s: invite codes, comma separated. */
			__( 'Delete these invite codes: %s. People will no longer be able to register with them.', 'user-registration' ),
			implode( ', ', $picked )
		);
	}

	/**
	 * Delete invite codes, like Delete and the bulk delete on the Invite Codes screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function delete_invite_codes( $input ) {
		$picked = self::pick_invite_codes( $input['codes'] ?? array() );

		if ( is_wp_error( $picked ) ) {
			return $picked;
		}

		$codes = self::invite_codes();

		foreach ( $picked as $code ) {
			unset( $codes[ $code ] );
		}

		self::save_invite_codes( $codes );

		return array(
			'deleted' => count( $picked ),
			'codes'   => $picked,
		);
	}

	/**
	 * Add invite codes from a list, like Import Invite Codes. A code that already exists is left as it is.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function import_invite_codes( $input ) {
		$ready = self::invite_form( (int) $input['form_id'] );

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$codes   = self::invite_codes();
		$added   = array();
		$skipped = array();

		foreach ( (array) $input['codes'] as $item ) {
			$item = is_array( $item ) ? $item : array();
			$code = self::clean_invite_code( $item['code'] ?? '' );

			if ( '' === $code ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'An invite code can use letters, numbers, hyphens and underscores.', 'user-registration' ) );
			}

			if ( isset( $codes[ $code ] ) ) {
				$skipped[] = $code;
				continue;
			}

			$details = self::invite_limits( $item );

			if ( is_wp_error( $details ) ) {
				return $details;
			}

			$row = self::with_invite_role( self::new_invite_row( (int) $input['form_id'], $details, 'manual' ), $item );

			if ( is_wp_error( $row ) ) {
				return $row;
			}

			$codes[ $code ] = $row;
			$added[]        = self::invite_output( $code, $row );
		}

		if ( empty( $added ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'Every invite code in that list already exists. Nothing was imported.', 'user-registration' ) );
		}

		self::save_invite_codes( $codes );

		return array(
			'items'   => $added,
			'skipped' => $skipped,
			'raw'     => implode( "\n", array_column( $added, 'code' ) ),
		);
	}

	/**
	 * An invite code field stays locked until a code is tied to the form.
	 *
	 * @since 5.3.4
	 *
	 * @param int    $form_id Form ID.
	 * @param string $code    Code to link, or empty to use one already on the form.
	 * @param bool   $link    Whether to move the code to the form. False only checks that it can be.
	 * @return true|array|WP_Error
	 */
	public static function prepare_invite_field( $form_id, $code, $link = true ) {
		$ready = self::invite_form( $form_id );

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		if ( '' !== $code && $link ) {
			return self::link_code( $code, $form_id );
		}

		if ( '' !== $code ) {
			$codes = self::invite_codes();
			$clean = self::clean_invite_code( $code );

			if ( '' === $clean || ! isset( $codes[ $clean ] ) || ! is_array( $codes[ $clean ] ) ) {
				return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'That invite code does not exist. List them, or create a new one.', 'user-registration' ) );
			}

			return self::assert_invite_row_allowed( $codes[ $clean ] );
		}

		if ( ! empty( self::invite_rows( $form_id ) ) ) {
			return true;
		}

		$names = array_keys( self::invite_codes() );

		if ( empty( $names ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invite_code_required', __( 'This form has no invite code, so the field would stay locked. Create one with create-invite-code, or generate random codes with generate-invite-codes, for this form. list-invite-codes shows the raw list once codes exist.', 'user-registration' ) );
		}

		return UR_Abilities_Error::invalid(
			'ur_abilities_invite_code_required',
			sprintf(
				/* translators: %s: invite codes, comma separated. */
				__( 'This form has no invite code, so the field would stay locked. Link one with link-invite-code, or create a new one. Existing codes: %s.', 'user-registration' ),
				implode( ', ', array_slice( $names, 0, 10 ) )
			)
		);
	}

	/**
	 * The Invite Codes addon has to be active before its codes can be read or saved.
	 *
	 * @return true|WP_Error
	 */
	private static function invite_addon_missing() {
		return function_exists( 'ur_register_invite_code_field' ) ? true : UR_Abilities_Error::invalid( 'ur_abilities_addon_inactive', __( 'The Invite Codes addon is not active. Turn on user-registration-invite-codes first.', 'user-registration' ) );
	}

	/**
	 * A registration form, and the Invite Codes addon.
	 *
	 * @param int $form_id Form ID.
	 * @return true|WP_Error
	 */
	private static function invite_form( $form_id ) {
		$missing = self::invite_addon_missing();

		if ( is_wp_error( $missing ) ) {
			return $missing;
		}

		$form = self::form_post( $form_id );

		return is_wp_error( $form ) ? $form : true;
	}

	/**
	 * Saved invite codes, keyed by the code.
	 *
	 * @return array
	 */
	private static function invite_codes() {
		$codes = get_option( 'ur_invite_codes', array() );

		return is_array( $codes ) ? $codes : array();
	}

	/**
	 * Save invite codes.
	 *
	 * @param array $codes Codes keyed by the code.
	 */
	private static function save_invite_codes( $codes ) {
		update_option( 'ur_invite_codes', $codes );
	}

	/**
	 * Code rows, optionally only those for one form.
	 *
	 * @param int $form_id Form ID, or 0 for every code.
	 * @return array
	 */
	private static function invite_rows( $form_id ) {
		$rows = array();

		foreach ( self::invite_codes() as $code => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			if ( $form_id && (int) ( $row['form'] ?? 0 ) !== $form_id ) {
				continue;
			}

			$rows[] = self::invite_output( (string) $code, $row );
		}

		return $rows;
	}

	/**
	 * One code in the shape an answer promises.
	 *
	 * @param string $code Code.
	 * @param array  $row  Stored row.
	 * @return array
	 */
	private static function invite_output( $code, $row ) {
		$override = $row['override_role'] ?? '';

		return array(
			'code'          => $code,
			'form_id'       => (int) ( $row['form'] ?? 0 ),
			'user_limit'    => (string) ( $row['user_limit'] ?? '' ),
			'user_count'    => (string) ( $row['user_count'] ?? '' ),
			'created_date'  => (string) ( $row['created_date'] ?? '' ),
			'expiry_date'   => (string) ( $row['expiry_date'] ?? '' ),
			'override_role' => true === $override || in_array( (string) $override, array( 'yes', 'on', '1', 'true' ), true ),
			'role'          => (string) ( $row['role'] ?? '' ),
			'source'        => (string) ( $row['source'] ?? '' ),
		);
	}

	/**
	 * A stored row matching Add New and Generate Random Codes.
	 *
	 * @param int    $form_id Form ID.
	 * @param array  $details user_limit and expiry_date.
	 * @param string $source  manual or random.
	 * @return array
	 */
	private static function new_invite_row( $form_id, $details, $source ) {
		return array(
			'user_limit'    => $details['user_limit'],
			'user_count'    => '',
			'created_date'  => gmdate( 'Y-m-d' ),
			'expiry_date'   => $details['expiry_date'],
			'form'          => (string) $form_id,
			'override_role' => '',
			'role'          => '',
			'source'        => $source,
		);
	}

	/**
	 * User limit and expiry from input.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	private static function invite_limits( $input ) {
		$expiry = '';

		if ( isset( $input['expiry_date'] ) && '' !== (string) $input['expiry_date'] ) {
			$expiry = self::clean_expiry( $input['expiry_date'] );

			if ( null === $expiry ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'The expiry date must be a date like 2026-12-31, or left empty.', 'user-registration' ) );
			}
		}

		return array(
			'user_limit'  => array_key_exists( 'user_limit', $input ) ? self::clean_user_limit( $input['user_limit'] ) : '',
			'expiry_date' => $expiry,
		);
	}

	/**
	 * A user limit, or an empty string when there is none.
	 *
	 * @param mixed $value Limit, or null for none.
	 * @return string
	 */
	private static function clean_user_limit( $value ) {
		return null === $value || '' === $value ? '' : (string) absint( $value );
	}

	/**
	 * An expiry date, an empty string when there is none, or null when it is not a date.
	 *
	 * @param mixed $date Date.
	 * @return string|null
	 */
	private static function clean_expiry( $date ) {
		$date = sanitize_text_field( (string) $date );

		if ( '' === $date ) {
			return '';
		}

		// The addon compares expiry dates as text, so only YYYY-MM-DD with two digits for month and day is kept.
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts ) ) {
			return null;
		}

		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $date : null;
	}

	/**
	 * Set or clear the role an invite code gives, like Override User Role on the Invite Codes screen.
	 *
	 * @param array $row   Stored row.
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	private static function with_invite_role( $row, $input ) {
		if ( ! array_key_exists( 'role', $input ) && ! array_key_exists( 'override_role', $input ) ) {
			return $row;
		}

		$override = array_key_exists( 'override_role', $input ) ? (bool) $input['override_role'] : true;

		if ( ! $override ) {
			$row['override_role'] = '';
			$row['role']          = '';

			return $row;
		}

		$role = sanitize_key( (string) ( $input['role'] ?? ( $row['role'] ?? '' ) ) );

		if ( '' === $role ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'Choose a role, such as subscriber, when the invite code overrides the form role.', 'user-registration' ) );
		}

		$allowed = UR_Abilities_Guard::assert_role_allowed( $role );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$row['override_role'] = 'yes';
		$row['role']          = $role;

		return $row;
	}

	/**
	 * Refuse to change a code that gives a role AI may not give, such as Administrator, so a code an admin made stays as it is.
	 *
	 * @param array $row Stored row.
	 * @return true|WP_Error
	 */
	private static function assert_invite_row_allowed( $row ) {
		$role = sanitize_key( (string) ( $row['role'] ?? '' ) );

		return '' === $role ? true : UR_Abilities_Guard::assert_role_allowed( $role );
	}

	/**
	 * The codes from a list that are actually saved.
	 *
	 * @param array $names Codes.
	 * @return array|WP_Error
	 */
	private static function pick_invite_codes( $names ) {
		$missing = self::invite_addon_missing();

		if ( is_wp_error( $missing ) ) {
			return $missing;
		}

		$codes = self::invite_codes();
		$found = array();

		foreach ( (array) $names as $name ) {
			$code = self::clean_invite_code( $name );

			if ( '' !== $code && isset( $codes[ $code ] ) && ! in_array( $code, $found, true ) ) {
				$found[] = $code;
			}
		}

		return $found ? $found : UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'None of those invite codes exist.', 'user-registration' ) );
	}

	/**
	 * Letters, numbers, hyphens and underscores, or an empty string when the code is not usable.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private static function clean_invite_code( $code ) {
		$code = sanitize_text_field( (string) $code );

		return preg_match( '/^[A-Za-z0-9_-]+$/', $code ) ? $code : '';
	}

	/**
	 * A random code that is not already saved, using the same five letters as Generate Random Codes.
	 *
	 * @param string $prefix Prefix.
	 * @param array  $codes  Codes already saved.
	 * @return string Empty when a unique code could not be made.
	 */
	private static function random_invite_code( $prefix, $codes ) {
		for ( $try = 0; $try < 20; $try++ ) {
			$code = $prefix . substr( str_shuffle( 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' ), 0, 5 );

			if ( ! isset( $codes[ $code ] ) ) {
				return $code;
			}
		}

		return '';
	}

	/**
	 * Point one saved code at a form.
	 *
	 * @param string $code    Code.
	 * @param int    $form_id Form ID.
	 * @return array|WP_Error
	 */
	private static function link_code( $code, $form_id ) {
		$code  = self::clean_invite_code( $code );
		$codes = self::invite_codes();

		if ( '' === $code || ! isset( $codes[ $code ] ) || ! is_array( $codes[ $code ] ) ) {
			return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'That invite code does not exist. List them, or create a new one.', 'user-registration' ) );
		}

		$allowed = self::assert_invite_row_allowed( $codes[ $code ] );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$codes[ $code ]['form'] = (string) $form_id;
		self::save_invite_codes( $codes );

		return self::invite_output( $code, $codes[ $code ] );
	}
}
