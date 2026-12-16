<?php
/**
 * MembershipGroupRepository.
 *
 * @package UserRegistration
 */

namespace WPEverest\URMembership\Admin\Repositories;

use WPEverest\URMembership\Admin\Interfaces\MembershipGroupInterface;
use WPEverest\URMembership\Admin\Interfaces\MembershipInterface;
use WPEverest\URMembership\Admin\Services\MembershipGroupService;
use WPEverest\URMembership\Admin\Services\MembershipService;
use WPEverest\URMembership\TableList;

/**
 * MembershipGroupRepository class.
 */
class MembershipGroupRepository extends BaseRepository implements MembershipGroupInterface {
	/**
	 * Table.
	 *
	 * @var mixed
	 */
	protected $table, $posts_meta_table;

	/**
	 * Construct.
	 */
	public function __construct() {
		$this->table            = TableList::posts_table();
		$this->posts_meta_table = TableList::posts_meta_table();
	}

	/**
	 * Get all membership groups.
	 *
	 * @return array
	 */
	public function get_all_membership_groups() {

		// TODO : maybe change this raw queries to wp_Query.

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
		$sql               = " SELECT wpp.ID, wpp.post_title, wpp.post_content, wpp.post_status, wpp.post_type, wpm.meta_value FROM $this->table wpp JOIN $this->posts_meta_table wpm on wpm.post_id = wpp.ID WHERE wpm.meta_key = 'urmg_memberships' AND wpp.post_type = 'ur_membership_groups' AND wpp.post_status = 'publish' ORDER BY 1 DESC ";
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$membership_groups = $this->wpdb()->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
		return $membership_groups;
	}


