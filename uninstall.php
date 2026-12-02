<?php
/**
 * Uninstall.
 *
 * Every temporary account on every site is disabled first (no role, sessions
 * or password), because on multisite the plugin can be deleted while still
 * active on individual sites, in which case deactivation never ran there.
 * Data is then removed only on sites where "remove all data on uninstall" was
 * enabled; content created by temporary users is reassigned, never deleted.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uninstall cleanup of the plugin's own tables.

define( 'TEMPOGRANT_DIR', __DIR__ . '/' );
define( 'TEMPOGRANT_BASENAME', basename( __DIR__ ) . '/tempogrant-temporary-login.php' );
require_once __DIR__ . '/includes/autoload.php';

// Nothing enforces expiry once the plugin is gone: disable every temporary account.
global $wpdb;
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Grant_Repository::table() ) ) === Grant_Repository::table() ) {
	$tempogrant_repo     = new Grant_Repository();
	$tempogrant_accounts = new Account_Manager();
	foreach ( $tempogrant_repo->ids() as $tempogrant_id ) {
		$tempogrant_grant = $tempogrant_repo->get( $tempogrant_id, true );
		if ( $tempogrant_grant ) {
			$tempogrant_accounts->disable( $tempogrant_grant );
		}
	}
}

/**
 * Removes the plugin's data for the current site when the site opted in.
 *
 * @return void
 */
function tempogrant_uninstall_site() {
	global $wpdb;
	wp_clear_scheduled_hook( 'tempogrant_maintenance' );

	$settings = get_option( 'tempogrant_settings', array() );
	if ( empty( $settings['delete_on_uninstall'] ) ) {
		return;
	}

	$table = Grant_Repository::table();
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
		$repo     = new Grant_Repository();
		$accounts = new Account_Manager();
		$reassign = isset( $settings['reassign_to'] ) ? (int) $settings['reassign_to'] : 0;
		foreach ( $repo->ids( get_current_blog_id() ) as $id ) {
			$grant = $repo->get( $id, true );
			if ( $grant ) {
				$accounts->delete_user( $grant, $reassign );
				$repo->delete( $id );
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE blog_id = %d', Logger::table(), get_current_blog_id() ) );
	}

	delete_option( 'tempogrant_settings' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $tempogrant_site_id ) {
		switch_to_blog( $tempogrant_site_id );
		tempogrant_uninstall_site();
		restore_current_blog();
	}
} else {
	tempogrant_uninstall_site();
}

// Drop the tables once no grants remain anywhere.
$tempogrant_grants = Grant_Repository::table();
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tempogrant_grants ) ) === $tempogrant_grants && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tempogrant_grants ) ) ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i', $tempogrant_grants, Logger::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
	delete_site_option( 'tempogrant_db_version' );
}

// Short-lived caches (rate limits, notices) on every site.
$tempogrant_option_tables = array( $wpdb->options );
if ( is_multisite() ) {
	$tempogrant_option_tables = array();
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $tempogrant_site_id ) {
		$tempogrant_option_tables[] = $wpdb->get_blog_prefix( $tempogrant_site_id ) . 'options';
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $wpdb->sitemeta, $wpdb->esc_like( '_site_transient_tempogrant_' ) . '%', $wpdb->esc_like( '_site_transient_timeout_tempogrant_' ) . '%' ) );
}
foreach ( $tempogrant_option_tables as $tempogrant_table ) {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $tempogrant_table, $wpdb->esc_like( '_transient_tempogrant_' ) . '%', $wpdb->esc_like( '_transient_timeout_tempogrant_' ) . '%' ) );
}

// The record of an upgrade from Secure Temporary Login goes with the data. Data still stored
// under the old plugin's names (upgrade pending or rolled back) is never touched here.
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tempogrant_grants ) ) !== $tempogrant_grants ) {
	delete_site_option( 'tempogrant_migration' );
}
