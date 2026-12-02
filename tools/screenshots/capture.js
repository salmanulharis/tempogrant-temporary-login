'use strict';
/**
 * Captures the WordPress.org screenshots from the demo site created by setup.sh.
 *
 *   node tools/screenshots/capture.js            # writes to tools/out/screenshots/ for review
 *   node tools/screenshots/capture.js --install  # writes into .wordpress-org/ (optimised with oxipng if available)
 *
 * The browser sees the demo site as https://example.com: an in-process HTTPS proxy forwards those
 * requests to the local web server (LOCAL_ORIGIN + DEMO_PATH), so no hosts file or server
 * configuration changes are needed. Screenshots 2-6 run the real flows: create a link, open it as a
 * guest, confirm, and sign in. Run setup.sh again (after teardown.sh) for a fresh set: each run
 * creates one more access link.
 *
 * Output: screenshot-1.png ... screenshot-8.png, 2560x1920 (1280x960 viewport at 2x).
 */
const fs = require( 'fs' );
const path = require( 'path' );
const https = require( 'https' );
const http = require( 'http' );
const puppeteer = require( 'puppeteer-core' );
const { findBrowser } = require( '../lib/browser' );
const { optimize } = require( '../lib/png' );

const HERE = __dirname;
const ROOT = path.resolve( HERE, '../..' );
const STATE = path.join( HERE, '.state' );
const INSTALL = process.argv.includes( '--install' );
const OUT = INSTALL ? path.join( ROOT, '.wordpress-org' ) : path.join( ROOT, 'tools/out/screenshots' );

