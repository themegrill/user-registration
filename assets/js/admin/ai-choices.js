/**
 * Generate choices with AI, in the Field Options tab of the form builder.
 *
 * Adds a small box above the choices of a dropdown, radio buttons or checkboxes field. The AI writes the choices and
 * they go into the same list the admin edits by hand, using the builder's own add and remove buttons, so the field
 * and the form keep working as before.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.urAiChoices || {};
	var i18n = cfg.i18n || {};
	var TYPES = [ 'select', 'select2', 'multi_select2', 'radio', 'checkbox' ];
	var SKIP = '.ur-regular-price, .ur-subscription-plan';

	function choiceInputs( $list ) {
		return $list.children( 'li' ).find( 'input[data-field="options"]' );
	}

	function fill( $list, choices ) {
		var count = choices.length;

		while ( $list.children( 'li' ).length > count ) {
			$list.children( 'li' ).last().find( 'a.remove' ).first().trigger( 'click' );
		}

		while ( $list.children( 'li' ).length < count ) {
			$list.children( 'li' ).last().find( 'a.add' ).first().trigger( 'click' );
		}

		$list.children( 'li' ).each( function ( index ) {
			$( this ).find( 'input[data-field="default_value"]' ).prop( 'checked', false );
			$( this ).find( 'input[data-field="options"]' ).first().val( choices[ index ] ).trigger( 'keyup' );
		} );
	}

	function render( item ) {
		var $panel = $( '#ur-tab-field-options' );
		var type = $( item ).find( '.ur-field' ).data( 'field-key' );
		var $list;

		$panel.find( '.ur-ai-choices' ).remove();

		if ( -1 === TYPES.indexOf( type ) ) {
			return;
		}

		$list = $panel.find( '.ur-general-setting-options' ).first().children( '.ur-options-list' );

		if ( ! $list.length || $list.find( SKIP ).length || $panel.find( '.ur-general-setting-image_choice input:checked' ).length ) {
			return;
		}

		var $box = $( '<div class="ur-ai-choices"></div>' );
		var $title = $( '<div class="ur-ai-choices__title"></div>' ).text( i18n.title );
		var $input = $( '<input type="text" class="ur-ai-choices__input" maxlength="300" />' ).attr( {
			placeholder: i18n.placeholder,
			'aria-label': i18n.title
		} );
		var $button = $( '<button type="button" class="button ur-ai-choices__button"></button>' ).text( i18n.generate );
		var $meta = $( '<span class="ur-ai-choices__meta"></span>' );
		var $note = $( '<div class="ur-ai-choices__note" role="status"></div>' );

		$box.append( $title, $input, $( '<div class="ur-ai-choices__row"></div>' ).append( $button, $meta ), $note );
		$list.before( $box );

		function run() {
			var prompt = $.trim( $input.val() );
			var label = $.trim( $panel.find( 'input.ur-general-setting-field[data-field="label"]' ).first().val() );

			$note.removeClass( 'is-error is-done' ).text( '' );

			if ( '' === prompt ) {
				$note.addClass( 'is-error' ).text( i18n.empty );
				return;
			}

			$button.prop( 'disabled', true ).text( i18n.generating );

			$.ajax( {
				url: cfg.url,
				method: 'POST',
				contentType: 'application/json',
				data: JSON.stringify( {
					prompt: prompt,
					label: label,
					existing: choiceInputs( $list ).map( function () {
						return $( this ).val();
					} ).get()
				} ),
				beforeSend: function ( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', cfg.nonce );
				}
			} )
				.done( function ( response ) {
					var data = response && response.data ? response.data : {};

					if ( ! data.choices || ! data.choices.length ) {
						$note.addClass( 'is-error' ).text( i18n.failed );
						return;
					}

					fill( $list, data.choices );
					$note.addClass( 'is-done' ).text( i18n.done );

					if ( data.usage && data.usage.daily_limit ) {
						$meta.text( i18n.left.replace( '%1$s', data.usage.daily_remaining ).replace( '%2$s', data.usage.daily_limit ) );
					}
				} )
				.fail( function ( xhr ) {
					var message = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : i18n.failed;

					$note.addClass( 'is-error' ).text( message );
				} )
				.always( function () {
					$button.prop( 'disabled', false ).text( i18n.generate );
				} );
		}

		$button.on( 'click', run );
		$input.on( 'keydown', function ( event ) {
			if ( 13 === event.which ) {
				event.preventDefault();
				run();
			}
		} );
	}

	$( document.body ).on( 'ur_rendered_field_options', function ( event, item ) {
		render( item );
	} );
}( jQuery ) );
