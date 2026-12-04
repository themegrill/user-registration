<?php
/**
 * AI abilities for payments made through registration forms.
 *
 * @package URMembership/Payment
 */

namespace WPEverest\URMembership\Payment;

use UR_Abilities;
use UR_Abilities_Common;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adds form payments to the Payments area of the AI abilities. They read the same rows as the Payment History screen.
 */
class Abilities {

	/**
	 * Add the form payment abilities to the Payments area.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $areas Areas keyed by slug.
	 * @return array
	 */
	public static function add_abilities( $areas ) {
		if ( ! class_exists( 'UR_Abilities' ) || ! isset( $areas['payments']['abilities'] ) ) {
			return $areas;
		}

		$string  = array( 'type' => 'string' );
		$key     = array(
			'type'      => 'string',
			'pattern'   => '^[a-z0-9_-]+$',
			'maxLength' => 32,
		);
		$payment = UR_Abilities::object_schema(
			array(
				'user_id'        => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'member_name'    => $string,
				'member_email'   => $string,
				'item_name'      => $string,
				'status'         => $string,
				'type'           => $string,
				'gateway'        => $string,
				'transaction_id' => $string,
				'amount'         => $string,
				'currency'       => $string,
				'created_at'     => $string,
			)
		);

		$areas['payments']['abilities']['list-form-payments'] = array(
			'label'       => __( 'List form payments', 'user-registration' ),
			'description' => __( 'List payments made through registration forms, like the Payment History screen does, newest first, by status, gateway or form. Membership payments are listed by list-orders.', 'user-registration' ),
			'input'       => array(
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => 20,
				),
				'status'   => $key,
				'gateway'  => $key,
				'form_id'  => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'output'      => UR_Abilities::page_schema( $payment ),
			'permission'  => array( 'UR_Abilities', 'members_permission' ),
			'execute'     => array( __CLASS__, 'list_form_payments' ),
		);

		$areas['payments']['abilities']['get-form-payment'] = array(
			'label'       => __( 'Get form payment', 'user-registration' ),
			'description' => __( 'Read the payment one member made through a registration form.', 'user-registration' ),
			'input'       => array(
				'user_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'required'    => array( 'user_id' ),
			'output'      => $payment,
			'permission'  => array( 'UR_Abilities', 'members_permission' ),
			'execute'     => array( __CLASS__, 'get_form_payment' ),
		);

		return $areas;
	}

	/**
	 * List form payments, newest first.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function list_form_payments( $input ) {
		$page = UR_Abilities_Common::page( $input );
		$args = array(
			'orderby'    => 'ID',
			'order'      => 'DESC',
			'number'     => $page['per_page'] + 1,
			'offset'     => ( $page['page'] - 1 ) * $page['per_page'],
			'meta_query' => array(),  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The same filter the Payment History screen uses.
		);

		$filters = array(
			'status'  => 'ur_payment_status',
			'gateway' => 'ur_payment_method',
			'form_id' => 'ur_form_id',
		);

		foreach ( $filters as $name => $meta_key ) {
			if ( isset( $input[ $name ] ) ) {
				$args['meta_query'][] = array(
					'key'   => $meta_key,
					'value' => $input[ $name ],
				);
			}
		}

		$payments         = Orders::get_form_payments( $args );
		$page['has_more'] = count( $payments ) > $page['per_page'];

		foreach ( array_slice( $payments, 0, $page['per_page'] ) as $payment ) {
			$page['items'][] = self::payment( $payment );
		}

		return $page;
	}

	/**
	 * Read the payment one member made through a form.
	 *
	 * @since xx.xx.xx
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function get_form_payment( $input ) {
		$payments = Orders::get_form_payments( array( 'include' => array( (int) $input['user_id'] ) ) );

		return empty( $payments ) ? UR_Abilities_Common::not_found() : self::payment( $payments[0] );
	}

	/**
	 * Shape one row the way the abilities answer.
	 *
	 * @param array $row A row from Orders::get_form_payments().
	 * @return array
	 */
	private static function payment( $row ) {
		return array(
			'user_id'        => (int) $row['user_id'],
			'member_name'    => (string) $row['display_name'],
			'member_email'   => (string) $row['user_email'],
			'item_name'      => wp_strip_all_tags( (string) $row['post_title'] ),
			'status'         => (string) $row['status'],
			'type'           => (string) $row['type'],
			'gateway'        => str_replace( ' ', '_', (string) $row['payment_method'] ),
			'transaction_id' => (string) $row['transaction_id'],
			'amount'         => (string) $row['total_amount'],
			'currency'       => (string) $row['currency'],
			'created_at'     => (string) $row['created_at'],
		);
	}
}
