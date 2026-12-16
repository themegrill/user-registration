<?php
/**
 * Deactivation admin notice
 *
 * Link to WPEverst contact form page.
 *
 * @package     User Registration/Admin
 * @since       1.1.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

$reason_deactivation_url = 'https://wpeverest.com/deactivation/user-registration/';
global $status, $page, $s;

$deactivate_url = wp_nonce_url( 'plugins.php?action=deactivate&amp;plugin=' . UR_PLUGIN_BASENAME . '&amp;plugin_status=' . $status . '&amp;paged=' . $page . '&amp;s=' . $s, 'deactivate-plugin_' . UR_PLUGIN_BASENAME );
?>
<tr class="plugin-update-tr active updated" data-slug="user-registration" data-plugin="user-registration/user-registration.php">
	<td colspan ="3" class="plugin-update colspanchange">
		<div class="notice inline notice-alt notice-warning">
			<p><?php printf( /* translators: %1$s is the feedback URL, %2$s is the deactivate URL. */ __( 'Before we deactivate User Registration & Membership, would you care to <a href="%1$s" rel="noreferrer noopener" target="_blank">let us know why</a> so we can improve it for you? <a href="%2$s">No, deactivate now</a>.', 'user-registration' ), esc_url( $reason_deactivation_url ), esc_url( $deactivate_url ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass. ?></p>
		</div>
	</td>
</tr>
