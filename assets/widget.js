/* DK Campaigns for Collaborator widget. No dependencies. */
( function () {
	'use strict';
	var cfg = window.dknmCollabDash;
	var root = document.querySelector( '.dknm-collab' );
	if ( ! cfg || ! root ) {
		return;
	}
	var dialog = document.querySelector( '.dknm-collab-modal' );
	if ( dialog && dialog.parentNode !== document.body ) {
		document.body.appendChild( dialog );
	}

	function post( action, data ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		if ( String( cfg.demo ) === '1' ) {
			body.append( 'dknm_collab_demo', '1' );
		}
		Object.keys( data || {} ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || cfg.i18n.error );
				}
				return json.data;
			} );
	}

	function load( period, refresh ) {
		root.classList.add( 'is-loading' );
		root.setAttribute( 'aria-busy', 'true' );
		return post( 'dknm_collab_widget', { period: period, refresh: refresh ? '1' : '' } )
			.then( function ( d ) {
				root.innerHTML = d.html;
				root.setAttribute( 'data-period', period );
				pollImport();
			} )
			.catch( function ( e ) { window.alert( e.message ); } )
			.then( function () {
				root.classList.remove( 'is-loading' );
				root.removeAttribute( 'aria-busy' );
			} );
	}

	function openDeal( id ) {
		if ( ! dialog ) {
			return;
		}
		var bodyEl = dialog.querySelector( '.dknm-collab-modal-body' );
		bodyEl.textContent = cfg.i18n.loading;
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
		post( 'dknm_collab_deal', { id: id } )
			.then( function ( d ) { bodyEl.innerHTML = d.html; } )
			.catch( function ( e ) { bodyEl.textContent = e.message; } );
	}
	window.dknmCollabOpenDeal = openDeal;

	// While a backfill runs, reload every few seconds so "Importing… X of Y" moves and the data fills in.
	var pollTimer = null;
	function pollImport() {
		window.clearTimeout( pollTimer );
		if ( root.querySelector( '[data-importing]' ) ) {
			pollTimer = window.setTimeout( function () {
				load( root.getAttribute( 'data-period' ) || 'month', false );
			}, 4000 );
		}
	}
	pollImport();

	root.addEventListener( 'click', function ( ev ) {
		var t = ev.target;
		var period = t.closest( '.dknm-collab-period' );
		if ( period ) {
			ev.preventDefault();
			load( period.getAttribute( 'data-period' ), false );
			return;
		}
		if ( t.closest( '.dknm-collab-refresh' ) ) {
			ev.preventDefault();
			load( root.getAttribute( 'data-period' ) || 'month', true );
			return;
		}
		var deal = t.closest( '.dknm-collab-deal-open' );
		if ( deal ) {
			openDeal( deal.getAttribute( 'data-id' ) );
		}
	} );

	function showTip( bar ) {
		var frame = bar.closest( '.dknm-collab-chart-frame' );
		var tip = frame && frame.querySelector( '.dknm-collab-tip' );
		if ( ! tip ) {
			return;
		}
		var fr = frame.getBoundingClientRect();
		var br = bar.getBoundingClientRect();
		tip.textContent = bar.getAttribute( 'data-tip' );
		tip.hidden = false;
		var left = br.left - fr.left + ( br.width / 2 );
		var half = tip.offsetWidth / 2;
		left = Math.max( half, Math.min( fr.width - half, left ) );
		tip.style.left = left + 'px';
		tip.style.top = ( br.top - fr.top ) + 'px';
	}
	function hideTip( bar ) {
		var frame = bar && bar.closest( '.dknm-collab-chart-frame' );
		var tip = frame && frame.querySelector( '.dknm-collab-tip' );
		if ( tip ) {
			tip.hidden = true;
		}
	}
	[ 'mouseover', 'focusin' ].forEach( function ( type ) {
		root.addEventListener( type, function ( ev ) {
			var bar = ev.target.closest && ev.target.closest( '.dknm-collab-bar' );
			if ( bar ) {
				showTip( bar );
			}
		} );
	} );
	[ 'mouseout', 'focusout' ].forEach( function ( type ) {
		root.addEventListener( type, function ( ev ) {
			var bar = ev.target.closest && ev.target.closest( '.dknm-collab-bar' );
			if ( bar && ! ( ev.relatedTarget && bar.contains( ev.relatedTarget ) ) ) {
				hideTip( bar );
			}
		} );
	} );
	root.addEventListener( 'keydown', function ( ev ) {
		if ( 'Escape' === ev.key ) {
			hideTip( ev.target.closest && ev.target.closest( '.dknm-collab-bar' ) );
		}
	} );

	if ( dialog ) {
		dialog.addEventListener( 'click', function ( ev ) {
			if ( ev.target === dialog || ev.target.closest( '.dknm-collab-modal-close' ) ) {
				dialog.close ? dialog.close() : dialog.removeAttribute( 'open' );
			}
		} );
	}
}() );
