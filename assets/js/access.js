/**
 * Sign-in link landing page.
 *
 * Links carry their token in the URL fragment (#…), which browsers never send to the
 * server. This script removes the token from the address bar and browser history right
 * away, then submits it in a POST body so it never appears in access logs or referrers.
 */
( function () {
	'use strict';

	var form = document.getElementById( 'tempogrant-open-form' );
	if ( ! form ) {
		return;
	}
	var status = document.getElementById( 'tempogrant-open-status' );
	var error = document.getElementById( 'tempogrant-open-error' );
	var title = document.getElementById( 'tempogrant-title' );
	var titleText = title.textContent;

	function open() {
		var token = window.location.hash.replace( /^#/, '' );

		// Forget the token in the address bar and in this history entry.
		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', window.location.pathname + window.location.search );
		}

		if ( ! /^[A-Za-z0-9_-]{43}$/.test( token ) ) {
			title.textContent = title.getAttribute( 'data-error-title' );
			status.hidden = true;
			error.hidden = false;
			return;
		}

		title.textContent = titleText;
		status.hidden = false;
		error.hidden = true;
		form.elements.namedItem( 'tempogrant_access' ).value = token;
		form.submit();
	}

	// A full link opened in a tab that already shows this page only changes the fragment,
	// which does not reload the page.
	window.addEventListener( 'hashchange', open );
	open();
}() );
