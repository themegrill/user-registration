<?php
/**
 * Restricted post in a list (blog, archive, search): locked label plus first paragraph.
 *
 * The label always shows. A {{locked_label}} tag in the rule's message only changes its text and style.
 *
 * @package UserRegistrationContentRestriction/Templates
 * @since   x.x.x
 */

defined( 'ABSPATH' ) || exit;

$teaser     = isset( $teaser ) ? $teaser : '';
$permalink  = isset( $permalink ) ? $permalink : '';
$label_args = isset( $label_args ) ? $label_args : array();

echo urcr_get_locked_label_css(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS.
echo urcr_get_locked_label( array_merge( $label_args, array( 'permalink' => $permalink ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.

echo wp_kses_post( $teaser );
