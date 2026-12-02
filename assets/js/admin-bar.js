/**
 * Live countdown in the toolbar for temporary users.
 */
( function () {
	'use strict';

	var label = document.querySelector( '#wp-admin-bar-sectl-access [data-sectl-expires]' );
	if ( ! label ) {
		return;
	}
	var __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : function ( s ) {
		return s;
	};
	var sprintf = window.wp && window.wp.i18n ? window.wp.i18n.sprintf : function ( s, v ) {
		return s.replace( '%s', v );
	};
	var expires = parseInt( label.getAttribute( 'data-sectl-expires' ), 10 ) * 1000;
	var node = document.getElementById( 'wp-admin-bar-sectl-access' );

	function format( ms ) {
		var m = Math.max( 0, Math.floor( ms / 60000 ) );
		if ( m >= 2880 ) {
			return sprintf( /* translators: %s: number of days. */ __( '%s days', 'secure-temporary-login' ), Math.floor( m / 1440 ) );
		}
		if ( m >= 120 ) {
			return sprintf( /* translators: %s: number of hours. */ __( '%s hours', 'secure-temporary-login' ), Math.floor( m / 60 ) );
		}
		if ( m >= 60 ) {
			return sprintf( /* translators: %s: number of minutes. */ __( '%s min', 'secure-temporary-login' ), m );
		}
		return sprintf( /* translators: %s: number of minutes. */ __( '%s min', 'secure-temporary-login' ), Math.max( 1, m ) );
	}

	function tick() {
		var left = expires - Date.now();
		if ( left <= 0 ) {
			label.textContent = __( 'Temporary access ended', 'secure-temporary-login' );
			node.classList.add( 'sectl-ab--urgent' );
			window.setTimeout( function () {
				window.location.reload();
			}, 1500 );
			return;
		}
		label.textContent = sprintf( /* translators: %s: remaining time, e.g. "2 hours". */ __( 'Temporary access · %s left', 'secure-temporary-login' ), format( left ) );
		node.classList.toggle( 'sectl-ab--urgent', left < 15 * 60000 );
		window.setTimeout( tick, 30000 );
	}

	tick();
}() );
