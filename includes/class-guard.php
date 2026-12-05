<?php
/**
 * Runtime enforcement for temporary users.
 *
 * - Validates every authenticated request (cookie, REST, AJAX) against the grant.
 * - Restricts capabilities through `map_meta_cap`. Returning `do_not_allow`
 *   is the only mechanism core honours for multisite super admins too.
 * - Blocks every other way to authenticate: passwords, password reset,
 *   application passwords and XML-RPC.
 * - Protects this plugin from being deactivated, deleted or edited by
 *   temporary users.
 *
 * Note: capability filtering cannot sandbox code execution. A temporary user
 * with "full" access can install or edit code and could therefore bypass these
 * safeguards; this is why restricted access is the default.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Guard.
 */
final class Guard {

	/**
	 * User meta: plugins a temporary user deactivated (and may re-activate).
	 */
	const DEACTIVATED_META = '_tempogrant_deactivated_plugins';

	/**
	 * Session information key set when a session starts from an access link.
	 */
	const SESSION_KEY = 'tempogrant_grant';

	/**
	 * Users refused during this request.
	 *
	 * @var array<int,bool>
	 */
	private $rejected = array();

	/**
	 * Repository.
	 *
	 * @var Grant_Repository
	 */
	private $repo;

	/**
	 * Service.
	 *
	 * @var Grant_Service
	 */
	private $service;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Re-entrancy flag for determine_current_user.
	 *
	 * @var bool
	 */
	private $checking = false;

	/**
	 * Per-request grant cache: user ID => Grant|false.
	 *
	 * @var array
	 */
	private $cache = array();

	/**
	 * Constructor.
	 *
	 * @param Grant_Repository $repo    Repository.
	 * @param Grant_Service    $service Service.
	 * @param Logger           $logger  Logger.
	 */
	public function __construct( Grant_Repository $repo, Grant_Service $service, Logger $logger ) {
		$this->repo    = $repo;
		$this->service = $service;
		$this->logger  = $logger;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'determine_current_user', array( $this, 'validate_current_user' ), 100 );
		add_action( 'auth_redirect', array( $this, 'validate_admin_request' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 100, 4 );

		add_filter( 'wp_authenticate_user', array( $this, 'block_password_login' ), 100 );
		add_filter( 'authenticate', array( $this, 'block_other_authentication' ), 100 );
		add_filter( 'allow_password_reset', array( $this, 'block_password_reset' ), 100, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( $this, 'block_application_passwords' ), 100, 2 );
		add_filter( 'auth_cookie_expiration', array( $this, 'cap_cookie_lifetime' ), 100, 2 );
		add_action( 'user_profile_update_errors', array( $this, 'protect_account_fields' ), 10, 3 );

		add_action( 'delete_plugin', array( $this, 'protect_plugin_delete' ) );
		add_action( 'deactivate_plugin', array( $this, 'protect_plugin_deactivate' ), 1 );
		add_action( 'deactivated_plugin', array( $this, 'remember_deactivated_plugin' ) );
		add_filter( 'network_admin_plugin_action_links_' . TEMPOGRANT_BASENAME, array( $this, 'hide_deactivate_link' ) );
		add_filter( 'plugin_action_links_' . TEMPOGRANT_BASENAME, array( $this, 'hide_deactivate_link' ) );
		add_action( 'load-plugin-editor.php', array( $this, 'protect_plugin_editor' ) );
		add_action( 'wp_ajax_edit-theme-plugin-file', array( $this, 'protect_plugin_editor' ), 1 );
		add_action( 'admin_menu', array( $this, 'hide_profile_menu' ), 999 );

		// Settings that could create permanent access or disable this plugin's enforcement.
		add_action( 'load-options.php', array( $this, 'protect_all_options_screen' ) );
		add_filter( 'pre_update_option', array( $this, 'protect_site_option_write' ), 999, 3 );
		add_action( 'admin_notices', array( $this, 'explain_locked_settings' ) );
		foreach ( self::protected_site_options() as $option ) {
			add_filter( 'pre_update_site_option_' . $option, array( $this, 'protect_option' ), 999, 3 );
		}
		add_filter( 'pre_update_option_active_plugins', array( $this, 'keep_plugin_active' ), 999, 2 );
		add_filter( 'pre_update_site_option_active_sitewide_plugins', array( $this, 'keep_plugin_network_active' ), 999, 2 );

		// Network screens that create users or add them to sites (Super Admin access).
		add_action( 'load-site-users.php', array( $this, 'deny_screen' ) );
		add_action( 'load-site-new.php', array( $this, 'deny_screen' ) );

		add_action( 'delete_user', array( $this, 'on_user_deleted' ) );
		add_action( 'wpmu_delete_user', array( $this, 'on_user_deleted' ) );
		add_action( 'remove_user_from_blog', array( $this, 'on_user_removed_from_site' ), 10, 2 );

		foreach ( array( 'tempogrant_grant_updated', 'tempogrant_grant_extended', 'tempogrant_grant_revoked', 'tempogrant_grant_reactivated', 'tempogrant_grant_expired', 'tempogrant_grant_deleted', 'tempogrant_grant_regenerated' ) as $hook ) {
			add_action( $hook, array( $this, 'flush' ) );
		}
	}

