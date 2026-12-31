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
	 * Get multiple membership by ID.
	 *
	 * @param mixed $ids Ids.
	 *
	 * @return mixed
	 */
	public function get_multiple_membership_by_ID( $ids );

	/**
	 * Get all page with membership form.
	 *
	 * @param mixed $form_id Form id.
	 *
	 * @return mixed
	 */
	public function replace_old_form_shortcode_with_new( $form_id );

	/**
	 * Get membership forms.
	 *
	 * @return mixed
	 */
	public function get_membership_forms();

	/**
	 * Assign users to new form.
	 *
	 * @param mixed $form_id Form id.
	 *
	 * @return mixed
	 */
	public function assign_users_to_new_form( $form_id );
}
