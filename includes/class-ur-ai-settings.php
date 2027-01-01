<?php
/**
 * Form and field settings that a form made with AI may set.
 *
 * The lists of settings are read from the form builder itself, so every core setting works and a setting added
 * later shows up here without changes. The AI only gets the keys listed here, and every value is checked
 * against the setting it belongs to before it is saved.
 *
 * @package UserRegistration
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Settings Class.
 */
class UR_AI_Settings {

	/**
	 * Form settings the AI may set, as the name it uses and the ID the form builder saves them under.
	 *
	 * @var array
	 */
	const FORM_SETTINGS = array(
		'form_style'                  => 'user_registration_form_template',
		'show_heading'                => 'user_registration_enable_form_title_description',
		'heading'                     => 'user_registration_form_title',
		'intro'                       => 'user_registration_form_description',
		'login_option'                => 'user_registration_form_setting_login_options',
		'user_role'                   => 'user_registration_form_setting_default_user_role',
		'redirect_after_registration' => 'user_registration_form_setting_redirect_after_registration',
		'redirect_page'               => 'user_registration_form_setting_redirect_page',
		'redirect_url'                => 'user_registration_form_setting_redirect_options',
		'redirect_delay'              => 'user_registration_form_setting_redirect_after',
		'strong_password'             => 'user_registration_form_setting_enable_strong_password',
		'min_password_strength'       => 'user_registration_form_setting_minimum_password_strength',
		'min_uppercase'               => 'user_registration_form_setting_form_minimum_uppercase',
		'min_digits'                  => 'user_registration_form_setting_form_minimum_digits',
		'min_special_chars'           => 'user_registration_form_setting_form_minimum_special_chars',
		'min_password_length'         => 'user_registration_form_setting_form_minimum_pass_length',
		'block_repeated_chars'        => 'user_registration_form_setting_no_repeat_chars',
		'max_repeated_chars'          => 'user_registration_form_setting_form_max_char_repeat_length',
		'submit_label'                => 'user_registration_form_setting_form_submit_label',
		'submit_class'                => 'user_registration_form_setting_form_submit_class',
		'success_message_position'    => 'user_registration_form_setting_success_message_position',
		'form_class'                  => 'user_registration_form_custom_class',
		'akismet'                     => 'user_registration_enable_akismet',
		'auto_password'               => 'user_registration_pro_auto_password_activate',
		'social_login'                => 'user_registration_social_connect_btn',
	);

	/**
	 * Settings that only make sense when another one is on, as the setting and the one it needs.
	 *
	 * @var array
	 */
	const NEEDS = array(
		'min_password_strength' => 'strong_password',
		'min_uppercase'         => 'strong_password',
		'min_digits'            => 'strong_password',
		'min_special_chars'     => 'strong_password',
		'min_password_length'   => 'strong_password',
		'block_repeated_chars'  => 'strong_password',
		'max_repeated_chars'    => 'block_repeated_chars',
		'heading'               => 'show_heading',
		'intro'                 => 'show_heading',
		'min_date'              => 'enable_min_max',
		'max_date'              => 'enable_min_max',
	);

	/**
	 * Settings of a field the AI may not set because they are filled in another way.
	 *
	 * @var array
	 */
	const SKIPPED_FIELD_SETTINGS = array( 'label', 'description', 'placeholder', 'required', 'options', 'field_name', 'hidden_value', 'image_choice' );

	/**
	 * Form settings read once.
	 *
	 * @var array|null
	 */
	private static $form_specs = null;

	/**
	 * Field settings read once, by field type.
	 *
	 * @var array
	 */
	private static $field_specs = array();

	/**
	 * Describe the settings for the AI, one short line each.
	 *
	 * @since 5.3.5
	 *
	 * @param string[] $types Field types the site has.
	 * @return array Lines for the form settings and for each field type.
	 */
	public static function catalog( $types ) {
		$catalog = array(
			'form'   => array(),
			'fields' => array(),
		);

		foreach ( self::form_specs() as $key => $spec ) {
			$catalog['form'][ $key ] = self::line( $spec );
		}

		foreach ( $types as $type ) {
			$lines = array();

			foreach ( self::field_specs( $type ) as $key => $spec ) {
				$lines[ $key ] = self::line( $spec );
			}

			if ( $lines ) {
				$catalog['fields'][ $type ] = $lines;
			}
		}

		return $catalog;
	}

