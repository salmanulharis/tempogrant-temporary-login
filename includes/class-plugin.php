<?php
/**
 * Plugin container: builds services and registers hooks.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	public $settings;

	/**
	 * Repository.
	 *
	 * @var Grant_Repository
	 */
	public $repo;

	/**
	 * Accounts.
	 *
	 * @var Account_Manager
	 */
	public $accounts;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	public $logger;

	/**
	 * Notifier.
	 *
	 * @var Notifier
	 */
	public $notifier;

	/**
	 * Service.
	 *
	 * @var Grant_Service
	 */
	public $service;

	/**
	 * Guard.
	 *
	 * @var Guard
	 */
	public $guard;

	/**
	 * Early loader (plugins_loaded, priority 1).
	 *
	 * Completes an upgrade from Secure Temporary Login when needed, then boots the plugin
	 * and keeps the old plugin, if it is still active, from booting as well.
	 *
	 * @return void
	 */
	public static function load() {
		wp_cache_add_global_groups( array( Grant_Repository::CACHE_GROUP ) );
		add_action( 'admin_notices', array( Migration::class, 'notices' ) );
		add_action( 'network_admin_notices', array( Migration::class, 'notices' ) );
		add_action( 'admin_post_tempogrant_upgrade', array( Migration::class, 'handle_upgrade_request' ) );
		if ( is_admin() ) {
			// Optional feedback when TempoGrant is deactivated (Plugins screen and its AJAX handler only).
			( new Admin\Deactivation_Feedback() )->register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'tempogrant', CLI\Command::class );
			\WP_CLI::add_command(
				'sectl',
				CLI\Command::class,
				array(
					'shortdesc'     => 'Deprecated alias of `wp tempogrant`.',
					'before_invoke' => static function () {
						\WP_CLI::warning( '`wp sectl` is deprecated. Use `wp tempogrant`.' );
					},
				)
			);
		}
		if ( 'busy' === Migration::state() ) {
			// An approved upgrade is running in another request: neither plugin can enforce access right now.
			Migration::suppress_legacy();
			add_filter( 'determine_current_user', array( Migration::class, 'sign_out_temporary_users' ), 100 );
			return;
		}
		if ( ! Migration::is_ready() ) {
			return; // Secure Temporary Login keeps working until the upgrade can complete.
		}
		Migration::suppress_legacy();
		add_action( 'plugins_loaded', array( self::class, 'boot_on_load' ), 5 );
	}

	/**
	 * Boots the plugin on plugins_loaded (priority 5).
	 *
	 * @return void
	 */
	public static function boot_on_load() {
		self::instance();
	}

	/**
	 * Singleton accessor.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Builds services and registers hooks.
	 *
	 * @return void
	 */
	private function boot() {
		wp_cache_add_global_groups( array( Grant_Repository::CACHE_GROUP ) );
		Compat::register();

		$this->settings = new Settings();
		$this->repo     = new Grant_Repository();
		$this->accounts = new Account_Manager();
		$this->logger   = new Logger( $this->settings );
		$this->notifier = new Notifier( $this->settings );
		$this->service  = new Grant_Service( $this->repo, $this->accounts, $this->logger, $this->settings, $this->notifier );
		$this->guard    = new Guard( $this->repo, $this->service, $this->logger );

		Installer::maybe_upgrade();

		$this->guard->register();
		$this->notifier->register();
		( new Authenticator( $this->repo, $this->service, $this->accounts, $this->logger ) )->register();
		( new Activity_Tracker( $this->guard, $this->logger, $this->settings ) )->register();
		( new Cron( $this->service ) )->register();
		( new Privacy( $this->repo ) )->register();
		( new Rest\Grants_Controller( $this->repo, $this->service ) )->register();
		( new Admin\Admin_Bar( $this->guard, $this->service ) )->register();

		if ( is_admin() ) {
			( new Admin\Admin( $this ) )->register();
		}

		add_action( 'switch_blog', array( $this->settings, 'reset' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'settings_changed' ), 10, 2 );
		add_action( 'before_woocommerce_init', array( Integrations\WooCommerce::class, 'declare_compatibility' ) );
		$woocommerce = new Integrations\WooCommerce();
		if ( did_action( 'woocommerce_loaded' ) ) {
			$woocommerce->register();
		} else {
			add_action( 'woocommerce_loaded', array( $woocommerce, 'register' ) );
		}
	}

	/**
	 * Settings changed (from any context): when link redisplay is switched
	 * off, every stored encrypted link is deleted.
	 *
	 * @param mixed $old_value Old value.
	 * @param mixed $new_value New value.
	 * @return void
	 */
	public function settings_changed( $old_value, $new_value ) {
		$this->settings->reset();
		if ( ! empty( $old_value['store_links'] ) && empty( $new_value['store_links'] ) ) {
			$this->repo->purge_encrypted_tokens();
		}
	}
}
