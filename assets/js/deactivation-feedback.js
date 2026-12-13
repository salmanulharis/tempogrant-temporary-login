/**
 * TempoGrant – optional deactivation feedback (Plugins screen).
 *
 * Opens a dialog when TempoGrant's own "Deactivate" link is clicked. Deactivation is never blocked: "Skip &
 * deactivate" follows WordPress' link at once, and "Send & deactivate" follows it as soon as the site has
 * received the answer (1.5 seconds at most, whatever happens). Delivery to the remote service is neither awaited
 * nor confirmed, and nothing tells the user it was. Without <dialog> support, or if anything is missing, the link
 * works as usual.
 */
( function ( config ) {
	'use strict';

	if ( ! config || ! config.basename ) {
		return;
	}

	function init() {
		var dialog = document.getElementById( 'tempogrant-feedback' );
		var row = null;
		Array.prototype.forEach.call( document.querySelectorAll( 'tr[data-plugin]' ), function ( tr ) {
			if ( tr.getAttribute( 'data-plugin' ) === config.basename ) {
				row = tr;
			}
		} );
		var link = row ? row.querySelector( '.deactivate a' ) : null;
		if ( ! dialog || ! link || typeof dialog.showModal !== 'function' ) {
			return; // Normal deactivation.
		}

		var form = dialog.querySelector( 'form' );
		var send = dialog.querySelector( '.tempogrant-feedback__send' );
		var skip = dialog.querySelector( '[data-tempogrant-feedback-skip]' );
		var status = dialog.querySelector( '.tempogrant-feedback__status' );
		var contact = dialog.querySelector( 'input[name="tempogrant_feedback_contact"]' );
		var radios = Array.prototype.slice.call( dialog.querySelectorAll( 'input[name="tempogrant_feedback_reason"]' ) );
		var url = link.href;
		var leaving = false;

		skip.href = url;

		function selected() {
			var checked = dialog.querySelector( 'input[name="tempogrant_feedback_reason"]:checked' );
			return checked ? checked.value : '';
		}

		function busy() {
			leaving = true;
			send.disabled = true;
			skip.setAttribute( 'aria-disabled', 'true' );
			status.textContent = send.getAttribute( 'data-busy-text' ) || '';
		}

		var navigated = false;
		function deactivate() {
			busy();
			if ( ! navigated ) {
				navigated = true;
				window.location.href = url;
			}
		}

		// Sends the answer, then calls done() as soon as the server has acknowledged it (it contacts the remote
		// service only after answering), on any error, or after MAX_WAIT ms, whichever comes first. Waiting for the
		// acknowledgement matters: if WordPress deactivated TempoGrant before the answer reached the server, the
		// request would find TempoGrant inactive and the answer would be lost.
		var MAX_WAIT = 1500;
		function post( reason, done ) {
			var detail = dialog.querySelector( '[data-tempogrant-feedback-detail="' + reason + '"] textarea' );
			var data = new FormData();
			data.append( 'action', config.action );
			data.append( 'nonce', config.nonce );
			data.append( 'reason', reason );
			data.append( 'details', detail ? detail.value.slice( 0, 1000 ) : '' );
			data.append( 'contact', contact && contact.checked ? '1' : '0' );
			window.setTimeout( done, MAX_WAIT );
			try {
				if ( window.fetch ) {
					window.fetch( config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin', keepalive: true } ).then( done, done );
				} else {
					var xhr = new XMLHttpRequest();
					xhr.open( 'POST', config.ajaxUrl );
					xhr.timeout = MAX_WAIT;
					xhr.onloadend = done;
					xhr.send( data );
				}
			} catch ( e ) {
				done(); // Feedback is optional; deactivation continues regardless.
			}
		}

		link.addEventListener( 'click', function ( event ) {
			if ( event.ctrlKey || event.metaKey || event.shiftKey || event.button > 0 ) {
				return; // Opening in a new tab or window: leave it to the browser.
			}
			event.preventDefault();
			dialog.showModal();
			if ( radios[ 0 ] ) {
				radios[ 0 ].focus();
			}
		} );

		radios.forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				var reason = selected();
				Array.prototype.forEach.call( dialog.querySelectorAll( '.tempogrant-feedback__reason' ), function ( card ) {
					card.classList.toggle( 'is-selected', card.contains( radio ) && radio.checked );
				} );
				Array.prototype.forEach.call( dialog.querySelectorAll( '[data-tempogrant-feedback-detail]' ), function ( box ) {
					box.hidden = box.getAttribute( 'data-tempogrant-feedback-detail' ) !== reason;
				} );
				send.disabled = leaving || ! reason;
			} );
		} );

		Array.prototype.forEach.call( dialog.querySelectorAll( '[data-tempogrant-feedback-cancel]' ), function ( button ) {
			button.addEventListener( 'click', function () {
				if ( ! leaving ) {
					dialog.close();
				}
			} );
		} );

		// Escape closes the dialog (native "cancel"), except while leaving the page.
		dialog.addEventListener( 'cancel', function ( event ) {
			if ( leaving ) {
				event.preventDefault();
			}
		} );

		dialog.addEventListener( 'close', function () {
			if ( ! leaving ) {
				link.focus();
			}
		} );

		// A click on the backdrop (outside the dialog box) cancels too.
		dialog.addEventListener( 'click', function ( event ) {
			if ( event.target === dialog && ! leaving ) {
				dialog.close();
			}
		} );

		skip.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			deactivate();
		} );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var reason = selected();
			if ( leaving ) {
				return;
			}
			if ( ! reason ) {
				deactivate();
				return;
			}
			busy();
			post( reason, deactivate );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )( window.tempograntFeedback );