	/**
	 * Check the form settings the AI asked for.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed $input   Settings from the gateway, by name.
	 * @param array $skipped Filled with a sentence for each setting that could not be used.
	 * @return array Valid settings by name. Toggles are booleans, numbers are integers and a page is its title.
	 */
	public static function clean_form( $input, &$skipped = array() ) {
		$specs = self::form_specs();
		$clean = array();

		if ( ! is_array( $input ) ) {
			return $clean;
		}

		foreach ( $input as $key => $value ) {
			$key = is_string( $key ) ? sanitize_key( $key ) : '';

			if ( ! isset( $specs[ $key ] ) ) {
				continue;
			}

			$checked = self::check( $specs[ $key ], $value, $skipped );

			if ( null !== $checked ) {
				$clean[ $key ] = $checked;
			}
		}

		foreach ( self::NEEDS as $key => $needs ) {
			if ( isset( $clean[ $key ], $specs[ $needs ] ) && ! isset( $clean[ $needs ] ) ) {
				$clean[ $needs ] = true;
			}
		}

		if ( isset( $clean['redirect_page'] ) && ! isset( $clean['redirect_after_registration'] ) ) {
			$clean['redirect_after_registration'] = 'internal-page';
		}

		if ( isset( $clean['redirect_url'] ) && ! isset( $clean['redirect_after_registration'] ) ) {
			$clean['redirect_after_registration'] = 'external-url';
		}

		$redirect = isset( $clean['redirect_after_registration'] ) ? $clean['redirect_after_registration'] : '';

		if ( 'internal-page' === $redirect && empty( $clean['redirect_page'] ) ) {
			unset( $clean['redirect_after_registration'] );
			$skipped[] = __( 'No redirect was set because the page to go to was not found on this site.', 'user-registration' );
		}

		if ( 'external-url' === $redirect && empty( $clean['redirect_url'] ) ) {
			unset( $clean['redirect_after_registration'] );
			$skipped[] = __( 'No redirect was set because there was no valid web address to go to.', 'user-registration' );
		}

		return $clean;
	}

	/**
	 * Turn checked form settings into the values the form builder saves, by setting ID.
	 *
	 * @since 5.3.5
	 *
	 * @param array $clean Settings from clean_form().
	 * @return array
	 */
	public static function form_values( $clean ) {
		$specs  = self::form_specs();
		$values = array();

		foreach ( $clean as $key => $value ) {
			if ( ! isset( $specs[ $key ] ) ) {
				continue;
			}

			$values[ self::FORM_SETTINGS[ $key ] ] = self::saved_form_value( $specs[ $key ], $value );
		}

		return $values;
	}

	/**
	 * Describe form settings for the admin, one label and value each.
	 *
	 * @since 5.3.5
	 *
	 * @param array $clean Settings from clean_form().
	 * @return array[]
	 */
	public static function describe( $clean ) {
		$specs = self::form_specs();
		$lines = array();

		foreach ( $clean as $key => $value ) {
			if ( ! isset( $specs[ $key ] ) ) {
				continue;
			}

			$lines[] = array(
				'label' => $specs[ $key ]['label'],
				'value' => self::show( $specs[ $key ], $value ),
			);
		}

		return $lines;
	}

	/**
	 * Check the settings the AI asked for on one field.
	 *
	 * @since 5.3.5
	 *
	 * @param string $type  Field type.
	 * @param mixed  $input Settings from the gateway, by name.
	 * @return array Valid settings by name.
	 */
	public static function clean_field( $type, $input ) {
		$specs = self::field_specs( $type );
		$clean = array();
		$skip  = array();

		if ( ! is_array( $input ) ) {
			return $clean;
		}

		foreach ( $input as $key => $value ) {
			$key = is_string( $key ) ? sanitize_key( $key ) : '';

			if ( ! isset( $specs[ $key ] ) ) {
				continue;
			}

			$checked = self::check( $specs[ $key ], $value, $skip );

			if ( null !== $checked ) {
				$clean[ $key ] = $checked;
			}
		}

		foreach ( $clean as $key => $value ) {
			$needs = isset( self::NEEDS[ $key ] ) ? self::NEEDS[ $key ] : '';

			if ( '' === $needs ) {
				foreach ( $specs as $toggle => $spec ) {
					if ( 'toggle' === $spec['type'] && 0 === strpos( $key, $toggle . '_' ) ) {
						$needs = $toggle;
						break;
					}
				}
			}

			if ( '' !== $needs && isset( $specs[ $needs ] ) && ! isset( $clean[ $needs ] ) ) {
				$clean[ $needs ] = true;
			}
		}

		return $clean;
	}

