<?php
defined( 'ABSPATH' ) || exit;

// Set default values if not provided
$message    = isset( $message ) ? $message : '';
$login_url  = isset( $login_url ) ? $login_url : '';
$signup_url = isset( $signup_url ) ? $signup_url : '';
$teaser     = isset( $teaser ) ? $teaser : '';

// Get URLs if not provided
if ( empty( $login_url ) ) {
	$login_page_id = get_option( 'user_registration_login_page_id' );
	$login_url     = $login_page_id ? get_permalink( $login_page_id ) : wp_login_url();
}

if ( empty( $signup_url ) ) {
	$registration_page_id = get_option( 'user_registration_member_registration_page_id' );
	$signup_url           = $registration_page_id ? get_permalink( $registration_page_id ) : ( isset( $login_page_id ) && $login_page_id ? get_permalink( $login_page_id ) : wp_registration_url() );

	if ( ! $registration_page_id ) {
		$default_form_page_id = get_option( 'user_registration_default_form_page_id' );
		if ( $default_form_page_id ) {
			$signup_url = get_permalink( $default_form_page_id );
		}
	}
}

?>
<style>
	/* Hide page title for whole site restrictions */
	body.urcr-hide-page-title .wp-block-post-title,
	body.urcr-hide-page-title .entry-header,
	body.urcr-hide-page-title .page-header,
	body.urcr-hide-page-title .entry-title,
	body.urcr-hide-page-title .page-title,
	body.urcr-hide-page-title h1.entry-title,
	body.urcr-hide-page-title h1.page-title,
	body.urcr-hide-page-title .post-title,
	body.urcr-hide-page-title .single-post-title,
	body.urcr-hide-page-title .single-page-title,
	body.urcr-hide-page-title article header.entry-header,
	body.urcr-hide-page-title article .entry-title {
		display: none !important;
	}
	.urcr-access-card {
		display: flex;
		flex-direction: column;
		background-color: #ffffff;
		border: 1px solid #f1f5f9;
		border-radius: 7px;
		padding: 32px;
		max-width: 800px !important;
		width: 100%;
		box-shadow: 0 6px 26px 0 rgba(10, 10, 10, 0.06);
		margin: 24px auto !important;
		box-sizing: border-box;
	}
	.urcr-access-card h3 {
		font-weight: 700;
		font-size: 28px;
		line-height: 36px;
		color: #1a1a1a;
		margin: 0 0 20px;
	}
	.urcr-access-card p {
		font-weight: 400;
		font-size: 16px;
		line-height: 24px;
		color: #6B6B6B;
		margin: 0 0 12px;
	}
	.urcr-access-card p:last-child,
	.urcr-access-card p:has(> .urcr-signup-link, > .urcr-access-button) {
		margin: 12px 0 0;
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 8px 20px;
	}
	.urcr-access-card p:has(> .urcr-signup-link, > .urcr-access-button):not(:last-child) {
		margin: 0 0 24px;
	}
	.urcr-access-card p:last-child:not(:has(> a)) {
		display: block;
		margin: 0;
	}
	.urcr-access-card p > a {
		font-size: 16px;
		line-height: 24px;
		padding: 14px 32px;
		font-weight: 500;
		border-radius: 4px;
		text-decoration: none;
		margin: 0;
		cursor: pointer;
		background: transparent;
		color: #4e4e4e;
		transition: all .3s ease;
	}
	.urcr-access-card p > a.urcr-signup-link {
		background: var(--ur-button-background-normal-color, #475bb2);
		color: var(--ur-button-text-normal-color, #ffffff);
	}
	.urcr-access-card p > a.urcr-signup-link:hover {
		background: var(--ur-button-background-hover-color, #38488e);
		color: var(--ur-button-text-hover-color, #ffffff);
	}
	.urcr-access-card p > a.urcr-access-button {
		background: transparent;
		text-decoration: underline;
		padding: 14px 16px;
	}
	.urcr-access-card p > a.urcr-access-button:hover {
		color: #475bb2;
	}
	.urcr-access-heading {
		font-size: 28px;
		font-weight: 700;
		color: #1a1a1a;
		margin: 0 0 16px 0;
		line-height: 1.2;
	}
	.urcr-access-description {
		font-size: 16px;
		color: #6B6B6B;
		margin: 0 0 40px 0;
		line-height: 1.5;
	}
	.urcr-access-description br {
		display: none;
	}
	.urcr-actions {
		display: block;
		text-align: center;
	}
	.urcr-actions br {
		display: none;
	}
	.urcr-actions a {
		text-decoration: none;
		margin: 0;
		display: block;
		text-align: left;
	}
	.urcr-paywall-preview {
		max-height: 520px;
		overflow: hidden;
		-webkit-mask-image: linear-gradient(to bottom, #000 30%, transparent 90%);
		mask-image: linear-gradient(to bottom, #000 30%, transparent 90%);
		pointer-events: none;
		user-select: none;
	}
	.urcr-paywall-preview + .urcr-access-card {
		max-width: var(--wp--style--global--content-size, 100%) !important;
		margin-top: 0 !important;
		padding: 8px 0 0;
		background: transparent;
		border: 0;
		border-radius: 0;
		box-shadow: none;
	}
	/* Without the card, the section sits on the theme background, so text follows the theme's colors. */
	.urcr-paywall-preview + .urcr-access-card h3,
	.urcr-paywall-preview + .urcr-access-card .urcr-access-heading {
		color: inherit;
	}
	.urcr-paywall-preview + .urcr-access-card p {
		color: inherit;
	}
	.urcr-paywall-preview + .urcr-access-card p:not(:has(> a)),
	.urcr-paywall-preview + .urcr-access-card .urcr-access-description {
		color: inherit;
		color: color-mix(in srgb, currentColor 72%, transparent);
	}
	/* URM always outputs its button colors, so theme colors go first; themes without them keep the URM button setting. */
	.urcr-paywall-preview + .urcr-access-card p > a.urcr-signup-link {
		background: var(--wp--preset--color--contrast, var(--ur-button-background-normal-color, #475bb2));
		color: var(--wp--preset--color--base, var(--ur-button-text-normal-color, #ffffff));
	}
	.urcr-paywall-preview + .urcr-access-card p > a.urcr-signup-link:hover {
		background: var(--wp--preset--color--contrast, var(--ur-button-background-hover-color, #38488e));
		color: var(--wp--preset--color--base, var(--ur-button-text-hover-color, #ffffff));
		opacity: 0.85;
	}
	.urcr-paywall-preview + .urcr-access-card p > a.urcr-access-button {
		color: inherit;
	}
	.urcr-paywall-preview + .urcr-access-card p > a.urcr-access-button:hover {
		color: inherit;
		opacity: 0.75;
	}
	.urcr-access-card p[style*="text-align: center"] {
		justify-content: center;
	}
	.urcr-access-card p[style*="text-align: right"] {
		justify-content: flex-end;
	}
	.urcr-access-card .user-registration-social-connect-networks {
		margin-top: 24px;
	}
	/* Social Connect buttons inside a restriction message: same height as Sign Up, normal text size. */
	.urcr-access-card .user-registration-social-connect-networks ul.ursc-network-lists {
		margin: 0;
		padding: 0;
	}
	.urcr-access-card .user-registration-social-connect-networks ul.ursc-network-lists li.ursc-login-media {
		margin: 0 10px 10px 0;
	}
	.urcr-access-card .user-registration-social-connect-networks ul.ursc-network-lists li.ursc-login-media a {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		gap: 10px;
		min-width: 240px;
		padding: 13px 24px;
		border: 1px solid transparent;
		border-radius: 6px;
		font-size: 16px;
		font-weight: 500;
		line-height: 24px;
		text-decoration: none;
		box-shadow: 0 1px 2px rgba(16, 24, 40, 0.06);
		transition: background-color .2s ease, border-color .2s ease, box-shadow .2s ease;
	}
	.urcr-access-card .user-registration-social-connect-networks ul.ursc-network-lists li.ursc-login-media a .ursc-icon-block {
		width: 20px;
		height: 20px;
		margin: 0;
		padding: 0;
		background-size: contain;
		background-position: center;
		background-repeat: no-repeat;
	}
	.urcr-access-card .user-registration-social-connect-networks ul.ursc-network-lists li.ursc-login-media a .ursc-login-text {
		display: inline;
		padding: 0;
		font-size: 16px;
		line-height: 24px;
		color: inherit;
	}
	/* Google's own button style: white, light border, dark text. */
	.urcr-access-card .user-registration-social-connect-networks ul.ursc-network-lists li.ursc-login-media--google a {
		background: #ffffff;
		border-color: #dadce0;
		color: #1f1f1f;
	}
	.urcr-access-card .user-registration-social-connect-networks ul.ursc-network-lists li.ursc-login-media--google a:hover {
		background: #f8f9fa;
		border-color: #c6c9ce;
		box-shadow: 0 2px 6px rgba(16, 24, 40, 0.12);
	}
	@media (max-width: 480px) {
		.urcr-access-card {
			padding: 24px;
		}
		.urcr-access-card h3 {
			font-size: 22px;
			line-height: 30px;
		}
		.urcr-access-card p {
			font-size: 15px;
			line-height: 25px;
		}
		.urcr-access-heading {
			font-size: 24px;
		}
	}
</style>
<?php if ( $teaser ) : ?>
<div class="urcr-paywall-preview"><?php echo wp_kses_post( $teaser ); ?></div>
<?php endif; ?>
<div class="urcr-access-card">
	<?php
	echo wp_kses_post( $message );
	?>
</div>
