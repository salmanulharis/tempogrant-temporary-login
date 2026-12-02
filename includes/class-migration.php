<?php
/**
 * Upgrade from Secure Temporary Login (1.0.x), the plugin's previous name.
 *
 * TempoGrant is installed as a new plugin (new folder and main file), so WordPress sees it as a
 * different plugin. The first time it loads on a site that holds Secure Temporary Login data it
 * takes that data over, in place and without changing any of it:
 *
 * - the grants and log tables are renamed in one atomic RENAME TABLE (IDs, token hashes,
 *   encrypted links, statuses, limits and dates are untouched);
 * - the user meta that marks temporary users is re-keyed in single UPDATE statements;
 * - the settings option is moved on every site (lazily on large networks, see Settings::all());
 * - the old maintenance event is unscheduled and the old database version option removed.
 *
 * Token hashing and link encryption use the same key derivation as before, so existing links,
 * sessions and stored links keep working. Revoked and expired access stays revoked or expired:
 * nothing is re-enabled by the move itself (activation re-applies roles only to valid grants).
 *
 * Because the data no longer exists under the old names, deactivating or deleting Secure
 * Temporary Login afterwards cannot disable or delete the migrated users. While both plugins are
 * active, the old one is kept from booting so only one of them ever enforces access.
 *
 * Every step is idempotent and the whole run is serialized with a MySQL named lock, so a repeated
 * or interrupted run simply completes the remaining steps. `wp tempogrant migration rollback`
 * reverses the move.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-off schema/data migration of the plugin's own tables and keys.

/**
 * Migration from Secure Temporary Login.
 */
final class Migration {

	/** Network option: record of the migration (status, counts, timestamps). */
	const STATE_OPTION = 'tempogrant_migration';

	/** Network option: set by a rollback; blocks automatic migration until TempoGrant is activated again. */
	const ROLLED_BACK_OPTION = 'tempogrant_migration_rolled_back';

	/** Previous identity. These names must never change. */
	const LEGACY_NAME        = 'Secure Temporary Login';
	const LEGACY_MAIN_FILE   = 'secure-temporary-login.php';
	const LEGACY_DB_OPTION   = 'sectl_db_version';
	const LEGACY_SETTINGS    = 'sectl_settings';
	const LEGACY_CRON        = 'sectl_maintenance';
	const LEGACY_CACHE_GROUP = 'sectl_grants';
	const LEGACY_PLUGIN      = 'SecureTempLogin\\Plugin';

	/**
	 * Request-level state: ready, pending, conflict, rolled_back or busy.
	 *
	 * @var string|null
	 */
	private static $state = null;

	/**
	 * Legacy user meta keys and their new names.
	 *
	 * @return array<string,string>
	 */
	public static function user_meta_map() {
		return array(
			'_sectl_grant_id'            => Grant_Repository::USER_META,
			'_sectl_deactivated_plugins' => Guard::DEACTIVATED_META,
			'sectl_per_page'             => 'tempogrant_per_page',
		);
	}

	/**
	 * Legacy table names (network-wide, like the new ones).
	 *
	 * @return array<string,string> Legacy table => new table.
	 */
	public static function table_map() {
		global $wpdb;
		return array(
			$wpdb->base_prefix . 'sectl_grants' => Grant_Repository::table(),
			$wpdb->base_prefix . 'sectl_log'    => Logger::table(),
		);
	}

	/**
	 * Whether TempoGrant may run in this request (migrating first when needed).
	 *
	 * @return bool
	 */
	public static function is_ready() {
		if ( null === self::$state ) {
			self::$state = self::evaluate();
		}
		return 'ready' === self::$state;
	}

	/**
	 * Current state (evaluated once per request).
	 *
	 * @return string
	 */
	public static function state() {
		self::is_ready();
		return (string) self::$state;
	}

	/**
	 * Decides the state, migrating when everything is in place.
	 *
	 * @param string $activating '' on normal loads; 'site' or 'network' while TempoGrant is being activated.
	 * @return string
	 */
	public static function evaluate( $activating = '' ) {
		if ( get_site_option( Installer::DB_OPTION ) ) {
			return 'ready'; // Installed (fresh, or already migrated).
		}
		if ( ! self::legacy_data_present() ) {
			return 'ready'; // Fresh install.
		}
		if ( get_site_option( self::ROLLED_BACK_OPTION ) ) {
			return 'rolled_back';
		}
		if ( self::coverage_problem( $activating ) ) {
			return 'pending';
		}
		return self::run();
	}

