<?php
/**
 * Backward compatibility for code written against Secure Temporary Login 1.0.x.
 *
 * Every action and filter was renamed from `sectl_*` to `tempogrant_*` in TempoGrant 1.0.0. Callbacks that
 * are still attached to an old name keep running (after the new hook's own priority-10
 * callbacks) and trigger WordPress's standard deprecation notice when WP_DEBUG is on.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Deprecated hook bridge.
 */
final class Compat {

	/**
	 * Renamed filters (new suffix after `tempogrant_`).
	 */
	const FILTERS = array( 'can_assign_role', 'client_ip', 'expiry_presets', 'guardrail_capabilities', 'link_email', 'login_redirect', 'login_url', 'manage_capability', 'normalize_grant', 'notification_recipients', 'protected_options', 'protected_site_options', 'rate_limit_attempts', 'rate_limit_window', 'restricted_capabilities', 'risky_plugins' );

	/**
	 * Renamed actions (new suffix after `tempogrant_`).
	 */
	const ACTIONS = array( 'grant_created', 'grant_deleted', 'grant_expired', 'grant_extended', 'grant_reactivated', 'grant_regenerated', 'grant_revoked', 'grant_updated', 'logged', 'login', 'login_blocked', 'track_activity' );

	/**
	 * Old hook prefix.
	 */
	const LEGACY_PREFIX = 'sectl_';

	/**
	 * Adds the bridges.
	 *
	 * @return void
	 */
	public static function register() {
		foreach ( self::FILTERS as $suffix ) {
			$hook   = 'tempogrant_' . $suffix;
			$legacy = self::LEGACY_PREFIX . $suffix;
			add_filter(
				$hook,
				static function ( ...$args ) use ( $hook, $legacy ) {
					if ( ! has_filter( $legacy ) ) {
						return $args[0];
					}
					return apply_filters_deprecated( $legacy, $args, '1.0.0', $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Deprecated name kept for compatibility.
				},
				10,
				10
			);
		}
		foreach ( self::ACTIONS as $suffix ) {
			$hook   = 'tempogrant_' . $suffix;
			$legacy = self::LEGACY_PREFIX . $suffix;
			add_action(
				$hook,
				static function ( ...$args ) use ( $hook, $legacy ) {
					if ( has_action( $legacy ) ) {
						do_action_deprecated( $legacy, $args, '1.0.0', $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Deprecated name kept for compatibility.
					}
				},
				10,
				10
			);
		}
	}
}
