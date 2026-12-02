/**
 * Secure Temporary Login – admin screen.
 *
 * Vanilla JS on top of core packages (wp-api-fetch, wp-i18n, wp-a11y).
 * All dynamic text is inserted with textContent.
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! config ) {
		return;
	}

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var apiFetch = wp.apiFetch;
	var speak = wp.a11y && wp.a11y.speak ? wp.a11y.speak : function () {};
	var FLASH_KEY = 'sectlFlash';

	function qs( sel, ctx ) {
		return ( ctx || document ).querySelector( sel );
	}
	function qsa( sel, ctx ) {
		return Array.prototype.slice.call( ( ctx || document ).querySelectorAll( sel ) );
	}

	/* ------------------------------------------------------------------ *
	 * Notices
	 * ------------------------------------------------------------------ */

	function showNotice( message, type ) {
		var host = qs( '#sectl-notices' );
		if ( ! host ) {
			return;
		}
		var notice = document.createElement( 'div' );
		notice.className = 'notice notice-' + ( type || 'success' ) + ' is-dismissible';
		var p = document.createElement( 'p' );
		p.textContent = message;
		notice.appendChild( p );
		var dismiss = document.createElement( 'button' );
		dismiss.type = 'button';
		dismiss.className = 'notice-dismiss';
		var sr = document.createElement( 'span' );
		sr.className = 'screen-reader-text';
		sr.textContent = __( 'Dismiss this notice.', 'secure-temporary-login' );
		dismiss.appendChild( sr );
		dismiss.addEventListener( 'click', function () {
			notice.remove();
		} );
		notice.appendChild( dismiss );
		host.prepend( notice );
		speak( message, 'error' === type ? 'assertive' : 'polite' );
	}

	function reloadWith( message, type ) {
		try {
			window.sessionStorage.setItem( FLASH_KEY, JSON.stringify( { message: message, type: type || 'success' } ) );
		} catch ( e ) {}
		window.location.reload();
	}

	function showFlash() {
		var raw = null;
		try {
			raw = window.sessionStorage.getItem( FLASH_KEY );
			window.sessionStorage.removeItem( FLASH_KEY );
		} catch ( e ) {}
		if ( raw ) {
			try {
				var data = JSON.parse( raw );
				showNotice( data.message, data.type );
			} catch ( e ) {}
		}
	}

	function errorMessage( err ) {
		return ( err && err.message ) || __( 'Something went wrong. Please try again.', 'secure-temporary-login' );
	}

	/* ------------------------------------------------------------------ *
	 * Dialogs
	 * ------------------------------------------------------------------ */

	var lastFocus = null;

	function openDialog( dialog ) {
		lastFocus = document.activeElement;
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
	}

	function closeDialog( dialog ) {
		if ( dialog.open ) {
			dialog.close();
		}
		if ( lastFocus && typeof lastFocus.focus === 'function' && document.contains( lastFocus ) ) {
			lastFocus.focus();
		}
	}

	qsa( 'dialog.sectl-dialog' ).forEach( function ( dialog ) {
		dialog.addEventListener( 'click', function ( e ) {
			if ( e.target.closest( '[data-sectl-close]' ) ) {
				closeDialog( dialog );
			}
		} );
	} );

	function confirmAction( opts ) {
		var dialog = qs( '#sectl-confirm-dialog' );
		if ( ! dialog ) {
			// eslint-disable-next-line no-alert
			return Promise.resolve( window.confirm( opts.title + '\n\n' + opts.message ) );
		}
		qs( '#sectl-confirm-title', dialog ).textContent = opts.title;
		qs( '#sectl-confirm-message', dialog ).textContent = opts.message;
		var ok = qs( '[data-sectl-ok]', dialog );
		var cancel = qs( '[data-sectl-cancel]', dialog );
		ok.textContent = opts.confirm;
		ok.classList.toggle( 'sectl-button-danger', !! opts.danger );
		openDialog( dialog );
		cancel.focus();

		return new Promise( function ( resolve ) {
			function done( value ) {
				ok.removeEventListener( 'click', onOk );
				cancel.removeEventListener( 'click', onCancel );
				dialog.removeEventListener( 'cancel', onCancel );
				closeDialog( dialog );
				resolve( value );
			}
			function onOk() {
				done( true );
			}
			function onCancel( e ) {
				if ( e ) {
					e.preventDefault();
				}
				done( false );
			}
			ok.addEventListener( 'click', onOk );
			cancel.addEventListener( 'click', onCancel );
			dialog.addEventListener( 'cancel', onCancel );
		} );
	}

	function setBusy( button, busy ) {
		if ( ! button ) {
			return;
		}
		button.disabled = busy;
		button.classList.toggle( 'is-busy', busy );
		button.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
	}

	/* ------------------------------------------------------------------ *
	 * Clipboard
	 * ------------------------------------------------------------------ */

	function copyText( text, button ) {
		var finish = function () {
			speak( __( 'Link copied to clipboard.', 'secure-temporary-login' ) );
			if ( button ) {
				var original = button.innerHTML;
				button.textContent = __( 'Copied!', 'secure-temporary-login' );
				window.setTimeout( function () {
					button.innerHTML = original;
				}, 2000 );
			}
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text ).then( finish );
		}
		var area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild( area );
		area.select();
		try {
			document.execCommand( 'copy' );
			finish();
		} catch ( e ) {}
		area.remove();
		return Promise.resolve();
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-sectl-copy]' );
		if ( ! btn ) {
			return;
		}
		var input = qs( btn.getAttribute( 'data-sectl-copy' ) );
		if ( input ) {
			input.select();
			copyText( input.value, btn );
		}
	} );

	/* ------------------------------------------------------------------ *
	 * Create / edit form
	 * ------------------------------------------------------------------ */

	var grantDialog = qs( '#sectl-grant-dialog' );
	var form = qs( '#sectl-grant-form' );
	var formState = { mode: 'create', id: 0 };

	function field( name ) {
		return form ? form.elements.namedItem( name ) : null;
	}

	function setRadio( name, value ) {
		qsa( 'input[name="' + name + '"]', form ).forEach( function ( r ) {
			r.checked = r.value === String( value );
		} );
	}

	function radioValue( name, ctx ) {
		var checked = qs( 'input[name="' + name + '"]:checked', ctx || form );
		return checked ? checked.value : '';
	}

	function toggleSections() {
		if ( ! form ) {
			return;
		}
		var choice = field( 'expiry_choice' ).value;
		var relative = 'duration' === choice || /^\d+(h|d|w|mo)$/.test( choice );
		qs( '[data-sectl-for="duration"]', form ).hidden = 'duration' !== choice;
		qs( '[data-sectl-for="date"]', form ).hidden = 'date' !== choice;
		qs( '[data-sectl-for="relative"]', form ).hidden = ! relative;
		var never = qs( '[data-sectl-for="never"]', form );
		if ( never ) {
			never.hidden = 'never' !== choice;
		}
		qs( '.sectl-current-expiry', form ).hidden = 'keep' !== choice;

		var redirect = field( 'redirect_type' ).value;
		qs( '[data-sectl-for="redirect-page"]', form ).hidden = 'page' !== redirect;
		qs( '[data-sectl-for="redirect-url"]', form ).hidden = 'url' !== redirect;

		qs( '.sectl-full-warning', form ).hidden = 'full' !== radioValue( 'access_mode' );

		var email = field( 'contact_email' ).value.trim();
		qs( '.sectl-send-email', form ).hidden = 'create' !== formState.mode || '' === email;
	}

	function clearErrors( scope ) {
		qsa( '.sectl-field-error', scope ).forEach( function ( el ) {
			el.remove();
		} );
		qsa( '[aria-invalid="true"]', scope ).forEach( function ( el ) {
			el.removeAttribute( 'aria-invalid' );
		} );
		var box = qs( '.sectl-form-error', scope );
		if ( box ) {
			box.hidden = true;
			box.textContent = '';
		}
	}

	function showError( scope, err ) {
		var message = errorMessage( err );
		var box = qs( '.sectl-form-error', scope );
		var fieldName = err && err.data && err.data.field;
		var map = { expiry_preset: 'expiry_choice', expiry_type: 'expiry_choice' };
		var input = fieldName ? qs( '[name="' + ( map[ fieldName ] || fieldName ) + '"]', scope ) : null;

		if ( input ) {
			var details = input.closest( 'details' );
			if ( details ) {
				details.open = true;
			}
			var p = document.createElement( 'p' );
			p.className = 'sectl-field-error';
			p.id = 'sectl-err-' + fieldName;
			p.textContent = message;
			var container = input.closest( '.sectl-field' ) || input.parentNode;
			container.appendChild( p );
			input.setAttribute( 'aria-invalid', 'true' );
			input.setAttribute( 'aria-describedby', p.id );
			input.focus();
			speak( message, 'assertive' );
		} else if ( box ) {
			box.textContent = message;
			box.hidden = false;
			box.focus && box.setAttribute( 'tabindex', '-1' );
			box.focus();
		}
	}

	function openCreate() {
		if ( ! form ) {
			return;
		}
		form.reset();
		formState = { mode: 'create', id: 0 };
		clearErrors( form );
		var keep = qs( 'option[value="keep"]', field( 'expiry_choice' ) );
		keep.hidden = true;
		keep.disabled = true;
		field( 'expiry_choice' ).value = config.defaults.expiry;
		setRadio( 'access_mode', config.defaults.access_mode );
		setRadio( 'expiry_start', 'now' );
		field( 'require_confirm' ).checked = !! config.defaults.requireConfirm;
		qs( '.sectl-advanced', form ).open = false;
		setTitles( 'create' );
		toggleSections();
		openDialog( grantDialog );
		( field( 'label' ) || field( 'role' ) ).focus();
	}

	function setTitles( mode ) {
		var title = qs( '#sectl-grant-title' );
		var submit = qs( 'button[type="submit"]', form );
		title.textContent = title.getAttribute( 'data-' + mode );
		submit.textContent = submit.getAttribute( 'data-' + mode );
	}

	function openEdit( id ) {
		apiFetch( { path: config.path + '/' + id } ).then( function ( res ) {
			var g = res.grant;
			form.reset();
			clearErrors( form );
			formState = { mode: 'edit', id: g.id };
			field( 'label' ).value = g.label;
			field( 'contact_email' ).value = g.contact_email;
			field( 'notes' ).value = g.notes;
			var role = field( 'role' );
			if ( role ) {
				if ( ! qs( 'option[value="' + g.role + '"]', role ) ) {
					var opt = document.createElement( 'option' );
					opt.value = g.role;
					opt.textContent = g.role_label;
					role.appendChild( opt );
				}
				role.value = g.role;
			}
			setRadio( 'access_mode', g.access_mode );

			var keep = qs( 'option[value="keep"]', field( 'expiry_choice' ) );
			keep.hidden = false;
			keep.disabled = false;
			field( 'expiry_choice' ).value = 'keep';
			setRadio( 'expiry_start', 'after_first_use' === g.expiry_mode ? 'first_login' : 'now' );
			qs( '.sectl-current-expiry', form ).textContent = sprintf( /* translators: %s: current expiry. */ __( 'Currently: %s', 'secure-temporary-login' ), g.expiry_text );

			field( 'starts_at' ).value = g.starts_at_local || '';
			field( 'max_uses' ).value = g.max_uses ? g.max_uses : '';
			field( 'allowed_ips' ).value = g.allowed_ips;
			field( 'redirect_type' ).value = g.redirect_type;
			if ( field( 'redirect_page' ) ) {
				field( 'redirect_page' ).value = String( g.redirect_page || 0 );
			}
			field( 'redirect_url' ).value = g.redirect_url;
			field( 'locale' ).value = g.locale || '';
			field( 'require_confirm' ).checked = !! g.require_confirm;

			var advanced = g.starts_at || g.max_uses || g.allowed_ips || 'dashboard' !== g.redirect_type || g.locale || g.notes;
			qs( '.sectl-advanced', form ).open = !! advanced;
			setTitles( 'edit' );
			toggleSections();
			openDialog( grantDialog );
			field( 'label' ).focus();
		} ).catch( function ( err ) {
			showNotice( errorMessage( err ), 'error' );
		} );
	}

	function collect() {
		var data = {
			label: field( 'label' ).value.trim(),
			contact_email: field( 'contact_email' ).value.trim(),
			notes: field( 'notes' ).value,
			access_mode: radioValue( 'access_mode' ) || 'restricted',
			starts_at: field( 'starts_at' ).value,
			max_uses: parseInt( field( 'max_uses' ).value, 10 ) || 0,
			allowed_ips: field( 'allowed_ips' ).value,
			redirect_type: field( 'redirect_type' ).value,
			redirect_page: field( 'redirect_page' ) ? parseInt( field( 'redirect_page' ).value, 10 ) || 0 : 0,
			redirect_url: field( 'redirect_url' ).value.trim(),
			locale: field( 'locale' ).value,
			require_confirm: field( 'require_confirm' ).checked,
		};
		if ( field( 'role' ) ) {
			data.role = field( 'role' ).value;
		}
		if ( field( 'network' ) ) {
			data.network = true;
		}
		var choice = field( 'expiry_choice' ).value;
		if ( 'keep' === choice ) {
			data.expiry_type = 'keep';
		} else if ( 'duration' === choice ) {
			data.expiry_type = 'duration';
			data.expiry_amount = parseInt( field( 'expiry_amount' ).value, 10 ) || 0;
			data.expiry_unit = field( 'expiry_unit' ).value;
		} else if ( 'date' === choice ) {
			data.expiry_type = 'date';
			data.expiry_date = field( 'expiry_date' ).value;
		} else if ( 'never' === choice ) {
			data.expiry_type = 'never';
		} else {
			data.expiry_type = 'preset';
			data.expiry_preset = choice;
		}
		if ( 'keep' !== choice && 'date' !== choice && 'never' !== choice ) {
			data.expiry_start = radioValue( 'expiry_start' ) || 'now';
		}
		if ( 'create' === formState.mode ) {
			data.send_email = !! ( field( 'send_email' ) && field( 'send_email' ).checked && ! qs( '.sectl-send-email', form ).hidden );
		}
		return data;
	}

	if ( form ) {
		form.addEventListener( 'input', toggleSections );
		form.addEventListener( 'change', toggleSections );
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			clearErrors( form );
			var submit = qs( 'button[type="submit"]', form );
			setBusy( submit, true );
			var isEdit = 'edit' === formState.mode;
			apiFetch( {
				path: isEdit ? config.path + '/' + formState.id : config.path,
				method: 'POST',
				data: collect(),
			} ).then( function ( res ) {
				setBusy( submit, false );
				if ( isEdit ) {
					closeDialog( grantDialog );
					reloadWith( res.message );
					return;
				}
				grantDialog.close();
				showResult( res.login_url, res.grant, res.emailed, __( 'Access link ready', 'secure-temporary-login' ), res.message );
			} ).catch( function ( err ) {
				setBusy( submit, false );
				showError( form, err );
			} );
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Result dialog (link shown once)
	 * ------------------------------------------------------------------ */

	var resultDialog = qs( '#sectl-result-dialog' );
	var result = { grant: null, url: '', message: '' };

	function tokenFromUrl( url ) {
		var match = /#([A-Za-z0-9_-]{43})$/.exec( url ) || /[?&]sectl_access=([^&#]+)/.exec( url );
		return match ? decodeURIComponent( match[ 1 ] ) : '';
	}

	function showResult( url, grant, emailed, heading, message ) {
		result = { grant: grant, url: url, message: message || heading };
		qs( '.sectl-result-heading', resultDialog ).textContent = heading;
		qs( '#sectl-result-link', resultDialog ).value = url;
		var access = 'full' === grant.access_mode ? __( 'Full access', 'secure-temporary-login' ) : __( 'Restricted access', 'secure-temporary-login' );
		qs( '.sectl-result-summary', resultDialog ).textContent = sprintf(
			/* translators: 1: person, 2: role, 3: access level, 4: expiry. */
			__( '%1$s · %2$s · %3$s · Expires: %4$s', 'secure-temporary-login' ),
			grant.display_name,
			grant.role_label,
			access,
			grant.expiry_text
		);
		qs( '.sectl-result-note--once', resultDialog ).hidden = !! config.storeLinks;
		qs( '.sectl-result-note--stored', resultDialog ).hidden = ! config.storeLinks;
		var emailBox = qs( '.sectl-result-email', resultDialog );
		var status = qs( '.sectl-result-status', resultDialog );
		status.textContent = emailed ? sprintf( /* translators: %s: e-mail address. */ __( 'Link sent to %s.', 'secure-temporary-login' ), grant.contact_email ) : '';
		emailBox.hidden = ! grant.contact_email || emailed;
		qs( '.sectl-result-email__label', resultDialog ).textContent = sprintf( /* translators: %s: e-mail address. */ __( 'E-mail it to %s', 'secure-temporary-login' ), grant.contact_email );
		openDialog( resultDialog );
		var input = qs( '#sectl-result-link', resultDialog );
		input.focus();
		input.select();
		speak( heading );
	}

	if ( resultDialog ) {
		resultDialog.addEventListener( 'close', function () {
			if ( result.grant ) {
				qs( '#sectl-result-link', resultDialog ).value = '';
				reloadWith( result.message );
			}
		} );
		qs( '[data-sectl-send-email]', resultDialog ).addEventListener( 'click', function () {
			var btn = this;
			setBusy( btn, true );
			apiFetch( {
				path: config.path + '/' + result.grant.id + '/email',
				method: 'POST',
				data: { token: tokenFromUrl( result.url ) },
			} ).then( function ( res ) {
				setBusy( btn, false );
				qs( '.sectl-result-email', resultDialog ).hidden = true;
				qs( '.sectl-result-status', resultDialog ).textContent = res.message;
			} ).catch( function ( err ) {
				setBusy( btn, false );
				qs( '.sectl-result-status', resultDialog ).textContent = errorMessage( err );
			} );
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Extend / reactivate
	 * ------------------------------------------------------------------ */

	var extendDialog = qs( '#sectl-extend-dialog' );
	var extendForm = qs( '#sectl-extend-form' );
	var extendState = { id: 0, mode: 'extend' };

	function toggleExtend() {
		var value = radioValue( 'extend', extendForm );
		qs( '[data-sectl-for="extend-custom"]', extendForm ).hidden = 'custom' !== value;
		qs( '[data-sectl-for="extend-until"]', extendForm ).hidden = 'until' !== value;
	}

	function openExtend( id, name, mode, current ) {
		extendState = { id: id, mode: mode };
		extendForm.reset();
		clearErrors( extendForm );
		var title = qs( '#sectl-extend-title' );
		var submit = qs( 'button[type="submit"]', extendForm );
		title.textContent = title.getAttribute( 'data-' + mode );
		submit.textContent = submit.getAttribute( 'data-' + mode );
		qs( '.sectl-extend-legend', extendForm ).textContent = 'reactivate' === mode ? __( 'New expiry from now', 'secure-temporary-login' ) : __( 'Add', 'secure-temporary-login' );
		qs( '.sectl-extend-intro', extendForm ).textContent = 'reactivate' === mode
			? sprintf( /* translators: %s: person name. */ __( 'Choose how long access for %s should last from now.', 'secure-temporary-login' ), name )
			: sprintf( /* translators: %s: person name. */ __( 'Extend access for %s.', 'secure-temporary-login' ), name ) +
				( current ? ' ' + sprintf( /* translators: %s: current expiry. */ __( 'Currently expires: %s.', 'secure-temporary-login' ), current ) : '' );
		toggleExtend();
		openDialog( extendDialog );
		qs( 'input[name="extend"]:checked', extendForm ).focus();
	}

	if ( extendForm ) {
		extendForm.addEventListener( 'change', toggleExtend );
		extendForm.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			clearErrors( extendForm );
			var value = radioValue( 'extend', extendForm );
			var data = {};
			if ( 'custom' === value ) {
				data = { amount: parseInt( extendForm.elements.namedItem( 'amount' ).value, 10 ) || 0, unit: extendForm.elements.namedItem( 'unit' ).value };
			} else if ( 'until' === value ) {
				data = { until: extendForm.elements.namedItem( 'until' ).value };
			} else if ( 'never' === value ) {
				data = { never: true };
			} else {
				data = { by: parseInt( value, 10 ) };
			}
			var submit = qs( 'button[type="submit"]', extendForm );
			setBusy( submit, true );
			apiFetch( {
				path: config.path + '/' + extendState.id + '/' + extendState.mode,
				method: 'POST',
				data: data,
			} ).then( function ( res ) {
				closeDialog( extendDialog );
				reloadWith( res.message );
			} ).catch( function ( err ) {
				setBusy( submit, false );
				showError( extendForm, err );
			} );
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Row actions
	 * ------------------------------------------------------------------ */

	function post( id, action, data ) {
		return apiFetch( { path: config.path + '/' + id + '/' + action, method: 'POST', data: data || {} } );
	}

	var handlers = {
		create: function () {
			openCreate();
		},
		edit: function ( id ) {
			openEdit( id );
		},
		copy: function ( id, name, btn ) {
			setBusy( btn, true );
			post( id, 'link' ).then( function ( res ) {
				setBusy( btn, false );
				return copyText( res.login_url ).then( function () {
					showNotice( sprintf( /* translators: %s: person name. */ __( 'Sign-in link for %s copied to the clipboard.', 'secure-temporary-login' ), name ) );
				} );
			} ).catch( function ( err ) {
				setBusy( btn, false );
				showNotice( errorMessage( err ), 'error' );
			} );
		},
		regenerate: function ( id, name ) {
			confirmAction( {
				title: sprintf( /* translators: %s: person name. */ __( 'Generate a new link for %s?', 'secure-temporary-login' ), name ),
				message: __( 'The current link stops working immediately, the usage count restarts and anyone signed in with it is signed out.', 'secure-temporary-login' ),
				confirm: __( 'Generate new link', 'secure-temporary-login' ),
			} ).then( function ( ok ) {
				if ( ! ok ) {
					return;
				}
				post( id, 'regenerate' ).then( function ( res ) {
					showResult( res.login_url, res.grant, false, __( 'New link ready', 'secure-temporary-login' ), res.message );
				} ).catch( function ( err ) {
					showNotice( errorMessage( err ), 'error' );
				} );
			} );
		},
		extend: function ( id, name, btn ) {
			openExtend( id, name, 'extend', btn.getAttribute( 'data-expiry' ) );
		},
		reactivate: function ( id, name, btn ) {
			if ( '1' === btn.getAttribute( 'data-expired' ) ) {
				openExtend( id, name, 'reactivate' );
				return;
			}
			post( id, 'reactivate' ).then( function ( res ) {
				reloadWith( res.message );
			} ).catch( function ( err ) {
				showNotice( errorMessage( err ), 'error' );
			} );
		},
		revoke: function ( id, name ) {
			confirmAction( {
				title: sprintf( /* translators: %s: person name. */ __( 'Revoke access for %s?', 'secure-temporary-login' ), name ),
				message: __( 'The link stops working and they are signed out everywhere immediately. You can reactivate access later.', 'secure-temporary-login' ),
				confirm: __( 'Revoke access', 'secure-temporary-login' ),
				danger: true,
			} ).then( function ( ok ) {
				if ( ok ) {
					post( id, 'revoke' ).then( function ( res ) {
						reloadWith( res.message );
					} ).catch( function ( err ) {
						showNotice( errorMessage( err ), 'error' );
					} );
				}
			} );
		},
		delete: function ( id, name ) {
			confirmAction( {
				title: sprintf( /* translators: %s: person name. */ __( 'Delete %s permanently?', 'secure-temporary-login' ), name ),
				message: __( 'The temporary user account is deleted and cannot be restored. Any content they created is reassigned, not deleted. The activity log is kept.', 'secure-temporary-login' ),
				confirm: __( 'Delete permanently', 'secure-temporary-login' ),
				danger: true,
			} ).then( function ( ok ) {
				if ( ok ) {
					apiFetch( { path: config.path + '/' + id, method: 'DELETE' } ).then( function ( res ) {
						reloadWith( res.message );
					} ).catch( function ( err ) {
						showNotice( errorMessage( err ), 'error' );
					} );
				}
			} );
		},
	};

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-sectl-action]' );
		if ( ! btn ) {
			return;
		}
		var action = btn.getAttribute( 'data-sectl-action' );
		if ( handlers[ action ] ) {
			e.preventDefault();
			handlers[ action ]( parseInt( btn.getAttribute( 'data-id' ), 10 ) || 0, btn.getAttribute( 'data-name' ) || '', btn );
		}
	} );

	/* ------------------------------------------------------------------ *
	 * Bulk delete + confirm forms + settings toggles
	 * ------------------------------------------------------------------ */

	var listForm = qs( '.sectl-list-form' );
	if ( listForm && grantDialog ) {
		listForm.addEventListener( 'submit', function ( e ) {
			if ( listForm.dataset.confirmed ) {
				return;
			}
			var top = qs( 'select[name="action"]', listForm );
			var bottom = qs( 'select[name="action2"]', listForm );
			var action = ( top && '-1' !== top.value ) ? top.value : ( bottom ? bottom.value : '' );
			var count = qsa( 'input[name="grant[]"]:checked', listForm ).length;
			if ( ( 'delete' === action || 'revoke' === action ) && count ) {
				e.preventDefault();
				confirmAction( {
					title: 'delete' === action
						? sprintf( /* translators: %d: number of users. */ __( 'Delete %d temporary users permanently?', 'secure-temporary-login' ), count )
						: sprintf( /* translators: %d: number of access links. */ __( 'Revoke %d access links?', 'secure-temporary-login' ), count ),
					message: 'delete' === action
						? __( 'The accounts are deleted and cannot be restored. Their content is reassigned.', 'secure-temporary-login' )
						: __( 'Everyone affected is signed out immediately.', 'secure-temporary-login' ),
					confirm: 'delete' === action ? __( 'Delete permanently', 'secure-temporary-login' ) : __( 'Revoke access', 'secure-temporary-login' ),
					danger: true,
				} ).then( function ( ok ) {
					if ( ok ) {
						listForm.dataset.confirmed = '1';
						var hidden = document.createElement( 'input' );
						hidden.type = 'hidden';
						hidden.name = 'action';
						hidden.value = action;
						listForm.appendChild( hidden );
						if ( top ) {
							top.value = '-1';
						}
						listForm.submit();
					}
				} );
			}
		} );
	}

	qsa( 'form[data-sectl-confirm]' ).forEach( function ( f ) {
		f.addEventListener( 'submit', function ( e ) {
			if ( f.dataset.confirmed ) {
				return;
			}
			e.preventDefault();
			confirmAction( {
				title: __( 'Are you sure?', 'secure-temporary-login' ),
				message: f.getAttribute( 'data-sectl-confirm' ),
				confirm: __( 'Yes, revoke everything', 'secure-temporary-login' ),
				danger: true,
			} ).then( function ( ok ) {
				if ( ok ) {
					f.dataset.confirmed = '1';
					f.submit();
				}
			} );
		} );
	} );

	qsa( '[data-sectl-show-if]' ).forEach( function ( el ) {
		var input = qs( '#sectl-set-' + el.getAttribute( 'data-sectl-show-if' ) );
		if ( ! input ) {
			return;
		}
		var sync = function () {
			el.hidden = ! input.checked;
		};
		input.addEventListener( 'change', sync );
		sync();
	} );

	showFlash();
}( window.wp, window.sectlAdmin ) );
