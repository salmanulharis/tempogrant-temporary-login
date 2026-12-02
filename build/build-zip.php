<?php
/**
 * Builds the distributable ZIP: build/tempogrant-temporary-login-<version>.zip
 *
 * Usage (from the repository root): php build/build-zip.php
 *
 * The repository root is the plugin. Only the release allowlist below is packed,
 * inside a "tempogrant-temporary-login/" folder (the WordPress.org slug), so
 * development files (tests, build tools, reference plugin, docs, dotfiles)
 * can never leak into a release.
 */

$root    = dirname( __DIR__ );
$slug    = 'tempogrant-temporary-login';
$include = array( 'tempogrant-temporary-login.php', 'uninstall.php', 'readme.txt', 'assets', 'includes', 'languages', 'templates' );
$allowed = array( 'php', 'js', 'css', 'txt', 'pot', 'po', 'mo', 'json', 'png', 'svg' );

$header = file_get_contents( $root . '/tempogrant-temporary-login.php' );
if ( ! preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $header, $m ) ) {
	fwrite( STDERR, "Version header not found.\n" );
	exit( 1 );
}
$version = $m[1];

// Release sanity checks: every version reference must agree.
$readme = file_get_contents( $root . '/readme.txt' );
$errors = array();
if ( ! preg_match( '/^Stable tag:\s*' . preg_quote( $version, '/' ) . '\s*$/m', $readme ) ) {
	$errors[] = 'readme.txt "Stable tag" does not match ' . $version;
}
if ( false === strpos( $readme, '= ' . $version . ' =' ) ) {
	$errors[] = 'readme.txt has no changelog entry for ' . $version;
}
if ( ! preg_match( "/define\( 'TEMPOGRANT_VERSION', '" . preg_quote( $version, '/' ) . "' \)/", $header ) ) {
	$errors[] = 'TEMPOGRANT_VERSION does not match ' . $version;
}
if ( $errors ) {
	fwrite( STDERR, "Release check failed:\n - " . implode( "\n - ", $errors ) . "\n" );
	exit( 1 );
}

$zipfile = __DIR__ . "/{$slug}-{$version}.zip";
if ( file_exists( $zipfile ) ) {
	unlink( $zipfile );
}
$zip = new ZipArchive();
if ( true !== $zip->open( $zipfile, ZipArchive::CREATE ) ) {
	fwrite( STDERR, "Cannot create {$zipfile}\n" );
	exit( 1 );
}

$count = 0;
foreach ( $include as $entry ) {
	$path = $root . '/' . $entry;
	if ( is_file( $path ) ) {
		$files = array( new SplFileInfo( $path ) );
	} elseif ( is_dir( $path ) ) {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) );
	} else {
		fwrite( STDERR, "Missing release path: {$entry}\n" );
		exit( 1 );
	}
	foreach ( $files as $file ) {
		$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
		if ( '.' === basename( $relative )[0] || ! in_array( strtolower( $file->getExtension() ), $allowed, true ) ) {
			fwrite( STDERR, "skip: {$relative}\n" );
			continue;
		}
		$zip->addFile( $file->getPathname(), $slug . '/' . $relative );
		++$count;
	}
}
$zip->close();

echo "Built {$zipfile} ({$count} files, " . round( filesize( $zipfile ) / 1024, 1 ) . " KB)\n";
