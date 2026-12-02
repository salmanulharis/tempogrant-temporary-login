<?php
/**
 * Admin screens: Users → Temporary Access.
 *
 * @package SecureTempLogin
 */

namespace SecureTempLogin\Admin;

use SecureTempLogin\Grant;
use SecureTempLogin\Grant_Repository;
use SecureTempLogin\Integrations\Legacy_Importer;
use SecureTempLogin\Plugin;
use SecureTempLogin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin controller.
 */
final class Admin {

	const SLUG = 'secure-temporary-login';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Page hook suffix.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'network_admin_menu', array( $this, 'network_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_sectl_tools', array( $this, 'handle_tools' ) );
		add_filter( 'plugin_action_links_' . SECTL_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . SECTL_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'user_row_actions', array( $this, 'user_row_actions' ), 10, 2 );
		add_filter( 'ms_user_row_actions', array( $this, 'user_row_actions' ), 10, 2 );
		add_filter( 'set_screen_option_sectl_per_page', array( $this, 'save_screen_option' ), 10, 3 );
	}

	/**
	 * Admin URL of the page.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function page_url( array $args = array() ) {
		$base = is_network_admin() ? network_admin_url( 'users.php' ) : admin_url( 'users.php' );
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), $base );
	}

	/**
	 * Site menu.
	 *
	 * @return void
	 */
	public function menu() {
		$this->hook = (string) add_users_page(
			__( 'Temporary Access', 'secure-temporary-login' ),
			__( 'Temporary Access', 'secure-temporary-login' ),
			'sectl_manage',
			self::SLUG,
			array( $this, 'render' )
		);
		add_action( 'load-' . $this->hook, array( $this, 'load' ) );
	}

	/**
	 * Network admin menu (multisite, network-activated).
	 *
	 * @return void
	 */
	public function network_menu() {
		$this->hook = (string) add_submenu_page(
			'users.php',
			__( 'Temporary Access', 'secure-temporary-login' ),
			__( 'Temporary Access', 'secure-temporary-login' ),
			'manage_network_users',
			self::SLUG,
			array( $this, 'render' )
		);
		add_action( 'load-' . $this->hook, array( $this, 'load' ) );
	}

	/**
	 * Settings registration.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'sectl_settings_group',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->plugin->settings, 'sanitize' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);
		add_filter(
			'option_page_capability_sectl_settings_group',
			static function () {
				return 'sectl_manage';
			}
		);
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private function tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'access';
		$tabs = is_network_admin() ? array( 'access', 'activity' ) : array( 'access', 'activity', 'settings' );
		return in_array( $tab, $tabs, true ) ? $tab : 'access';
	}

	/**
	 * Page load: screen options, help, bulk actions.
	 *
	 * @return void
	 */
	public function load() {
		if ( 'access' === $this->tab() ) {
			add_screen_option(
				'per_page',
				array(
					'default' => 20,
					'option'  => 'sectl_per_page',
				)
			);
		}
		$this->help_tabs();
		$this->handle_bulk();
	}

	/**
	 * Saves the per-page screen option.
	 *
	 * @param mixed  $status Status.
	 * @param string $option Option.
	 * @param mixed  $value  Value.
	 * @return mixed
	 */
	public function save_screen_option( $status, $option, $value ) {
		return 'sectl_per_page' === $option ? min( 200, max( 1, (int) $value ) ) : $status;
	}

	/**
	 * Contextual help.
	 *
	 * @return void
	 */
	private function help_tabs() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		$screen->add_help_tab(
			array(
				'id'      => 'sectl-overview',
				'title'   => __( 'Overview', 'secure-temporary-login' ),
				'content' => '<p>' . esc_html__( 'Create a private sign-in link for someone who needs temporary access, such as a developer or support agent. They do not need a password, and access ends automatically when it expires. You can extend, revoke or delete access at any time; revoking signs the person out immediately.', 'secure-temporary-login' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'sectl-access-levels',
				'title'   => __( 'Access levels', 'secure-temporary-login' ),
				'content' => '<p><strong>' . esc_html__( 'Restricted (recommended):', 'secure-temporary-login' ) . '</strong> ' . esc_html__( 'the role’s normal capabilities, except installing, uploading, editing or deleting plugins and themes, activating plugins that are currently inactive (plugins they switched off themselves can be switched back on), running importers, editing files, and posting unfiltered HTML. These are the abilities that allow running arbitrary code or creating accounts.', 'secure-temporary-login' ) . '</p>'
					. '<p><strong>' . esc_html__( 'Full:', 'secure-temporary-login' ) . '</strong> ' . esc_html__( 'every capability of the role. Someone who can install or edit code can bypass any restriction, including this plugin’s safeguards and expiry, for example by planting a backdoor. Only grant full access to people you would trust with your server.', 'secure-temporary-login' ) . '</p>'
					. '<p>' . esc_html__( 'In both levels, temporary users can never manage users, open registration or change the default role, create application passwords or API keys, change their own account, or manage, deactivate or delete this plugin.', 'secure-temporary-login' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'sectl-security',
				'title'   => __( 'Link security', 'secure-temporary-login' ),
				'content' => '<p>' . esc_html__( 'Links contain a 256-bit random token. Only a keyed hash is stored, so a copy of the database alone cannot be used to sign in. By default links are shown only once; you can enable encrypted storage in the settings to copy them again later. The confirmation page stops e-mail scanners and link previews from using up a link.', 'secure-temporary-login' ) . '</p>',
			)
		);
		if ( is_multisite() ) {
			$screen->add_help_tab(
				array(
					'id'      => 'sectl-multisite',
					'title'   => __( 'Multisite', 'secure-temporary-login' ),
					'content' => '<p>' . esc_html__( 'Site administrators see and manage only their own site’s temporary access. Network administrators can grant network-wide Super Admin access from the Network Admin screen. Super Admins bypass most capability checks in WordPress; restrictions are applied with the strongest mechanism core supports, but some core screens check Super Admin status directly. Grant Super Admin access only when it is truly necessary.', 'secure-temporary-login' ) . '</p>',
				)
			);
		}
	}

	/**
	 * Enqueues assets on the plugin page.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_style( 'sectl-admin', SECTL_URL . 'assets/css/admin.css', array(), SECTL_VERSION );
		wp_enqueue_script( 'sectl-admin', SECTL_URL . 'assets/js/admin.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), SECTL_VERSION, true );
		wp_set_script_translations( 'sectl-admin', 'secure-temporary-login', SECTL_DIR . 'languages' );
		wp_localize_script(
			'sectl-admin',
			'sectlAdmin',
			array(
				'path'       => '/secure-temporary-login/v1/grants',
				'network'    => is_network_admin(),
				'storeLinks' => (bool) $this->plugin->settings->get( 'store_links' ),
				'allowNever' => (bool) $this->plugin->settings->get( 'allow_never' ),
				'defaults'   => array(
					'role'           => (string) $this->plugin->settings->get( 'default_role' ),
					'access_mode'    => (string) $this->plugin->settings->get( 'default_access_mode' ),
					'expiry'         => (string) $this->plugin->settings->get( 'default_expiry' ),
					'requireConfirm' => (bool) $this->plugin->settings->get( 'require_confirm' ),
				),
			)
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		if ( current_user_can( 'sectl_manage' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Manage', 'secure-temporary-login' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Users screen: link temporary users to this page and drop the password reset action.
	 *
	 * @param array    $actions Actions.
	 * @param \WP_User $user    User.
	 * @return array
	 */
	public function user_row_actions( $actions, $user ) {
		if ( ! Grant_Repository::is_temporary_user( $user->ID ) ) {
			return $actions;
		}
		unset( $actions['resetpassword'] );
		if ( current_user_can( 'sectl_manage' ) ) {
			$actions['sectl'] = '<a href="' . esc_url( self::page_url( array( 's' => $user->user_login ) ) ) . '">' . esc_html__( 'Temporary access', 'secure-temporary-login' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Handles list table bulk actions.
	 *
	 * @return void
	 */
	private function handle_bulk() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified below before acting.
		$action = isset( $_REQUEST['action'] ) && '-1' !== $_REQUEST['action'] ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( '' === $action && isset( $_REQUEST['action2'] ) && '-1' !== $_REQUEST['action2'] ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['action2'] ) );
		}
		$ids = isset( $_REQUEST['grant'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['grant'] ) ) : array();
		// phpcs:enable
		if ( '' === $action || ! $ids ) {
			return;
		}
		check_admin_referer( 'bulk-grants' );

		$extend = array(
			'extend_1d'  => DAY_IN_SECONDS,
			'extend_7d'  => WEEK_IN_SECONDS,
			'extend_30d' => MONTH_IN_SECONDS,
		);
		$actor  = get_current_user_id();
		$done   = 0;
		$failed = 0;
		foreach ( $ids as $id ) {
			$grant = $this->plugin->repo->get( $id, true );
			if ( ! $grant || ! $this->plugin->service->can_access( $actor, $grant ) ) {
				++$failed;
				continue;
			}
			if ( 'revoke' === $action ) {
				$result = $this->plugin->service->revoke( $grant, $actor );
			} elseif ( 'delete' === $action ) {
				$result = $this->plugin->service->delete( $grant, $actor );
			} elseif ( isset( $extend[ $action ] ) ) {
				$result = Grant::STATUS_REVOKED === $grant->status
					? $this->plugin->service->reactivate( $grant, array( 'by' => $extend[ $action ] ), $actor )
					: $this->plugin->service->extend( $grant, array( 'by' => $extend[ $action ] ), $actor );
			} else {
				return;
			}
			if ( is_wp_error( $result ) ) {
				++$failed;
			} else {
				++$done;
			}
		}

		$messages = array(
			/* translators: %d: number of items. */
			'revoke' => _n( 'Revoked %d access link. Active sessions were signed out.', 'Revoked %d access links. Active sessions were signed out.', $done, 'secure-temporary-login' ),
			/* translators: %d: number of items. */
			'delete' => _n( 'Permanently deleted %d temporary user.', 'Permanently deleted %d temporary users.', $done, 'secure-temporary-login' ),
		);
		/* translators: %d: number of items. */
		$message = isset( $messages[ $action ] ) ? $messages[ $action ] : _n( 'Extended %d access link.', 'Extended %d access links.', $done, 'secure-temporary-login' );
		self::flash( sprintf( $message, $done ), $failed ? 'warning' : 'success' );
		if ( $failed ) {
			/* translators: %d: number of items. */
			self::flash( sprintf( _n( '%d item could not be changed.', '%d items could not be changed.', $failed, 'secure-temporary-login' ), $failed ), 'warning' );
		}

		wp_safe_redirect( remove_query_arg( array( 'action', 'action2', 'grant', '_wpnonce', '_wp_http_referer' ), wp_get_referer() ? wp_get_referer() : self::page_url() ) );
		exit;
	}

	/**
	 * Tools: legacy import and emergency revoke-all.
	 *
	 * @return void
	 */
	public function handle_tools() {
		check_admin_referer( 'sectl_tools' );
		$actor = get_current_user_id();
		if ( ! $this->plugin->service->can_manage( $actor ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'secure-temporary-login' ), '', array( 'response' => 403 ) );
		}
		$tool = isset( $_POST['tool'] ) ? sanitize_key( wp_unslash( $_POST['tool'] ) ) : '';
		$back = isset( $_POST['_back'] ) ? esc_url_raw( wp_unslash( $_POST['_back'] ) ) : self::page_url();

		if ( 'revoke_all' === $tool ) {
			$count = $this->plugin->service->revoke_all( is_multisite() && ! empty( $_POST['network'] ) && is_super_admin() ? null : get_current_blog_id(), $actor );
			if ( is_wp_error( $count ) ) {
				self::flash( $count->get_error_message(), 'error' );
			} else {
				/* translators: %d: number revoked. */
				self::flash( sprintf( _n( 'Emergency revoke complete: %d access link revoked and signed out.', 'Emergency revoke complete: %d access links revoked and signed out.', $count, 'secure-temporary-login' ), $count ), 'success' );
			}
		} elseif ( 'import_legacy' === $tool ) {
			$count = ( new Legacy_Importer() )->import( $actor );
			if ( is_wp_error( $count ) ) {
				self::flash( $count->get_error_message(), 'error' );
			} else {
				/* translators: %d: number imported. */
				self::flash( sprintf( _n( 'Imported %d temporary user. Generate a new link for anyone who still needs access — old links no longer work.', 'Imported %d temporary users. Generate a new link for anyone who still needs access — old links no longer work.', $count, 'secure-temporary-login' ), $count ), 'success' );
			}
		}
		wp_safe_redirect( wp_validate_redirect( $back, self::page_url() ) );
		exit;
	}

	/**
	 * Stores a one-time notice for the current user.
	 *
	 * @param string $message Message.
	 * @param string $type    success|warning|error|info.
	 * @return void
	 */
	public static function flash( $message, $type = 'success' ) {
		$key     = 'sectl_flash_' . get_current_user_id();
		$queue   = get_transient( $key );
		$queue   = is_array( $queue ) ? $queue : array();
		$queue[] = array(
			'message' => (string) $message,
			'type'    => $type,
		);
		set_transient( $key, $queue, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Prints and clears queued notices.
	 *
	 * @return void
	 */
	private function print_flash() {
		$key   = 'sectl_flash_' . get_current_user_id();
		$queue = get_transient( $key );
		if ( ! is_array( $queue ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( $queue as $notice ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice['type'] ), esc_html( $notice['message'] ) );
		}
	}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public function render() {
		$tab     = $this->tab();
		$plugin  = $this->plugin;
		$network = is_network_admin();
		$tabs    = array(
			'access'   => __( 'Access links', 'secure-temporary-login' ),
			'activity' => __( 'Activity log', 'secure-temporary-login' ),
		);
		if ( ! $network ) {
			$tabs['settings'] = __( 'Settings', 'secure-temporary-login' );
		}
		?>
		<div class="wrap sectl-wrap">
			<div class="sectl-header">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Temporary Access', 'secure-temporary-login' ); ?></h1>
				<?php if ( 'access' === $tab ) : ?>
					<button type="button" class="page-title-action sectl-create-button" data-sectl-action="create">
						<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
						<?php esc_html_e( 'Create access link', 'secure-temporary-login' ); ?>
					</button>
				<?php endif; ?>
			</div>
			<hr class="wp-header-end">

			<div id="sectl-notices" aria-live="polite">
				<?php
				$this->print_flash();
				if ( 'settings' === $tab ) {
					settings_errors();
				}
				?>
			</div>

			<nav class="nav-tab-wrapper sectl-tabs" aria-label="<?php esc_attr_e( 'Temporary Access sections', 'secure-temporary-login' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::page_url( 'access' === $key ? array() : array( 'tab' => $key ) ) ); ?>" class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'settings' === $tab ) {
				( new Settings_Page( $plugin ) )->render();
			} elseif ( 'activity' === $tab ) {
				$this->render_activity();
			} else {
				$this->render_access();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Access links tab.
	 *
	 * @return void
	 */
	private function render_access() {
		$plugin  = $this->plugin;
		$network = is_network_admin();
		$blog_id = $network ? null : get_current_blog_id();
		$counts  = $plugin->repo->counts( $blog_id );
		$table   = new Grants_List_Table( $plugin, $counts );
		$table->prepare_items();

		if ( ! $network && Legacy_Importer::pending_user_ids() ) {
			$this->render_legacy_notice();
		}

		if ( 0 === $counts['all'] ) {
			include SECTL_DIR . 'templates/admin/empty-state.php';
		} else {
			include SECTL_DIR . 'templates/admin/summary.php';
			?>
			<form method="get" class="sectl-list-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php
				$table->views();
				$table->search_box( __( 'Search', 'secure-temporary-login' ), 'sectl-search' );
				$table->display();
				?>
			</form>
			<?php
		}
		include SECTL_DIR . 'templates/admin/dialogs.php';
	}

	/**
	 * Notice offering to import legacy users.
	 *
	 * @return void
	 */
	private function render_legacy_notice() {
		$count = count( Legacy_Importer::pending_user_ids() );
		?>
		<div class="notice notice-info sectl-legacy-notice">
			<p>
				<?php
				/* translators: %d: number of users. */
				echo esc_html( sprintf( _n( 'Found %d temporary user created by “Temporary Login Without Password”.', 'Found %d temporary users created by “Temporary Login Without Password”.', $count, 'secure-temporary-login' ), $count ) );
				?>
				<?php if ( ! Legacy_Importer::actor_may_import( get_current_user_id() ) ) : ?>
					<?php esc_html_e( 'A network administrator can import them.', 'secure-temporary-login' ); ?>
				<?php elseif ( Legacy_Importer::legacy_active() ) : ?>
					<?php esc_html_e( 'Deactivate that plugin, then import them here.', 'secure-temporary-login' ); ?>
				<?php endif; ?>
			</p>
			<?php if ( ! Legacy_Importer::legacy_active() && Legacy_Importer::actor_may_import( get_current_user_id() ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'sectl_tools' ); ?>
					<input type="hidden" name="action" value="sectl_tools">
					<input type="hidden" name="tool" value="import_legacy">
					<input type="hidden" name="_back" value="<?php echo esc_url( self::page_url() ); ?>">
					<p><button type="submit" class="button"><?php esc_html_e( 'Import them now', 'secure-temporary-login' ); ?></button>
					<span class="description"><?php esc_html_e( 'Their old links stop working; you can generate new ones afterwards.', 'secure-temporary-login' ); ?></span></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Activity tab.
	 *
	 * @return void
	 */
	private function render_activity() {
		$table = new Log_List_Table( $this->plugin );
		$table->prepare_items();
		?>
		<form method="get" class="sectl-list-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<input type="hidden" name="tab" value="activity">
			<?php $table->display(); ?>
		</form>
		<?php
	}
}
