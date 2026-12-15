/* DK Campaigns for Collaborator: Campaigns screen deal details. No dependencies. */
( function () {
	'use strict';
	var cfg = window.dknmCollabCampaigns;
	var dialog = document.querySelector( '.dknm-collab-modal' );
	if ( ! cfg || ! dialog ) {
		return;
	}
	if ( dialog.parentNode !== document.body ) {
		document.body.appendChild( dialog );
	}
	var bodyEl = dialog.querySelector( '.dknm-collab-modal-body' );
	var opener = null;

	function close() {
		if ( dialog.close ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
	}

	function open( id ) {
		bodyEl.textContent = cfg.i18n.loading;
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
		var body = new URLSearchParams();
		body.append( 'action', 'dknm_collab_deal' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'scope', 'all' );
		body.append( 'id', id );
		fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || cfg.i18n.error );
				}
				bodyEl.innerHTML = json.data.html; // Escaped server-side.
			} )
			.catch( function ( e ) { bodyEl.textContent = e.message; } );
	}

	document.addEventListener( 'click', function ( ev ) {
		var btn = ev.target.closest && ev.target.closest( '.dknm-collab-deal-open' );
		if ( btn ) {
			ev.preventDefault();
			opener = btn;
			open( btn.getAttribute( 'data-id' ) );
			return;
		}
		if ( ev.target === dialog || ( ev.target.closest && ev.target.closest( '.dknm-collab-modal-close' ) ) ) {
			close();
		}
	} );
	dialog.addEventListener( 'close', function () {
		if ( opener ) {
			opener.focus();
		}
	} );
}() );
