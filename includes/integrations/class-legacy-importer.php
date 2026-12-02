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

		$expire = $meta( '_wtlwp_expire' );
		$mode   = Grant::MODE_FIXED;
		$exp_at = 0;
		$dur    = 0;
		$status = Grant::STATUS_ACTIVE;
		if ( is_string( $expire ) && false !== strpos( $expire, '_after_access' ) ) {
			$map  = array(
				'hour'    => HOUR_IN_SECONDS,
				'3_hours' => 3 * HOUR_IN_SECONDS,
				'day'     => DAY_IN_SECONDS,
				'3_days'  => 3 * DAY_IN_SECONDS,
				'week'    => WEEK_IN_SECONDS,
				'month'   => MONTH_IN_SECONDS,
			);
			$key  = str_replace( '_after_access', '', $expire );
			$mode = Grant::MODE_FIRST_USE;
			$dur  = isset( $map[ $key ] ) ? $map[ $key ] : DAY_IN_SECONDS;
		} else {
			$exp_at = (int) $expire;
			if ( $exp_at <= $now ) {
				$exp_at = $exp_at > 0 ? $exp_at : $now;
				$status = Grant::STATUS_EXPIRED;
			}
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
		$last  = (int) $meta( '_wtlwp_last_login' );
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
				'notes'           => __( 'Imported from Temporary Login Without Password.', 'tempogrant-temporary-login' ),
				'expires_at'      => $exp_at,
				'expiry_mode'     => $mode,
				'expiry_duration' => $dur,
				'max_uses'        => ( $limit > 0 && 99 !== $limit ) ? $limit : 0,
				'use_count'       => (int) $meta( '_wtlwp_login_count' ),
				'allowed_ips'     => $ips['valid'],
				'redirect_to'     => $redirect,
				'require_confirm' => (bool) $plugin->settings->get( 'require_confirm' ),
				'locale'          => (string) $meta( 'locale' ),
				'created_by'      => $actor_id,
				'created_at'      => (int) $meta( '_wtlwp_created' ) ? (int) $meta( '_wtlwp_created' ) : $now,
				'updated_at'      => $now,
				'first_used_at'   => $last,
				'last_used_at'    => $last,
				'ended_at'        => Grant::STATUS_EXPIRED === $status ? $exp_at : 0,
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