	/**
	 * Get_single_membership_by_ID
	 *
	 * @param mixed $id
	 *
	 * @return array|object|\stdClass|void|null
	 */
	public function get_single_membership_group_by_ID( $id ) {

		return $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"
			SELECT
				wpp.ID,
				wpp.post_title,
				wpp.post_content,
				wpp.post_status,
				wpp.post_type,

				wpm.meta_value    AS memberships,
				wpmode.meta_value AS mode,
				wput.meta_value   AS upgrade_type,
				wpup.meta_value   AS upgrade_path

			FROM {$this->table} wpp

			LEFT JOIN {$this->posts_meta_table} wpm
				ON wpm.post_id = wpp.ID
				AND wpm.meta_key = 'urmg_memberships'

			LEFT JOIN {$this->posts_meta_table} wpmode
				ON wpmode.post_id = wpp.ID
				AND wpmode.meta_key = 'urmg_mode'

			LEFT JOIN {$this->posts_meta_table} wput
				ON wput.post_id = wpp.ID
				AND wput.meta_key = 'urmg_upgrade_type'

			LEFT JOIN {$this->posts_meta_table} wpup
				ON wpup.post_id = wpp.ID
				AND wpup.meta_key = 'urmg_upgrade_path'

			WHERE wpp.post_type = 'ur_membership_groups'
			  AND wpp.post_status = 'publish'
			  AND wpp.ID = %d

			LIMIT 1
			",
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				absint( $id )
			),
			ARRAY_A
		);
	}


	/**
	 * Get_group_memberships_by_id
	 *
	 * @param mixed $id
	 *
	 * @return array|mixed
	 */
	public function get_group_memberships_by_id( $id ) {

		$memberships = get_post_meta( $id, 'urmg_memberships', true );
		$memberships = str_replace( array( '[', ']' ), '', $memberships );

		if ( empty( $memberships ) ) {
			return array();
		}
		$membership_repository = new MembershipRepository();

		return $membership_repository->get_multiple_membership_by_ID( $memberships );
	}

	/**
	 * Get_single_membership_group_by_name
	 *
	 * @param mixed $name
	 *
	 * @return array|object|\stdClass|null
	 */
	public function get_single_membership_group_by_name( $name ) {
		// TODO : maybe change this raw queries to wp_Query.

		return $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"SELECT wpp.ID,
				       wpp.post_title,
				       wpp.post_content,
				       wpp.post_status,
				       wpp.post_type,
				       wpm.meta_value as memberships
				FROM $this->table wpp
				         JOIN $this->posts_meta_table wpm on wpm.post_id = wpp.ID
				WHERE wpm.meta_key = 'urmg_memberships'
				  AND wpp.post_type = 'ur_membership_groups'
				AND wpp.post_title = %s
				ORDER BY 1 DESC",
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				strtolower( $name ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);
	}

	/**
	 * Is_form_related
	 * Just having the meta key means the form consist of a membership group
	 *
	 * @param mixed $group_id
	 *
	 * @return bool
	 */
	public function get_group_form_id( $group_id ) {
		$meta_key_exists = $this->wpdb()->get_var(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT post_id FROM $this->posts_meta_table WHERE meta_key = %s LIMIT 1",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'urm_form_group_' . $group_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			)
		);

		return $meta_key_exists;
	}

	/**
	 * Get_default_group_id
	 *
	 * @return string|null
	 */
	public function get_default_group_id() {
		return $this->wpdb()->get_var(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT post_id FROM $this->posts_meta_table WHERE meta_key = %s LIMIT 1",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'urmg_default_group'
			)
		);
	}

	/**
	 * Get membership group by membership id.
	 *
	 * @param mixed $membership_id Membership id.
	 */
	public function get_membership_group_by_membership_id( $membership_id ) {
		$membership_id = intval( $membership_id );

		return $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"
			SELECT
				wpp.ID,
				wpp.post_title,
				wpm.meta_value   AS memberships,
				wpup.meta_value  AS upgrade_path,
				wpmode.meta_value AS mode,
				wput.meta_value  AS upgrade_type
			FROM {$this->table} wpp

			JOIN {$this->posts_meta_table} wpm
				ON wpm.post_id = wpp.ID
				AND wpm.meta_key = 'urmg_memberships'

			LEFT JOIN {$this->posts_meta_table} wpmode
				ON wpmode.post_id = wpp.ID
				AND wpmode.meta_key = 'urmg_mode'

			LEFT JOIN {$this->posts_meta_table} wput
				ON wput.post_id = wpp.ID
				AND wput.meta_key = 'urmg_upgrade_type'

			LEFT JOIN {$this->posts_meta_table} wpup
				ON wpup.post_id = wpp.ID
				AND wpup.meta_key = 'urmg_upgrade_path'

			WHERE wpp.post_type = 'ur_membership_groups'
			  AND wpp.post_status = 'publish'
			  AND wpm.meta_value LIKE %s

			LIMIT 1
			",
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'%' . $membership_id . '%' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);
	}

	/**
	 * Delete membership group post using wp_delete_post to trigger WordPress hooks
	 *
	 * @param int $id Membership group post ID.
	 * @return bool|int|\mysqli_result|null
	 */
	public function delete( $id ) {
		$id = absint( $id );
		if ( ! $id ) {
			return false;
		}

		$post = get_post( $id );
		if ( ! $post || 'ur_membership_groups' !== $post->post_type ) {
			return false;
		}

		$result = wp_delete_post( $id, true );
		return $result ? true : false;
	}

	/**
	 * Delete multiple membership groups using wp_delete_post to trigger WordPress hooks
	 *
	 * @param string $ids Comma-separated membership group IDs.
	 * @return bool|int|\mysqli_result|null
	 */
	public function delete_multiple( $ids ) {
		if ( empty( $ids ) ) {
			return false;
		}

		$ids_array = explode( ',', $ids );
		$ids_array = array_map( 'absint', $ids_array );
		$ids_array = array_filter( $ids_array );

		if ( empty( $ids_array ) ) {
			return false;
		}

		$deleted_count = 0;
		foreach ( $ids_array as $id ) {
			$result = $this->delete( $id );
			if ( $result ) {
				++$deleted_count;
			}
		}

		return $deleted_count > 0;
	}
}
