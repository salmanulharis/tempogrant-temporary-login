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
 * @package SecureTempLogin
 */

namespace SecureTempLogin;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uninstall cleanup of the plugin's own tables.

define( 'SECTL_DIR', __DIR__ . '/' );
define( 'SECTL_BASENAME', basename( __DIR__ ) . '/secure-temporary-login.php' );
require_once __DIR__ . '/includes/autoload.php';

// Nothing enforces expiry once the plugin is gone: disable every temporary account.
global $wpdb;
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Grant_Repository::table() ) ) === Grant_Repository::table() ) {
	$sectl_repo     = new Grant_Repository();
	$sectl_accounts = new Account_Manager();
	foreach ( $sectl_repo->ids() as $sectl_id ) {
		$sectl_grant = $sectl_repo->get( $sectl_id, true );
		if ( $sectl_grant ) {
			$sectl_accounts->disable( $sectl_grant );
		}
	}
}

/**
 * Removes the plugin's data for the current site when the site opted in.
 *
 * @return void
 */
function sectl_uninstall_site() {
	global $wpdb;
	wp_clear_scheduled_hook( 'sectl_maintenance' );

	$settings = get_option( 'sectl_settings', array() );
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

	delete_option( 'sectl_settings' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $sectl_site_id ) {
		switch_to_blog( $sectl_site_id );
		sectl_uninstall_site();
		restore_current_blog();
	}
} else {
	sectl_uninstall_site();
}

// Drop the tables once no grants remain anywhere.
$sectl_grants = Grant_Repository::table();
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sectl_grants ) ) === $sectl_grants && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $sectl_grants ) ) ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i', $sectl_grants, Logger::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
	delete_site_option( 'sectl_db_version' );
}
