<?php
/**
 * Conditional logic field markup.
 *
 * @package UserRegistration
 */

?>
<!-- Conditional Logic Field UI Model -->
<div class="urcr-label-input-pair urcr-conditional-logic-field urcr-conditional-logic-item ur-row ur-align-items-center ur-form-group" id="urcr-conditional-logic-field-{{{ID}}}" data-store-id="{{{ID}}}" data-type="{{{type}}}">
	<label class="urcr-label-container ur-col-4">
		<span class="text">{{{label}}}</span>
		<span class="urcr-puncher"></span>
		<span class="user-registration-help-tip" data-tip="{{{tooltip}}}"></span>
	</label>
	<div class="ur-col-8 ur-row ur-px-0 ur-align-items-center">
		<div class="urcr-input-container ur-col">{{{input}}}</div>
		<div class="ur-col-auto ur-px-0">
			<button type="button" title="Remove" class="button button-icon button-danger urcr-trash urcrcl-trash">
				<span class="dashicons dashicons-trash "></span>
			</button>
		</div>
	</div>
</div>

