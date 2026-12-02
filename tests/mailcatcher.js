/* Minimal local SMTP sink for testing. Listens on 127.0.0.1:2525 and writes each message to ./mail/NNN.eml. */
const net = require( 'net' );
const fs = require( 'fs' );
const path = require( 'path' );
const dir = path.join( __dirname, 'mail' );
fs.mkdirSync( dir, { recursive: true } );
let n = fs.readdirSync( dir ).length;

net.createServer( ( sock ) => {
	let buf = '';
	let inData = false;
	let env = { from: '', to: [] };
	const send = ( s ) => sock.write( s + '\r\n' );
	send( '220 localhost mailcatcher ready' );
	sock.on( 'data', ( chunk ) => {
		buf += chunk.toString( 'binary' );
		while ( true ) {
			if ( inData ) {
				const end = buf.indexOf( '\r\n.\r\n' );
				if ( end === -1 ) return;
				const body = buf.slice( 0, end );
				buf = buf.slice( end + 5 );
				inData = false;
				n++;
				const file = path.join( dir, String( n ).padStart( 3, '0' ) + '.eml' );
				fs.writeFileSync( file, `X-Envelope-From: ${ env.from }\r\nX-Envelope-To: ${ env.to.join( ', ' ) }\r\n` + body, 'binary' );
				console.log( 'saved', file, 'to', env.to.join( ', ' ) );
				env = { from: '', to: [] };
				send( '250 OK queued' );
				continue;
			}
			const i = buf.indexOf( '\r\n' );
			if ( i === -1 ) return;
			const line = buf.slice( 0, i );
			buf = buf.slice( i + 2 );
			const cmd = line.slice( 0, 4 ).toUpperCase();
			if ( cmd === 'EHLO' ) { send( '250-localhost' ); send( '250 8BITMIME' ); }
			else if ( cmd === 'HELO' ) send( '250 localhost' );
			else if ( cmd === 'MAIL' ) { env.from = line.slice( 10 ).trim(); send( '250 OK' ); }
			else if ( cmd === 'RCPT' ) { env.to.push( line.slice( 8 ).trim() ); send( '250 OK' ); }
			else if ( cmd === 'DATA' ) { inData = true; send( '354 End data with <CR><LF>.<CR><LF>' ); }
			else if ( cmd === 'QUIT' ) { send( '221 Bye' ); sock.end(); return; }
			else send( '250 OK' );
		}
	} );
	sock.on( 'error', () => {} );
} ).listen( 2525, '127.0.0.1', () => console.log( 'mailcatcher listening on 127.0.0.1:2525' ) );
