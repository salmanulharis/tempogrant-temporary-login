<?php
/**
 * Activity / audit log.
 *
 * Never stores tokens or login URLs.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom log table; rows are written once and listed in admin only.

/**
 * Logger.
 */
final class Logger {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'tempogrant_log';
	}

	/**
	 * Event labels.
	 *
	 * @return array<string,string>
	 */
	public static function event_labels() {
		return array(
			'created'        => __( 'Access created', 'tempogrant-temporary-login' ),
			'updated'        => __( 'Access updated', 'tempogrant-temporary-login' ),
			'extended'       => __( 'Access extended', 'tempogrant-temporary-login' ),
			'revoked'        => __( 'Access revoked', 'tempogrant-temporary-login' ),
			'reactivated'    => __( 'Access reactivated', 'tempogrant-temporary-login' ),
			'expired'        => __( 'Access expired', 'tempogrant-temporary-login' ),
			'regenerated'    => __( 'New link generated', 'tempogrant-temporary-login' ),
			'link_viewed'    => __( 'Link copied by admin', 'tempogrant-temporary-login' ),
			'link_emailed'   => __( 'Link e-mailed', 'tempogrant-temporary-login' ),
			'deleted'        => __( 'Temporary user deleted', 'tempogrant-temporary-login' ),
			'imported'       => __( 'Imported from legacy plugin', 'tempogrant-temporary-login' ),
			'login'          => __( 'Signed in', 'tempogrant-temporary-login' ),
			'login_failed'   => __( 'Sign-in blocked', 'tempogrant-temporary-login' ),
			'logout'         => __( 'Signed out', 'tempogrant-temporary-login' ),
			'session_ended'  => __( 'Session ended', 'tempogrant-temporary-login' ),
			'blocked_change' => __( 'Change blocked', 'tempogrant-temporary-login' ),
			'activity'       => __( 'Activity', 'tempogrant-temporary-login' ),
			'revoked_all'    => __( 'Emergency: all access revoked', 'tempogrant-temporary-login' ),
		);
	}

	/**
	 * Labels for login failure reasons.
	 *
	 * @return array<string,string>
	 */
	public static function reason_labels() {
		return array(
			'invalid_token'  => __( 'Unknown or malformed link', 'tempogrant-temporary-login' ),
			'revoked'        => __( 'Access was revoked', 'tempogrant-temporary-login' ),
			'expired'        => __( 'Access had expired', 'tempogrant-temporary-login' ),
			'not_started'    => __( 'Access had not started yet', 'tempogrant-temporary-login' ),
			'limit_reached'  => __( 'Usage limit reached', 'tempogrant-temporary-login' ),
			'ip_not_allowed' => __( 'IP address not allowed', 'tempogrant-temporary-login' ),
			'not_from_link'  => __( 'Signed in without the access link', 'tempogrant-temporary-login' ),
			'rate_limited'   => __( 'Too many failed attempts from this IP', 'tempogrant-temporary-login' ),
			'wrong_site'     => __( 'Link belongs to another site', 'tempogrant-temporary-login' ),
		);
	}

	/**
	 * Human-readable description of a blocked change.
	 *
	 * Blocked changes are stored with a machine target ("option:default_role",
	 * "screen:options.php", "deactivate:<plugin file>"), so the text can be translated
	 * at display time and entries written by earlier versions read the same way.
	 *
	 * @param string $target Stored target.
	 * @return string
	 */
	public static function blocked_label( $target ) {
		$parts = explode( ':', (string) $target, 2 );
		$type  = $parts[0];
		$name  = isset( $parts[1] ) ? $parts[1] : '';

		if ( 'deactivate' === $type || ( 'option' === $type && in_array( $name, array( 'active_plugins', 'active_sitewide_plugins' ), true ) ) ) {
			return __( 'Tried to deactivate TempoGrant', 'tempogrant-temporary-login' );
		}

		if ( 'screen' === $type ) {
			$screens = array(
				'options.php'    => __( 'Tried to open the screen that edits every site option (options.php)', 'tempogrant-temporary-login' ),
				'site-users.php' => __( 'Tried to manage the users of a network site', 'tempogrant-temporary-login' ),
				'site-new.php'   => __( 'Tried to add a new site to the network', 'tempogrant-temporary-login' ),
			);
			/* translators: %s: admin screen file name. */
			return isset( $screens[ $name ] ) ? $screens[ $name ] : sprintf( __( 'Tried to open a restricted screen (%s)', 'tempogrant-temporary-login' ), $name );
		}

		if ( 'option' === $type ) {
			$options = array(
				'users_can_register' => __( 'Tried to let anyone register', 'tempogrant-temporary-login' ),
				'default_role'       => __( 'Tried to change the default role for new users', 'tempogrant-temporary-login' ),
				'admin_email'        => __( 'Tried to change the administration e-mail address', 'tempogrant-temporary-login' ),
				'new_admin_email'    => __( 'Tried to change the administration e-mail address', 'tempogrant-temporary-login' ),
				Settings::OPTION     => __( 'Tried to change the TempoGrant settings', 'tempogrant-temporary-login' ),
				'sectl_settings'     => __( 'Tried to change the TempoGrant settings', 'tempogrant-temporary-login' ), // Logged by Secure Temporary Login 1.0.x.
				'registration'       => __( 'Tried to change the network registration settings', 'tempogrant-temporary-login' ),
				'add_new_users'      => __( 'Tried to let site administrators add new users', 'tempogrant-temporary-login' ),
				'site_admins'        => __( 'Tried to change the list of Super Admins', 'tempogrant-temporary-login' ),
			);
			if ( isset( $options[ $name ] ) ) {
				return $options[ $name ];
			}
			if ( '_user_roles' === substr( $name, -11 ) ) {
				return __( 'Tried to change the user role definitions', 'tempogrant-temporary-login' );
			}
			/* translators: %s: option name. */
			return sprintf( __( 'Tried to change the protected setting “%s”', 'tempogrant-temporary-login' ), $name );
		}

		return (string) $target;
	}

	/**
	 * Writes a log entry.
	 *
	 * @param string $event Event key.
	 * @param array  $args  { grant_id, user_id, actor_id, blog_id, details (array) }.
	 * @return void
	 */
	public function log( $event, array $args = array() ) {
		global $wpdb;

		$ip = Util::client_ip();
		if ( $ip && $this->settings->get( 'anonymize_ip' ) ) {
			$ip = wp_privacy_anonymize_ip( $ip );
		}

		$details = isset( $args['details'] ) && is_array( $args['details'] ) ? $args['details'] : array();

		$wpdb->insert(
			self::table(),
			array(
				'blog_id'    => isset( $args['blog_id'] ) ? (int) $args['blog_id'] : get_current_blog_id(),
				'grant_id'   => isset( $args['grant_id'] ) ? (int) $args['grant_id'] : 0,
				'user_id'    => isset( $args['user_id'] ) ? (int) $args['user_id'] : 0,
				'actor_id'   => isset( $args['actor_id'] ) ? (int) $args['actor_id'] : get_current_user_id(),
				'event'      => substr( sanitize_key( $event ), 0, 40 ),
				'details'    => $details ? wp_json_encode( $details ) : '',
				'ip'         => (string) $ip,
				'user_agent' => defined( 'WP_CLI' ) && WP_CLI ? 'WP-CLI' : Util::user_agent(),
				'created_at' => time(),
			)
		);

		/**
		 * Fires after a log entry is written.
		 *
		 * @param string $event Event key.
		 * @param array  $args  Arguments.
		 */
		do_action( 'tempogrant_logged', $event, $args );
	}

	/**
	 * Convenience wrapper for grant events.
	 *
	 * @param string $event   Event key.
	 * @param Grant  $grant   Grant.
	 * @param array  $details Details.
	 * @param int    $actor   Actor ID (null = current user).
	 * @return void
	 */
	public function grant_event( $event, Grant $grant, array $details = array(), $actor = null ) {
		$details = array_merge( array( 'name' => $grant->display_name() ), $details );
		$this->log(
			$event,
			array(
				'grant_id' => $grant->id,
				'user_id'  => $grant->user_id,
				'actor_id' => null === $actor ? get_current_user_id() : (int) $actor,
				'blog_id'  => $grant->network ? 0 : $grant->blog_id, // Network activity is shown only on the network screen.
				'details'  => $details,
			)
		);
	}

	/**
	 * Queries log entries.
	 *
	 * @param array $args { blog_id (null=all), grant_id, event, search, per_page, page }.
	 * @return array{items:array,total:int}
	 */
	public function query( array $args ) {
		global $wpdb;
		$args      = wp_parse_args(
			$args,
			array(
				'blog_id'  => get_current_blog_id(),
				'grant_id' => 0,
				'event'    => '',
				'per_page' => 50,
				'page'     => 1,
			)
		);
		$all_sites = null === $args['blog_id'] ? 1 : 0;
		$security  = 'security' === $args['event'] ? 1 : 0;
		$event     = $security ? '' : (string) $args['event'];
		$blog_id   = (int) $args['blog_id'];
		$grant_id  = (int) $args['grant_id'];
		$limit     = max( 1, (int) $args['per_page'] );
		$off       = max( 0, ( (int) $args['page'] - 1 ) * $limit );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE (%d = 1 OR blog_id = %d) AND (%d = 0 OR grant_id = %d) AND (%s = '' OR event = %s)
				AND (%d = 0 OR event IN ('login','login_failed','logout','session_ended','revoked','revoked_all','expired','blocked_change'))",
				self::table(),
				$all_sites,
				$blog_id,
				$grant_id,
				$grant_id,
				$event,
				$event,
				$security
			)
		);
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE (%d = 1 OR blog_id = %d) AND (%d = 0 OR grant_id = %d) AND (%s = '' OR event = %s)
				AND (%d = 0 OR event IN ('login','login_failed','logout','session_ended','revoked','revoked_all','expired','blocked_change'))
				ORDER BY id DESC LIMIT %d OFFSET %d",
				self::table(),
				$all_sites,
				$blog_id,
				$grant_id,
				$grant_id,
				$event,
				$event,
				$security,
				$limit,
				$off
			),
			ARRAY_A
		);

		foreach ( $rows as &$row ) {
			$decoded        = $row['details'] ? json_decode( $row['details'], true ) : array();
			$row['details'] = is_array( $decoded ) ? $decoded : array();
		}
		return array(
			'items' => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Deletes entries older than the retention period.
	 *
	 * @param int|null $blog_id Site ID or null for all.
	 * @return void
	 */
	public function prune( $blog_id ) {
		global $wpdb;
		$days = (int) $this->settings->get( 'log_retention_days' );
		if ( $days < 1 ) {
			return;
		}
		$cutoff = time() - $days * DAY_IN_SECONDS;
		if ( null === $blog_id ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %d LIMIT 5000', self::table(), $cutoff ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE blog_id = %d AND created_at < %d LIMIT 5000', self::table(), $blog_id, $cutoff ) );
		}
	}
}
