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

$teaser = wp_kses_post( $teaser );

echo function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ? $teaser : urcr_prepend_locked_icon( $teaser ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above, the icon is escaped inside.
