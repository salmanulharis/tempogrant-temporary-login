<?php
/**
 * Access grant value object.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * One temporary access grant (one temporary user + one login link).
 */
final class Grant {

	const STATUS_ACTIVE  = 'active';
	const STATUS_EXPIRED = 'expired';
	const STATUS_REVOKED = 'revoked';

	const MODE_FIXED      = 'fixed';
	const MODE_FIRST_USE  = 'after_first_use';
	const MODE_NEVER      = 'never';
	const ACCESS_RESTRICT = 'restricted';
	const ACCESS_FULL     = 'full';

	/** Derived display states. */
	const STATE_ACTIVE    = 'active';
	const STATE_SCHEDULED = 'scheduled';
	const STATE_EXPIRED   = 'expired';
	const STATE_REVOKED   = 'revoked';

	/**
	 * Row ID.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Site ID.
	 *
	 * @var int
	 */
	public $blog_id = 0;

	/**
	 * Temporary user ID.
	 *
	 * @var int
	 */
	public $user_id = 0;

	/**
	 * Network-wide (super admin) access.
	 *
	 * @var bool
	 */
	public $network = false;

	/**
	 * Keyed token hash.
	 *
	 * @var string
	 */
	public $token_hash = '';

	/**
	 * Encrypted token (empty when links are shown only once).
	 *
	 * @var string
	 */
	public $token_enc = '';

	/**
	 * Stored status (active|expired|revoked).
	 *
	 * @var string
	 */
	public $status = self::STATUS_ACTIVE;

	/**
	 * Role slug.
	 *
	 * @var string
	 */
	public $role = '';

	/**
	 * Access level (restricted|full).
	 *
	 * @var string
	 */
	public $access_mode = self::ACCESS_RESTRICT;

	/**
	 * Display label / name.
	 *
	 * @var string
	 */
	public $label = '';

	/**
	 * Contact e-mail (never stored on the WP user).
	 *
	 * @var string
	 */
	public $contact_email = '';

	/**
	 * Internal notes.
	 *
	 * @var string
	 */
	public $notes = '';

	/**
	 * Access start timestamp (0 = immediately).
	 *
	 * @var int
	 */
	public $starts_at = 0;

	/**
	 * Expiry timestamp (0 = none yet / never).
	 *
	 * @var int
	 */
	public $expires_at = 0;

	/**
	 * Expiry mode.
	 *
	 * @var string
	 */
	public $expiry_mode = self::MODE_FIXED;

	/**
	 * Duration in seconds for after-first-use expiry.
	 *
	 * @var int
	 */
	public $expiry_duration = 0;

	/**
	 * Maximum link uses (0 = unlimited).
	 *
	 * @var int
	 */
	public $max_uses = 0;

	/**
	 * Number of successful link logins.
	 *
	 * @var int
	 */
	public $use_count = 0;

	/**
	 * Allowed IPs / CIDR ranges.
	 *
	 * @var string[]
	 */
	public $allowed_ips = array();

	/**
	 * Redirect target descriptor.
	 *
	 * @var string
	 */
	public $redirect_to = 'dashboard';

	/**
	 * Require the confirmation page before signing in.
	 *
	 * @var bool
	 */
	public $require_confirm = true;

	/**
	 * User locale ('' = site default).
	 *
	 * @var string
	 */
	public $locale = '';

	/**
	 * Creator user ID (0 = system / WP-CLI).
	 *
	 * @var int
	 */
	public $created_by = 0;

	/**
	 * Created timestamp.
	 *
	 * @var int
	 */
	public $created_at = 0;

	/**
	 * Updated timestamp.
	 *
	 * @var int
	 */
	public $updated_at = 0;

	/**
	 * First use timestamp.
	 *
	 * @var int
	 */
	public $first_used_at = 0;

	/**
	 * Last use timestamp.
	 *
	 * @var int
	 */
	public $last_used_at = 0;

	/**
	 * Last login IP.
	 *
	 * @var string
	 */
	public $last_ip = '';

	/**
	 * When access ended (expired / revoked).
	 *
	 * @var int
	 */
	public $ended_at = 0;

