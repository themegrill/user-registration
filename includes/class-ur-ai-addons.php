<?php
/**
 * Turns on the Pro addons a generated form needs.
 *
 * @package UserRegistration
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Addons Class.
 */
class UR_AI_Addons {

	const CONDITIONAL_LOGIC = 'user-registration-conditional-logic';

	/**
	 * Field types each addon provides.
	 *
	 * @since 5.3.5
	 *
	 * @return array Addon slug mapped to its field types.
	 */
	public static function field_types() {
		return array(
			'user-registration-advanced-fields' => array( 'phone', 'profile_picture', 'range', 'timepicker', 'select2', 'multi_select2', 'wysiwyg', 'section_title' ),
			'user-registration-file-upload'     => array( 'file' ),
		);
	}

	/**
	 * Names shown to the admin for the addons.
	 *
	 * @since 5.3.5
	 *
	 * @return array
	 */
	public static function names() {
		return array(
			'user-registration-advanced-fields' => __( 'Advanced Fields', 'user-registration' ),
			'user-registration-file-upload'     => __( 'File Upload', 'user-registration' ),
			self::CONDITIONAL_LOGIC             => __( 'Conditional Logic', 'user-registration' ),
		);
	}

	/**
	 * Whether this site has a Pro license, so addons can be turned on for the admin.
	 *
	 * @since 5.3.5
	 *
	 * @return bool
	 */
	public static function can_enable() {
		$licensed = defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE && function_exists( 'ur_get_license_plan' ) && ur_get_license_plan();

		/**
		 * Filters whether Generate with AI may turn on addons for the admin.
		 *
		 * @since 5.3.5
		 *
		 * @param bool $licensed Whether the site has a valid Pro license.
		 */
		return (bool) apply_filters( 'user_registration_ai_can_enable_addons', $licensed ) && current_user_can( 'install_plugins' );
	}

	/**
	 * Field types of addons that are not active yet.
	 *
	 * @since 5.3.5
	 *
	 * @return string[]
	 */
	public static function inactive_types() {
		$types = array();

		foreach ( self::field_types() as $slug => $list ) {
			if ( ! self::is_active( $slug ) ) {
				$types = array_merge( $types, $list );
			}
		}

		return array_diff( $types, ur_get_registered_form_fields() );
	}

	/**
	 * Addons the AI answer needs that are not active.
	 *
	 * @since 5.3.5
	 *
	 * @param array $form Form from the gateway.
	 * @return string[] Addon slugs.
	 */
	public static function missing( $form ) {
		$missing = array();
		$fields  = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();

		foreach ( $fields as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			foreach ( self::field_types() as $slug => $list ) {
				if ( isset( $item['type'] ) && in_array( $item['type'], $list, true ) && ! self::is_active( $slug ) ) {
					$missing[] = $slug;
				}
			}

			if ( ! empty( $item['condition'] ) && ! self::is_active( self::CONDITIONAL_LOGIC ) ) {
				$missing[] = self::CONDITIONAL_LOGIC;
			}
		}

		if ( ! empty( $form['row_conditions'] ) && ! self::is_active( self::CONDITIONAL_LOGIC ) ) {
			$missing[] = self::CONDITIONAL_LOGIC;
		}

		return array_values( array_unique( $missing ) );
	}

	/**
	 * Take out the fields that need addons the admin chose not to turn on.
	 *
	 * @since 5.3.5
	 *
	 * @param array    $form    Form from the gateway.
	 * @param string[] $missing Addon slugs that stay off.
	 * @return array Form without those fields and conditions. Removed field names go to left_out.
	 */
	public static function skip( $form, $missing ) {
		$blocked  = array();
		$left_out = isset( $form['left_out'] ) && is_array( $form['left_out'] ) ? $form['left_out'] : array();
		$items    = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();
		$fields   = array();

		foreach ( self::field_types() as $slug => $list ) {
			if ( in_array( $slug, $missing, true ) ) {
				$blocked = array_merge( $blocked, $list );
			}
		}

		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['type'] ) && in_array( $item['type'], $blocked, true ) ) {
				$left_out[] = ! empty( $item['label'] ) && is_string( $item['label'] ) ? $item['label'] : $item['type'];
				continue;
			}

			if ( is_array( $item ) && in_array( self::CONDITIONAL_LOGIC, $missing, true ) ) {
				unset( $item['condition'] );
			}

			$fields[] = $item;
		}

		$form['fields']   = $fields;
		$form['left_out'] = $left_out;

		if ( in_array( self::CONDITIONAL_LOGIC, $missing, true ) ) {
			unset( $form['row_conditions'] );
		}

		return $form;
	}

	/**
	 * Make the builder templates of addon fields available outside the admin screens.
	 *
	 * The addons only register these when an admin page loads, so a REST request needs them added here.
	 *
	 * @since 5.3.5
	 */
	public static function load_builder_templates() {
		static $loaded = false;

		if ( $loaded ) {
			return;
		}

		$loaded = true;

		if ( defined( 'URAF_ABSPATH' ) ) {
			foreach ( self::field_types()['user-registration-advanced-fields'] as $type ) {
				add_filter(
					'user_registration_' . $type . '_admin_template',
					function ( $path ) {
						return str_replace( UR_ABSPATH, URAF_ABSPATH, $path );
					}
				);
			}
		}

		if ( defined( 'URFU_ABSPATH' ) ) {
			add_filter(
				'user_registration_file_admin_template',
				function () {
					return URFU_ABSPATH . 'includes/form/views/admin/admin-file.php';
				}
			);

			if ( function_exists( 'urfu_form_field_file' ) ) {
				add_filter( 'user_registration_form_field_file_path', 'urfu_form_field_file' );
			}
		}
	}

	/**
	 * Install and turn on addons, skipping any that fail.
	 *
	 * @since 5.3.5
	 *
	 * @param string[] $slugs Addon slugs.
	 * @param string[] $failed Filled with the addons that could not be installed, each with the reason.
    * @return string[] Names of the addons that are now on.
	 */
	public static function enable( $slugs, &$failed = array() ) {
		$names   = self::names();
		$enabled = array();

		foreach ( $slugs as $slug ) {
			if ( ! isset( $names[ $slug ] ) ) {
				continue;
			}

			// It reports a failure in its result instead of throwing.
			$result = ur_install_extensions( $names[ $slug ], $slug );

			if ( empty( $result['success'] ) ) {
				$failed[] = $names[ $slug ] . ': ' . wp_strip_all_tags( (string) ( $result['message'] ?? '' ) );
				continue;
			}

			if ( self::is_active( $slug ) ) {
				$enabled[] = $names[ $slug ];
			}
		}

		return $enabled;
	}

	/**
	 * Whether an addon plugin is active.
	 *
	 * @since 5.3.5
	 *
	 * @param string $slug Addon slug.
	 * @return bool
	 */
	private static function is_active( $slug ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( $slug . '/' . $slug . '.php' );
	}
}
