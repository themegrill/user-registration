<?php
/**
 * URMembership Interfaces.
 *
 * @package  URMembership/MembershipInterface
 */

namespace WPEverest\URMembership\Admin\Interfaces;

/**
 * MembershipInterface
 * This is the interface for Membership.
 */
interface MembershipInterface extends BaseInterface {
	/**
	 * Get all membership
	 *
	 * @return array $result
	 */
	public function get_all_membership();

	/**
	 * Get single membership by ID
	 *
	 * @param int $id membership id.
	 * @return array $result
	 */
	public function get_single_membership_by_ID( $id );

	/**
	 * Get_multiple_membership_by_ID
	 *
	 * @param mixed $ids Ids.
	 *
	 * @return mixed
	 */
	public function get_multiple_membership_by_ID( $ids );

	/**
	 * Get_all_page_with_membership_form
	 *
	 * @param mixed $form_id Form id.
	 *
	 * @return mixed
	 */
	public function replace_old_form_shortcode_with_new( $form_id );

	/**
	 * Get_membership_forms
	 *
	 * @return mixed
	 */
	public function get_membership_forms();

	/**
	 * Assign_users_to_new_form
	 *
	 * @param mixed $form_id Form id.
	 *
	 * @return mixed
	 */
	public function assign_users_to_new_form( $form_id );
}
