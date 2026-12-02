<?php
/**
 * Plugin settings (one option per site).
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Settings store.
 */
final class Settings {

	const OPTION = 'tempogrant_settings';

	/**
	 * Request-level cache.
	 *
	 * @var array|null
	 */
	private $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'default_role'        => 'editor',
			'default_access_mode' => Grant::ACCESS_RESTRICT,
			'default_expiry'      => '1w',
			'visible_roles'       => array(),
			'require_confirm'     => 1,
			'store_links'         => 0,
			'allow_never'         => 0,
			'cleanup_enabled'     => 0,
			'cleanup_days'        => 30,
			'reassign_to'         => 0,
			'notify_first_login'  => 0,
			'notify_every_login'  => 0,
			'notify_blocked'      => 0,
			'notify_creator'      => 1,
			'notify_admin_email'  => 0,
			'notify_extra'        => '',
			'email_subject'       => '', // Empty = translated default, resolved lazily in get().
			'email_body'          => '',
			'log_retention_days'  => 90,
			'anonymize_ip'        => 0,
			'track_activity'      => 1,
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public function all() {
		if ( null === $this->cache ) {
			$stored = get_option( self::OPTION, false );
			if ( false === $stored && false !== get_option( Migration::LEGACY_SETTINGS, false ) ) {
				Migration::migrate_site(); // Sites not reached by the upgrade run (large networks).
				$stored = get_option( self::OPTION, array() );
			}
			$this->cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return $this->cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( $key ) {
		$all   = $this->all();
		$value = isset( $all[ $key ] ) ? $all[ $key ] : null;
		if ( '' === $value && 'email_subject' === $key ) {
			return self::default_email_subject();
		}
		if ( '' === $value && 'email_body' === $key ) {
			return self::default_email_body();
		}
		return $value;
	}

	/**
	 * Default link e-mail subject. Translated on demand (never before `init`).
	 *
	 * @return string
	 */
	public static function default_email_subject() {
		return __( 'Your temporary access to {site_name}', 'tempogrant-temporary-login' );
	}

	/**
	 * Default link e-mail body.
	 *
	 * @return string
	 */
	public static function default_email_body() {
		return __( "Hello {name},\n\nYou have been given temporary {role} access to {site_name}.\n\nSign in using this private link:\n{login_link}\n\nAccess expires: {expires}\n\nPlease do not share this link. It signs you in without a password.", 'tempogrant-temporary-login' );
	}

	/**
	 * Clears the request cache (after saves / blog switches).
	 *
	 * @return void
	 */
	public function reset() {
		$this->cache = null;
	}

	/**
	 * Sanitizes submitted settings. Registered as the option sanitize callback.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$out      = array();
		$roles    = wp_roles()->get_names();

		$out['default_role']        = isset( $input['default_role'], $roles[ $input['default_role'] ] ) ? (string) $input['default_role'] : $defaults['default_role'];
		$out['default_access_mode'] = ( isset( $input['default_access_mode'] ) && Grant::ACCESS_FULL === $input['default_access_mode'] ) ? Grant::ACCESS_FULL : Grant::ACCESS_RESTRICT;

		$expiry_keys               = array_keys( Util::expiry_presets() );
		$out['default_expiry']     = ( isset( $input['default_expiry'] ) && in_array( $input['default_expiry'], $expiry_keys, true ) ) ? $input['default_expiry'] : $defaults['default_expiry'];
		$visible                   = isset( $input['visible_roles'] ) ? array_map( 'strval', (array) $input['visible_roles'] ) : array();
		$out['visible_roles']      = array_values( array_intersect( $visible, array_keys( $roles ) ) );
		$out['reassign_to']        = isset( $input['reassign_to'] ) ? absint( $input['reassign_to'] ) : 0;
		$out['cleanup_days']       = isset( $input['cleanup_days'] ) ? min( 3650, max( 0, absint( $input['cleanup_days'] ) ) ) : $defaults['cleanup_days'];
		$out['log_retention_days'] = isset( $input['log_retention_days'] ) ? min( 3650, max( 0, absint( $input['log_retention_days'] ) ) ) : $defaults['log_retention_days'];
		$out['notify_extra']       = isset( $input['notify_extra'] ) ? implode( ', ', Util::parse_email_list( $input['notify_extra'] ) ) : '';
		$subject                   = isset( $input['email_subject'] ) ? sanitize_text_field( $input['email_subject'] ) : '';
		$body                      = isset( $input['email_body'] ) ? sanitize_textarea_field( $input['email_body'] ) : '';
		$out['email_subject']      = self::default_email_subject() === $subject ? '' : $subject; // Unchanged default stays translatable.
		$out['email_body']         = self::default_email_body() === str_replace( "\r\n", "\n", $body ) ? '' : $body;

		foreach ( array( 'require_confirm', 'store_links', 'allow_never', 'cleanup_enabled', 'notify_first_login', 'notify_every_login', 'notify_blocked', 'notify_creator', 'notify_admin_email', 'anonymize_ip', 'track_activity', 'delete_on_uninstall' ) as $flag ) {
			$out[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}

		if ( $out['visible_roles'] && ! in_array( $out['default_role'], $out['visible_roles'], true ) ) {
			$out['visible_roles'][] = $out['default_role'];
		}

		$this->cache = null;
		return $out;
	}
}
