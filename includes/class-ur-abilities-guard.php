<?php
/**
 * The checks that keep AI abilities away from what only an admin may touch.
 *
 * Roles, payment gateways and protected users each have one check here, and every ability uses it, so a new ability cannot
 * miss one by writing its own.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Central guards for AI abilities. */
class UR_Abilities_Guard {
	/** Modules and addons AI assistants never turn on or off: the payment gateways. An addon adds its own with the filter. */
	const PAYMENT_MODULES = array(
		'payments',
		'user-registration-payments',
		'user-registration-stripe',
		'user-registration-membership-stripe-v3',
		'user-registration-paypal',
		'user-registration-paypal-addon',
		'user-registration-authorize-net',
		'user-registration-mollie',
	);

	/**
	 * Slugs of the modules and addons AI assistants may not change.
	 *
	 * @since xx.xx.xx
	 *
	 * @return string[]
	 */
	public static function protected_modules() {
		/**
		 * Filters the modules and addons AI assistants may not turn on or off.
		 *
		 * @since xx.xx.xx
		 *
		 * @param string[] $slugs Slugs. Starts with the payment gateways.
		 */
		return array_map( 'strval', (array) apply_filters( 'user_registration_ability_protected_modules', self::PAYMENT_MODULES ) );
	}

	/**
	 * Whether a role may be given by an AI assistant, or used in a setting it changes.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $role Role key.
	 * @param string $for  `assign` for a role people are given (no admin-level rights, and it must exist), `block_login` for a
	 *                     role that is kept out of the dashboard, which only locks people out when the role runs the site.
	 * @return bool
	 */
	public static function role_allowed( $role, $for = 'assign' ) {
		if ( 'block_login' === $for ) {
			$wp_role = get_role( $role );

			return ! ( $wp_role && $wp_role->has_cap( 'manage_options' ) );
		}

		return ! ur_registration_role_is_privileged( $role );
	}

	/**
	 * Refuse a role with admin-level rights, so nobody is given more than the AI could give itself.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $role Role key.
	 * @return true|WP_Error
	 */
	public static function assert_role_allowed( $role ) {
		if ( self::role_allowed( $role ) ) {
			return true;
		}

		return UR_Abilities_Error::forbidden( 'ur_abilities_role_not_allowed', __( 'A role with admin-level rights, or a role that does not exist, cannot be given. Choose a role such as subscriber.', 'user-registration' ) );
	}

	/**
	 * Refuse a payment gateway module or addon, which carries keys and money settings.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $slug Module or addon slug.
	 * @return true|WP_Error
	 */
	public static function assert_module_changeable( $slug ) {
		if ( ! in_array( (string) $slug, self::protected_modules(), true ) ) {
			return true;
		}

		return UR_Abilities_Error::forbidden( 'ur_abilities_module_protected', __( 'Payment gateways are turned on and off on the Modules and Addons screen, not by AI assistants.', 'user-registration' ) );
	}

	/**
	 * Refuse a member an AI assistant must never change: the account it works as, or anyone who runs the site.
	 *
	 * @since xx.xx.xx
	 *
	 * @param WP_User $user   The member.
	 * @param string  $action `status` or `delete`.
	 * @return true|WP_Error
	 */
	public static function assert_not_protected_user( $user, $action ) {
		$manager = new UR_Admin_User_Manager( $user );

		if ( 'delete' === $action ) {
			if ( ! $manager->can_be_deleted() ) {
				return UR_Abilities_Error::forbidden( 'ur_abilities_forbidden', __( 'You cannot delete this member, for example your own account.', 'user-registration' ) );
			}

			// Like approve and deny, never remove an administrator: that could lock everyone out of the site.
			if ( user_can( $user, 'manage_options' ) ) {
				return UR_Abilities_Error::forbidden( 'ur_abilities_forbidden', __( 'You cannot delete an administrator.', 'user-registration' ) );
			}

			return true;
		}

		if ( ! $manager->can_status_be_changed_by( get_current_user_id() ) ) {
			return UR_Abilities_Error::forbidden( 'ur_abilities_forbidden', __( 'You cannot change the status of this member, for example your own account or another admin.', 'user-registration' ) );
		}

		return true;
	}
}