	/**
	 * Re-evaluates the state (used by activation and WP-CLI).
	 *
	 * @param string $activating See evaluate().
	 * @return string
	 */
	public static function refresh( $activating = '' ) {
		self::$state = self::evaluate( $activating );
		return self::$state;
	}

	/**
	 * Whether Secure Temporary Login data exists.
	 *
	 * @return bool
	 */
	public static function legacy_data_present() {
		if ( false !== get_site_option( self::LEGACY_DB_OPTION, false ) ) {
			return true;
		}
		$tables = array_keys( self::table_map() );
		return self::table_exists( $tables[0] );
	}

	/**
	 * On multisite the data is shared by every site, so it may only move when TempoGrant will
	 * enforce access everywhere Secure Temporary Login currently does.
	 *
	 * @param string $activating See evaluate().
	 * @return bool True when the migration must wait.
	 */
	public static function coverage_problem( $activating = '' ) {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( 'network' === $activating || isset( self::network_active_plugins()[ TEMPOGRANT_BASENAME ] ) ) {
			return false;
		}
		if ( self::legacy_files( array_keys( self::network_active_plugins() ) ) ) {
			return true; // The old plugin is network-active: TempoGrant must be network-activated.
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			$active = (array) get_blog_option( $site_id, 'active_plugins', array() );
			if ( ! self::legacy_files( $active ) ) {
				continue;
			}
			$covered = in_array( TEMPOGRANT_BASENAME, $active, true ) || ( 'site' === $activating && (int) get_current_blog_id() === (int) $site_id );
			if ( ! $covered ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Runs the migration under a named lock.
	 *
	 * @return string State after the run.
	 */
	public static function run() {
		global $wpdb;
		$lock = 'tempogrant_migrate_' . substr( md5( $wpdb->base_prefix . DB_NAME ), 0, 16 );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock ) ) ) {
			return 'busy';
		}
		try {
			// Another request may have finished while this one waited for the lock.
			if ( self::fresh_site_option( Installer::DB_OPTION ) ) {
				self::forget_cached_site_options();
				return 'ready';
			}
			return self::migrate();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * The migration steps. Each one can be repeated safely.
	 *
	 * @return string
	 */
	private static function migrate() {
		global $wpdb;
		$record = get_site_option( self::STATE_OPTION, array() );
		$record = array_merge(
			array(
				'from'              => self::LEGACY_NAME,
				'legacy_db_version' => (int) get_site_option( self::LEGACY_DB_OPTION, 0 ),
				'started_at'        => time(),
				'grants'            => 0,
				'users'             => 0,
			),
			is_array( $record ) ? $record : array(),
			array( 'status' => 'running' )
		);
		update_site_option( self::STATE_OPTION, $record );

		// 1. Tables: check everything first, then rename both in one atomic statement.
		$renames = array();
		foreach ( self::table_map() as $old => $new ) {
			if ( ! self::table_exists( $old ) ) {
				continue; // Already moved.
			}
			if ( self::table_exists( $new ) ) {
				if ( self::row_count( $new ) > 0 ) {
					if ( self::row_count( $old ) > 0 ) {
						$record['status'] = 'conflict';
						update_site_option( self::STATE_OPTION, $record );
						return 'conflict'; // Both hold data: never merge automatically.
					}
					continue; // Empty leftover of the old plugin; its own uninstaller drops it.
				}
				$renames[] = array( 'drop' => $new );
			}
			$renames[] = array( $old, $new );
		}
		$pairs = array();
		foreach ( $renames as $rename ) {
			if ( isset( $rename['drop'] ) ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $rename['drop'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Empty table created ahead of the migration.
				continue;
			}
			$pairs[] = $rename;
		}
		if ( $pairs ) {
			$sql  = 'RENAME TABLE ' . implode( ', ', array_fill( 0, count( $pairs ), '%i TO %i' ) );
			$args = array_merge( ...$pairs );
			if ( false === $wpdb->query( $wpdb->prepare( $sql, $args ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Placeholders only.
				$record['status'] = 'failed';
				$record['error']  = $wpdb->last_error;
				update_site_option( self::STATE_OPTION, $record );
				return 'busy';
			}
		}
		Grant_Repository::invalidate_cache();

		// 2. User meta (temporary-user marker, re-activatable plugins, screen option).
		$record['users'] = max( (int) $record['users'], self::move_user_meta( self::user_meta_map() ) );

		// 3. Settings and the maintenance event of each site (the rest move lazily, see Settings::all()).
		$sites = is_multisite() ? get_sites(
			array(
				'fields' => 'ids',
				'number' => 200,
			)
		) : array( get_current_blog_id() );
		foreach ( $sites as $site_id ) {
			$switched = is_multisite() && get_current_blog_id() !== (int) $site_id;
			if ( $switched ) {
				switch_to_blog( (int) $site_id );
			}
			self::migrate_site();
			if ( $switched ) {
				restore_current_blog();
			}
		}

		// 4. Network level: the old version marker goes, the new schema is confirmed.
		delete_site_option( self::LEGACY_DB_OPTION );
		Installer::install();

		$grants             = Grant_Repository::table();
		$record['grants']   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $grants ) );
		$record['status']   = 'complete';
		$record['finished'] = time();
		unset( $record['error'] );
		update_site_option( self::STATE_OPTION, $record );
		return 'ready';
	}

	/**
	 * Moves the current site's settings and drops the old maintenance event.
	 *
	 * @return void
	 */
	public static function migrate_site() {
		$legacy = get_option( self::LEGACY_SETTINGS, null );
		if ( null !== $legacy ) {
			if ( false === get_option( Settings::OPTION, false ) && is_array( $legacy ) ) {
				add_option( Settings::OPTION, $legacy );
			}
			delete_option( self::LEGACY_SETTINGS );
		}
		if ( wp_next_scheduled( self::LEGACY_CRON ) ) {
			wp_clear_scheduled_hook( self::LEGACY_CRON );
		}
	}

	/**
	 * Re-keys user meta. Users that already have the new key keep it.
	 *
	 * @param array<string,string> $map Old key => new key.
	 * @return int Number of users whose temporary-user marker moved.
	 */
	private static function move_user_meta( array $map ) {
		global $wpdb;
		$moved = 0;
		foreach ( $map as $old => $new ) {
			$users = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE meta_key = %s', $wpdb->usermeta, $old ) ) );
			if ( ! $users ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'DELETE o FROM %i o INNER JOIN %i n ON n.user_id = o.user_id AND n.meta_key = %s WHERE o.meta_key = %s', $wpdb->usermeta, $wpdb->usermeta, $new, $old ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = %s WHERE meta_key = %s', $wpdb->usermeta, $new, $old ) );
			foreach ( $users as $user_id ) {
				wp_cache_delete( $user_id, 'user_meta' );
			}
			if ( Grant_Repository::USER_META === $new ) {
				$moved = count( $users );
			}
		}
		return $moved;
	}

	/**
	 * Reverses the migration so Secure Temporary Login 1.0.x can take over again.
	 *
	 * Access changed in TempoGrant (new, revoked, extended) is kept: the data moves back as it is now.
	 * TempoGrant is deactivated without running its deactivation routine, so accounts stay as they are.
	 *
	 * @return true|\WP_Error
	 */
	public static function rollback() {
		global $wpdb;
		$record = get_site_option( self::STATE_OPTION, array() );
		if ( ! is_array( $record ) || empty( $record['status'] ) || 'complete' !== $record['status'] ) {
			return new \WP_Error( 'tempogrant_no_migration', 'There is no completed migration from Secure Temporary Login to roll back.' );
		}

		$pairs = array();
		foreach ( self::table_map() as $old => $new ) {
			if ( self::table_exists( $old ) ) {
				if ( self::row_count( $old ) > 0 ) {
					return new \WP_Error( 'tempogrant_rollback_conflict', sprintf( 'Table %s already holds data. Nothing was changed.', $old ) );
				}
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Empty table recreated by the old plugin.
			}
			if ( self::table_exists( $new ) ) {
				$pairs[] = array( $new, $old );
			}
		}
		if ( $pairs ) {
			$sql = 'RENAME TABLE ' . implode( ', ', array_fill( 0, count( $pairs ), '%i TO %i' ) );
			if ( false === $wpdb->query( $wpdb->prepare( $sql, array_merge( ...$pairs ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Placeholders only.
				return new \WP_Error( 'tempogrant_rollback_failed', $wpdb->last_error );
			}
		}

		self::move_user_meta( array_flip( self::user_meta_map() ) );

		$sites = is_multisite() ? get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) : array( get_current_blog_id() );
		foreach ( $sites as $site_id ) {
			$switched = is_multisite() && get_current_blog_id() !== (int) $site_id;
			if ( $switched ) {
				switch_to_blog( (int) $site_id );
			}
			$settings = get_option( Settings::OPTION, null );
			if ( null !== $settings ) {
				delete_option( self::LEGACY_SETTINGS );
				add_option( self::LEGACY_SETTINGS, $settings );
				delete_option( Settings::OPTION );
			}
			wp_clear_scheduled_hook( Cron::HOOK );
			$active = (array) get_option( 'active_plugins', array() );
			if ( in_array( TEMPOGRANT_BASENAME, $active, true ) ) {
				update_option( 'active_plugins', array_values( array_diff( $active, array( TEMPOGRANT_BASENAME ) ) ) );
			}
			if ( $switched ) {
				restore_current_blog();
			}
		}
		if ( is_multisite() ) {
			$network = self::network_active_plugins();
			if ( isset( $network[ TEMPOGRANT_BASENAME ] ) ) {
				unset( $network[ TEMPOGRANT_BASENAME ] );
				update_site_option( 'active_sitewide_plugins', $network );
			}
		}

		// Cached grants of either plugin may predate the move.
		wp_cache_add_global_groups( array( self::LEGACY_CACHE_GROUP ) );
		$ids = self::table_exists( Grant_Repository::table() ) ? array() : $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', $wpdb->base_prefix . 'sectl_grants' ) );
		foreach ( $ids as $id ) {
			wp_cache_delete( 'grant_' . (int) $id, self::LEGACY_CACHE_GROUP );
		}
		Grant_Repository::invalidate_cache();

		update_site_option( self::LEGACY_DB_OPTION, 1 );
		delete_site_option( Installer::DB_OPTION );
		$record['status']         = 'rolled_back';
		$record['rolled_back_at'] = time();
		update_site_option( self::STATE_OPTION, $record );
		update_site_option( self::ROLLED_BACK_OPTION, time() );
		self::$state = 'rolled_back';
		return true;
	}

	/**
	 * Keeps Secure Temporary Login from booting in this request (TempoGrant enforces access instead).
	 *
	 * @return void
	 */
	public static function suppress_legacy() {
		remove_action( 'plugins_loaded', array( self::LEGACY_PLUGIN, 'instance' ), 5 );
	}

	/**
	 * Active Secure Temporary Login copies on this site and the network.
	 *
	 * @return string[] Plugin basenames.
	 */
	public static function active_legacy_plugins() {
		$active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( self::network_active_plugins() ) );
		return self::legacy_files( $active );
	}

	/**
	 * Admin notices about the upgrade.
	 *
	 * @return void
	 */
	public static function notices() {
		$network = is_network_admin();
		if ( ! current_user_can( $network ? 'manage_network_plugins' : 'activate_plugins' ) || Grant_Repository::is_temporary_user( get_current_user_id() ) ) {
			return;
		}
		$state = self::state();
		$name  = __( 'TempoGrant – Temporary Login', 'tempogrant-temporary-login' );

		if ( 'pending' === $state ) {
			$message = sprintf(
				/* translators: 1: TempoGrant – Temporary Login, 2: Secure Temporary Login. */
				__( '%1$s is ready to take over from %2$s, its previous name. Network-activate %1$s, or activate it on every site where %2$s is active, to move your temporary access, settings and activity log. Until then, %2$s keeps working as before.', 'tempogrant-temporary-login' ),
				$name,
				self::LEGACY_NAME
			);
			self::print_notice( 'warning', $message );
			return;
		}
		if ( 'conflict' === $state ) {
			$message = sprintf(
				/* translators: 1: TempoGrant – Temporary Login, 2: Secure Temporary Login, 3: command. */
				__( '%1$s could not move the data of %2$s because both plugins already hold temporary access. Nothing was changed. Run %3$s for details.', 'tempogrant-temporary-login' ),
				$name,
				self::LEGACY_NAME,
				'<code>wp tempogrant migration status</code>'
			);
			self::print_notice( 'error', $message );
			return;
		}
		if ( 'rolled_back' === $state ) {
			$message = sprintf(
				/* translators: 1: TempoGrant – Temporary Login, 2: Secure Temporary Login. */
				__( 'The upgrade to %1$s was rolled back, so it is not managing temporary access. Deactivate it and keep using %2$s, or activate %1$s again to repeat the upgrade.', 'tempogrant-temporary-login' ),
				$name,
				self::LEGACY_NAME
			);
			self::print_notice( 'warning', $message );
			return;
		}
		if ( 'ready' !== $state ) {
			return;
		}

		foreach ( self::active_legacy_plugins() as $file ) {
			$network_active = isset( self::network_active_plugins()[ $file ] );
			if ( $network_active !== $network && is_multisite() ) {
				continue;
			}
			$url     = wp_nonce_url( self_admin_url( 'plugins.php?action=deactivate&plugin=' . rawurlencode( $file ) ), 'deactivate-plugin_' . $file );
			$message = sprintf(
				/* translators: 1: Secure Temporary Login, 2: TempoGrant – Temporary Login. */
				__( '%1$s is now %2$s. Your temporary access, settings and activity log have moved to %2$s, which is protecting them. The old plugin is no longer doing anything: deactivate and delete it.', 'tempogrant-temporary-login' ),
				self::LEGACY_NAME,
				$name
			) . ' <a href="' . esc_url( $url ) . '">' . esc_html(
				/* translators: %s: Secure Temporary Login. */
				sprintf( __( 'Deactivate %s', 'tempogrant-temporary-login' ), self::LEGACY_NAME )
			) . '</a>';
			self::print_notice( 'info', $message );
		}
	}

	/**
	 * Prints one notice.
	 *
	 * @param string $type    Notice type.
	 * @param string $message Message (may contain <a> and <code>).
	 * @return void
	 */
	private static function print_notice( $type, $message ) {
		printf(
			'<div class="notice notice-%1$s"><p>%2$s</p></div>',
			esc_attr( $type ),
			wp_kses(
				$message,
				array(
					'a'    => array( 'href' => true ),
					'code' => array(),
				)
			)
		);
	}

	/**
	 * Basenames of Secure Temporary Login copies in a list of plugin files.
	 *
	 * @param string[] $plugins Plugin basenames.
	 * @return string[]
	 */
	private static function legacy_files( array $plugins ) {
		return array_values(
			array_filter(
				array_map( 'strval', $plugins ),
				static function ( $plugin ) {
					return self::LEGACY_MAIN_FILE === basename( $plugin );
				}
			)
		);
	}

	/**
	 * Network-activated plugins.
	 *
	 * @return array<string,int>
	 */
	private static function network_active_plugins() {
		return is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Rows in a table.
	 *
	 * @param string $table Table name.
	 * @return int
	 */
	private static function row_count( $table ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	/**
	 * Reads a network option from the database, bypassing every cache.
	 *
	 * @param string $key Option name.
	 * @return string|null
	 */
	private static function fresh_site_option( $key ) {
		global $wpdb;
		if ( is_multisite() ) {
			return $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s AND site_id = %d LIMIT 1', $wpdb->sitemeta, $key, get_current_network_id() ) );
		}
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $key ) );
	}

	/**
	 * Drops cached copies of the options another request may have changed.
	 *
	 * @return void
	 */
	private static function forget_cached_site_options() {
		foreach ( array( Installer::DB_OPTION, self::LEGACY_DB_OPTION, self::STATE_OPTION ) as $key ) {
			if ( is_multisite() ) {
				wp_cache_delete( get_current_network_id() . ':' . $key, 'site-options' );
			} else {
				wp_cache_delete( $key, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
			}
		}
	}
}
