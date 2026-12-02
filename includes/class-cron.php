<?php
/**
 * Scheduled maintenance.
 *
 * Expiry is enforced on every request regardless of cron; the hourly task
 * finalizes expired grants (disabling accounts that are not in use), runs the
 * opt-in cleanup and prunes old log entries.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Cron.
 */
final class Cron {

	const HOOK = 'tempogrant_maintenance';

	/**
	 * Service.
	 *
	 * @var Grant_Service
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param Grant_Service $service Service.
	 */
	public function __construct( Grant_Service $service ) {
		$this->service = $service;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );
	}

	/**
	 * Runs maintenance for the current site (network grants on the main site).
	 *
	 * @return void
	 */
	public function run() {
		$this->service->maintenance( get_current_blog_id() );
	}

	/**
	 * Schedules the event when missing.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * Removes the event.
	 *
	 * @param bool $network_wide On every site of the network.
	 * @return void
	 */
	public static function unschedule( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 1000,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				wp_clear_scheduled_hook( self::HOOK );
				restore_current_blog();
			}
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
	}
}
