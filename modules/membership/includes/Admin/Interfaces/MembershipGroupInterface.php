<?php
/**
 * URMembership Interfaces.
 *
 * @package  URMembership/MembershipGroupInterface
 */

namespace WPEverest\URMembership\Admin\Interfaces;

/**
 * MembershipInterface
 * This is the interface for Membership.
 */
interface MembershipGroupInterface extends BaseInterface {
	/**
	 * Get all membership
	 *
	 * @return array $result
	 */
	public function get_all_membership_groups();

	/**
	 * Get single membership by ID
	 *
	 * @param int $id membership id.
	 * @return array $result
	 */
	public function get_single_membership_group_by_ID( $id );

	/**
	 * Get_group_memberships_by_id
	 *
	 * @param mixed $id Id.
	 *
	 * @return mixed
	 */
	public function get_group_memberships_by_id( $id );

	/**
	 * Is_form_related
	 *
	 * @param mixed $id Id.
	 *
	 * @return mixed
	 */
	public function get_group_form_id( $id );
}
