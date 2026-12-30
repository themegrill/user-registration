<?php

namespace WPEverest\URMembership\Admin\Repositories;

use BlockArt\BlockTypes\Tab;
use WPEverest\URMembership\Admin\Interfaces\MembersInterface;
use WPEverest\URMembership\TableList;

class MembersRepository extends BaseRepository implements MembersInterface {
	/**
	 * @var string
	 */
	protected $table, $subscription_table, $posts_table, $orders_table;

	/**
	 *  Constructor for this class
	 */
	public function __construct() {
		$this->table              = TableList::users_table();
		$this->subscription_table = TableList::subscriptions_table();
		$this->posts_table        = TableList::posts_table();
		$this->orders_table       = TableList::orders_table();
	}

	/**
	 * Delete several users one at a time, each followed by the membership rows the schema no longer cascades.
	 *
	 * The rows go last so a user row that cannot be deleted keeps its membership data.
	 *
	 * @param string $ids Comma separated user IDs.
	 * @return bool|int False when nothing was asked for, a user row could not be deleted (that member keeps their rows, the ones before it are fully deleted) or a deleted member's rows could not be removed; otherwise the number of users deleted.
	 */
	public function delete_multiple( $ids ) {
		$user_ids = array_filter( array_map( 'absint', explode( ',', $ids ) ) );

		if ( empty( $user_ids ) ) {
			return false;
		}

		$subscriptions_repository = new SubscriptionRepository();
		$deleted                  = 0;

		foreach ( $user_ids as $user_id ) {
			$result = parent::delete_multiple( (string) $user_id );

			if ( false === $result ) {
				return false;
			}

			$deleted += (int) $result;

			if ( ! $subscriptions_repository->delete_by_user( $user_id ) ) {
				return false;
			}
		}

		return $deleted;
	}

	/**
	 * Create new Membership
	 *
	 * @param $data
	 *
	 * @return false|\WP_Error|\WP_User
	 */
	public function create( $data ) {
		$new_user_id = wp_insert_user( $data['user_data'] );

		// A WP_Error is truthy, so return it before it becomes a WP_User with ID 0.
		if ( is_wp_error( $new_user_id ) ) {
			return $new_user_id;
		}

		if ( $new_user_id ) {
			$user = new \WP_User( $new_user_id );
			update_user_meta( $new_user_id, 'ur_registration_source', 'membership' );

			$user->set_role( $data['role'] );

			if ( isset( $data['coupon_data'] ) && ! empty( $data['coupon_data'] ) ) {
				update_user_meta( $new_user_id, 'ur_coupon_discount_type', $data['coupon_data']['coupon_discount_type'] );
				update_user_meta( $new_user_id, 'ur_coupon_discount', $data['coupon_data']['coupon_discount'] );
			}

			return $user;
		}

		return false;
	}

	/**
	 * update
	 *
	 * @param $data
	 *
	 * @return false|\WP_User
	 */
	public function update( $id, $data ) {
		$updated_user_id = wp_update_user( $data['user_data'] );
		if ( $updated_user_id ) {
			$user = new \WP_User( $updated_user_id );
			if ( ! empty( $data['role'] ) ) {
				$user->set_role( $data['role'] );
			}
			return $user;
		}

		return false;
	}
	/**
	 * Get Member by their membership id.
	 *
	 * @param $id
	 *
	 * @return array|object|\stdClass|void|null
	 */
	public function get_member_membership_by_id( $id ) {
		$result = $this->wpdb()->get_results(
			$this->wpdb()->prepare(
				"SELECT wp.ID as post_id,
                urs.ID as subscription_id,
                -- wo.ID as order_id,
                urs.user_id,
                urs.cancel_sub,
                wp.post_title,
                wp.post_content,
                urs.status,
                urs.trial_start_date,
                urs.trial_end_date,
                urs.billing_amount,
                urs.expiry_date,
                urs.start_date,
                urs.next_billing_date,
                urs.billing_cycle
				FROM $this->subscription_table AS urs
				JOIN $this->posts_table AS wp
						ON wp.ID = urs.item_id
				-- LEFT JOIN $this->orders_table AS wo
				-- 		ON urs.ID = wo.subscription_id
				WHERE urs.user_id = %d
				AND wp.post_type = 'ur_membership'
				ORDER BY urs.ID DESC",
				$id
			),
			ARRAY_A
		);

		return $result;
	}

