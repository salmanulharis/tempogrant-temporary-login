'use strict';
/**
 * Exports the WordPress.org icon and banner PNGs from the editable sources in design/.
 *
 *   node tools/assets/export.js            # writes to tools/out/assets/ for review
 *   node tools/assets/export.js --install  # writes into .wordpress-org/
 *
 * Each SVG is rendered at its exact target size (vector, no upscaling) in a headless browser.
 * icon.svg is the icon source without comments and ids. PNGs are optimised with oxipng if available.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const puppeteer = require( 'puppeteer-core' );
const { findBrowser } = require( '../lib/browser' );
const { optimize } = require( '../lib/png' );

const ROOT = path.resolve( __dirname, '../..' );
const OUT = process.argv.includes( '--install' ) ? path.join( ROOT, '.wordpress-org' ) : path.join( ROOT, 'tools/out/assets' );

const ICON_SRC = path.join( ROOT, 'design/icon/icon-source.svg' );
const BANNER_SRC = path.join( ROOT, 'design/banner/banner.svg' );

// The published icon.svg: same artwork, without the XML prolog, comments and layer ids.
function minifyIcon( svg ) {
	return svg
		.replace( /<\?xml[^>]*>\s*/, '' )
		.replace( /<!--[\s\S]*?-->\s*/g, '' )
		.replace( /\s+id="[^"]*"/g, '' )
		.replace( />\s+</g, '><' )
		.replace( /\s{2,}/g, ' ' )
		.trim() + '\n';
}

const JOBS = [
	{ src: 'icon', file: 'icon-256x256.png', w: 256, h: 256 },
	{ src: 'icon', file: 'icon-128x128.png', w: 128, h: 128 },
	{ src: 'banner', file: 'banner-1544x500.png', w: 1544, h: 500 },
	{ src: 'banner', file: 'banner-772x250.png', w: 772, h: 250 },
];

( async () => {
	fs.mkdirSync( OUT, { recursive: true } );
	const icon = minifyIcon( fs.readFileSync( ICON_SRC, 'utf8' ) );
	fs.writeFileSync( path.join( OUT, 'icon.svg' ), icon );
	const sources = { icon, banner: fs.readFileSync( BANNER_SRC, 'utf8' ) };

	const browser = await puppeteer.launch( { executablePath: findBrowser(), headless: true } );
	const page = await browser.newPage();
	const written = [];
	for ( const job of JOBS ) {
		const uri = 'data:image/svg+xml;base64,' + Buffer.from( sources[ job.src ] ).toString( 'base64' );
		await page.setViewport( { width: job.w, height: job.h, deviceScaleFactor: 1 } );
		await page.setContent( `<body style="margin:0"><img id="i" src="${ uri }" width="${ job.w }" height="${ job.h }" style="display:block"></body>`, { waitUntil: 'load' } );
		if ( ! ( await page.$eval( '#i', ( img ) => img.naturalWidth ) ) ) {
			throw new Error( `Could not render ${ job.src } SVG.` );
		}
		const file = path.join( OUT, job.file );
		await page.screenshot( { path: file, clip: { x: 0, y: 0, width: job.w, height: job.h } } );
		written.push( file );
	}
	await browser.close();
	optimize( written );
	console.log( `Wrote icon.svg and ${ written.length } PNGs to ${ path.relative( ROOT, OUT ) || '.' }/` );
} )().catch( ( e ) => {
	console.error( e.message || e );
	process.exit( 1 );
} );
