<?php
/**
 * Form View: Input Type Password.
 *
 * @package  UserRegistration/Form/Views/Admin/Password
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

?>
<div class="ur-input-type-password ur-admin-template">
	<div class="ur-label">
		<label><?php echo esc_html( $this->get_general_setting_data( 'label' ) ); ?></label>
	</div>
	<div class="ur-field" data-field-key="password">
		<input type="password"<?php echo '' !== (string) $this->get_general_setting_data( 'field_name' ) ? ' id="ur-input-type-' . esc_attr( $this->get_general_setting_data( 'field_name' ) ) . '"' : ''; ?> disabled/>
	</div>
</div>
