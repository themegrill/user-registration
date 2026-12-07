<?php
/**
 * Ability callbacks for modules and addons.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Ability callbacks for modules and addons. */
class UR_Abilities_Modules {
	/**
	 * List the modules and addons, using the list the Modules and Addons screen shows.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function list_modules( $input ) {
		$page  = UR_Abilities_Common::page( $input );
		$items = array_values(
			array_filter(
				self::modules(),
				function ( $entry ) use ( $input ) {
					return ( ! isset( $input['type'] ) || $input['type'] === $entry['type'] ) && ( ! isset( $input['status'] ) || $input['status'] === $entry['status'] );
				}
			)
		);

		$page['has_more'] = count( $items ) > $page['page'] * $page['per_page'];
		$page['items']    = array_map( array( __CLASS__, 'module_output' ), array_slice( $items, ( $page['page'] - 1 ) * $page['per_page'], $page['per_page'] ) );

		return $page;
	}

	/**
	 * Turn on a module, or install and activate an addon, the way the Modules and Addons screen does.
	 *
	 * An addon that is not on the site yet is downloaded with the same installer as the Addons screen, then activated.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function enable_module( $input ) {
		$entry = self::module_target( $input['slug'] );

		if ( is_wp_error( $entry ) || 'active' === $entry['status'] ) {
			return is_wp_error( $entry ) ? $entry : self::module_output( $entry );
		}

		if ( ! $entry['available'] ) {
			return UR_Abilities::plan_required_error( $entry['name'], $entry['plans'], $entry['slug'] );
		}

		$plugin = $entry['slug'] . '/' . $entry['slug'] . '.php';

		if ( 'addon' === $entry['type'] ) {
			if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
				$ready = self::can_install_addon();

				if ( is_wp_error( $ready ) ) {
					return $ready;
				}
			}

			$status = UR_Modules::ur_install_addons( $entry['slug'], $entry['install_name'], $plugin );
		} else {
			$status = UR_Modules::ur_enable_feature( $entry['slug'] );
		}

		if ( empty( $status['success'] ) ) {
			return UR_Abilities_Error::failed( 'ur_abilities_module_failed', ! empty( $status['errorMessage'] ) && is_string( $status['errorMessage'] ) ? $status['errorMessage'] : __( 'It could not be turned on. Try again later.', 'user-registration' ) );
		}

		$fresh = self::module_find( $entry['slug'] );

		return self::module_output( $fresh ? $fresh : $entry );
	}

	/**
	 * Whether turning a module or addon on needs a confirmation: only when an addon has to be downloaded first, because
	 * that puts new plugin code on the site.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Ability input.
	 * @return bool
	 */
	public static function enable_module_needs_confirmation( $input ) {
		return self::addon_needs_install( (string) ( $input['slug'] ?? '' ) );
	}