	/**
	 * Capabilities no temporary user ever receives (any role, any access level).
	 *
	 * @return string[]
	 */
	public static function guardrail_caps() {
		$caps = array(
			'tempogrant_manage',
			'create_users',
			'add_users',
			'edit_users',
			'edit_user',
			'delete_users',
			'delete_user',
			'remove_users',
			'remove_user',
			'promote_users',
			'promote_user',
			'manage_network_users',
			'create_customers',
			'create_app_password',
			'list_app_passwords',
			'read_app_password',
			'edit_app_password',
			'delete_app_passwords',
			'delete_app_password',
		);

		/**
		 * Filters capabilities that are always denied to temporary users.
		 *
		 * @param string[] $caps Capabilities.
		 */
		return (array) apply_filters( 'tempogrant_guardrail_capabilities', $caps );
	}

	/**
	 * Additional capabilities denied in Restricted mode (code execution and
	 * persistence vectors).
	 *
	 * @return string[]
	 */
	public static function restricted_caps() {
		$caps = array(
			'install_plugins',
			'upload_plugins',
			'delete_plugins',
			'edit_plugins',
			'install_themes',
			'upload_themes',
			'delete_themes',
			'edit_themes',
			'edit_files',
			'unfiltered_html',
			'unfiltered_upload',
			'import', // Importers can create users and side-load files.
			'switch_themes', // Activating an installed but inactive theme runs its code.
			'export_others_personal_data',
			'erase_others_personal_data', // Could wipe the activity log entries of temporary access.
		);

		/**
		 * Filters capabilities denied to temporary users with restricted access.
		 *
		 * @param string[] $caps Capabilities.
		 */
		return (array) apply_filters( 'tempogrant_restricted_capabilities', $caps );
	}

	/**
	 * Site options temporary users may never change: they control who can create
	 * accounts with which role, role definitions, the site recovery address, and
	 * this plugin's own settings.
	 *
	 * @return string[]
	 */
	public static function protected_options() {
		$options = array( 'users_can_register', 'default_role', 'admin_email', 'new_admin_email', Settings::OPTION );

		/**
		 * Filters options that temporary users cannot change.
		 *
		 * @param string[] $options Option names.
		 */
		return (array) apply_filters( 'tempogrant_protected_options', $options );
	}

	/**
	 * Network options temporary users may never change (multisite).
	 *
	 * @return string[]
	 */
	public static function protected_site_options() {
		/**
		 * Filters network options that temporary users cannot change.
		 *
		 * @param string[] $options Network option names.
		 */
		return (array) apply_filters( 'tempogrant_protected_site_options', array( 'registration', 'add_new_users', 'site_admins', 'admin_email', 'new_admin_email' ) );
	}

