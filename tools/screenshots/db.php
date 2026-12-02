<?php
/**
 * Creates or drops the demo database. Uses DB_* environment variables (from .env).
 *
 *   php db.php create   # fails if the database already exists (never reuses a database)
 *   php db.php drop     # only called by teardown.sh after it verified the demo marker
 *
 * @package TempoGrant\TemporaryLogin
 */

// phpcs:disable -- Standalone CLI helper, not WordPress code.
mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );

$action = isset( $argv[1] ) ? $argv[1] : '';
$name   = (string) getenv( 'DB_NAME' );
if ( ! in_array( $action, array( 'create', 'drop' ), true ) || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $name ) ) {
	fwrite( STDERR, "Usage: DB_NAME=... php db.php create|drop (DB_NAME: letters, digits, underscore)\n" );
	exit( 1 );
}

$host = getenv( 'DB_HOST' ) ? getenv( 'DB_HOST' ) : 'localhost';
$port = null;
if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
	$host = $m[1];
	$port = (int) $m[2];
}
$db     = new mysqli( $host, (string) getenv( 'DB_USER' ), (string) getenv( 'DB_PASS' ), '', $port );
$exists = (bool) $db->query( "SHOW DATABASES LIKE '" . $db->real_escape_string( $name ) . "'" )->num_rows;

if ( 'create' === $action ) {
	if ( $exists ) {
		fwrite( STDERR, "Refusing: database '$name' already exists. Choose a new DB_NAME.\n" );
		exit( 1 );
	}
	$db->query( "CREATE DATABASE `$name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
	echo "Created database $name\n";
} elseif ( $exists ) {
	$db->query( "DROP DATABASE `$name`" );
	echo "Dropped database $name\n";
}
