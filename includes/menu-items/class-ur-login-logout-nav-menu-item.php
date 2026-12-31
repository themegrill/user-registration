<?php
/**
 * Abstract UR_Nav_Menu_Item Class
 *
 * @since 4.2.3
 * @package  UserRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * UR_Login_Logout_Nav_Menu_Item Class
 */
class UR_Login_Logout_Nav_Menu_Item extends UR_Nav_Menu_Item {
	/**
	 * Menu item prefix.
	 *
	 * @var mixed
	 */
	protected $menu_item_prefix = 'ur_login_logout_';

	/**
	 * Construct.
	 */
	public function __construct() { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- Public method kept for add-on compatibility.
		parent::__construct();
	}
	/**
	 * Get title.
	 */
	protected function get_title() {
		return __( 'Login | Logout', 'user-registration' );
	}
	/**
	 * Get key identifier.
	 */
	protected function get_key_identifier() {
		return 'ur-login-logout';
	}
	/**
	 * Get menu item field options to modify via menu editor UI.
	 *
	 * @return array[]
	 */
	protected function get_fields() {
		return array(
			'login_label'  => array(
				'label'   => 'Login Label',
				'type'    => 'text',
				'default' => 'Login',
			),
			'login_page'   => array(
				'label' => 'Login Page',
				'type'  => 'page',
			),
			'logout_label' => array(
				'label'   => 'Logout Label',
				'type'    => 'text',
				'default' => 'Logout',
			),
		);
	}
}
new UR_Login_Logout_Nav_Menu_Item();
