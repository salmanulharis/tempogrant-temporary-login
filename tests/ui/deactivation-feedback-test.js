/*
 * Browser test for the deactivation feedback dialog (headless Edge via puppeteer-core, axe-core).
 *
 * Needs a disposable single site with TempoGrant active, an "admin"/"admin" account, and a must-use plugin that
 * records outbound requests in wp-content/http-log.jsonl and answers the feedback endpoint locally (the endpoint
 * mode is read from the option tg_test_endpoint: ok | slow). WP-CLI runs through TEMPOGRANT_WP (a command
 * prefix, e.g. "docker exec tgtest-wp84-1 php /opt/bin/wp --allow-root --path=/var/www/html").
 *
 *   TEMPOGRANT_BASE_URL=http://localhost:8084 TEMPOGRANT_WP="..." TEMPOGRANT_SHELL="docker exec tgtest-wp84-1" node deactivation-feedback-test.js
 */
const puppeteer = require( 'puppeteer-core' );
const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );
const axeSource = fs.readFileSync( require.resolve( 'axe-core/axe.min.js' ), 'utf8' );

const BASE = process.env.TEMPOGRANT_BASE_URL || 'http://localhost:8084';
const WP = process.env.TEMPOGRANT_WP;
const SHELL = process.env.TEMPOGRANT_SHELL;
const BROWSER = process.env.TEMPOGRANT_BROWSER || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
const OUT = path.join( __dirname, 'shots' );
const ROW = 'tr[data-plugin="tempogrant-temporary-login/tempogrant-temporary-login.php"]';
fs.mkdirSync( OUT, { recursive: true } );

let pass = 0, fail = 0;
function check( name, ok, extra ) {
	ok ? pass++ : fail++;
	console.log( ( ok ? '  PASS  ' : '  FAIL  ' ) + name + ( extra ? ' — ' + extra : '' ) );
}
const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );
const WP_CMD = WP.split( ' ' );
const SHELL_CMD = SHELL.split( ' ' );
const run = ( cmd, args ) => { try { return execFileSync( cmd[ 0 ], cmd.slice( 1 ).concat( args ), { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] } ); } catch ( e ) { return String( e.stdout || '' ) + String( e.stderr || '' ); } };
const wp = ( ...args ) => run( WP_CMD, args );
const feedbackRequests = () => run( SHELL_CMD, [ 'cat', '/var/www/html/wp-content/http-log.jsonl' ] )
	.split( '\n' ).filter( ( l ) => l.includes( 'script.google.com' ) ).map( ( l ) => JSON.parse( l ) );
const active = () => wp( 'plugin', 'get', 'tempogrant-temporary-login', '--field=status' ).trim() === 'active';
function resetPlugin() {
	if ( ! active() ) {
		wp( 'plugin', 'activate', 'tempogrant-temporary-login' );
	}
	wp( 'transient', 'delete', 'tempogrant_feedback_1' );
}

async function openDialog( page ) {
	await page.goto( BASE + '/wp-admin/plugins.php', { waitUntil: 'load' } );
	await page.click( ROW + ' .deactivate a' );
	await page.waitForFunction( () => document.getElementById( 'tempogrant-feedback' ).open );
}
const isOpen = ( page ) => page.evaluate( () => document.getElementById( 'tempogrant-feedback' ).open );