	/**
	 * Put checked settings on a field the way the form builder saves them.
	 *
	 * Once a field has any advanced setting the builder saves all of them, so the ones not asked for keep their default.
	 *
	 * @since 5.3.5
	 *
	 * @param object $field    Field object of the form builder.
	 * @param array  $settings Settings from clean_field().
	 */
	public static function apply_field( $field, $settings ) {
		$specs  = self::field_specs( $field->field_key );
		$filled = false;

		foreach ( $settings as $key => $value ) {
			if ( ! isset( $specs[ $key ] ) ) {
				continue;
			}

			if ( 'general' === $specs[ $key ]['group'] ) {
				$field->general_setting->$key = $value;
				continue;
			}

			if ( ! $filled ) {
				foreach ( $specs as $name => $spec ) {
					if ( 'advance' === $spec['group'] && ! isset( $field->advance_setting->$name ) ) {
						$field->advance_setting->$name = self::field_default( $spec );
					}
				}

				$filled = true;
			}

			$field->advance_setting->$key = $value;
		}
	}

	/**
	 * Read back the settings a field has that differ from the default.
	 *
	 * @since 5.3.5
	 *
	 * @param object $field Field object of the form builder.
	 * @return array Settings by name, in the form clean_field() accepts.
	 */
	public static function read_field( $field ) {
		$settings = array();

		foreach ( self::field_specs( $field->field_key ) as $key => $spec ) {
			$group = 'general' === $spec['group'] ? 'general_setting' : 'advance_setting';

			if ( ! isset( $field->$group->$key ) ) {
				continue;
			}

			$value = $field->$group->$key;

			if ( 'toggle' === $spec['type'] ) {
				$value = (bool) ur_string_to_bool( $value );
			}

			$default = self::field_default( $spec );

			if ( $default === $value || '' === $value || array() === $value || ( is_scalar( $value ) && is_scalar( $default ) && (string) $default === (string) $value ) ) {
				continue;
			}

			$settings[ $key ] = $value;
		}

		return $settings;
	}

	/**
	 * Describe the settings of one field for the admin.
	 *
	 * @since 5.3.5
	 *
	 * @param string $type     Field type.
	 * @param array  $settings Settings from clean_field().
	 * @return string[] Sentences like "Maximum Length: On".
	 */
	public static function describe_field( $type, $settings ) {
		$specs = self::field_specs( $type );
		$lines = array();

		foreach ( $settings as $key => $value ) {
			if ( isset( $specs[ $key ] ) ) {
				$lines[] = $specs[ $key ]['label'] . ': ' . self::show( $specs[ $key ], $value );
			}
		}

		return $lines;
	}

	/**
	 * Get the social login choices of the Social Connect addon: each enabled network, and None.
	 *
	 * @since 5.3.5
	 *
	 * @return array Choices by saved value, empty when the addon is off or no network is enabled.
	 */
	private static function social_choices() {
		if ( ! function_exists( 'user_registration_social_networks' ) ) {
			return array();
		}

		$choices = array();

		foreach ( user_registration_social_networks() as $network_key => $network_data ) {
			if ( ur_string_to_bool( get_option( $network_data['enable_id'] ) ) ) {
				$choices[ ucfirst( $network_key ) ] = ucfirst( $network_key );
			}
		}

		if ( $choices ) {
			$choices['None'] = 'None';
		}

		return $choices;
	}

