<?php
/**
 * Lost password confirmation text.
 *
 * This template can be overridden by copying it to yourtheme/user-registration/myaccount/lost-password-confirmation.php.
 *
 * HOWEVER, on occasion UserRegistration will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see     https://docs.wpuserregistration.com/docs/how-to-edit-user-registration-template-files-such-as-login-form/
 * @package UserRegistration/Templates
 * @version 1.0.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
?>
	<div class="ur-message-container ">
	<svg xmlns="http://www.w3.org/2000/svg" width="25" height="25" viewBox="0 0 25 25" fill="none">
	<path d="M12.5 22.4995C18.0228 22.4995 22.5 18.0224 22.5 12.4995C22.5 6.97666 18.0228 2.49951 12.5 2.49951C6.97715 2.49951 2.5 6.97666 2.5 12.4995C2.5 18.0224 6.97715 22.4995 12.5 22.4995Z" stroke="#49C85F" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
	<path d="M9.5 12.5005L11.5 14.5005L15.5 10.5005" stroke="#49C85F" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
</svg>
		<?php
			ur_print_notice( apply_filters( 'ur_password_reset_change_message', __( 'Password reset email has been sent.', 'user-registration' ) ) );
		?>

		<?php // The plugin stylesheet hides every br here; this message keeps its line breaks. ?>
		<style>.ur-message-content br { display: inline !important; }</style>
		<div class="ur-message-content">
			<?php
			$custom_message  = trim( (string) get_option( 'user_registration_lost_password_confirmation_message', '' ) );
			$custom_message  = '' !== $custom_message ? ur_string_translation( 0, 'user_registration_lost_password_confirmation_message', $custom_message ) : '';
			$default_message = __( 'A password reset email has been sent to the email address on file for your account, but may take several minutes to show up in your inbox. Please wait at least 10 minutes before attempting another reset.', 'user-registration' );

			$base_message = ur_process_template_smart_tags( '' !== $custom_message ? $custom_message : $default_message );

			/**
			 * Filter to modify the user registration lost password message.
			 *
			 * @param string message content for user registration lost password.
			 * @return string message content of user registration lost password.
			 */
			$message = (string) apply_filters( 'user_registration_lost_password_message', $base_message );

			// wpautop only for multi-line text, so a one-line message keeps its plain markup.
			echo wp_kses_post( false === strpos( $message, "\n" ) ? $message : wpautop( $message ) );
			?>
	</div>
</div>