function readEnv( file ) {
	if ( ! fs.existsSync( file ) ) {
		throw new Error( `Missing ${ path.relative( ROOT, file ) }. Run tools/screenshots/setup.sh first.` );
	}
	const env = {};
	for ( const line of fs.readFileSync( file, 'utf8' ).split( /\r?\n/ ) ) {
		const m = line.match( /^\s*([A-Z_][A-Z0-9_]*)=(.*)$/ );
		if ( m ) {
			env[ m[ 1 ] ] = m[ 2 ].trim().replace( /^(['"])(.*)\1$/, '$2' );
		}
	}
	return env;
}

const cfg = { ...readEnv( path.join( HERE, '.env' ) ), ...readEnv( path.join( STATE, 'credentials.env' ) ), ...process.env };
const ORIGIN = new URL( cfg.LOCAL_ORIGIN || 'http://127.0.0.1' );
const PREFIX = ( cfg.DEMO_PATH || '' ).replace( /\/$/, '' );
const PORT = parseInt( cfg.PROXY_PORT || '8443', 10 );
const BASE = 'https://example.com';
const VIEW = { width: 1280, height: 960, deviceScaleFactor: 2 };
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0';
const ADMIN_IP = '198.51.100.24'; // RFC 5737 documentation ranges.
const GUEST_IP = '203.0.113.61';
const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

// https://example.com/... -> LOCAL_ORIGIN + DEMO_PATH + ...
function startProxy() {
	const lib = 'https:' === ORIGIN.protocol ? https : http;
	const server = https.createServer( { key: fs.readFileSync( path.join( STATE, 'key.pem' ) ), cert: fs.readFileSync( path.join( STATE, 'cert.pem' ) ) }, ( req, res ) => {
		const headers = { ...req.headers, host: 'example.com', 'x-tempogrant-shots': '1' };
		const up = lib.request( { host: ORIGIN.hostname, port: ORIGIN.port || ( 'https:' === ORIGIN.protocol ? 443 : 80 ), method: req.method, path: PREFIX + req.url, headers, rejectUnauthorized: false }, ( r ) => {
			res.writeHead( r.statusCode, r.headers );
			r.pipe( res );
		} );
		up.on( 'error', ( e ) => {
			res.writeHead( 502 );
			res.end( String( e ) );
		} );
		req.pipe( up );
	} );
	return new Promise( ( resolve ) => server.listen( PORT, '127.0.0.1', () => resolve( server ) ) );
}

( async () => {
	if ( ! cfg.TEMPOGRANT_ADMIN_PASS ) {
		throw new Error( 'No demo credentials found. Run tools/screenshots/setup.sh first.' );
	}
	fs.mkdirSync( OUT, { recursive: true } );
	const proxy = await startProxy();
	const browser = await puppeteer.launch( {
		executablePath: findBrowser(),
		headless: true,
		args: [ `--host-resolver-rules=MAP example.com 127.0.0.1:${ PORT }`, '--ignore-certificate-errors', '--font-render-hinting=none', '--hide-scrollbars', '--lang=en-US' ],
	} );
	const written = [];
	const prep = async ( pg, ip ) => {
		await pg.setViewport( VIEW );
		await pg.setUserAgent( UA );
		await pg.emulateMediaFeatures( [ { name: 'prefers-color-scheme', value: 'light' }, { name: 'prefers-reduced-motion', value: 'reduce' } ] );
		await pg.setExtraHTTPHeaders( { 'X-Demo-Ip': ip, 'Accept-Language': 'en-US,en;q=0.9' } );
	};
	const save = async ( pg, n, label, opts = {} ) => {
		const file = path.join( OUT, `screenshot-${ n }.png` );
		await pg.screenshot( { path: file, ...opts } );
		written.push( file );
		console.log( `screenshot-${ n }.png  ${ label }` );
	};
	const parkMouse = async ( pg ) => {
		await pg.mouse.move( 120, 940 );
		await sleep( 400 );
	};

	try {
		// Admin session.
		const admin = await browser.createBrowserContext();
		const a = await admin.newPage();
		await prep( a, ADMIN_IP );
		await a.goto( `${ BASE }/wp-login.php`, { waitUntil: 'networkidle0' } );
		await a.type( '#user_login', cfg.TEMPOGRANT_ADMIN_USER || 'alex' );
		await a.type( '#user_pass', cfg.TEMPOGRANT_ADMIN_PASS );
		await Promise.all( [ a.waitForNavigation( { waitUntil: 'networkidle0' } ), a.click( '#wp-submit' ) ] );
		const page = `${ BASE }/wp-admin/users.php?page=tempogrant-temporary-login`;

		// 1. Access list, with the row actions of one row visible.
		await a.goto( page, { waitUntil: 'networkidle0' } );
		await parkMouse( a );
		const row = await a.evaluateHandle( () => [ ...document.querySelectorAll( '#the-list tr' ) ].find( ( tr ) => tr.textContent.includes( 'Maya Chen' ) ) );
		await row.hover();
		await sleep( 300 );
		await save( a, 1, 'Access list' );

		// 2. Create dialog: essentials.
		await a.click( '.tempogrant-create-button' );
		await a.waitForSelector( '#tempogrant-grant-dialog[open]' );
		await sleep( 400 );
		await a.type( '#tempogrant-f-label', 'Priya Shah – Payments support' );
		await a.type( '#tempogrant-f-contact_email', 'priya@example.com' );
		await a.select( '#tempogrant-f-role', 'editor' );
		await a.select( '#tempogrant-f-expiry', '3d' );
		await a.evaluate( () => {
			document.querySelector( '#tempogrant-f-expiry' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
			document.activeElement.blur();
		} );
		await parkMouse( a );
		await save( a, 2, 'Create dialog' );

		// 3. Advanced options.
		await a.click( '.tempogrant-advanced summary' );
		await sleep( 300 );
		await a.type( '#tempogrant-f-max_uses', '5' );
		await a.type( '#tempogrant-f-allowed_ips', '203.0.113.0/24' );
		await a.type( '#tempogrant-f-notes', 'Ticket #519 – payment gateway error' );
		await a.evaluate( () => {
			const cb = document.querySelector( 'input[name="require_confirm"]' );
			if ( cb && ! cb.checked ) {
				cb.click();
			}
			document.activeElement.blur();
			const d = document.querySelector( '.tempogrant-advanced' );
			const body = d.closest( '.tempogrant-dialog__body' );
			body.scrollTop = d.getBoundingClientRect().top - body.getBoundingClientRect().top + body.scrollTop - 20;
		} );
		await parkMouse( a );
		await save( a, 3, 'Advanced options' );

		// 4. Result dialog (real creation; the link only works on this throwaway site).
		await a.click( '#tempogrant-grant-form button[type="submit"]' );
		await a.waitForSelector( '#tempogrant-result-dialog[open]', { timeout: 15000 } );
		await sleep( 500 );
		const link = await a.$eval( '#tempogrant-result-link', ( el ) => el.value );
		await a.evaluate( () => {
			const i = document.querySelector( '#tempogrant-result-link' );
			i.setSelectionRange( 0, 0 );
			i.scrollLeft = 0;
			i.blur();
			window.getSelection().removeAllRanges();
		} );
		await parkMouse( a );
		await save( a, 4, 'Link ready' );

		// 5. Guest confirmation page: the card region rendered at 4x (same 2560x1920 output).
		const guest = await browser.createBrowserContext();
		const g = await guest.newPage();
		await prep( g, GUEST_IP );
		await g.setViewport( { ...VIEW, deviceScaleFactor: 4 } );
		await g.goto( link, { waitUntil: 'networkidle0' } );
		await sleep( 800 );
		const card = await g.evaluate( () => {
			const r = document.querySelector( '#tempogrant-title' ).closest( 'main' ).getBoundingClientRect();
			return { cx: r.x + r.width / 2, cy: r.y + r.height / 2 };
		} );
		await g.mouse.move( 5, 5 );
		await save( g, 5, 'Confirmation page', { clip: { x: card.cx - 320, y: card.cy - 240, width: 640, height: 480 } } );

		// 6. The temporary user's dashboard with the toolbar countdown open.
		await g.setViewport( VIEW );
		await Promise.all( [ g.waitForNavigation( { waitUntil: 'networkidle0' } ), g.click( 'button.tempogrant-button' ) ] );
		if ( ! g.url().includes( '/wp-admin/' ) ) {
			await g.goto( `${ BASE }/wp-admin/`, { waitUntil: 'networkidle0' } );
		}
		const node = await g.$eval( '#wp-admin-bar-tempogrant-access', ( el ) => {
			const r = el.getBoundingClientRect();
			return { x: r.x, y: r.y };
		} );
		await g.mouse.move( node.x + 20, node.y + 10 );
		await sleep( 500 );
		await save( g, 6, 'Temporary user dashboard' );

		// 7. Activity log.
		await a.goto( `${ page }&tab=activity`, { waitUntil: 'networkidle0' } );
		await parkMouse( a );
		await save( a, 7, 'Activity log' );

		// 8. Settings.
		await a.goto( `${ page }&tab=settings`, { waitUntil: 'networkidle0' } );
		await parkMouse( a );
		await save( a, 8, 'Settings' );
	} finally {
		await browser.close();
		proxy.close();
	}

	if ( INSTALL ) {
		optimize( written );
	}
	console.log( `Wrote ${ written.length } screenshots to ${ path.relative( ROOT, OUT ) }/` );
} )().catch( ( e ) => {
	console.error( e.message || e );
	process.exit( 1 );
} );
