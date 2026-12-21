/**
 * Date picker for the plugin's date fields on the WordPress profile screens.
 *
 * Mirrors the date field handler in form-builder.js so those screens no longer need the Form Builder bundle.
 */
jQuery( function ( $ ) {
	var prevArrow =
		"<svg version='1.1' xmlns='http://www.w3.org/2000/svg' xmlns:xlink='http://www.w3.org/1999/xlink' viewBox='0 0 17 17'><g></g><path d='M5.207 8.471l7.146 7.147-0.707 0.707-7.853-7.854 7.854-7.853 0.707 0.707-7.147 7.146z' /></svg>";
	var nextArrow =
		"<svg version='1.1' xmlns='http://www.w3.org/2000/svg' xmlns:xlink='http://www.w3.org/1999/xlink' viewBox='0 0 17 17'><g></g><path d='M13.207 8.472l-7.854 7.854-0.707-0.707 7.146-7.146-7.146-7.148 0.707-0.707 7.854 7.854z' /></svg>";

	$( document.body ).on( 'click', 'input.ur-flatpickr-field', function () {
		var $field = $( this );

		if ( ! this._flatpickr ) {
			// Flatpickr reads data-default-date, which holds a "1"/"true" flag here, not a date.
			$field.attr( 'data-default-date', $field.val() );
			$field.flatpickr( {
				disableMobile: true,
				// Static arrows: flatpickr would otherwise read these from data attributes and write them via innerHTML.
				prevArrow: prevArrow,
				nextArrow: nextArrow,
				onChange: function ( selectedDates, dateString ) {
					$( '#' + $field.data( 'id' ) ).val( dateString );
				},
			} );
		}

		this._flatpickr.open();
	} );
} );
