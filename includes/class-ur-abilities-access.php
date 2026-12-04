<?php
/**
 * What AI assistants may do in each ability area.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Reads which modules the admin gave to AI assistants, and whether they may change things in them. */
class UR_Abilities_Access {
	/** Option that stores the modules (ability area slugs) AI assistants can use. Not saved yet means every module. */
	const MODULES_OPTION = 'user_registration_ability_modules';

	/** The areas the first, read-only version of AI abilities covered. An unsaved list starts with these, so an update never widens access. Payments and other module features follow Modules and addons instead. */
	const LAUNCH_AREAS = array( 'forms', 'members', 'memberships' );

	/** Option that stores whether AI assistants can also make changes in those modules. Off means they only read. */
	const WRITE_OPTION = 'user_registration_ability_allow_changes';

	/** Add the settings from the ability areas, so a new area shows up in the list without extra code. */
	public static function init() {
		add_filter( 'user_registration_settings_advanced_ai_integration', array( __CLASS__, 'add_settings' ) );
	}

	/**
	 * Get the modules AI assistants can use. The areas of the first version until the admin saves the list.
	 *
	 * @since xx.xx.xx
	 *
	 * @return string[] Area slugs.
	 */
	public static function modules() {
		$saved = get_option( self::MODULES_OPTION, null );

		return null === $saved ? self::default_modules() : array_map( 'sanitize_key', array_filter( (array) $saved, 'is_string' ) );
	}

	/**
	 * The modules chosen before the admin saves the list: the areas AI abilities covered at launch. Areas added later, such as
	 * settings and modules, wait until the admin chooses them. Module features follow the Modules and addons switch.
	 *
	 * @since xx.xx.xx
	 *
	 * @return string[] Area slugs.
	 */
	public static function default_modules() {
		return array_values( array_intersect( array_map( 'sanitize_key', array_keys( UR_Abilities::get_areas() ) ), self::LAUNCH_AREAS ) );
	}

	/**
	 * Whether AI assistants may make changes, and not only read.
	 *
	 * @since xx.xx.xx
	 *
	 * @return bool
	 */
	public static function can_change() {
		return true === ur_string_to_bool( get_option( self::WRITE_OPTION, 'no' ) );
	}

	/**
	 * Whether an ability is available to AI assistants. A module feature follows Modules and addons, even if its own name was saved before.
	 *
	 * An ability that changes or deletes things stays visible while changes are off, so the AI can say why it cannot
	 * do it, but it refuses to run. See changes_off() and changes_off_error().
	 *
	 * @since xx.xx.xx
	 *
	 * @param string     $slug  Area slug.
	 * @param string     $name  Ability name, without the `user-registration/` prefix.
	 * @param string     $level `read`, `write` or `delete`.
	 * @param array|null $area  Area definition, when the caller already has it.
	 * @return bool
	 */
	public static function is_enabled( $slug, $name, $level, $area = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		unset( $name, $level );

		$slug = sanitize_key( $slug );

		if ( ! is_array( $area ) ) {
			$areas = UR_Abilities::get_areas();
			$area  = isset( $areas[ $slug ] ) && is_array( $areas[ $slug ] ) ? $areas[ $slug ] : array();
		}

		$gate   = isset( $area['gate'] ) ? sanitize_key( $area['gate'] ) : '';
		$chosen = self::modules();

		// Payments, coupons, content rules and later module features are not their own switches.
		if ( '' !== $gate ) {
			return in_array( $gate, $chosen, true );
		}

		return in_array( $slug, $chosen, true );
	}

	/**
	 * Whether an ability of this level is refused because the admin has not allowed changes.
	 * Making changes and deleting both sit under the one changes switch, and the ones that ask first still do.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $level `read`, `write` or `delete`.
	 * @return bool
	 */
	public static function changes_off( $level ) {
		return 'read' !== $level && ! self::can_change();
	}

	/**
	 * Say that changes are off, in words an AI assistant can pass on to the person it works for.
	 *
	 * @since xx.xx.xx
	 *
	 * @return WP_Error
	 */
	public static function changes_off_error() {
		return UR_Abilities_Error::forbidden( 'ur_abilities_changes_off', self::changes_off_message() );
	}

	/**
	 * The sentence that says changes are off.
	 *
	 * @since xx.xx.xx
	 *
	 * @return string
	 */
	public static function changes_off_message() {
		return __( 'Changes are switched off, so AI assistants can only read on this site. The site owner can turn on Allow changes under Settings, Advanced, AI Integration.', 'user-registration' );
	}

	/**
	 * Add one card with the module list and the switch for changes, shown only while AI abilities are switched on.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $settings Settings of the AI Integration section.
	 * @return array
	 */
	public static function add_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$options = array();

		foreach ( UR_Abilities::get_areas() as $slug => $area ) {
			if ( is_array( $area ) && empty( $area['gate'] ) && ! empty( $area['label'] ) && is_string( $area['label'] ) && '' !== sanitize_key( $slug ) ) {
				$options[ sanitize_key( $slug ) ] = $area['label'];
			}
		}

		if ( empty( $options ) ) {
			return $settings;
		}

		$settings['sections']['ai_abilities_access'] = array(
			'id'                => 'ur-ability-access',
			'title'             => __( 'AI Abilities Access', 'user-registration' ),
			'type'              => 'card',
			'desc'              => '',
			'settings'          => array(
				array(
					'title'    => __( 'Enabled Abilities', 'user-registration' ),
					'desc'     => __( 'The parts of the site AI assistants can work with. They can only read them, unless you allow changes below.', 'user-registration' ),
					'id'       => self::MODULES_OPTION,
					'type'     => 'multiselect',
					'class'    => 'ur-enhanced-select',
					'css'      => 'min-width: 350px;',
					'desc_tip' => true,
					'default'  => self::default_modules(),
					'options'  => $options,
				),
				array(
					'title'    => __( 'Allow changes', 'user-registration' ),
					'desc'     => __( 'Let AI assistants also create, change and delete things in the chosen modules. Risky changes still show a preview and wait for your confirmation.', 'user-registration' ),
					'id'       => self::WRITE_OPTION,
					'type'     => 'toggle',
					'desc_tip' => true,
					'css'      => '',
					'default'  => 'no',
				),
			),
			'display_condition' => array(
				'field'    => 'user_registration_enable_abilities',
				'operator' => 'equals',
				'value'    => 'yes',
				'case'     => 'insensitive',
			),
		);

		return $settings;
	}
}
