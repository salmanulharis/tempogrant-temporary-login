/* Browser UI test for TempoGrant (headless Edge via puppeteer-core). */
const puppeteer = require( 'puppeteer-core' );
const fs = require( 'fs' );
const path = require( 'path' );
const axeSource = fs.readFileSync( require.resolve( 'axe-core/axe.min.js' ), 'utf8' );

const BASE = process.env.TEMPOGRANT_BASE_URL || 'https://localsite/offload';
const PAGE = BASE + '/wp-admin/users.php?page=tempogrant-temporary-login';
const OUT = path.join( __dirname, 'shots' ); // Screenshots + results.txt are written here.
fs.mkdirSync( OUT, { recursive: true } );

let pass = 0, fail = 0;
const results = [];
function check( name, ok, extra ) {
	ok ? pass++ : fail++;
	const line = ( ok ? '  PASS  ' : '  FAIL  ' ) + name + ( extra ? ' — ' + extra : '' );
	results.push( line );
	console.log( line );
}
const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

async function shot( page, name ) {
	await page.screenshot( { path: path.join( OUT, name + '.png' ), fullPage: false } );
}

async function axe( page, label, include ) {
	await page.evaluate( axeSource );
	const res = await page.evaluate( async ( inc ) => {
		const r = await window.axe.run( inc ? { include: inc } : document, { runOnly: [ 'wcag2a', 'wcag2aa', 'wcag21aa' ], resultTypes: [ 'violations' ] } );
		return r.violations.map( ( v ) => ( { id: v.id, impact: v.impact, n: v.nodes.length, target: v.nodes.slice( 0, 3 ).map( ( x ) => x.target.join( ' ' ) ), summary: v.nodes[ 0 ] && v.nodes[ 0 ].failureSummary } ) );
	}, include || null );
	check( `axe (${ label }): no WCAG A/AA violations`, res.length === 0, res.map( ( v ) => `${ v.id}[${ v.impact }]x${ v.n } ${ v.target.join( ' | ' ) }` ).join( '; ' ) );
	return res;
}

async function waitReload( page, action ) {
	await Promise.all( [ page.waitForNavigation( { waitUntil: 'networkidle0' } ), action() ] );
}

