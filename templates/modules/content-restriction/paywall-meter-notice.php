<?php
/**
 * Banner shown on a restricted post read for free under the metered paywall.
 *
 * @package UserRegistrationContentRestriction/Templates
 * @since   x.x.x
 */

defined( 'ABSPATH' ) || exit;

$left = isset( $left ) ? absint( $left ) : 0;

$registration_page_id = get_option( 'user_registration_member_registration_page_id' );
$signup_url           = $registration_page_id ? get_permalink( $registration_page_id ) : wp_registration_url();

$period = isset( $period ) ? $period : 'month';

if ( 'day' === $period ) {
	/* translators: %d: number of free posts left */
	$text = _n( 'You have %d free member-only post left today.', 'You have %d free member-only posts left today.', $left, 'user-registration' );
	$last = __( 'This is your last free member-only post today.', 'user-registration' );
} elseif ( 'week' === $period ) {
	/* translators: %d: number of free posts left */
	$text = _n( 'You have %d free member-only post left this week.', 'You have %d free member-only posts left this week.', $left, 'user-registration' );
	$last = __( 'This is your last free member-only post this week.', 'user-registration' );
} else {
	/* translators: %d: number of free posts left */
	$text = _n( 'You have %d free member-only post left this month.', 'You have %d free member-only posts left this month.', $left, 'user-registration' );
	$last = __( 'This is your last free member-only post this month.', 'user-registration' );
}

$text = $left ? sprintf( $text, $left ) : $last;
?>
<style>
	.urcr-paywall-meter {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: 8px 16px;
		padding: 12px 16px;
		margin: 0 0 24px;
		border-radius: 6px;
		background: #f4f6fd;
		color: #2d3559;
		font-size: 15px;
		line-height: 1.5;
	}
	.urcr-paywall-meter a {
		font-weight: 600;
		color: var(--ur-button-background-normal-color, #475bb2);
	}
</style>
<div class="urcr-paywall-meter">
	<span><?php echo esc_html( $text ); ?></span>
	<a href="<?php echo esc_url( $signup_url ); ?>"><?php esc_html_e( 'Get unlimited access', 'user-registration' ); ?></a>
</div>
