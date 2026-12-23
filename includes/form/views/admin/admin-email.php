<?php
/**
 * Form View: Input Type Email.
 *
 * @package UserRegistration/Form/Views/Admin/Email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

?>
<div class="ur-input-type-email ur-admin-template">
	<div class="ur-label">
		<label><?php echo esc_html( $this->get_general_setting_data( 'label' ) ); ?></label>
	</div>
	<div class="ur-field" data-field-key="email">
		<input type="email"<?php echo '' !== (string) $this->get_general_setting_data( 'field_name' ) ? ' id="ur-input-type-' . esc_attr( $this->get_general_setting_data( 'field_name' ) ) . '"' : ''; ?> disabled/>
	</div>
</div>