( async () => {
	const browser = await puppeteer.launch( {
		executablePath: process.env.TEMPOGRANT_BROWSER || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
		headless: true,
		args: [ '--ignore-certificate-errors', '--no-first-run' ],
	} );
	const page = await browser.newPage();
	page.setDefaultTimeout( 20000 );
	await page.setViewport( { width: 1440, height: 900 } );
	const jsErrors = [];
	page.on( 'pageerror', ( e ) => jsErrors.push( e.message ) );
	page.on( 'console', ( m ) => { if ( m.type() === 'error' && ! /status of 400/.test( m.text() ) ) jsErrors.push( m.text() ); } );

	// Log in.
	await page.goto( BASE + '/wp-login.php', { waitUntil: 'networkidle0' } );
	await page.type( '#user_login', process.env.TEMPOGRANT_ADMIN_USER );
	await page.type( '#user_pass', process.env.TEMPOGRANT_ADMIN_PASS );
	await waitReload( page, () => page.click( '#wp-submit' ) );

	// Access tab.
	await page.goto( PAGE, { waitUntil: 'networkidle0' } );
	check( 'access page loads with title', ( await page.$eval( 'h1', ( e ) => e.textContent.trim() ) ) === 'Temporary Access' );
	if ( await page.$( '.tempogrant-empty' ) ) {
		check( 'empty state explains the feature and offers a create button', !! ( await page.$( '.tempogrant-empty [data-tempogrant-action="create"]' ) ) );
		await shot( page, '00-empty-state' );
		await axe( page, 'empty state', [ '.tempogrant-wrap' ] );
	} else {
		check( 'summary cards rendered', ( await page.$$( '.tempogrant-summary__item' ) ).length === 4 );
		check( 'list table rendered', !! ( await page.$( '.wp-list-table' ) ) );
		await shot( page, '01-access-list' );
		await axe( page, 'access list', [ '.tempogrant-wrap' ] );
	}
	check( 'no tokens or login links in page markup', ! /tempogrant_access=|tempogrant_login=1#/.test( await page.content() ) );

	// Create dialog.
	await page.click( '.tempogrant-create-button' );
	await page.waitForSelector( '#tempogrant-grant-dialog[open]' );
	check( 'create dialog opens', true );
	check( 'focus moves into dialog', await page.evaluate( () => document.getElementById( 'tempogrant-grant-dialog' ).contains( document.activeElement ) ) );
	check( 'restricted selected by default', await page.$eval( 'input[name="access_mode"][value="restricted"]', ( e ) => e.checked ) );
	check( 'confirmation page enabled by default', await page.$eval( 'input[name="require_confirm"]', ( e ) => e.checked ) );
	await shot( page, '02-create-dialog' );
	await axe( page, 'create dialog', [ '#tempogrant-grant-dialog' ] );

	await page.click( 'input[name="access_mode"][value="full"]' );
	check( 'full access shows warning', await page.$eval( '.tempogrant-full-warning', ( e ) => ! e.hidden ) );
	await page.click( 'input[name="access_mode"][value="restricted"]' );
	check( 'warning hides again for restricted', await page.$eval( '.tempogrant-full-warning', ( e ) => e.hidden ) );

	await page.type( '#tempogrant-f-label', 'Jane – Acme Support' );
	await page.type( '#tempogrant-f-contact_email', 'jane@example.test' );
	check( 'send-email option appears when e-mail entered', await page.$eval( '.tempogrant-send-email', ( e ) => ! e.hidden ) );
	await page.select( '#tempogrant-f-role', 'editor' );
	await page.select( '#tempogrant-f-expiry', 'duration' );
	check( 'custom duration fields appear', await page.$eval( '[data-tempogrant-for="duration"]', ( e ) => ! e.hidden ) );
	await page.$eval( '#tempogrant-f-expiry_amount', ( e ) => { e.value = '3'; } );
	await page.select( '#tempogrant-f-expiry_unit', 'days' );
	await page.select( '#tempogrant-f-expiry', 'date' );
	check( 'date field appears for specific date', await page.$eval( '[data-tempogrant-for="date"]', ( e ) => ! e.hidden ) );
	await page.select( '#tempogrant-f-expiry', 'duration' );

	// Validation error path.
	await page.click( '.tempogrant-advanced summary' );
	await page.type( '#tempogrant-f-allowed_ips', 'not-an-ip' );
	await page.click( '#tempogrant-grant-form button[type="submit"]' );
	await page.waitForSelector( '.tempogrant-field-error' );
	const err = await page.$eval( '.tempogrant-field-error', ( e ) => e.textContent );
	check( 'invalid IP shows inline field error', /not valid IP/.test( err ), err );
	check( 'invalid field marked aria-invalid', await page.$eval( '#tempogrant-f-allowed_ips', ( e ) => e.getAttribute( 'aria-invalid' ) === 'true' ) );
	await shot( page, '03-validation-error' );
	await page.$eval( '#tempogrant-f-allowed_ips', ( e ) => { e.value = '127.0.0.1\n::1'; } );
	await page.$eval( '#tempogrant-f-max_uses', ( e ) => { e.value = '5'; } );
	await page.type( '#tempogrant-f-notes', 'Ticket #482 – checkout bug' );

	await page.click( '#tempogrant-grant-form button[type="submit"]' );
	await page.waitForSelector( '#tempogrant-result-dialog[open]' );
	const link = await page.$eval( '#tempogrant-result-link', ( e ) => e.value );
	check( 'result dialog shows a login link (token only in the #fragment)', /\?tempogrant_login=1#[A-Za-z0-9_-]{43}$/.test( link ), link.slice( 0, 50 ) );
	check( 'show-once warning visible', await page.$eval( '.tempogrant-result-note--once', ( e ) => ! e.hidden ) );
	check( 'stored-link note hidden in show-once mode', await page.$eval( '.tempogrant-result-note--stored', ( e ) => getComputedStyle( e ).display === 'none' ) );
	check( 'access-level cards lay out radio beside text', await page.evaluate( () => getComputedStyle( document.querySelector( 'label.tempogrant-choice' ) ).display === 'flex' ) );
	check( 'summary mentions role and expiry', /Editor/.test( await page.$eval( '.tempogrant-result-summary', ( e ) => e.textContent ) ) );
	await shot( page, '04-result-dialog' );
	await axe( page, 'result dialog', [ '#tempogrant-result-dialog' ] );
	await waitReload( page, () => page.click( '#tempogrant-result-dialog [data-tempogrant-close]' ) );
	check( 'flash notice after create', /created/i.test( await page.$eval( '.wrap', ( e ) => [ ...e.querySelectorAll( '.notice' ) ].map( ( n ) => n.textContent ).join( ' ' ) ) ) );
	const rowSel = 'tr.tempogrant-row:has(.tempogrant-person)';
	const janeRow = await page.evaluateHandle( () => [ ...document.querySelectorAll( 'tr.tempogrant-row' ) ].find( ( r ) => r.textContent.includes( 'Jane – Acme Support' ) ) );
	check( 'new row in list', !! ( await janeRow.asElement() ) );
	check( 'summary cards rendered after creation', ( await page.$$( '.tempogrant-summary__item' ) ).length === 4 );
	check( 'list markup contains no login links', ! /tempogrant_access=|tempogrant_login=1#/.test( await page.content() ) );
	await axe( page, 'access list', [ '.tempogrant-wrap' ] );
	const janeId = await page.evaluate( ( r ) => r.id.replace( 'tempogrant-grant-', '' ), janeRow );
	check( 'row shows usage 0 of 5', /0 of 5 uses/.test( await page.evaluate( ( r ) => r.textContent, janeRow ) ) );
	await shot( page, '05-list-after-create' );
	void rowSel;

	// Extend.
	await page.evaluate( ( id ) => document.querySelector( `[data-tempogrant-action="extend"][data-id="${ id }"]` ).click(), janeId );
	await page.waitForSelector( '#tempogrant-extend-dialog[open]' );
	check( 'extend dialog shows the current expiry', /Currently expires: .*20[0-9][0-9]/.test( await page.$eval( '.tempogrant-extend-intro', ( e ) => e.textContent ) ) );
	check( 'extend custom fields hidden until chosen', await page.$eval( '[data-tempogrant-for="extend-custom"]', ( e ) => getComputedStyle( e ).display === 'none' ) );
	await page.click( '#tempogrant-extend-form input[name="extend"][value="604800"]' );
	await shot( page, '06-extend-dialog' );
	await axe( page, 'extend dialog', [ '#tempogrant-extend-dialog' ] );
	await waitReload( page, () => page.click( '#tempogrant-extend-form button[type="submit"]' ) );
	check( 'extend shows notice', /extended/i.test( await page.$eval( '.wrap', ( e ) => [ ...e.querySelectorAll( '.notice' ) ].map( ( n ) => n.textContent ).join( ' ' ) ) ) );

	// Revoke via confirm dialog.
	await page.evaluate( ( id ) => document.querySelector( `[data-tempogrant-action="revoke"][data-id="${ id }"]` ).click(), janeId );
	await page.waitForSelector( '#tempogrant-confirm-dialog[open]' );
	check( 'confirm dialog focuses Cancel (safe default)', await page.evaluate( () => document.activeElement && document.activeElement.hasAttribute( 'data-tempogrant-cancel' ) ) );
	await shot( page, '07-revoke-confirm' );
	await waitReload( page, () => page.click( '#tempogrant-confirm-dialog [data-tempogrant-ok]' ) );
	const status = await page.evaluate( ( id ) => document.querySelector( `#tempogrant-grant-${ id } .tempogrant-pill` ).textContent, janeId );
	check( 'status shows Revoked', status === 'Revoked', status );

	// Reactivate (not time-expired -> direct).
	await waitReload( page, () => page.evaluate( ( id ) => document.querySelector( `[data-tempogrant-action="reactivate"][data-id="${ id }"]` ).click(), janeId ) );
	check( 'reactivated → Active', ( await page.evaluate( ( id ) => document.querySelector( `#tempogrant-grant-${ id } .tempogrant-pill` ).textContent, janeId ) ) === 'Active' );

	// Edit.
	await page.evaluate( ( id ) => document.querySelector( `[data-tempogrant-action="edit"][data-id="${ id }"]` ).click(), janeId );
	await page.waitForSelector( '#tempogrant-grant-dialog[open]' );
	await sleep( 300 );
	check( 'edit dialog prefilled', ( await page.$eval( '#tempogrant-f-label', ( e ) => e.value ) ) === 'Jane – Acme Support' );
	check( 'edit keeps current expiry by default', ( await page.$eval( '#tempogrant-f-expiry', ( e ) => e.value ) ) === 'keep' );
	check( 'edit opens advanced when used', await page.$eval( '.tempogrant-advanced', ( e ) => e.open ) );
	await shot( page, '08-edit-dialog' );
	await page.$eval( '#tempogrant-f-label', ( e ) => { e.value = 'Jane Doe – Acme Support'; } );
	await waitReload( page, () => page.click( '#tempogrant-grant-form button[type="submit"]' ) );
	check( 'edit saved', ( await page.content() ).includes( 'Jane Doe – Acme Support' ) );

	// Filters / search.
	await page.goto( PAGE + '&s=Jane', { waitUntil: 'networkidle0' } );
	check( 'search finds the grant', ( await page.$$( 'tr.tempogrant-row' ) ).length >= 1 );
	await page.goto( PAGE + '&view=revoked', { waitUntil: 'networkidle0' } );
	check( 'revoked view renders', !! ( await page.$( '.wp-list-table' ) ) );

	// Activity.
	await page.goto( PAGE + '&tab=activity', { waitUntil: 'networkidle0' } );
	const logText = await page.$eval( '.wp-list-table', ( e ) => e.textContent );
	check( 'activity log lists created/extended/revoked', /Access created/.test( logText ) && /Access extended/.test( logText ) && /Access revoked/.test( logText ) );
	check( 'activity log contains no links', ! /tempogrant_access=|tempogrant_login=1#/.test( await page.content() ) );
	await shot( page, '09-activity' );
	await axe( page, 'activity log', [ '.tempogrant-wrap' ] );

	// Settings.
	await page.goto( PAGE + '&tab=settings', { waitUntil: 'networkidle0' } );
	check( 'settings render 6 cards + emergency', ( await page.$$( '.tempogrant-card' ) ).length >= 7 );
	check( 'never-expires warning hidden while disabled', await page.$eval( '[data-tempogrant-show-if="allow_never"]', ( e ) => e.hidden ) );
	await page.click( '#tempogrant-set-allow_never' );
	check( 'never-expires warning appears when enabled', await page.$eval( '[data-tempogrant-show-if="allow_never"]', ( e ) => ! e.hidden ) );
	await page.click( '#tempogrant-set-allow_never' );
	await shot( page, '10-settings' );
	await page.screenshot( { path: path.join( OUT, '10b-settings-full.png' ), fullPage: true } );
	await axe( page, 'settings', [ '.tempogrant-wrap' ] );
	await waitReload( page, () => page.click( '.tempogrant-settings #submit' ) );
	check( 'settings save shows notice', /saved/i.test( await page.$eval( '.wrap', ( e ) => [ ...e.querySelectorAll( '.notice' ) ].map( ( n ) => n.textContent ).join( ' ' ) ) ) );

	// Mobile.
	await page.setViewport( { width: 390, height: 844, isMobile: true, hasTouch: true } );
	await page.goto( PAGE, { waitUntil: 'networkidle0' } );
	const overflow = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
	check( 'no horizontal page overflow on mobile', overflow <= 1, 'overflow ' + overflow + 'px' );
	await shot( page, '11-mobile-list' );
	await page.click( '.tempogrant-create-button' );
	await page.waitForSelector( '#tempogrant-grant-dialog[open]' );
	const dlg = await page.$eval( '#tempogrant-grant-dialog', ( e ) => { const r = e.getBoundingClientRect(); return { w: r.width, left: r.left }; } );
	check( 'dialog fits mobile viewport', dlg.w <= 390 && dlg.left >= 0, JSON.stringify( dlg ) );
	await shot( page, '12-mobile-dialog' );
	await page.keyboard.press( 'Escape' );
	await page.setViewport( { width: 1440, height: 900 } );

	check( 'no JavaScript errors in admin', jsErrors.length === 0, jsErrors.join( ' | ' ) );

	// Temporary user experience in a clean context.
	const ctx = await browser.createBrowserContext();
	const guest = await ctx.newPage();
	await guest.setViewport( { width: 1280, height: 800 } );
	await page.goto( PAGE, { waitUntil: 'networkidle0' } );
	await page.evaluate( ( id ) => document.querySelector( `[data-tempogrant-action="regenerate"][data-id="${ id }"]` ).click(), janeId );
	await page.waitForSelector( '#tempogrant-confirm-dialog[open]' );
	await page.click( '#tempogrant-confirm-dialog [data-tempogrant-ok]' );
	await page.waitForSelector( '#tempogrant-result-dialog[open]' );
	const fresh = await page.$eval( '#tempogrant-result-link', ( e ) => e.value );
	check( 'regenerate returns a different link', fresh !== link );
	// The landing page reads the #fragment, strips it from the address bar and POSTs it.
	const followLink = async ( url ) => {
		await guest.goto( url, { waitUntil: 'domcontentloaded' } );
		await guest.waitForFunction( () => /Link not valid|Sign in with temporary access|Access /.test( document.body.innerText ), { timeout: 15000 } );
	};
	await followLink( link );
	check( 'old link rejected after regeneration', /Link not valid/.test( await guest.content() ) );
	const guestRequests = [];
	const pendingBodies = [];
	guest.on( 'request', ( r ) => {
		const entry = { url: r.url(), body: r.postData() || '' };
		guestRequests.push( entry );
		// Newer Puppeteer versions do not include form-navigation bodies in postData(); fetch them.
		if ( ! entry.body && r.hasPostData && r.hasPostData() ) {
			pendingBodies.push( r.fetchPostData().then( ( b ) => { entry.body = b || ''; } ).catch( () => {} ) );
		}
	} );
	await followLink( fresh );
	check( 'confirmation page shown', /Sign in with temporary access/.test( await guest.content() ) );
	const freshToken = fresh.split( '#' )[ 1 ];
	await Promise.all( pendingBodies );
	check( 'token never sent in a URL (only in the POST body)', guestRequests.every( ( r ) => ! r.url.split( '#' )[ 0 ].includes( freshToken ) ) /* The #fragment is never sent to the server. */ && guestRequests.some( ( r ) => r.body.includes( 'tempogrant_access=' + freshToken ) ) );
	check( 'token not left in the address bar', ! guest.url().includes( freshToken ) );
	guest.removeAllListeners( 'request' );
	await guest.goto( fresh.split( '#' )[ 0 ], { waitUntil: 'networkidle0' } );
	check( 'landing page without token explains the problem', /incomplete/.test( await guest.evaluate( () => document.body.innerText ) ) );
	await Promise.all( [
		guest.waitForResponse( ( r ) => 'POST' === r.request().method() && r.request().url().replace( /\/$/, '' ) === BASE ),
		guest.evaluate( ( h ) => { setTimeout( () => { window.location.hash = h; }, 0 ); }, freshToken ),
	] );
	await guest.waitForSelector( '.tempogrant-button', { timeout: 15000 } );
	check( 'pasting the full link into that tab still signs in (hashchange)', /Sign in with temporary access/.test( await guest.content() ) );
	await guest.screenshot( { path: path.join( OUT, '13-guest-confirm.png' ) } );
	await axe( guest, 'guest confirm page' );
	await guest.setViewport( { width: 390, height: 844, isMobile: true } );
	await guest.screenshot( { path: path.join( OUT, '13b-guest-confirm-mobile.png' ) } );
	await guest.setViewport( { width: 1280, height: 800 } );
	await Promise.all( [ guest.waitForNavigation( { waitUntil: 'networkidle0' } ), guest.click( '.tempogrant-button' ) ] );
	check( 'guest lands in wp-admin', guest.url().includes( '/wp-admin/' ) );
	check( 'guest sees toolbar countdown', !! ( await guest.$( '#wp-admin-bar-tempogrant-access' ) ) );
	check( 'guest has no Profile menu', ! ( await guest.$( '#menu-users a[href="profile.php"], #menu-profile' ) ) );
	await guest.screenshot( { path: path.join( OUT, '14-guest-dashboard.png' ) } );
	await guest.hover( '#wp-admin-bar-tempogrant-access' );
	await sleep( 300 );
	await guest.screenshot( { path: path.join( OUT, '14b-guest-toolbar-menu.png' ), clip: { x: 800, y: 0, width: 480, height: 140 } } );

	// Revoke while the guest is browsing → next navigation ends the session.
	await page.goto( PAGE, { waitUntil: 'networkidle0' } );
	await page.evaluate( ( id ) => document.querySelector( `[data-tempogrant-action="revoke"][data-id="${ id }"]` ).click(), janeId );
	await page.waitForSelector( '#tempogrant-confirm-dialog[open]' );
	await waitReload( page, () => page.click( '#tempogrant-confirm-dialog [data-tempogrant-ok]' ) );
	await guest.goto( BASE + '/wp-admin/edit.php', { waitUntil: 'networkidle0' } );
	check( 'revoked guest is signed out immediately', ! guest.url().includes( '/wp-admin/edit.php' ) && ! ( await guest.$( '#wp-admin-bar-tempogrant-access' ) ), guest.url() );

	// Delete (cleanup of the UI-created grant).
	await page.evaluate( ( id ) => document.querySelector( `[data-tempogrant-action="delete"][data-id="${ id }"]` ).click(), janeId );
	await page.waitForSelector( '#tempogrant-confirm-dialog[open]' );
	await waitReload( page, () => page.click( '#tempogrant-confirm-dialog [data-tempogrant-ok]' ) );
	check( 'delete removes row', ! ( await page.$( `#tempogrant-grant-${ janeId }` ) ) );

	await browser.close();
	console.log( `\nUI RESULT: ${ pass } passed, ${ fail } failed` );
	fs.writeFileSync( path.join( OUT, 'results.txt' ), results.join( '\n' ) + `\n\n${ pass } passed, ${ fail } failed\n` );
} )().catch( ( e ) => {
	console.error( 'FATAL', e );
	process.exit( 1 );
} );
