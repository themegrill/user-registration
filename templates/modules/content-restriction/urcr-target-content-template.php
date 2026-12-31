<?php
/**
 * Target content markup.
 *
 * @package UserRegistration
 */

?>
<!-- Target Content UI Model -->

<div class="urcr-label-input-pair urcr-target-content ur-row ur-align-items-center ur-form-group"" id="urcr-target-content-{{{ID}}}" data-store-id="{{{ID}}}" data-type="{{{type}}}">
	<label class="urcr-label-container ur-col-4">
		<span class="urcr-target-content-label">{{{label}}}</span>
		<span class="urcr-puncher"></span>
		<span class="user-registration-help-tip" data-tip="{{{tooltip}}}"></span>
	</label>
	<div class="ur-col-8 ur-row ur-px-0 ur-align-items-center">
		<div class="urcr-input-container ur-col">{{{input}}}</div>
		<div class="ur-col-auto ur-px-0">
			<button class="button button-icon button-danger urcr-trash urcr-trash-target-content" title="Remove">
				<span class="dashicons dashicons-trash"></span>
			</button>
		</div>
	</div>
</div>

