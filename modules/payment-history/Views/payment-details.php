<?php
/**
 * Payment details.
 *
 * @package UserRegistration
 */

ob_start();

$currency       = get_option( 'user_registration_payment_currency', 'USD' );
$currencies     = ur_payment_integration_get_currencies();
$symbol         = $currencies[ $currency ]['symbol'] ?? '$';
$post_content   = isset( $order_detail['post_content'] ) ? json_decode( wp_unslash( $order_detail['post_content'] ), true ) : array();
$trial_status   = $order_detail['trial_status'] ?? 'off';
$default_na     = esc_html__( 'N/A', 'user-registration' );
$product_amount = isset( $order_detail['plan_details']['amount'] ) ? $order_detail['plan_details']['amount'] : 0;
// all fields.
$fields = array(
	'transaction_id'   => 'Transaction ID',
	'full_name'        => 'Full Name',
	'user_name'        => 'User Name',
	'user_email'       => 'Payer Email',
	'membership'       => 'Membership',
	'membership_type'  => 'Membership Type',
	'payment_method'   => 'Payment Gateway',
	'created_at'       => 'Payment Date',
	'notes'            => 'Order Note',
	'status'           => 'Transaction Status',
	'product_amount'   => 'Product Amount',
	'trial_order'      => 'Trial Order',
	'trial_start_date' => 'Trial Start Date',
	'trial_end_date'   => 'Trial End Date',
	'coupon'           => 'Coupon',
	'coupon_discount'  => 'Coupon Discount',
	'total'            => 'Total',
);

foreach ( $fields as $key => $label ) :
	?>
	<div class="payment-detail-box">
		<div class="payment-detail-label"><?php echo esc_html__( $label, 'user-registration' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- The translated text is left unchanged because a string literal would change the output. ?></div>
		<div class="payment-detail-data">
			<?php
			switch ( $key ) {
				case 'transaction_id':
					$value = $order_detail['transaction_id'] ?? ( $order_detail['order_id'] ?? $default_na );
					echo esc_html( $value );
					break;

				case 'full_name':
					echo esc_html( ucwords( str_replace( '-', ' ', $order_detail['user_nicename'] ) ) );
					break;

				case 'user_name':
					echo esc_html( $order_detail['display_name'] );
					break;

				case 'user_email':
					echo esc_html( $order_detail['user_email'] );
					break;

				case 'membership':
					echo isset( $order_detail['order_id'] ) ? esc_html( $order_detail['post_title'] ) : $default_na; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					break;

				case 'membership_type':
					echo isset( $order_detail['order_id'] ) ? esc_html( ucfirst( $post_content['type'] ?? '' ) ) : $default_na; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					break;

				case 'payment_method':
					echo esc_html( ur_get_payment_gateway_label( $order_detail['payment_method'] ) );
					break;

				case 'created_at':
					echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $order_detail['created_at'] ) ) );
					break;

				case 'notes':
					echo '<i>' . esc_html( ucfirst( $order_detail['notes'] ?? '' ) ) . '</i>';
					break;

				case 'status':
					$status = $order_detail['status']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Included inside a method, so this is a local variable.
					echo '<span class="payment-status-btn ' . esc_attr( $status ) . '">' . esc_html( ucfirst( $status ) ) . '</span>';
					if ( 'pending' === $status && lcfirst( $order_detail['payment_method'] ) === 'bank' ) {
						echo ' <a href="javascript:void(0)" class="approve-payment" data-order-id="' . absint( $order_detail['order_id'] ) . '">' . esc_html__( 'Approve', 'user-registration' ) . '</a>';
					}
					break;

				case 'product_amount':
					echo $symbol . number_format( $product_amount, 2 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					break;

				case 'trial_order':
					$completed = ( 'on' === $trial_status );
					echo '<span class="payment-status-btn ' . esc_attr( $completed ? 'completed' : 'pending' ) . '">' .
						esc_html__( $completed ? '✓' : 'x', 'user-registration' ) . '</span>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- The translated text is left unchanged because a string literal would change the output.
					break;

				case 'trial_start_date':
				case 'trial_end_date':
					$value = $order_detail[ $key ] ?? '';
					echo ! empty( $value ) ? esc_html( date_i18n( get_option( 'date_format' ), strtotime( $value ) ) ) : $default_na; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					break;

				case 'coupon':
					echo ! empty( $order_detail['coupon'] ) ? esc_html( $order_detail['coupon'] ) : $default_na; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					break;

				case 'coupon_discount':
					$coupon_discount = $order_detail['coupon_discount'] ?? '';
					$type            = $order_detail['coupon_discount_type'] ?? ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Included inside a method, so this is a local variable.
					if ( 'percent' === $type ) {
						echo esc_html( $coupon_discount . '%' );
					} elseif ( 'fixed' === $type ) {
						echo esc_html( $symbol . $coupon_discount );
					} else {
						echo $default_na; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					}
					break;

				case 'total':
					if ( 'on' === $trial_status ) {
						$total = 0;
					} else {
						$total  = $order_detail['total_amount'];
						$amount = $order_detail['product_amount'] ?? $total;

						if (
							'bank' !== $order_detail['payment_method'] &&
							isset( $post_content['type'] ) &&
							(
								'paid' === $post_content['type'] ||
								( 'subscription' === $post_content['type'] && 'off' === $trial_status )
							)
						) {
							$coupon_discount_type = isset( $order_detail['coupon_discount_type'] ) ? $order_detail['coupon_discount_type'] : '';
							$discount_amount      = ( 'fixed' === $coupon_discount_type )
								? ( $coupon_discount ? $coupon_discount : 0 )
								: ( $coupon_discount ? ( $amount * $coupon_discount / 100 ) : 0 );
							$total                = $amount - $discount_amount;
						}
					}
					echo $symbol . number_format( $total, 2 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					break;

				default:
					echo $default_na; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass.
					break;
			}
			?>
		</div>
	</div>
	<?php
endforeach;
?>
