<?php
/**
 * MembershipService.
 *
 * @package UserRegistration
 */

namespace WPEverest\URM\Analytics\Services;

defined( 'ABSPATH' ) || exit;

/**
 * MembershipService class.
 */
class MembershipService {

	/**
	 * Get memberships list.
	 */
	public function get_memberships_list() {
		$memberships = get_posts(
			array(
				'post_type'      => 'ur_membership',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
			)
		);

		return array_map(
			function ( $membership ) {
				return array(
					'id'   => $membership->ID,
					'name' => $membership->post_title,
				);
			},
			$memberships
		);
	}
}
