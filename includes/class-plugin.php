<?php
/**
 * Plugin container: builds services and registers hooks.
 *
 * @package SecureTempLogin
 */

namespace SecureTempLogin;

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

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'sectl', CLI\Command::class );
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