	/**
	 * Tells temporary users which settings on the current screen they cannot change, so a
	 * "Settings saved" message is not misleading.
	 *
	 * @return void
	 */
	public function explain_locked_settings() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! $this->current_is_temporary() ) {
			return;
		}
		$locked = array(
			'options-general'  => __( 'Membership (anyone can register), New User Default Role and Administration Email Address', 'tempogrant-temporary-login' ),
			'settings-network' => __( 'Registration settings and the Network Admin Email', 'tempogrant-temporary-login' ),
		);
		if ( isset( $locked[ $screen->id ] ) ) {
			/* translators: %s: list of settings. */
			printf( '<div class="notice notice-info is-dismissible"><p>%s</p></div>', esc_html( sprintf( __( 'You are using temporary access. These settings stay unchanged even if you save them: %s.', 'tempogrant-temporary-login' ), $locked[ $screen->id ] ) ) );
		}
	}

	/**
	 * Generic option-write guard (covers every site, including writes made after
	 * switch_to_blog(), and every site's "{prefix}user_roles" role definitions).
	 *
	 * @param mixed  $value     New value.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Old value.
	 * @return mixed
	 */
	public function protect_site_option_write( $value, $option, $old_value ) {
		$protected = in_array( $option, self::protected_options(), true ) || '_user_roles' === substr( (string) $option, -11 );
		return $protected ? $this->protect_option( $value, $old_value, $option ) : $value;
	}

	/**
	 * Keeps the previous value of a protected option when a temporary user changes it.
	 *
	 * @param mixed  $value     New value.
	 * @param mixed  $old_value Old value.
	 * @param string $option    Option name.
	 * @return mixed
	 */
	public function protect_option( $value, $old_value, $option ) {
		if ( $value === $old_value || ! $this->current_is_temporary() ) {
			return $value;
		}
		$this->log_blocked( 'option:' . $option );
		return $old_value;
	}

	/**
	 * Temporary users may deactivate other plugins but never this one.
	 *
	 * @param mixed $value     New active plugins.
	 * @param mixed $old_value Old active plugins.
	 * @return mixed
	 */
	public function keep_plugin_active( $value, $old_value ) {
		if ( $this->current_is_temporary() && is_array( $old_value ) && in_array( TEMPOGRANT_BASENAME, $old_value, true ) && ! in_array( TEMPOGRANT_BASENAME, (array) $value, true ) ) {
			$value   = is_array( $value ) ? $value : array();
			$value[] = TEMPOGRANT_BASENAME;
			$this->log_blocked( 'option:active_plugins' );
		}
		return $value;
	}

	/**
	 * Network-activated variant of keep_plugin_active().
	 *
	 * @param mixed $value     New network active plugins.
	 * @param mixed $old_value Old network active plugins.
	 * @return mixed
	 */
	public function keep_plugin_network_active( $value, $old_value ) {
		if ( $this->current_is_temporary() && is_array( $old_value ) && isset( $old_value[ TEMPOGRANT_BASENAME ] ) && ! isset( ( (array) $value )[ TEMPOGRANT_BASENAME ] ) ) {
			$value                        = is_array( $value ) ? $value : array();
			$value[ TEMPOGRANT_BASENAME ] = $old_value[ TEMPOGRANT_BASENAME ];
			$this->log_blocked( 'option:active_sitewide_plugins' );
		}
		return $value;
	}

	/**
	 * Blocks the raw "All options" screen (options.php without a registered settings page),
	 * which can write any option, for temporary users.
	 *
	 * @return void
	 */
	public function protect_all_options_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only check that only ever denies access.
		$page = isset( $_POST['option_page'] ) ? sanitize_key( wp_unslash( $_POST['option_page'] ) ) : '';
		if ( $this->current_is_temporary() && ( '' === $page || 'options' === $page ) ) {
			$this->deny_screen();
		}
	}

	/**
	 * Denies the current admin screen to temporary users.
	 *
	 * @return void
	 */
	public function deny_screen() {
		if ( $this->current_is_temporary() ) {
			$this->log_blocked( 'screen:' . ( isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '' ) );
			wp_die( esc_html__( 'Temporary users cannot access this screen.', 'tempogrant-temporary-login' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Records a blocked attempt once per request and target.
	 *
	 * @param string $target What was blocked.
	 * @return void
	 */
	private function log_blocked( $target ) {
		static $seen = array();
		$grant       = $this->grant_for_user( get_current_user_id() );
		if ( ! $grant || isset( $seen[ $target ] ) ) {
			return;
		}
		$seen[ $target ] = true;
		$this->logger->grant_event( 'blocked_change', $grant, array( 'summary' => $target ), $grant->user_id );
	}

	/**
	 * Grant of a temporary user (per-request cache).
	 *
	 * @param int $user_id User ID.
	 * @return Grant|null
	 */
	public function grant_for_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! array_key_exists( $user_id, $this->cache ) ) {
			$grant                   = $this->repo->get_by_user( $user_id, true );
			$this->cache[ $user_id ] = $grant ? $grant : false;
		}
		return $this->cache[ $user_id ] ? $this->cache[ $user_id ] : null;
	}

	/**
	 * Valid grant of the current user, if the current user is a temporary user.
	 *
	 * @return Grant|null
	 */
	public function current_grant() {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! Grant_Repository::is_temporary_user( $user_id ) ) {
			return null;
		}
		$grant = $this->grant_for_user( $user_id );
		return ( $grant && $grant->is_session_valid() ) ? $grant : null;
	}

	/**
	 * Clears the per-request cache.
	 *
	 * @return void
	 */
	public function flush() {
		$this->cache = array();
	}

	/**
	 * Rejects authenticated requests of temporary users whose access is no longer valid.
	 *
	 * @param int|false $user_id Resolved user ID.
	 * @return int|false
	 */
	public function validate_current_user( $user_id ) {
		if ( ! $user_id || $this->checking || ! Grant_Repository::is_temporary_user( (int) $user_id ) ) {
			return $user_id;
		}
		if ( isset( $this->rejected[ (int) $user_id ] ) ) {
			return 0; // Already refused in this request (clearing cookies can resolve the user again).
		}
		$this->checking = true;
		$reason         = $this->session_problem( (int) $user_id );
		$this->checking = false;

		if ( '' === $reason ) {
			self::clear_email( (int) $user_id );
			return $user_id;
		}
		$this->rejected[ (int) $user_id ] = true;
		$this->end_request_session( (int) $user_id, $reason );
		return 0;
	}

	/**
	 * Same check for wp-admin, where auth_redirect() validates the cookie directly.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function validate_admin_request( $user_id ) {
		if ( Grant_Repository::is_temporary_user( (int) $user_id ) ) {
			$reason = $this->session_problem( (int) $user_id );
			if ( '' !== $reason ) {
				$this->end_request_session( (int) $user_id, $reason );
			}
		}
	}

	/**
	 * Why the session of a temporary user must end, or '' if it is valid.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private function session_problem( $user_id ) {
		$grant = $this->repo->get_by_user( $user_id, true ); // Fresh read: never trust a possibly stale persistent cache for access decisions.
		if ( ! $grant ) {
			return 'orphaned';
		}
		if ( ! $grant->is_session_valid() ) {
			if ( Grant::STATUS_ACTIVE === $grant->status && $grant->is_time_expired() ) {
				$this->service->expire( $grant );
			}
			return Grant::STATUS_REVOKED === $grant->status ? 'revoked' : 'expired';
		}
		if ( ! $grant->ip_allowed( Util::client_ip() ) ) {
			if ( ! get_transient( 'tempogrant_ipblk_' . $grant->id ) ) {
				set_transient( 'tempogrant_ipblk_' . $grant->id, 1, 10 * MINUTE_IN_SECONDS );
				$this->logger->grant_event( 'session_ended', $grant, array( 'reason' => 'ip_not_allowed' ), $grant->user_id );
			}
			return 'ip_not_allowed';
		}
		if ( ! self::session_from_link( $user_id ) ) {
			if ( ! get_transient( 'tempogrant_nolink_' . $grant->id ) ) {
				set_transient( 'tempogrant_nolink_' . $grant->id, 1, 10 * MINUTE_IN_SECONDS );
				$this->logger->grant_event( 'session_ended', $grant, array( 'reason' => 'not_from_link' ), $grant->user_id );
			}
			\WP_Session_Tokens::get_instance( $user_id )->destroy( wp_get_session_token() );
			return 'not_from_link';
		}
		return '';
	}

	/**
	 * Whether the current session of a temporary user was started by an access link.
	 *
	 * Password sign-in is blocked wherever TempoGrant runs, but on multisite a password could be set
	 * through a site where it is not active; such sessions are rejected here. Sessions that existed
	 * before an upgrade from Secure Temporary Login (which did not tag sessions) remain valid.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function session_from_link( $user_id ) {
		$token = wp_get_session_token();
		if ( '' === $token ) {
			return true; // No cookie session (e.g. WP-CLI); other paths are blocked separately.
		}
		$session = \WP_Session_Tokens::get_instance( (int) $user_id )->get( $token );
		if ( ! is_array( $session ) ) {
			return false;
		}
		if ( ! empty( $session[ self::SESSION_KEY ] ) ) {
			return true;
		}
		$record = get_site_option( Migration::STATE_OPTION, array() );
		$since  = is_array( $record ) && isset( $record['finished'] ) ? (int) $record['finished'] : 0;
		return $since > 0 && isset( $session['login'] ) && (int) $session['login'] <= $since;
	}

	/**
	 * Temporary accounts never keep an e-mail address (it would enable password resets).
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private static function clear_email( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user && '' !== (string) $user->user_email ) {
			global $wpdb;
			$wpdb->update( $wpdb->users, array( 'user_email' => '' ), array( 'ID' => $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Avoids user-update hooks; cache cleared below.
			clean_user_cache( $user_id );
		}
	}

	/**
	 * Clears the auth cookie and, for wp-admin page loads, shows a clear message.
	 *
	 * @param int    $user_id User ID.
	 * @param string $reason  Reason.
	 * @return void
	 */
	private function end_request_session( $user_id, $reason ) {
		if ( ! headers_sent() ) {
			wp_clear_auth_cookie();
		}
		$is_page = is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! Util::is_rest_request()
			&& isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD'];

		if ( $is_page && ! headers_sent() ) {
			wp_safe_redirect( add_query_arg( 'tempogrant_notice', 'ip_not_allowed' === $reason ? 'ip' : 'ended', home_url( '/' ) ) );
			exit;
		}
	}

	/**
	 * Capability restrictions.
	 *
	 * @param string[] $caps    Primitive caps required.
	 * @param string   $cap     Capability checked.
	 * @param int      $user_id User ID.
	 * @param array    $args    Extra args.
	 * @return string[]
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		$is_temp = $user_id && Grant_Repository::is_temporary_user( (int) $user_id );

		if ( 'tempogrant_manage' === $cap ) {
			/**
			 * Filters the capability required to manage temporary access.
			 *
			 * @param string $capability Capability. Default 'manage_options'.
			 */
			return $is_temp ? array( 'do_not_allow' ) : array( (string) apply_filters( 'tempogrant_manage_capability', 'manage_options' ) );
		}

		if ( ! $is_temp ) {
			return $caps;
		}

		$grant  = $this->grant_for_user( (int) $user_id );
		$denied = self::guardrail_caps();
		if ( ! $grant || ! $grant->is_full_access() ) {
			$denied = array_merge( $denied, self::restricted_caps() );
		}

		if ( in_array( $cap, $denied, true ) || array_intersect( (array) $caps, $denied ) ) {
			return array( 'do_not_allow' );
		}

		if ( 'deactivate_plugin' === $cap && isset( $args[0] ) && TEMPOGRANT_BASENAME === $args[0] ) {
			return array( 'do_not_allow' );
		}

		// Restricted access may switch plugins off and back on (conflict testing), but may not
		// activate dormant plugins: an installed-but-inactive file manager, code snippet or role
		// editor plugin would otherwise turn restricted access into code execution or user creation.
		if ( 'activate_plugin' === $cap && ( ! $grant || ! $grant->is_full_access() ) ) {
			$plugin = isset( $args[0] ) ? (string) $args[0] : '';
			if ( ! in_array( $plugin, self::reactivatable_plugins( (int) $user_id ), true ) ) {
				return array( 'do_not_allow' );
			}
		}

		return $caps;
	}

	/**
	 * Plugins this temporary user deactivated and may therefore activate again.
	 *
	 * @param int $user_id User ID.
	 * @return string[]
	 */
	public static function reactivatable_plugins( $user_id ) {
		$list = get_user_meta( (int) $user_id, self::DEACTIVATED_META, true );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}

	/**
	 * Remembers plugins a temporary user deactivates so they can switch them back on.
	 *
	 * @param string $plugin Plugin file.
	 * @return void
	 */
	public function remember_deactivated_plugin( $plugin ) {
		$user_id = get_current_user_id();
		if ( ! $this->current_is_temporary() ) {
			return;
		}
		$list = self::reactivatable_plugins( $user_id );
		if ( ! in_array( (string) $plugin, $list, true ) ) {
			$list[] = (string) $plugin;
			update_user_meta( $user_id, self::DEACTIVATED_META, $list );
		}
	}

	/**
	 * Active plugins known to let administrators run code, edit files, or change roles and users,
	 * which restricted access cannot contain. Shown as a warning when granting administrator access.
	 *
	 * @return string[] Plugin names.
	 */
	public static function risky_active_plugins() {
		/**
		 * Filters plugin folder slugs considered able to bypass restricted access when active.
		 *
		 * @param string[] $slugs Plugin directory names.
		 */
		$slugs = (array) apply_filters( 'tempogrant_risky_plugins', array( 'code-snippets', 'insert-headers-and-footers', 'insert-php-code-snippet', 'php-code-widget', 'wp-file-manager', 'file-manager-advanced', 'filester', 'user-role-editor', 'members', 'capability-manager-enhanced', 'adminimize', 'wp-phpmyadmin-extension', 'advanced-database-cleaner', 'user-switching' ) );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$names = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( in_array( dirname( $file ), $slugs, true ) && ( is_plugin_active( $file ) || is_plugin_active_for_network( $file ) ) ) {
				$names[] = $data['Name'];
			}
		}
		return $names;
	}

	/**
	 * Blocks username/password login for temporary accounts.
	 *
	 * @param WP_User|WP_Error $user User.
	 * @return WP_User|WP_Error
	 */
	public function block_password_login( $user ) {
		if ( $user instanceof WP_User && Grant_Repository::is_temporary_user( $user->ID ) ) {
			return new WP_Error( 'tempogrant_link_only', __( 'This account can only sign in with its temporary access link.', 'tempogrant-temporary-login' ) );
		}
		return $user;
	}

	/**
	 * Blocks application passwords, XML-RPC and any other `authenticate` path.
	 *
	 * @param WP_User|WP_Error|null $user User.
	 * @return WP_User|WP_Error|null
	 */
	public function block_other_authentication( $user ) {
		return $this->block_password_login( $user );
	}

	/**
	 * Disables password resets for temporary accounts.
	 *
	 * @param bool $allow   Allow.
	 * @param int  $user_id User ID.
	 * @return bool
	 */
	public function block_password_reset( $allow, $user_id ) {
		return Grant_Repository::is_temporary_user( (int) $user_id ) ? false : $allow;
	}

	/**
	 * Disables application passwords for temporary accounts.
	 *
	 * @param bool    $available Available.
	 * @param WP_User $user      User.
	 * @return bool
	 */
	public function block_application_passwords( $available, $user ) {
		return ( $user instanceof WP_User && Grant_Repository::is_temporary_user( $user->ID ) ) ? false : $available;
	}

	/**
	 * Never lets an auth cookie outlive the grant.
	 *
	 * @param int $length  Cookie lifetime.
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function cap_cookie_lifetime( $length, $user_id ) {
		if ( ! Grant_Repository::is_temporary_user( (int) $user_id ) ) {
			return $length;
		}
		$grant = $this->repo->get_by_user( (int) $user_id, true );
		if ( $grant && $grant->expires_at > 0 ) {
			return (int) max( MINUTE_IN_SECONDS, min( (int) $length, $grant->expires_at - time() ) );
		}
		return $length;
	}

	/**
	 * Prevents adding an e-mail address or password to a temporary account, which
	 * could otherwise be used to regain access through the password reset flow.
	 *
	 * @param WP_Error $errors Errors.
	 * @param bool     $update Update.
	 * @param object   $user   User data.
	 * @return void
	 */
	public function protect_account_fields( $errors, $update, $user ) {
		if ( ! $update || empty( $user->ID ) || ! Grant_Repository::is_temporary_user( (int) $user->ID ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core verified the nonce before this hook.
		if ( ! empty( $user->user_email ) || ! empty( $_POST['pass1'] ) ) {
			$errors->add( 'tempogrant_locked', __( 'Temporary accounts cannot have an e-mail address or password. Manage this person under Users → Temporary Access.', 'tempogrant-temporary-login' ) );
		}
	}

	/**
	 * Stops temporary users from deleting this plugin.
	 *
	 * @param string $plugin_file Plugin file.
	 * @return void
	 */
	public function protect_plugin_delete( $plugin_file ) {
		if ( TEMPOGRANT_BASENAME === $plugin_file && $this->current_is_temporary() ) {
			wp_die( esc_html__( 'Temporary users cannot delete this plugin.', 'tempogrant-temporary-login' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Stops temporary users from deactivating this plugin through any path (including
	 * network bulk actions, which core does not check per plugin).
	 *
	 * @param string $plugin_file Plugin file.
	 * @return void
	 */
	public function protect_plugin_deactivate( $plugin_file ) {
		if ( TEMPOGRANT_BASENAME === $plugin_file && $this->current_is_temporary() ) {
			$this->log_blocked( 'deactivate:' . $plugin_file );
			wp_die( esc_html__( 'Temporary users cannot deactivate this plugin.', 'tempogrant-temporary-login' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Hides the Deactivate/Delete links of this plugin from temporary users.
	 *
	 * @param array $actions Action links.
	 * @return array
	 */
	public function hide_deactivate_link( $actions ) {
		if ( $this->current_is_temporary() ) {
			unset( $actions['deactivate'], $actions['delete'] );
		}
		return $actions;
	}

	/**
	 * Stops temporary users (full access) from editing this plugin's files.
	 *
	 * @return void
	 */
	public function protect_plugin_editor() {
		if ( ! $this->current_is_temporary() ) {
			return;
		}
		$dir = dirname( TEMPOGRANT_BASENAME ) . '/';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only check that only ever denies access.
		$plugin = isset( $_REQUEST['plugin'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['plugin'] ) ) : '';
		$file   = isset( $_REQUEST['file'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['file'] ) ) : '';
		// phpcs:enable
		if ( 0 === strpos( $plugin, $dir ) || 0 === strpos( $file, $dir ) ) {
			wp_die( esc_html__( 'Temporary users cannot edit this plugin.', 'tempogrant-temporary-login' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Removes the Profile screen for temporary users (they cannot edit their account).
	 *
	 * @return void
	 */
	public function hide_profile_menu() {
		if ( $this->current_is_temporary() ) {
			remove_menu_page( 'profile.php' );
			remove_submenu_page( 'users.php', 'profile.php' );
		}
	}

	/**
	 * Removes the grant when an administrator deletes the account elsewhere.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function on_user_deleted( $user_id ) {
		$grant = $this->repo->get_by_user( (int) $user_id, true );
		if ( $grant ) {
			$this->repo->delete( $grant->id );
			$this->logger->grant_event( 'deleted', $grant, array( 'external' => true ) );
		}
	}

	/**
	 * Revokes the grant when the account is removed from its site elsewhere.
	 *
	 * @param int $user_id User ID.
	 * @param int $blog_id Site ID.
	 * @return void
	 */
	public function on_user_removed_from_site( $user_id, $blog_id ) {
		$grant = $this->repo->get_by_user( (int) $user_id, true );
		if ( $grant && ! $grant->network && (int) $grant->blog_id === (int) $blog_id && Grant::STATUS_ACTIVE === $grant->status ) {
			$this->repo->update(
				$grant->id,
				array(
					'status'   => Grant::STATUS_REVOKED,
					'ended_at' => time(),
				)
			);
			\WP_Session_Tokens::get_instance( (int) $user_id )->destroy_all();
			$this->logger->grant_event( 'revoked', $grant, array( 'external' => true ) );
		}
	}

	/**
	 * Is the current user a temporary user?
	 *
	 * @return bool
	 */
	private function current_is_temporary() {
		return Grant_Repository::is_temporary_user( get_current_user_id() );
	}
}
