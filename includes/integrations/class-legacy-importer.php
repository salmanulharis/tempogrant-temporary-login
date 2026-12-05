<?php
/**
 * Imports temporary users created by "Temporary Login Without Password".
 *
 * Old links are NOT carried over: that plugin stores tokens in plain text, so
 * every imported user receives a fresh token and the old token is deleted.
 * Administrators generate a new link for anyone who still needs access.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Integrations;

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Grant_Repository;
use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Token;
use TempoGrant\TemporaryLogin\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Legacy importer.
 */
final class Legacy_Importer {

	const LEGACY_PLUGIN = 'temporary-login-without-password/temporary-login-without-password.php';

	/**
	 * Is the legacy plugin currently active?
	 *
	 * @return bool
	 */
	public static function legacy_active() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( self::LEGACY_PLUGIN ) || class_exists( 'Wp_Temporary_Login_Without_Password' );
	}

	/**
	 * Legacy users on the current site that have not been imported.
	 *
	 * @return int[]
	 */
	public static function pending_user_ids() {
		$ids = get_users(
			array(
				'blog_id'  => get_current_blog_id(),
				'meta_key' => '_wtlwp_user', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-off admin lookup.
				'fields'   => 'ID',
				'number'   => 1000,
			)
		);
		return array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( $id ) {
					return ! Grant_Repository::is_temporary_user( $id );
				}
			)
		);
	}

	/**
	 * May this actor import? Single site: anyone who manages temporary access.
	 * Multisite: network administrators (or WP-CLI) only.
	 *
	 * @param int $actor_id Actor.
	 * @return bool
	 */
	public static function actor_may_import( $actor_id ) {
		if ( ! is_multisite() ) {
			return true;
		}
		return ( 0 === (int) $actor_id && defined( 'WP_CLI' ) && WP_CLI ) || is_super_admin( (int) $actor_id );
	}

	/**
	 * Imports all pending legacy users.
	 *
	 * @param int $actor_id Actor.
	 * @return int|WP_Error Number imported.
	 */
	public function import( $actor_id ) {
		$plugin = Plugin::instance();
		if ( ! $plugin->service->can_manage( $actor_id ) ) {
			return new WP_Error( 'tempogrant_forbidden', __( 'Sorry, you are not allowed to do that.', 'tempogrant-temporary-login' ) );
		}
		// Legacy accounts are network-wide users that may hold roles on several sites or be
		// Super Admins. Taking control of them (and their links) is a network-level decision.
		if ( ! self::actor_may_import( $actor_id ) ) {
			return new WP_Error( 'tempogrant_forbidden', __( 'On a multisite network, only network administrators can import legacy temporary users.', 'tempogrant-temporary-login' ) );
		}
		if ( self::legacy_active() ) {
			return new WP_Error( 'tempogrant_legacy_active', __( 'Deactivate “Temporary Login Without Password” before importing, so both plugins do not manage the same users.', 'tempogrant-temporary-login' ) );
		}

		$backup = get_option( 'temporary_logins_data', array() );
		$backup = is_array( $backup ) ? $backup : array();
		$count  = 0;

		foreach ( self::pending_user_ids() as $user_id ) {
			if ( $this->import_user( $user_id, $backup, (int) $actor_id ) ) {
				unset( $backup[ $user_id ] );
				++$count;
			}
		}
		update_option( 'temporary_logins_data', $backup );
		return $count;
	}

	/**
	 * Durations of the "after access" options of Temporary Login Without Password
	 * (Wp_Temporary_Login_Without_Password_Common::get_expiry_options(), version 1.9.12).
	 *
	 * @return int[] Seconds by option key (without the "_after_access" suffix).
	 */
	private static function after_access_durations() {
		return array(
			'hour'    => HOUR_IN_SECONDS,
			'3_hours' => 3 * HOUR_IN_SECONDS,
			'day'     => DAY_IN_SECONDS,
			'3_days'  => 3 * DAY_IN_SECONDS,
			'week'    => WEEK_IN_SECONDS,
			'month'   => MONTH_IN_SECONDS,
		);
	}

	/**
	 * Works out how an imported account expires, from the legacy `_wtlwp_expire` value.
	 *
	 * Temporary Login Without Password stores either a GMT Unix timestamp, or, for the
	 * "after access" options, the option key (e.g. "day_after_access"), which it replaces with
	 * "first use + duration" the first time the link is used. Disabling an account sets the
	 * timestamp to "now". So:
	 *
	 * - a future timestamp stays active until then; a past one is imported as expired;
	 * - a known "after access" key on an account that was never used keeps its countdown pending;
	 * - everything else fails closed and is imported as expired: an "after access" key on an
	 *   account that was already used (its countdown already started, but the data no longer says
	 *   when, so it must never restart), an unknown key, and a missing, zero, negative, malformed
	 *   or out-of-range value (the old plugin treated an empty value as "never expires"; an
	 *   administrator can reactivate such an account with an explicit expiry).
	 *
	 * @param mixed $expire      Raw `_wtlwp_expire` meta value.
	 * @param int   $last_login  `_wtlwp_last_login` (0 when never used).
	 * @param int   $login_count `_wtlwp_login_count` (0 when never used).
	 * @param int   $now         Current timestamp.
	 * @return array{status: string, mode: string, expires_at: int, duration: int, reason: string}
	 *         reason: active|pending_first_use|expired|ambiguous.
	 */
	public static function legacy_expiry( $expire, $last_login, $login_count, $now ) {
		$now     = (int) $now;
		$used    = (int) $last_login > 0 || (int) $login_count > 0;
		$expired = array(
			'status'     => Grant::STATUS_EXPIRED,
			'mode'       => Grant::MODE_FIXED,
			'expires_at' => $now,
			'duration'   => 0,
			'reason'     => 'ambiguous',
		);

		if ( is_string( $expire ) && 1 === preg_match( '/^([a-z0-9_]+)_after_access$/', $expire, $m ) ) {
			$durations = self::after_access_durations();
			if ( ! isset( $durations[ $m[1] ] ) || $used ) {
				return $expired;
			}
			return array(
				'status'     => Grant::STATUS_ACTIVE,
				'mode'       => Grant::MODE_FIRST_USE,
				'expires_at' => 0,
				'duration'   => $durations[ $m[1] ],
				'reason'     => 'pending_first_use',
			);
		}

		// Timestamps are stored as integers or as numeric strings (sometimes with a fraction:
		// the old plugin adds a float). Anything else is malformed.
		if ( is_int( $expire ) || is_float( $expire ) ) {
			$expire = (string) $expire;
		}
		if ( ! is_string( $expire ) || 1 !== preg_match( '/^\d{1,11}(\.\d+)?$/', trim( $expire ) ) ) {
			return $expired;
		}
		$timestamp = (int) floor( (float) trim( $expire ) );
		// Zero, or beyond the year 2100 (milliseconds, corrupted values): not a usable expiry.
		if ( $timestamp < 1 || $timestamp > 4102444800 ) {
			return $expired;
		}
		if ( $timestamp <= $now ) {
			$expired['expires_at'] = $timestamp;
			$expired['reason']     = 'expired';
			return $expired;
		}
		return array(
			'status'     => Grant::STATUS_ACTIVE,
			'mode'       => Grant::MODE_FIXED,
			'expires_at' => $timestamp,
			'duration'   => 0,
			'reason'     => 'active',
		);
	}

	/**
	 * Imports one user.
	 *
	 * @param int   $user_id  User ID.
	 * @param array $backup   Role backup written by the legacy plugin on deactivation.
	 * @param int   $actor_id Actor.
	 * @return bool
	 */
	private function import_user( $user_id, array $backup, $actor_id ) {
		$plugin = Plugin::instance();
		$user   = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		$meta = static function ( $key ) use ( $user_id ) {
			return get_user_meta( $user_id, $key, true );
		};

		$now     = time();
		$network = is_multisite() && is_super_admin( $user_id );
		$roles   = array_values( (array) $user->roles );
		$role    = $roles ? $roles[0] : ( isset( $backup[ $user_id ] ) ? (string) $backup[ $user_id ] : '' );
		$role    = get_role( $role ) ? $role : (string) get_option( 'default_role', 'subscriber' );
		if ( ! $network && ! $plugin->service->can_assign_role( $actor_id, $role ) ) {
			return false; // Never take over an account the actor could not have created.
		}

		$last   = max( 0, (int) $meta( '_wtlwp_last_login' ) );
		$uses   = max( 0, (int) $meta( '_wtlwp_login_count' ) );
		$expiry = self::legacy_expiry( $meta( '_wtlwp_expire' ), $last, $uses, $now );
		$status = $expiry['status'];
		$mode   = $expiry['mode'];
		$exp_at = $expiry['expires_at'];
		$dur    = $expiry['duration'];
		$notes  = __( 'Imported from Temporary Login Without Password.', 'tempogrant-temporary-login' );
		if ( 'ambiguous' === $expiry['reason'] ) {
			$notes .= ' ' . __( 'Imported as expired: the old plugin’s data did not show when this access ends. Reactivate it with a new expiry if it is still needed.', 'tempogrant-temporary-login' );
		}

		$redirect = (string) $meta( '_wtlwp_redirect_to' );
		if ( 'home_page' === $redirect ) {
			$redirect = 'home';
		} elseif ( is_numeric( $redirect ) && (int) $redirect > 0 ) {
			$redirect = 'page:' . (int) $redirect;
		} else {
			$redirect = 'dashboard';
		}

		$limit = (int) $meta( '_wtlwp_max_login_limit' );
		$ips   = Util::parse_ip_list( (string) $meta( '_wtlwp_allowed_ips' ) );
		$token = Token::generate();
		$label = trim( $user->first_name . ' ' . $user->last_name );

		$id = $plugin->repo->insert(
			array(
				'blog_id'         => $network ? get_main_site_id() : get_current_blog_id(),
				'user_id'         => $user_id,
				'network'         => $network,
				'token_hash'      => Token::hash( $token ),
				'token_enc'       => $plugin->settings->get( 'store_links' ) ? Token::encrypt( $token ) : '',
				'status'          => $status,
				'role'            => $role,
				'access_mode'     => Grant::ACCESS_RESTRICT,
				'label'           => '' !== $label ? $label : $user->display_name,
				'contact_email'   => (string) $user->user_email,
				'notes'           => $notes,
				'expires_at'      => $exp_at,
				'expiry_mode'     => $mode,
				'expiry_duration' => $dur,
				'max_uses'        => ( $limit > 0 && 99 !== $limit ) ? $limit : 0,
				'use_count'       => $uses,
				'allowed_ips'     => $ips['valid'],
				'redirect_to'     => $redirect,
				'require_confirm' => (bool) $plugin->settings->get( 'require_confirm' ),
				'locale'          => (string) $meta( 'locale' ),
				'created_by'      => $actor_id,
				'created_at'      => (int) $meta( '_wtlwp_created' ) ? (int) $meta( '_wtlwp_created' ) : $now,
				'updated_at'      => $now,
				'first_used_at'   => $last,
				'last_used_at'    => $last,
				'ended_at'        => Grant::STATUS_EXPIRED === $status ? min( $exp_at, $now ) : 0,
			)
		);
		if ( ! $id ) {
			return false;
		}

		update_user_meta( $user_id, Grant_Repository::USER_META, $id );
		foreach ( array( '_wtlwp_user', '_wtlwp_token', '_wtlwp_expire', '_wtlwp_created', '_wtlwp_updated', '_wtlwp_redirect_to', '_wtlwp_max_login_limit', '_wtlwp_last_login', '_wtlwp_login_count', '_wtlwp_allowed_ips' ) as $key ) {
			delete_user_meta( $user_id, $key );
		}
		// Temporary accounts never keep an e-mail address (it would allow password resets).
		// No "e-mail changed" notification is sent to the guest for this housekeeping change.
		add_filter( 'send_email_change_email', '__return_false', 99 );
		wp_update_user(
			array(
				'ID'         => $user_id,
				'user_email' => '',
			)
		);
		remove_filter( 'send_email_change_email', '__return_false', 99 );

		$grant = $plugin->repo->get( $id, true );
		$plugin->accounts->apply( $grant );
		$plugin->logger->grant_event( 'imported', $grant, array(), $actor_id );
		return true;
	}
}
