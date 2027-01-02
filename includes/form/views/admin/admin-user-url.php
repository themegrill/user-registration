<?php
/**
 * Form View: Input Type User URL
 *
 * @package UserRegistration/Form/Views/Admin/UserURL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

?>
<div class="ur-input-type-user-url ur-admin-template">
	<div class="ur-label">
		<label><?php echo esc_html( $this->get_general_setting_data( 'label' ) ); ?></label>
	</div>
	<div class="ur-field" data-field-key="user_url">
		<input type="text"<?php echo '' !== (string) $this->get_general_setting_data( 'field_name' ) ? ' id="ur-input-type-' . esc_attr( $this->get_general_setting_data( 'field_name' ) ) . '"' : ''; ?> placeholder="<?php echo esc_attr( $this->get_general_setting_data( 'placeholder' ) ); ?>" disabled/>
	</div>
</div>
