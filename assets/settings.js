/*
 * DK Campaigns for Collaborator: Settings screen API key show/hide toggle.
 * Loaded only on the plugin's Settings screen (admin_enqueue_scripts).
 */
( function () {
	'use strict';

	function dknmCollabInitKeyToggle() {
		var button = document.querySelector( '.dknm-collab-key-toggle' );
		var input = document.getElementById( 'dknm_collab_api_key' );

		if ( ! button || ! input ) {
			return;
		}

		button.addEventListener( 'click', function () {
			var show = 'password' === input.type;
			var icon = button.querySelector( '.dashicons' );

			input.type = show ? 'text' : 'password';
			button.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
			button.setAttribute( 'aria-label', button.getAttribute( show ? 'data-hide' : 'data-show' ) );
			if ( icon ) {
				icon.classList.toggle( 'dashicons-visibility', ! show );
				icon.classList.toggle( 'dashicons-hidden', show );
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', dknmCollabInitKeyToggle );
	} else {
		dknmCollabInitKeyToggle();
	}
}() );
