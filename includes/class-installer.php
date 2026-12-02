<?php
/**
 * Installation, upgrades, activation and deactivation.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Installer.
 */
final class Installer {

	const DB_OPTION = 'tempogrant_db_version';

	/**
	 * Activation hook.
	 *
	 * Creates tables and re-applies roles only to grants that are still valid.
	 * Expired grants are finalized; revoked grants stay disabled.
	 *
	 * @param bool $network_wide Network activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		// Activating again is how an administrator repeats an upgrade that was rolled back.
		delete_site_option( Migration::ROLLED_BACK_OPTION );
		if ( 'ready' !== Migration::refresh( ( is_multisite() && $network_wide ) ? 'network' : 'site' ) ) {
			return; // An admin notice explains what the upgrade from Secure Temporary Login is waiting for.
		}
		self::install();
		$plugin = Plugin::instance();

		$blog_id = ( is_multisite() && $network_wide ) ? null : get_current_blog_id();
		foreach ( $plugin->repo->ids( $blog_id ) as $id ) {
			$grant = $plugin->repo->get( $id, true );
			if ( ! $grant || ( $grant->network && ! $network_wide && is_multisite() ) ) {
				continue;
			}
			if ( Grant::STATUS_ACTIVE === $grant->status && $grant->is_time_expired() ) {
				$plugin->service->expire( $grant );
				continue;
			}
			$plugin->accounts->apply( $grant );
		}

		Cron::schedule();
	}

	/**
	 * Deactivation hook.
	 *
	 * While the plugin is inactive nothing enforces expiry, so every temporary
	 * account loses its role, its sessions and its (random) password.
	 * Grant status is left untouched so activation can restore only valid access.
	 *
	 * @param bool $network_wide Network deactivation.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( ! Migration::is_ready() ) {
			return; // Not managing anything yet (upgrade pending or rolled back).
		}
		$plugin  = Plugin::instance();
		$blog_id = ( is_multisite() && $network_wide ) ? null : get_current_blog_id();

		foreach ( $plugin->repo->ids( $blog_id ) as $id ) {
			$grant = $plugin->repo->get( $id, true );
			if ( ! $grant ) {
				continue;
			}
			// Network grants are only suspended when the plugin leaves the whole network.
			if ( $grant->network && is_multisite() && ! $network_wide ) {
				continue;
			}
			$plugin->accounts->disable( $grant );
		}

		Cron::unschedule( is_multisite() && $network_wide );
	}

	/**
	 * Runs DB upgrades when needed. Hooked early on every load.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( (int) get_site_option( self::DB_OPTION, 0 ) < TEMPOGRANT_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates / updates tables.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$grants  = Grant_Repository::table();
		$log     = Logger::table();

		dbDelta(
			"CREATE TABLE {$grants} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				network tinyint(1) NOT NULL DEFAULT 0,
				token_hash char(64) NOT NULL DEFAULT '',
				token_enc text NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				role varchar(64) NOT NULL DEFAULT '',
				access_mode varchar(20) NOT NULL DEFAULT 'restricted',
				label varchar(191) NOT NULL DEFAULT '',
				contact_email varchar(191) NOT NULL DEFAULT '',
				notes text NULL,
				starts_at bigint(20) unsigned NOT NULL DEFAULT 0,
				expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
				expiry_mode varchar(20) NOT NULL DEFAULT 'fixed',
				expiry_duration bigint(20) unsigned NOT NULL DEFAULT 0,
				max_uses int(10) unsigned NOT NULL DEFAULT 0,
				use_count int(10) unsigned NOT NULL DEFAULT 0,
				allowed_ips text NULL,
				redirect_to varchar(255) NOT NULL DEFAULT '',
				require_confirm tinyint(1) NOT NULL DEFAULT 1,
				locale varchar(20) NOT NULL DEFAULT '',
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
				first_used_at bigint(20) unsigned NOT NULL DEFAULT 0,
				last_used_at bigint(20) unsigned NOT NULL DEFAULT 0,
				last_ip varchar(45) NOT NULL DEFAULT '',
				ended_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash),
				KEY blog_status (blog_id,status),
				KEY expires_at (expires_at),
				KEY user_id (user_id)
			) {$collate};
			CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
				grant_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
				event varchar(40) NOT NULL DEFAULT '',
				details text NULL,
				ip varchar(45) NOT NULL DEFAULT '',
				user_agent varchar(255) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY grant_id (grant_id),
				KEY blog_created (blog_id,created_at),
				KEY event (event)
			) {$collate};"
		);

		update_site_option( self::DB_OPTION, TEMPOGRANT_DB_VERSION );
	}
}
