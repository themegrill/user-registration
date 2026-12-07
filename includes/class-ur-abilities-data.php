<?php
/**
 * Ability callbacks for the native abilities API.
 *
 * The work lives in one class per area (members, plans, subscriptions, forms, modules, settings). This class only hands each
 * call to the class that owns it, so callbacks registered as UR_Abilities_Data::name keep working.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Ability callbacks. Input validation and authorization belong to WP_Ability. */
class UR_Abilities_Data {
	/**
	 * Run the list forms ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::list_forms()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_forms( ...$args ) {
		return UR_Abilities_Forms::list_forms( ...$args );
	}

	/**
	 * Run the get form ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::get_form()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_form( ...$args ) {
		return UR_Abilities_Forms::get_form( ...$args );
	}

	/**
	 * Run the set form layout ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::set_form_layout()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function set_form_layout( ...$args ) {
		return UR_Abilities_Forms::set_form_layout( ...$args );
	}

	/**
	 * Run the list members ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::list_members()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_members( ...$args ) {
		return UR_Abilities_Members::list_members( ...$args );
	}

	/**
	 * Run the list memberships ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::list_memberships()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_memberships( ...$args ) {
		return UR_Abilities_Plans::list_memberships( ...$args );
	}

	/**
	 * Run the list subscriptions ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::list_subscriptions()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_subscriptions( ...$args ) {
		return UR_Abilities_Subscriptions::list_subscriptions( ...$args );
	}

	/**
	 * Run the list orders ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::list_orders()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_orders( ...$args ) {
		return UR_Abilities_Subscriptions::list_orders( ...$args );
	}

	/**
	 * Run the get order ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::get_order()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_order( ...$args ) {
		return UR_Abilities_Subscriptions::get_order( ...$args );
	}

	/**
	 * Run the get revenue summary ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::get_revenue_summary()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_revenue_summary( ...$args ) {
		return UR_Abilities_Subscriptions::get_revenue_summary( ...$args );
	}

	/**
	 * Run the get member ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::get_member()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_member( ...$args ) {
		return UR_Abilities_Members::get_member( ...$args );
	}

	/**
	 * Run the preview approve member ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::preview_approve_member()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_approve_member( ...$args ) {
		return UR_Abilities_Members::preview_approve_member( ...$args );
	}

	/**
	 * Run the approve member ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::approve_member()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function approve_member( ...$args ) {
		return UR_Abilities_Members::approve_member( ...$args );
	}

	/**
	 * Run the preview deny member ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::preview_deny_member()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_deny_member( ...$args ) {
		return UR_Abilities_Members::preview_deny_member( ...$args );
	}

	/**
	 * Run the deny member ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::deny_member()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function deny_member( ...$args ) {
		return UR_Abilities_Members::deny_member( ...$args );
	}

	/**
	 * Run the resend verification email ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::resend_verification_email()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function resend_verification_email( ...$args ) {
		return UR_Abilities_Members::resend_verification_email( ...$args );
	}

	/**
	 * Run the get registration stats ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::get_registration_stats()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_registration_stats( ...$args ) {
		return UR_Abilities_Members::get_registration_stats( ...$args );
	}

	/**
	 * Run the preview assign membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::preview_assign_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_assign_membership( ...$args ) {
		return UR_Abilities_Subscriptions::preview_assign_membership( ...$args );
	}

	/**
	 * Run the assign membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::assign_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function assign_membership( ...$args ) {
		return UR_Abilities_Subscriptions::assign_membership( ...$args );
	}

	/**
	 * Run the preview extend subscription ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::preview_extend_subscription()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_extend_subscription( ...$args ) {
		return UR_Abilities_Subscriptions::preview_extend_subscription( ...$args );
	}

	/**
	 * Run the extend subscription ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::extend_subscription()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function extend_subscription( ...$args ) {
		return UR_Abilities_Subscriptions::extend_subscription( ...$args );
	}

	/**
	 * Run the preview cancel subscription ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::preview_cancel_subscription()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_cancel_subscription( ...$args ) {
		return UR_Abilities_Subscriptions::preview_cancel_subscription( ...$args );
	}

	/**
	 * Run the cancel subscription ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::cancel_subscription()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function cancel_subscription( ...$args ) {
		return UR_Abilities_Subscriptions::cancel_subscription( ...$args );
	}

	/**
	 * Run the preview delete member ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::preview_delete_member()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_delete_member( ...$args ) {
		return UR_Abilities_Members::preview_delete_member( ...$args );
	}

	/**
	 * Run the delete member ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Members::delete_member()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function delete_member( ...$args ) {
		return UR_Abilities_Members::delete_member( ...$args );
	}

	/**
	 * Run the preview delete membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::preview_delete_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_delete_membership( ...$args ) {
		return UR_Abilities_Plans::preview_delete_membership( ...$args );
	}

	/**
	 * Run the delete membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::delete_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function delete_membership( ...$args ) {
		return UR_Abilities_Plans::delete_membership( ...$args );
	}

	/**
	 * Run the preview delete membership group ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::preview_delete_membership_group()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_delete_membership_group( ...$args ) {
		return UR_Abilities_Plans::preview_delete_membership_group( ...$args );
	}

	/**
	 * Run the delete membership group ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::delete_membership_group()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function delete_membership_group( ...$args ) {
		return UR_Abilities_Plans::delete_membership_group( ...$args );
	}

	/**
	 * Run the preview delete subscription ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::preview_delete_subscription()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_delete_subscription( ...$args ) {
		return UR_Abilities_Subscriptions::preview_delete_subscription( ...$args );
	}

	/**
	 * Run the delete subscription ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Subscriptions::delete_subscription()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function delete_subscription( ...$args ) {
		return UR_Abilities_Subscriptions::delete_subscription( ...$args );
	}

	/**
	 * Run the get membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::get_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_membership( ...$args ) {
		return UR_Abilities_Plans::get_membership( ...$args );
	}

	/**
	 * Run the preview create membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::preview_create_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_create_membership( ...$args ) {
		return UR_Abilities_Plans::preview_create_membership( ...$args );
	}

	/**
	 * Run the create membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::create_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function create_membership( ...$args ) {
		return UR_Abilities_Plans::create_membership( ...$args );
	}

	/**
	 * Run the preview update membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::preview_update_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_update_membership( ...$args ) {
		return UR_Abilities_Plans::preview_update_membership( ...$args );
	}

	/**
	 * Run the update membership ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::update_membership()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function update_membership( ...$args ) {
		return UR_Abilities_Plans::update_membership( ...$args );
	}

	/**
	 * Run the list membership groups ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::list_membership_groups()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_membership_groups( ...$args ) {
		return UR_Abilities_Plans::list_membership_groups( ...$args );
	}

	/**
	 * Run the get membership group ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::get_membership_group()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_membership_group( ...$args ) {
		return UR_Abilities_Plans::get_membership_group( ...$args );
	}

	/**
	 * Run the preview create membership group ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::preview_create_membership_group()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_create_membership_group( ...$args ) {
		return UR_Abilities_Plans::preview_create_membership_group( ...$args );
	}

	/**
	 * Run the create membership group ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::create_membership_group()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function create_membership_group( ...$args ) {
		return UR_Abilities_Plans::create_membership_group( ...$args );
	}

	/**
	 * Run the preview update membership group ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::preview_update_membership_group()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_update_membership_group( ...$args ) {
		return UR_Abilities_Plans::preview_update_membership_group( ...$args );
	}

	/**
	 * Run the update membership group ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Plans::update_membership_group()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function update_membership_group( ...$args ) {
		return UR_Abilities_Plans::update_membership_group( ...$args );
	}

	/**
	 * Run the list form templates ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::list_form_templates()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_form_templates( ...$args ) {
		return UR_Abilities_Forms::list_form_templates( ...$args );
	}

	/**
	 * Run the create form ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::create_form()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function create_form( ...$args ) {
		return UR_Abilities_Forms::create_form( ...$args );
	}

	/**
	 * Run the add form field ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::add_form_field()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function add_form_field( ...$args ) {
		return UR_Abilities_Forms::add_form_field( ...$args );
	}

	/**
	 * Run the list invite codes ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::list_invite_codes()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_invite_codes( ...$args ) {
		return UR_Abilities_Forms::list_invite_codes( ...$args );
	}

	/**
	 * Run the create invite code ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::create_invite_code()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function create_invite_code( ...$args ) {
		return UR_Abilities_Forms::create_invite_code( ...$args );
	}

	/**
	 * Run the generate invite codes ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::generate_invite_codes()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function generate_invite_codes( ...$args ) {
		return UR_Abilities_Forms::generate_invite_codes( ...$args );
	}

	/**
	 * Run the link invite code ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::link_invite_code()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function link_invite_code( ...$args ) {
		return UR_Abilities_Forms::link_invite_code( ...$args );
	}

	/**
	 * Run the update invite code ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::update_invite_code()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function update_invite_code( ...$args ) {
		return UR_Abilities_Forms::update_invite_code( ...$args );
	}

	/**
	 * Run the preview delete invite codes ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::preview_delete_invite_codes()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_delete_invite_codes( ...$args ) {
		return UR_Abilities_Forms::preview_delete_invite_codes( ...$args );
	}

	/**
	 * Run the delete invite codes ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::delete_invite_codes()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function delete_invite_codes( ...$args ) {
		return UR_Abilities_Forms::delete_invite_codes( ...$args );
	}

	/**
	 * Run the import invite codes ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::import_invite_codes()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function import_invite_codes( ...$args ) {
		return UR_Abilities_Forms::import_invite_codes( ...$args );
	}

	/**
	 * Run the update form field ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::update_form_field()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function update_form_field( ...$args ) {
		return UR_Abilities_Forms::update_form_field( ...$args );
	}

	/**
	 * Run the preview remove form field ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::preview_remove_form_field()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_remove_form_field( ...$args ) {
		return UR_Abilities_Forms::preview_remove_form_field( ...$args );
	}

	/**
	 * Run the remove form field ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::remove_form_field()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function remove_form_field( ...$args ) {
		return UR_Abilities_Forms::remove_form_field( ...$args );
	}

	/**
	 * Run the move form field ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::move_form_field()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function move_form_field( ...$args ) {
		return UR_Abilities_Forms::move_form_field( ...$args );
	}

	/**
	 * Run the get form settings ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::get_form_settings()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_form_settings( ...$args ) {
		return UR_Abilities_Forms::get_form_settings( ...$args );
	}

	/**
	 * Run the preview update form settings ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::preview_update_form_settings()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_update_form_settings( ...$args ) {
		return UR_Abilities_Forms::preview_update_form_settings( ...$args );
	}

	/**
	 * Run the update form settings ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Forms::update_form_settings()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function update_form_settings( ...$args ) {
		return UR_Abilities_Forms::update_form_settings( ...$args );
	}

	/**
	 * Run the list modules ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Modules::list_modules()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_modules( ...$args ) {
		return UR_Abilities_Modules::list_modules( ...$args );
	}

	/**
	 * Run the enable module ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Modules::enable_module()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function enable_module( ...$args ) {
		return UR_Abilities_Modules::enable_module( ...$args );
	}

	/**
	 * Tell whether turning on a module needs a confirmation.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Modules::enable_module_needs_confirmation()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function enable_module_needs_confirmation( ...$args ) {
		return UR_Abilities_Modules::enable_module_needs_confirmation( ...$args );
	}

	/**
	 * Run the preview enable module ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Modules::preview_enable_module()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_enable_module( ...$args ) {
		return UR_Abilities_Modules::preview_enable_module( ...$args );
	}

	/**
	 * Run the preview disable module ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Modules::preview_disable_module()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_disable_module( ...$args ) {
		return UR_Abilities_Modules::preview_disable_module( ...$args );
	}

	/**
	 * Run the disable module ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Modules::disable_module()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function disable_module( ...$args ) {
		return UR_Abilities_Modules::disable_module( ...$args );
	}

	/**
	 * Run the list settings ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Site_Settings::list_settings()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function list_settings( ...$args ) {
		return UR_Abilities_Site_Settings::list_settings( ...$args );
	}

	/**
	 * Run the get setting ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Site_Settings::get_setting()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_setting( ...$args ) {
		return UR_Abilities_Site_Settings::get_setting( ...$args );
	}

	/**
	 * Run the setting needs confirmation ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Site_Settings::setting_needs_confirmation()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function setting_needs_confirmation( ...$args ) {
		return UR_Abilities_Site_Settings::setting_needs_confirmation( ...$args );
	}

	/**
	 * Run the get site assistant ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Site_Settings::get_site_assistant()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function get_site_assistant( ...$args ) {
		return UR_Abilities_Site_Settings::get_site_assistant( ...$args );
	}

	/**
	 * Run the preview update setting ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Site_Settings::preview_update_setting()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function preview_update_setting( ...$args ) {
		return UR_Abilities_Site_Settings::preview_update_setting( ...$args );
	}

	/**
	 * Run the update setting ability.
	 *
	 * @since xx.xx.xx
	 *
	 * @see UR_Abilities_Site_Settings::update_setting()
	 *
	 * @param mixed ...$args Arguments of the ability callback.
	 * @return mixed
	 */
	public static function update_setting( ...$args ) {
		return UR_Abilities_Site_Settings::update_setting( ...$args );
	}
}
