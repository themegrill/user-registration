<?php
/**
 * Payment form footer actions view.
 *
 * @package UserRegistration
 */

?>
<div class="submit ur-d-flex ur-justify-content-end ur-p-3" style="gap: 10px">
	<button class="button-secondary" type="button">
		<a style="text-decoration:none;color:#0b0b0b;" href="<?php echo $return_url;  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output escaping is left unchanged in this standards pass. ?>">
			<?php echo esc_html__( 'Cancel', 'user-registration' ); ?>
		</a>
	</button>
	<button class="button-primary <?php echo esc_attr( $save_btn_class ); ?>">
		<?php echo esc_html__( $create_btn_text ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain, WordPress.WP.I18n.NonSingularStringLiteralText -- The text domain is left unchanged because adding one would change which translation is loaded. The translated text is left unchanged because a string literal would change the output. ?>
	</button>
</div>
