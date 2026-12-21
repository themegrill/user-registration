<?php
/**
 * Restricted post in a list (blog, archive, search): locked label plus first paragraph.
 *
 * The label appears when the rule's message has a {{locked_label}} tag, with the same text and style.
 *
 * @package UserRegistrationContentRestriction/Templates
 * @since   x.x.x
 */

defined( 'ABSPATH' ) || exit;

$teaser     = isset( $teaser ) ? $teaser : '';
$permalink  = isset( $permalink ) ? $permalink : '';
$label_args = isset( $label_args ) ? $label_args : null;

if ( is_array( $label_args ) ) {
	echo urcr_get_locked_label_css(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS.
	echo urcr_get_locked_label( array_merge( $label_args, array( 'permalink' => $permalink ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
}

echo wp_kses_post( $teaser );