	public function get_all_members( $args ) {
		global $wpdb;

		$membership_id = isset( $args['membership_id'] ) ? intval( $args['membership_id'] ) : null;
		$search        = ! empty( $args['search'] ) ? sanitize_text_field( $args['search'] ) : '';
		$include       = ! empty( $args['include'] ) && is_array( $args['include'] ) ? array_map( 'intval', $args['include'] ) : array();

		$allowed_orderby = array(
			'user_registered',
			'user_login',
			'user_email',
			'post_title',
			'expiry_date',
			'status',
			'ID',
			'subscription_id',
		);
		$order_by        = ! empty( $args['orderby'] ) && in_array( $args['orderby'], $allowed_orderby ) ? $args['orderby'] : 'user_registered';

		// Only allow ASC or DESC for order
		$order = ( ! empty( $args['order'] ) && strtoupper( $args['order'] ) === 'ASC' ) ? 'ASC' : 'DESC';

		$sql = "
		SELECT
			wpu.ID,
			wpu.user_login,
			wpu.user_email,
			wpu.user_registered,
			wpp.post_title,
			wums.status
		FROM $this->table wpu
		JOIN $this->subscription_table wums ON wpu.ID = wums.user_id
		JOIN $this->posts_table wpp ON wums.item_id = wpp.ID
		WHERE wpp.post_status = 'publish'
		AND 1 = 1
	";

		$prepare_args = array();

		if ( $membership_id ) {
			$sql           .= ' AND wpp.ID = %d';
			$prepare_args[] = $membership_id;
		}
		if ( ! empty( $search ) ) {
			$sql           .= ' AND (wpu.display_name LIKE %s OR wpu.user_email LIKE %s)';
			$like           = '%' . $wpdb->esc_like( $search ) . '%';
			$prepare_args[] = $like;
			$prepare_args[] = $like;
		}
		if ( ! empty( $include ) ) {
			$in_ids = implode( ',', $include );
			$sql   .= " AND wpu.ID IN ($in_ids)";
			// $include is already sanitized to integers
		}

		$sql .= " ORDER BY $order_by $order";

		// Prepare only if there are arguments to bind
		if ( ! empty( $prepare_args ) ) {
			$sql = $wpdb->prepare( $sql, $prepare_args );
		}

		$rows = $this->wpdb()->get_results( $sql, ARRAY_A );

		if ( empty( $rows ) ) {
			return array();
		}

		$final = array();

		foreach ( $rows as $row ) {
			$user_id = $row['ID'];

			if ( ! isset( $final[ $user_id ] ) ) {
				$final[ $user_id ] = array(
					'ID'              => $row['ID'],
					'user_login'      => $row['user_login'],
					'user_email'      => $row['user_email'],
					'user_registered' => $row['user_registered'],
					'subscriptions'   => array(),
					'status'          => 'inactive',
				);
			}

			// Add subscription title
			$final[ $user_id ]['subscriptions'][] = $row['post_title'];

			// If any active → overall status becomes active
			if ( $row['status'] === 'active' ) {
				$final[ $user_id ]['status'] = 'active';
			}
		}

		// Convert subscriptions to comma-separated string
		foreach ( $final as &$user ) {
			$user['subscriptions'] = implode( ', ', $user['subscriptions'] );
		}

		return array_values( $final );
	}

	// TODO - Handle Multiple ( Remove after multiple memberships merge )
	/**
	 * Get Member by their membership id.
	 *
	 * @param $id
	 *
	 * @return array|object|\stdClass|void|null
	 */
	public function get_member_memberships_by_id( $id ) {
		return $this->wpdb()->get_results(
			$this->wpdb()->prepare(
				"SELECT wp.ID as post_id,
                    urs.ID as subscription_id,
                    urs.user_id,
                    urs.cancel_sub,
                    wp.post_title,
                    wp.post_content,
                    urs.status,
                    urs.trial_start_date,
                    urs.trial_end_date,
                    urs.billing_amount,
                    urs.expiry_date,
                    urs.start_date,
                    urs.next_billing_date,
                    urs.billing_cycle
            FROM $this->subscription_table urs
            JOIN $this->posts_table wp ON wp.ID = urs.item_id
            WHERE urs.user_id = %d
              AND wp.post_type = 'ur_membership'",
				$id
			),
			ARRAY_A
		);
	}

	/**
	 * Delete multiple members through WordPress so user meta is removed and `delete_user` / `deleted_user` run.
	 *
	 * @since x.x.x
	 *
	 * @param string $ids Comma separated user IDs.
	 *
	 * @return int|false Number of users deleted, or false when none were.
	 */
	public function delete_multiple( $ids ) {
		$deleted = 0;

		foreach ( array_filter( array_map( 'absint', explode( ',', $ids ) ) ) as $id ) {
			if ( $this->delete( $id ) ) {
				++$deleted;
			}
		}

		return $deleted > 0 ? $deleted : false;
	}

	/**
	 * Delete a member through WordPress so user meta is removed and `delete_user` / `deleted_user` run.
	 *
	 * @since x.x.x
	 *
	 * @param int $id User ID.
	 *
	 * @return bool True when the user was deleted. False when it was refused or failed, with nothing removed.
	 */
	public function delete( $id ) {
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$id = absint( $id );

		// Deleting would remove the user's posts and links, and orders they created for others block the user row after their meta is gone.
		if ( ! $id || \UR_Admin_User_Manager::users_created_orders_for_others( $id ) || \UR_Admin_User_Manager::users_have_content( array( $id ) ) ) {
			return false;
		}

		// Same cleanup the single-user delete runs before the user is gone.
		do_action( 'ur_remove_profile_pictures_and_metadata', $id );

		return wp_delete_user( $id );
	}
}