	/**
	 * Say what turning a module or addon on would do. An addon that is not on the site is named as a download.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_enable_module( $input ) {
		$entry = self::module_target( $input['slug'] );

		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		if ( 'active' === $entry['status'] ) {
			/* translators: %s: module or addon name. */
			return sprintf( __( '%s is already on. Nothing would change.', 'user-registration' ), $entry['name'] );
		}

		if ( ! $entry['available'] ) {
			return UR_Abilities::plan_required_error( $entry['name'], $entry['plans'], $entry['slug'] );
		}

		if ( self::addon_needs_install( $entry['slug'] ) ) {
			/* translators: %s: addon name. */
			return sprintf( __( 'Download the %s addon from the plugin directory, install it on this site and activate it. This adds new plugin code to the site.', 'user-registration' ), $entry['name'] );
		}

		return 'addon' === $entry['type']
			/* translators: %s: addon name. */
			? sprintf( __( 'Activate the %s addon.', 'user-registration' ), $entry['name'] )
			/* translators: %s: module name. */
			: sprintf( __( 'Turn on the %s module.', 'user-registration' ), $entry['name'] );
	}

	/**
	 * Say what turning a module or addon off would do.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_disable_module( $input ) {
		$entry = self::module_target( $input['slug'] );

		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		if ( 'active' !== $entry['status'] ) {
			/* translators: %s: module or addon name. */
			return sprintf( __( '%s is already off. Nothing would change.', 'user-registration' ), $entry['name'] );
		}

		return 'addon' === $entry['type']
			/* translators: %s: addon name. */
			? sprintf( __( 'Deactivate the %s addon. Its data stays saved, but its features stop working until it is activated again.', 'user-registration' ), $entry['name'] )
			/* translators: %s: module name. */
			: sprintf( __( 'Turn off the %s module. Its data stays saved, but its screens and features stop working until it is turned on again.', 'user-registration' ), $entry['name'] );
	}

	/**
	 * Turn off a module, or deactivate an installed addon, the way the Modules and Addons screen does.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function disable_module( $input ) {
		$entry = self::module_target( $input['slug'] );

		if ( is_wp_error( $entry ) || 'active' !== $entry['status'] ) {
			return is_wp_error( $entry ) ? $entry : self::module_output( $entry );
		}

		$status = 'addon' === $entry['type']
			? UR_Modules::ur_deactivate_addon( $entry['slug'] . '/' . $entry['slug'] . '.php' )
			: UR_Modules::ur_disable_feature( $entry['slug'] );

		if ( empty( $status['success'] ) ) {
			// The same message the Modules screen gives when forms still depend on the module.
			$message = 'user-registration-multiple-registration' === $entry['slug']
				? __( 'You have multiple registration forms, so you can\'t deactivate the module.', 'user-registration' )
				: __( 'It could not be turned off. Try again later.', 'user-registration' );

			return UR_Abilities_Error::make( 'ur_abilities_module_failed', $message, 'user-registration-multiple-registration' === $entry['slug'] ? 400 : 500 );
		}

		$fresh = self::module_find( $entry['slug'] );

		return self::module_output( $fresh ? $fresh : $entry );
	}

	/**
	 * Get the modules and addons from the Modules and Addons screen, with the plan check for this site.
	 *
	 * @return array Entries with slug, name, type, status, required_plan, available, plans and install_name.
	 */
	private static function modules() {
		if ( ! class_exists( 'UR_Modules' ) ) {
			return array();
		}

		$response = UR_Modules::ur_get_modules();
		$data     = $response instanceof WP_REST_Response ? $response->get_data() : array();
		$entries  = array();
		$seen     = array();

		foreach ( (array) ( $data['modules_lists'] ?? array() ) as $item ) {
			$slug = (string) $item->slug;

			// The same slug is in the module list and the addon list. The Modules screen keeps the first.
			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}

			$seen[ $slug ] = true;
			$plans         = array_values( (array) ( $item->plan ?? array() ) );
			$display       = wp_strip_all_tags( (string) ( $item->title ?? $item->name ?? $item->slug ) );
			$product       = wp_strip_all_tags( (string) ( $item->name ?? '' ) );
			$entries[]     = array(
				'slug'          => (string) $item->slug,
				'name'          => $display,
				'install_name'  => '' !== $product ? $product : $display,
				'type'          => 'addon' === ( $item->type ?? '' ) ? 'addon' : 'module',
				'status'        => in_array( $item->status ?? '', array( 'active', 'not-installed' ), true ) ? $item->status : 'inactive',
				'required_plan' => UR_Abilities::lowest_plan( $plans ),
				'available'     => UR_Abilities::plan_allows( $plans ),
				'plans'         => $plans,
			);
		}

		return $entries;
	}

	/**
	 * Whether an addon slug is one this site still has to download.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $slug Addon slug.
	 * @return bool
	 */
	public static function addon_needs_install( $slug ) {
		$entry = self::module_find( $slug );

		return $entry && 'addon' === $entry['type'] && ! file_exists( WP_PLUGIN_DIR . '/' . $entry['slug'] . '/' . $entry['slug'] . '.php' );
	}

	/**
	 * Whether this request may download an addon: the install right, and a filesystem that does not ask for FTP details.
	 *
	 * @since xx.xx.xx
	 *
	 * @return true|WP_Error
	 */
	private static function can_install_addon() {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return UR_Abilities_Error::forbidden( 'ur_abilities_addon_install', __( 'Installing an addon needs permission to install plugins.', 'user-registration' ) );
		}

		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'ur_ai_install_addon' ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_addon_filesystem', __( 'This site cannot install plugins by itself. Install the addon from the Addons screen.', 'user-registration' ) );
		}

		if ( ! function_exists( 'get_filesystem_method' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( function_exists( 'get_filesystem_method' ) && 'direct' !== get_filesystem_method() ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_addon_filesystem', __( 'This site cannot install plugins by itself. Install the addon from the Addons screen.', 'user-registration' ) );
		}

		return true;
	}

	/**
	 * Find one module or addon by its slug.
	 *
	 * @param string $slug Slug.
	 * @return array|null
	 */
	private static function module_find( $slug ) {
		foreach ( self::modules() as $entry ) {
			if ( $slug === $entry['slug'] ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Find the module or addon an AI assistant may change, or say why it may not.
	 *
	 * @param string $slug Slug.
	 * @return array|WP_Error
	 */
	private static function module_target( $slug ) {
		$entry = self::module_find( $slug );

		if ( ! $entry ) {
			return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'Module or addon not found. List them to see the slugs.', 'user-registration' ) );
		}

		$changeable = UR_Abilities_Guard::assert_module_changeable( $entry['slug'] );

		if ( is_wp_error( $changeable ) ) {
			return $changeable;
		}

		return $entry;
	}

	/**
	 * Keep only the fields an answer promises.
	 *
	 * @param array $entry Entry from self::modules().
	 * @return array
	 */
	private static function module_output( $entry ) {
		return array_diff_key(
			$entry,
			array(
				'plans'        => true,
				'install_name' => true,
			)
		);
	}
}
