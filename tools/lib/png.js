'use strict';
/**
 * Optional lossless PNG optimisation with oxipng (https://github.com/shssoichiro/oxipng).
 * If oxipng is not installed the files are left as rendered (still valid, just larger).
 */
const { spawnSync } = require( 'child_process' );

function optimize( files ) {
	const probe = spawnSync( 'oxipng', [ '--version' ], { encoding: 'utf8' } );
	if ( probe.error || probe.status !== 0 ) {
		console.warn( 'oxipng not found: PNGs were not optimised. Install oxipng for smaller, pixel-identical files.' );
		return false;
	}
	const r = spawnSync( 'oxipng', [ '-o', '4', '--strip', 'safe', '--alpha', ...files ], { stdio: 'inherit' } );
	return r.status === 0;
}

module.exports = { optimize };
