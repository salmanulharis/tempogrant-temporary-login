'use strict';
/**
 * Locates a Chromium-based browser for puppeteer-core.
 * Set TEMPOGRANT_BROWSER to override; otherwise the usual install locations are tried.
 */
const fs = require( 'fs' );

const CANDIDATES = {
	win32: [
		'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
		'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
		'C:/Program Files/Google/Chrome/Application/chrome.exe',
		'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
	],
	darwin: [
		'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
		'/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
		'/Applications/Chromium.app/Contents/MacOS/Chromium',
	],
	linux: [ '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/microsoft-edge' ],
};

function findBrowser() {
	if ( process.env.TEMPOGRANT_BROWSER ) {
		if ( ! fs.existsSync( process.env.TEMPOGRANT_BROWSER ) ) {
			throw new Error( `TEMPOGRANT_BROWSER does not exist: ${ process.env.TEMPOGRANT_BROWSER }` );
		}
		return process.env.TEMPOGRANT_BROWSER;
	}
	const found = ( CANDIDATES[ process.platform ] || [] ).find( ( p ) => fs.existsSync( p ) );
	if ( ! found ) {
		throw new Error( 'No Chrome, Edge or Chromium found. Set TEMPOGRANT_BROWSER to the browser executable.' );
	}
	return found;
}

module.exports = { findBrowser };