	/**
	 * Read the form settings from the form builder.
	 *
	 * @return array Specs by name: type, label, options, group and default.
	 */
	private static function form_specs() {
		if ( null !== self::$form_specs ) {
			return self::$form_specs;
		}

		$by_id = array();

		foreach ( ur_admin_form_settings_fields( 0 ) as $field ) {
			if ( ! empty( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}

		self::$form_specs = array();

		foreach ( self::FORM_SETTINGS as $key => $id ) {
			if ( 'auto_password' === $key && defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE && file_exists( UR_ABSPATH . 'includes/pro/class-ur-pro-admin.php' ) && function_exists( 'ur_get_license_plan' ) && ur_get_license_plan() ) {
				// Pro keeps this setting out of the core list, so it is described here and saved as a form meta.
				self::$form_specs[ $key ] = array(
					'type'    => 'toggle',
					'label'   => __( 'Auto-Generate Passwords', 'user-registration' ),
					'options' => array(),
					'group'   => 'form',
					'default' => '',
				);
				continue;
			}

			if ( 'social_login' === $key ) {
				$networks = self::social_choices();

				if ( $networks ) {
					// The Social Connect addon adds this setting through its own filter, so it is described here.
					self::$form_specs[ $key ] = array(
						'type'    => 'select',
						'label'   => __( 'Social login buttons on this form. None hides them all', 'user-registration' ),
						'options' => $networks,
						'group'   => 'form',
						'default' => '',
					);
				}

				continue;
			}

			if ( ! isset( $by_id[ $id ] ) ) {
				continue;
			}

			$field   = $by_id[ $id ];
			$type    = isset( $field['type'] ) ? $field['type'] : 'text';
			$options = array();

			if ( isset( $field['options'] ) && is_array( $field['options'] ) ) {
				foreach ( $field['options'] as $value => $label ) {
					$options[ (string) $value ] = html_entity_decode( wp_strip_all_tags( (string) $label ), ENT_QUOTES );
				}
			}

			if ( 'user_role' === $key ) {
				$options = array_filter(
					$options,
					function ( $role ) {
						return 'ur_ai_assistant' !== $role && UR_Abilities_Guard::role_allowed( $role );
					},
					ARRAY_FILTER_USE_KEY
				);
			}

			if ( 'redirect_page' === $key ) {
				$type    = 'page';
				$options = array();

				foreach ( array_slice( get_pages( array( 'post_status' => 'publish' ) ), 0, 40 ) as $page ) {
					$options[ (string) $page->ID ] = wp_strip_all_tags( $page->post_title );
				}
			}

			if ( 'redirect_url' === $key ) {
				$type = 'url';
			}

			if ( in_array( $type, array( 'select', 'radio-group', 'radio' ), true ) ) {
				$type = 'select';
			} elseif ( ! in_array( $type, array( 'toggle', 'number', 'page', 'url' ), true ) ) {
				$type = 'text';
			}

			if ( 'select' === $type && ! $options ) {
				continue;
			}

			self::$form_specs[ $key ] = array(
				'type'    => $type,
				'label'   => wp_strip_all_tags( isset( $field['label'] ) ? (string) $field['label'] : $key ),
				'options' => $options,
				'group'   => 'form',
				'default' => isset( $field['default_value'] ) && is_scalar( $field['default_value'] ) ? $field['default_value'] : '',
			);
		}

		return self::$form_specs;
	}

	/**
	 * Read the settings of one field type from the form builder: the general ones and the advanced ones.
	 *
	 * @param string $type Field type.
	 * @return array Specs by name: type, label, options, group and default.
	 */
	private static function field_specs( $type ) {
		if ( isset( self::$field_specs[ $type ] ) ) {
			return self::$field_specs[ $type ];
		}

		self::$field_specs[ $type ] = array();

		$class = ur_load_form_field_class( $type );

		if ( ! $class || ! class_exists( $class ) ) {
			return array();
		}

		$field = $class::get_instance();
		$specs = array();

		foreach ( ur_get_general_settings( $field->id ) as $key => $setting ) {
			if ( in_array( $key, self::SKIPPED_FIELD_SETTINGS, true ) || ! isset( $setting['type'] ) || 'toggle' !== $setting['type'] ) {
				continue;
			}

			$specs[ $key ] = self::field_spec( $setting, 'general' );
		}

		if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
			$specs['default_value'] = array(
				'type'    => 'checkbox' === $type ? 'multi' : 'text',
				'label'   => __( 'Default choice', 'user-registration' ),
				'options' => array(),
				'group'   => 'general',
				'default' => '',
			);
		}

		$slug     = preg_replace( '/^user_registration_/', '', $field->id );
		$captured = array();
		$capture  = function ( $fields ) use ( &$captured ) {
			$captured = $fields;

			return $fields;
		};

		add_filter( $slug . '_custom_advance_settings', $capture, PHP_INT_MAX );

		$field->admin_data = (object) array(
			'general_setting' => (object) array(),
			'advance_setting' => (object) array(),
		);

		$field->get_field_advance_settings();

		remove_filter( $slug . '_custom_advance_settings', $capture, PHP_INT_MAX );

		foreach ( $captured as $key => $setting ) {
			if ( ! is_array( $setting ) || ! isset( $setting['type'] ) || in_array( $key, self::SKIPPED_FIELD_SETTINGS, true ) ) {
				continue;
			}

			$spec = self::field_spec( $setting, 'advance' );

			if ( $spec ) {
				$specs[ $key ] = $spec;
			}
		}

		self::$field_specs[ $type ] = $specs;

		return $specs;
	}

	/**
	 * Make a spec from the definition of a setting in the form builder.
	 *
	 * @param array  $setting Definition: type, label, options and default.
	 * @param string $group   Either general or advance.
	 * @return array Empty when the setting cannot be filled by the AI.
	 */
	private static function field_spec( $setting, $group ) {
		$type    = $setting['type'];
		$options = array();

		if ( 'select' === $type ) {
			foreach ( isset( $setting['options'] ) && is_array( $setting['options'] ) ? $setting['options'] : array() as $value => $label ) {
				$options[ (string) $value ] = html_entity_decode( wp_strip_all_tags( (string) $label ), ENT_QUOTES );
			}

			$type = ! empty( $setting['multiple'] ) ? 'multi' : 'select';
		} elseif ( ! in_array( $type, array( 'toggle', 'number', 'text', 'textarea' ), true ) ) {
			return array();
		}

		return array(
			'type'    => 'textarea' === $type ? 'text' : $type,
			'label'   => wp_strip_all_tags( isset( $setting['label'] ) ? (string) $setting['label'] : '' ),
			'options' => $options,
			'group'   => $group,
			'default' => isset( $setting['default'] ) ? $setting['default'] : '',
		);
	}

	/**
	 * The value a field setting has when the AI does not set it.
	 *
	 * @param array $spec Spec of the setting.
	 * @return mixed
	 */
	private static function field_default( $spec ) {
		if ( 'toggle' === $spec['type'] ) {
			return (bool) ur_string_to_bool( $spec['default'] );
		}

		if ( 'multi' === $spec['type'] ) {
			return array();
		}

		return $spec['default'];
	}

	/**
	 * Check one value against its setting.
	 *
	 * @param array $spec    Spec of the setting.
	 * @param mixed $value   Value from the gateway.
	 * @param array $skipped Filled with a sentence when a value is not usable and the admin should know.
	 * @return mixed Cleaned value, or null when it cannot be used.
	 */
	private static function check( $spec, $value, &$skipped ) {
		switch ( $spec['type'] ) {
			case 'toggle':
				return is_scalar( $value ) ? (bool) ur_string_to_bool( is_bool( $value ) ? $value : strtolower( (string) $value ) ) : null;

			case 'number':
				if ( ! is_numeric( $value ) ) {
					return null;
				}

				return 'advance' === $spec['group'] ? max( -1000000, min( 1000000, $value + 0 ) ) : max( 0, min( 100000, (int) $value ) );

			case 'select':
				return self::match_option( $spec['options'], $value );

			case 'multi':
				$values = array();

				foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
					$match = $spec['options'] ? self::match_option( $spec['options'], $item ) : ( is_scalar( $item ) ? sanitize_text_field( (string) $item ) : null );

					if ( null !== $match && '' !== $match ) {
						$values[] = $match;
					}
				}

				return array_values( array_unique( $values ) );

			case 'url':
				$url = is_string( $value ) ? esc_url_raw( trim( $value ) ) : '';

				return '' !== $url && wp_http_validate_url( $url ) ? $url : null;

			case 'page':
				$page = self::find_page( $value );

				if ( ! $page ) {
					/* translators: %s: page title. */
					$skipped[] = sprintf( __( 'The page "%s" was not found on this site.', 'user-registration' ), is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '' );

					return null;
				}

				return wp_strip_all_tags( get_the_title( $page ) );

			default:
				return is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, 200 ) : null;
		}
	}

	/**
	 * Find the option a value stands for, by its key or its label.
	 *
	 * @param array $options Options by key.
	 * @param mixed $value   Value from the gateway.
	 * @return string|null Key of the option.
	 */
	private static function match_option( $options, $value ) {
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( ! isset( $options[ $value ] ) && false !== strpos( $value, '=' ) ) {
			$value = trim( strstr( $value, '=', true ) );
		}

		foreach ( $options as $key => $label ) {
			if ( 0 === strcasecmp( (string) $key, $value ) || 0 === strcasecmp( $label, $value ) ) {
				return (string) $key;
			}
		}

		return null;
	}

	/**
	 * Find a published page by its title or its slug.
	 *
	 * @param mixed $title Title from the gateway, or a page ID.
	 * @return int Page ID, 0 when there is none.
	 */
	private static function find_page( $title ) {
		if ( ! is_scalar( $title ) || '' === trim( (string) $title ) ) {
			return 0;
		}

		$title = trim( (string) $title );

		foreach ( get_pages( array( 'post_status' => 'publish' ) ) as $page ) {
			if ( (string) $page->ID === $title || 0 === strcasecmp( $page->post_title, $title ) || sanitize_title( $title ) === $page->post_name ) {
				return (int) $page->ID;
			}
		}

		return 0;
	}

	/**
	 * Turn a checked form setting into what the form builder saves.
	 *
	 * @param array $spec  Spec of the setting.
	 * @param mixed $value Checked value.
	 * @return string
	 */
	private static function saved_form_value( $spec, $value ) {
		if ( 'toggle' === $spec['type'] ) {
			return $value ? '1' : '';
		}

		if ( 'page' === $spec['type'] ) {
			return (string) self::find_page( $value );
		}

		return (string) $value;
	}

	/**
	 * Show a checked value in words.
	 *
	 * @param array $spec  Spec of the setting.
	 * @param mixed $value Checked value.
	 * @return string
	 */
	private static function show( $spec, $value ) {
		if ( 'toggle' === $spec['type'] ) {
			return $value ? __( 'On', 'user-registration' ) : __( 'Off', 'user-registration' );
		}

		if ( 'multi' === $spec['type'] ) {
			$names = array();

			foreach ( (array) $value as $item ) {
				$names[] = isset( $spec['options'][ $item ] ) ? $spec['options'][ $item ] : $item;
			}

			return implode( ', ', array_slice( $names, 0, 6 ) ) . ( count( $names ) > 6 ? '...' : '' );
		}

		if ( 'select' === $spec['type'] && isset( $spec['options'][ $value ] ) ) {
			return $spec['options'][ $value ];
		}

		return (string) $value;
	}

	/**
	 * One short line telling the AI what a setting takes.
	 *
	 * @param array $spec Spec of the setting.
	 * @return string
	 */
	private static function line( $spec ) {
		$label = $spec['label'];

		switch ( $spec['type'] ) {
			case 'toggle':
				return 'true or false. ' . $label;

			case 'number':
				return 'whole number. ' . $label;

			case 'multi':
				if ( ! $spec['options'] ) {
					return 'list of text. ' . $label;
				}

				// Falls through to list the options.
			case 'select':
				$pairs = array();

				foreach ( array_slice( $spec['options'], 0, 12, true ) as $key => $name ) {
					$pairs[] = (string) $name === (string) $key ? $key : $key . '=' . $name;
				}

				return ( 'multi' === $spec['type'] ? 'list of ' : 'one of ' ) . implode( ' | ', $pairs ) . ( count( $spec['options'] ) > 12 ? ' | ... (use the codes)' : '' ) . '. ' . $label;

			case 'page':
				return 'title of a page: ' . implode( ' | ', array_values( $spec['options'] ) ) . '. ' . $label;

			case 'url':
				return 'full web address. ' . $label;

			default:
				return 'text. ' . $label;
		}
	}
}
