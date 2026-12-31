<?php
/**
 * Restricted page whose own template never prints post_content.
 *
 * @since 5.3.6
 *
 * @package UserRegistration/Templates
 */

defined( 'ABSPATH' ) || exit;

get_header();
echo urcr_get_restricted_page_content(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from base-restriction-template.php.
get_footer();
