/* DK Campaigns for Collaborator: confirm screen helpers (reject note, prefill, double-submit guard). */
( function () {
	var r = document.getElementById( 'dknm-collab-reason' ), o = document.getElementById( 'dknm-collab-reason-other' );
	if ( r && o ) { var t = function () { o.required = 'other' === r.value; }; r.addEventListener( 'change', t ); t(); }
	var b = document.getElementById( 'dknm-collab-prefill' ), f = document.getElementById( 'dknm-collab-from-post' );
	if ( b && f ) {
		var go = function () { var u = new URL( b.getAttribute( 'data-url' ), window.location.href ); u.searchParams.set( 'from_post', f.value ); window.location.href = u.toString(); };
		b.addEventListener( 'click', go );
		f.addEventListener( 'keydown', function ( e ) { if ( 'Enter' === e.key ) { e.preventDefault(); go(); } } );
	}
	var form = document.querySelector( '.dknm-collab-action-form' );
	if ( form ) { form.addEventListener( 'submit', function () { var s = form.querySelector( '[type=submit]' ); if ( s ) { setTimeout( function () { s.disabled = true; }, 0 ); } } ); }
} )();