( async () => {
	const browser = await puppeteer.launch( { executablePath: BROWSER, headless: true, args: [ '--no-first-run' ] } );
	const page = await browser.newPage();
	await page.setViewport( { width: 1280, height: 900 } );
	const errors = [];
	page.on( 'pageerror', ( e ) => errors.push( String( e ) ) );
	page.on( 'console', ( m ) => { if ( m.type() === 'error' && /deactivation-feedback/.test( m.location().url || '' ) ) { errors.push( m.text() ); } } );

	resetPlugin();
	wp( 'option', 'update', 'tg_test_endpoint', 'ok' );
	await page.goto( BASE + '/wp-login.php', { waitUntil: 'load' } );
	await page.type( '#user_login', 'admin' );
	await page.type( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );

	console.log( '== Opening and closing keeps TempoGrant active' );
	const before = feedbackRequests().length;
	await openDialog( page );
	check( 'Deactivate opens the dialog instead of deactivating', await isOpen( page ) && page.url().endsWith( '/wp-admin/plugins.php' ) );
	check( 'focus moves to the first reason', await page.evaluate( () => document.activeElement && document.activeElement.name === 'tempogrant_feedback_reason' ) );
	check( 'Send is disabled until a reason is chosen', await page.$eval( '.tempogrant-feedback__send', ( b ) => b.disabled ) );
	await page.screenshot( { path: path.join( OUT, 'feedback-dialog.png' ) } );

	await page.evaluate( axeSource );
	const violations = await page.evaluate( async () => ( await window.axe.run( { include: [ '#tempogrant-feedback' ] }, { runOnly: [ 'wcag2a', 'wcag2aa', 'wcag21aa' ] } ) ).violations.map( ( v ) => v.id + ' (' + v.nodes.length + ')' ) );
	check( 'axe WCAG 2.1 A/AA: no violations in the dialog', violations.length === 0, violations.join( ', ' ) );
	const policyLinks = await page.$$eval( '.tempogrant-feedback__privacy a', ( links ) => links.map( ( a ) => ( { href: a.href, target: a.target, rel: a.rel, text: a.textContent.trim() } ) ) );
	const newTab = ( l ) => l && l.target === '_blank' && /noopener/.test( l.rel ) && /noreferrer/.test( l.rel );
	check( 'privacy text links the developer\'s plugin privacy policy (new tab)', policyLinks.length === 2 && policyLinks[ 0 ].href === 'https://www.techbysh.com/policy/wordpress-plugins/' && newTab( policyLinks[ 0 ] ), JSON.stringify( policyLinks ) );
	check( 'and Google\'s privacy policy (new tab)', policyLinks[ 1 ] && policyLinks[ 1 ].href === 'https://policies.google.com/privacy' && newTab( policyLinks[ 1 ] ) );

	await page.keyboard.press( 'Escape' );
	await sleep( 200 );
	check( 'Escape closes it; still on the Plugins screen', ! await isOpen( page ) && page.url().endsWith( '/wp-admin/plugins.php' ) );
	check( 'focus returns to the Deactivate link', await page.evaluate( ( row ) => document.activeElement === document.querySelector( row + ' .deactivate a' ), ROW ) );

	await page.click( ROW + ' .deactivate a' );
	await page.click( '.tempogrant-feedback__close' );
	await sleep( 150 );
	check( 'the × button closes it', ! await isOpen( page ) );
	await page.click( ROW + ' .deactivate a' );
	await page.click( '.tempogrant-feedback__cancel' );
	await sleep( 150 );
	check( 'Cancel closes it', ! await isOpen( page ) );
	await page.click( ROW + ' .deactivate a' );
	await page.mouse.click( 5, 5 );
	await sleep( 150 );
	check( 'a click on the backdrop closes it', ! await isOpen( page ) );
	check( 'TempoGrant still active and nothing sent', active() && feedbackRequests().length === before );

	console.log( '== Choosing a reason' );
	await page.click( ROW + ' .deactivate a' );
	await page.click( 'input[value="not_working"]' );
	check( 'the matching text field appears, others stay hidden', await page.evaluate( () =>
		! document.querySelector( '[data-tempogrant-feedback-detail="not_working"]' ).hidden &&
		document.querySelector( '[data-tempogrant-feedback-detail="other"]' ).hidden ) );
	check( 'Send is enabled', ! await page.$eval( '.tempogrant-feedback__send', ( b ) => b.disabled ) );
	await page.type( '#tempogrant-feedback-detail-not_working', 'Browser test answer' );
	await page.screenshot( { path: path.join( OUT, 'feedback-dialog-reason.png' ) } );

	console.log( '== Send & deactivate does not wait for a slow endpoint' );
	wp( 'option', 'update', 'tg_test_endpoint', 'slow' ); // The endpoint takes 4 s to answer.
	const t0 = Date.now();
	await Promise.all( [ page.waitForNavigation( { waitUntil: 'load' } ), page.click( '.tempogrant-feedback__send' ) ] );
	const elapsed = Date.now() - t0;
	check( 'deactivated without waiting for the endpoint', page.url().includes( '/wp-admin/plugins.php' ) && ! active() && elapsed < 3500, elapsed + ' ms, ' + page.url() );
	check( 'TempoGrant is inactive', ! active() );
	await sleep( 5000 );
	const sent = feedbackRequests().slice( before );
	check( 'the answer still arrived (one request)', sent.length === 1 && sent[ 0 ].body.reason === 'not_working' && sent[ 0 ].body.details === 'Browser test answer', JSON.stringify( sent.map( ( s ) => s.body.reason ) ) );
	check( 'no contact data without the checkbox', sent[ 0 ] && sent[ 0 ].body.site_url === '' && sent[ 0 ].body.admin_email === '' );
	wp( 'option', 'update', 'tg_test_endpoint', 'ok' );

	console.log( '== Skip & deactivate sends nothing' );
	resetPlugin();
	const before2 = feedbackRequests().length;
	await openDialog( page );
	await page.click( 'input[value="other"]' );
	await page.type( '#tempogrant-feedback-detail-other', 'should not be sent' );
	await page.click( '.tempogrant-feedback__consent input' );
	await Promise.all( [ page.waitForNavigation( { waitUntil: 'load' } ), page.click( '[data-tempogrant-feedback-skip]' ) ] );
	await sleep( 1500 );
	check( 'deactivated (back on the Plugins screen, TempoGrant inactive)', page.url().includes( '/wp-admin/plugins.php' ) && ! active() );
	check( 'nothing sent, even with a reason, text and consent filled in', feedbackRequests().length === before2 );

	console.log( '== Consent' );
	resetPlugin();
	await openDialog( page );
	await page.click( 'input[value="temporary"]' );
	await page.click( '.tempogrant-feedback__consent input' );
	await Promise.all( [ page.waitForNavigation( { waitUntil: 'load' } ), page.click( '.tempogrant-feedback__send' ) ] );
	await sleep( 1500 );
	const last = feedbackRequests().pop();
	check( 'with the checkbox: site address and the admin\'s own e-mail', last.body.reason === 'temporary' && last.body.site_url === BASE + '/' && last.body.admin_email === 'admin@example.com' );

	console.log( '== Keyboard only' );
	resetPlugin();
	await page.goto( BASE + '/wp-admin/plugins.php', { waitUntil: 'load' } );
	await page.focus( ROW + ' .deactivate a' );
	await page.keyboard.press( 'Enter' );
	await page.waitForFunction( () => document.getElementById( 'tempogrant-feedback' ).open );
	await page.keyboard.press( 'ArrowDown' ); // Second reason.
	const chosen = await page.evaluate( () => ( document.querySelector( 'input[name="tempogrant_feedback_reason"]:checked' ) || {} ).value );
	check( 'arrow keys choose a reason', chosen === 'no_longer_needed', chosen );
	let reachedSend = false;
	for ( let i = 0; i < 12 && ! reachedSend; i++ ) {
		await page.keyboard.press( 'Tab' );
		reachedSend = await page.evaluate( () => document.activeElement.classList.contains( 'tempogrant-feedback__send' ) );
	}
	check( 'Tab reaches Send & deactivate', reachedSend );
	const inside = await page.evaluate( () => document.getElementById( 'tempogrant-feedback' ).contains( document.activeElement ) );
	check( 'focus stays inside the dialog', inside );
	await page.keyboard.press( 'Escape' );

	console.log( '== Phone width (390 px)' );
	await page.setViewport( { width: 390, height: 844, isMobile: true, hasTouch: true } );
	await openDialog( page );
	const box = await page.$eval( '#tempogrant-feedback', ( d ) => { const r = d.getBoundingClientRect(); return { l: r.left, r: r.right, w: document.documentElement.clientWidth, sw: d.scrollWidth, cw: d.clientWidth }; } );
	check( 'dialog fits the screen, no horizontal scrolling', box.l >= 0 && box.r <= box.w && box.sw <= box.cw, JSON.stringify( box ) );
	await page.screenshot( { path: path.join( OUT, 'feedback-dialog-390.png' ) } );
	await page.keyboard.press( 'Escape' );

	check( 'no JavaScript errors from the dialog', errors.length === 0, errors.join( ' | ' ) );
	await browser.close();
	resetPlugin();
	console.log( '\nDeactivation feedback browser test: ' + pass + ' passed, ' + fail + ' failed' );
	process.exit( fail ? 1 : 0 );
} )().catch( ( e ) => { console.error( e ); process.exit( 1 ); } );