	/**
	 * Builds a grant from a database row.
	 *
	 * @param object|array $row Row.
	 * @return self
	 */
	public static function from_row( $row ) {
		$row   = (array) $row;
		$grant = new self();
		foreach ( array( 'id', 'blog_id', 'user_id', 'starts_at', 'expires_at', 'expiry_duration', 'max_uses', 'use_count', 'created_by', 'created_at', 'updated_at', 'first_used_at', 'last_used_at', 'ended_at' ) as $key ) {
			$grant->$key = isset( $row[ $key ] ) ? (int) $row[ $key ] : 0;
		}
		foreach ( array( 'token_hash', 'token_enc', 'status', 'role', 'access_mode', 'label', 'contact_email', 'notes', 'expiry_mode', 'redirect_to', 'locale', 'last_ip' ) as $key ) {
			$grant->$key = isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
		}
		$grant->network         = ! empty( $row['network'] );
		$grant->require_confirm = ! empty( $row['require_confirm'] );
		$ips                    = isset( $row['allowed_ips'] ) ? json_decode( (string) $row['allowed_ips'], true ) : array();
		$grant->allowed_ips     = is_array( $ips ) ? array_map( 'strval', $ips ) : array();
		return $grant;
	}

	/**
	 * Has the expiry time passed?
	 *
	 * @param int|null $now Timestamp.
	 * @return bool
	 */
	public function is_time_expired( $now = null ) {
		$now = null === $now ? time() : $now;
		return $this->expires_at > 0 && $this->expires_at <= $now;
	}

	/**
	 * Has the usage limit been reached?
	 *
	 * @return bool
	 */
	public function is_exhausted() {
		return $this->max_uses > 0 && $this->use_count >= $this->max_uses;
	}

	/**
	 * Has the access not started yet?
	 *
	 * @param int|null $now Timestamp.
	 * @return bool
	 */
	public function is_scheduled( $now = null ) {
		$now = null === $now ? time() : $now;
		return $this->starts_at > $now;
	}

	/**
	 * May an existing session of this user continue?
	 *
	 * @param int|null $now Timestamp.
	 * @return bool
	 */
	public function is_session_valid( $now = null ) {
		return self::STATUS_ACTIVE === $this->status && ! $this->is_time_expired( $now ) && ! $this->is_scheduled( $now );
	}

	/**
	 * Should the WordPress account currently hold its role?
	 * True for active, not-yet-expired grants (including scheduled ones).
	 *
	 * @param int|null $now Timestamp.
	 * @return bool
	 */
	public function should_hold_role( $now = null ) {
		return self::STATUS_ACTIVE === $this->status && ! $this->is_time_expired( $now );
	}

	/**
	 * Reason the link cannot be used to sign in right now, or '' when it can.
	 *
	 * @param string   $ip  Client IP.
	 * @param int|null $now Timestamp.
	 * @return string revoked|expired|not_started|limit_reached|ip_not_allowed|''
	 */
	public function login_block_reason( $ip, $now = null ) {
		if ( self::STATUS_REVOKED === $this->status ) {
			return 'revoked';
		}
		if ( self::STATUS_EXPIRED === $this->status || $this->is_time_expired( $now ) ) {
			return 'expired';
		}
		if ( $this->is_scheduled( $now ) ) {
			return 'not_started';
		}
		if ( $this->is_exhausted() ) {
			return 'limit_reached';
		}
		if ( ! $this->ip_allowed( $ip ) ) {
			return 'ip_not_allowed';
		}
		return '';
	}

	/**
	 * Is the IP allowed by the allowlist (empty list = any IP)?
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public function ip_allowed( $ip ) {
		return empty( $this->allowed_ips ) || Util::ip_in_list( $ip, $this->allowed_ips );
	}

	/**
	 * Derived display state.
	 *
	 * @param int|null $now Timestamp.
	 * @return string
	 */
	public function state( $now = null ) {
		if ( self::STATUS_REVOKED === $this->status ) {
			return self::STATE_REVOKED;
		}
		if ( self::STATUS_EXPIRED === $this->status || $this->is_time_expired( $now ) ) {
			return self::STATE_EXPIRED;
		}
		if ( $this->is_scheduled( $now ) ) {
			return self::STATE_SCHEDULED;
		}
		return self::STATE_ACTIVE;
	}

	/**
	 * Is this full (unrestricted) access?
	 *
	 * @return bool
	 */
	public function is_full_access() {
		return self::ACCESS_FULL === $this->access_mode;
	}

	/**
	 * Display name for lists and e-mails.
	 *
	 * @return string
	 */
	public function display_name() {
		if ( '' !== $this->label ) {
			return $this->label;
		}
		$user = get_userdata( $this->user_id );
		return $user ? $user->user_login : __( 'Temporary user', 'tempogrant-temporary-login' );
	}
}
