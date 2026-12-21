<?php
/**
 * Restricted post in a list (blog, archive): the first paragraph.
 *
 * Block themes get the lock icon next to the post date. Other themes get it here, before the paragraph.
 *
 * @package UserRegistrationContentRestriction/Templates
 * @since   x.x.x
 */

defined( 'ABSPATH' ) || exit;

$teaser = isset( $teaser ) ? $teaser : '';

if ( ! wp_is_block_theme() ) {
	echo urcr_get_locked_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
}

echo wp_kses_post( $teaser );
