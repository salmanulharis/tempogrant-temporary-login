<?php
/**
 * Admin screens: Users → Temporary Access.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Admin;

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Grant_Repository;
use TempoGrant\TemporaryLogin\Integrations\Legacy_Importer;
use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin controller.
 */
final class Admin {

	const SLUG = 'tempogrant-temporary-login';

	/**
	 * Page slug used by Secure Temporary Login 1.0.x.
	 */
	const LEGACY_SLUG = 'secure-temporary-login';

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
		add_action( 'admin_page_access_denied', array( $this, 'redirect_legacy_page' ) ); // Unknown page slugs are rejected before admin_init.
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_tempogrant_tools', array( $this, 'handle_tools' ) );
		add_filter( 'plugin_action_links_' . TEMPOGRANT_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . TEMPOGRANT_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'user_row_actions', array( $this, 'user_row_actions' ), 10, 2 );
		add_filter( 'ms_user_row_actions', array( $this, 'user_row_actions' ), 10, 2 );
		add_filter( 'set_screen_option_tempogrant_per_page', array( $this, 'save_screen_option' ), 10, 3 );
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
	 * Bookmarks and e-mails from Secure Temporary Login 1.0.x point at the page's old slug.
	 *
	 * @return void
	 */
	public function redirect_legacy_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect to the same screen.
		if ( ! isset( $_GET['page'] ) || self::LEGACY_SLUG !== $_GET['page'] ) {
			return;
		}
		$args = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		unset( $args['page'] );
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	/**
	 * Site menu.
	 *
	 * @return void
	 */
	public function menu() {
		$this->hook = (string) add_users_page(
			__( 'Temporary Access', 'tempogrant-temporary-login' ),
			__( 'Temporary Access', 'tempogrant-temporary-login' ),
			'tempogrant_manage',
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
			__( 'Temporary Access', 'tempogrant-temporary-login' ),
			__( 'Temporary Access', 'tempogrant-temporary-login' ),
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
			'tempogrant_settings_group',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->plugin->settings, 'sanitize' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);
		add_filter(
			'option_page_capability_tempogrant_settings_group',
			static function () {
				return 'tempogrant_manage';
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
					'option'  => 'tempogrant_per_page',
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
		return 'tempogrant_per_page' === $option ? min( 200, max( 1, (int) $value ) ) : $status;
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
				'id'      => 'tempogrant-overview',
				'title'   => __( 'Overview', 'tempogrant-temporary-login' ),
				'content' => '<p>' . esc_html__( 'Create a private sign-in link for someone who needs temporary access, such as a developer or support agent. They do not need a password, and access ends automatically when it expires. You can extend, revoke or delete access at any time; revoking signs the person out immediately.', 'tempogrant-temporary-login' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'tempogrant-access-levels',
				'title'   => __( 'Access levels', 'tempogrant-temporary-login' ),
				'content' => '<p><strong>' . esc_html__( 'Restricted (recommended):', 'tempogrant-temporary-login' ) . '</strong> ' . esc_html__( 'the role’s normal capabilities, except installing, uploading, editing or deleting plugins and themes, activating plugins that are currently inactive (plugins they switched off themselves can be switched back on), running importers, editing files, and posting unfiltered HTML. These are the abilities that allow running arbitrary code or creating accounts.', 'tempogrant-temporary-login' ) . '</p>'
					. '<p><strong>' . esc_html__( 'Full:', 'tempogrant-temporary-login' ) . '</strong> ' . esc_html__( 'every capability of the role. Someone who can install or edit code can bypass any restriction, including this plugin’s safeguards and expiry, for example by planting a backdoor. Only grant full access to people you would trust with your server.', 'tempogrant-temporary-login' ) . '</p>'
					. '<p>' . esc_html__( 'In both levels, temporary users can never manage users, open registration or change the default role, create application passwords or API keys, change their own account, or manage, deactivate or delete this plugin.', 'tempogrant-temporary-login' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'tempogrant-security',
				'title'   => __( 'Link security', 'tempogrant-temporary-login' ),
				'content' => '<p>' . esc_html__( 'Links contain a 256-bit random token. Only a keyed hash is stored, so a copy of the database alone cannot be used to sign in. By default links are shown only once; you can enable encrypted storage in the settings to copy them again later. The confirmation page stops e-mail scanners and link previews from using up a link.', 'tempogrant-temporary-login' ) . '</p>',
			)
		);
		if ( is_multisite() ) {
			$screen->add_help_tab(
				array(
					'id'      => 'tempogrant-multisite',
					'title'   => __( 'Multisite', 'tempogrant-temporary-login' ),
					'content' => '<p>' . esc_html__( 'Site administrators see and manage only their own site’s temporary access. Network administrators can grant network-wide Super Admin access from the Network Admin screen. Super Admins bypass most capability checks in WordPress; restrictions are applied with the strongest mechanism core supports, but some core screens check Super Admin status directly. Grant Super Admin access only when it is truly necessary.', 'tempogrant-temporary-login' ) . '</p>',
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
		wp_enqueue_style( 'tempogrant-admin', TEMPOGRANT_URL . 'assets/css/admin.css', array(), TEMPOGRANT_VERSION );
		wp_enqueue_script( 'tempogrant-admin', TEMPOGRANT_URL . 'assets/js/admin.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), TEMPOGRANT_VERSION, true );
		wp_set_script_translations( 'tempogrant-admin', 'tempogrant-temporary-login', TEMPOGRANT_DIR . 'languages' );
		wp_localize_script(
			'tempogrant-admin',
			'tempograntAdmin',
			array(
				'path'       => '/' . \TempoGrant\TemporaryLogin\Rest\Grants_Controller::NAMESPACE_V1 . '/grants',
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
		if ( current_user_can( 'tempogrant_manage' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Manage', 'tempogrant-temporary-login' ) . '</a>' );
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
		if ( current_user_can( 'tempogrant_manage' ) ) {
			$actions['tempogrant'] = '<a href="' . esc_url( self::page_url( array( 's' => $user->user_login ) ) ) . '">' . esc_html__( 'Temporary access', 'tempogrant-temporary-login' ) . '</a>';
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
		$extend = array(
			'extend_1d'  => DAY_IN_SECONDS,
			'extend_7d'  => WEEK_IN_SECONDS,
			'extend_30d' => MONTH_IN_SECONDS,
		);
		if ( '' === $action || ! $ids || ! ( in_array( $action, array( 'revoke', 'delete' ), true ) || isset( $extend[ $action ] ) ) ) {
			return;
		}
		// CSRF protection (nonce), then authorization: the page capability here, each grant's
		// scope (site, role, access level) in the loop below.
		check_admin_referer( 'bulk-grants' );
		$actor = get_current_user_id();
		if ( ! $this->plugin->service->can_manage( $actor ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'tempogrant-temporary-login' ), '', array( 'response' => 403 ) );
		}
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
			} else {
				$result = Grant::STATUS_REVOKED === $grant->status
					? $this->plugin->service->reactivate( $grant, array( 'by' => $extend[ $action ] ), $actor )
					: $this->plugin->service->extend( $grant, array( 'by' => $extend[ $action ] ), $actor );
			}
			if ( is_wp_error( $result ) ) {
				++$failed;
			} else {
				++$done;
			}
		}

		$messages = array(
			/* translators: %d: number of items. */
			'revoke' => _n( 'Revoked %d access link. Active sessions were signed out.', 'Revoked %d access links. Active sessions were signed out.', $done, 'tempogrant-temporary-login' ),
			/* translators: %d: number of items. */
			'delete' => _n( 'Permanently deleted %d temporary user.', 'Permanently deleted %d temporary users.', $done, 'tempogrant-temporary-login' ),
		);
		/* translators: %d: number of items. */
		$message = isset( $messages[ $action ] ) ? $messages[ $action ] : _n( 'Extended %d access link.', 'Extended %d access links.', $done, 'tempogrant-temporary-login' );
		self::flash( sprintf( $message, $done ), $failed ? 'warning' : 'success' );
		if ( $failed ) {
			/* translators: %d: number of items. */
			self::flash( sprintf( _n( '%d item could not be changed.', '%d items could not be changed.', $failed, 'tempogrant-temporary-login' ), $failed ), 'warning' );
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
		check_admin_referer( 'tempogrant_tools' );
		$actor = get_current_user_id();
		if ( ! $this->plugin->service->can_manage( $actor ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'tempogrant-temporary-login' ), '', array( 'response' => 403 ) );
		}
		$tool = isset( $_POST['tool'] ) ? sanitize_key( wp_unslash( $_POST['tool'] ) ) : '';
		$back = isset( $_POST['_back'] ) ? esc_url_raw( wp_unslash( $_POST['_back'] ) ) : self::page_url();

		if ( 'revoke_all' === $tool ) {
			$count = $this->plugin->service->revoke_all( is_multisite() && ! empty( $_POST['network'] ) && is_super_admin() ? null : get_current_blog_id(), $actor );
			if ( is_wp_error( $count ) ) {
				self::flash( $count->get_error_message(), 'error' );
			} else {
				/* translators: %d: number revoked. */
				self::flash( sprintf( _n( 'Emergency revoke complete: %d access link revoked and signed out.', 'Emergency revoke complete: %d access links revoked and signed out.', $count, 'tempogrant-temporary-login' ), $count ), 'success' );
			}
		} elseif ( 'import_legacy' === $tool ) {
			$count = ( new Legacy_Importer() )->import( $actor );
			if ( is_wp_error( $count ) ) {
				self::flash( $count->get_error_message(), 'error' );
			} else {
				/* translators: %d: number imported. */
				self::flash( sprintf( _n( 'Imported %d temporary user. Generate a new link for anyone who still needs access — old links no longer work.', 'Imported %d temporary users. Generate a new link for anyone who still needs access — old links no longer work.', $count, 'tempogrant-temporary-login' ), $count ), 'success' );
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
		$key     = 'tempogrant_flash_' . get_current_user_id();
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
		$key   = 'tempogrant_flash_' . get_current_user_id();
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
			'access'   => __( 'Access links', 'tempogrant-temporary-login' ),
			'activity' => __( 'Activity log', 'tempogrant-temporary-login' ),
		);
		if ( ! $network ) {
			$tabs['settings'] = __( 'Settings', 'tempogrant-temporary-login' );
		}
		?>
		<div class="wrap tempogrant-wrap">
			<div class="tempogrant-header">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Temporary Access', 'tempogrant-temporary-login' ); ?></h1>
				<?php if ( 'access' === $tab ) : ?>
					<button type="button" class="page-title-action tempogrant-create-button" data-tempogrant-action="create">
						<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
						<?php esc_html_e( 'Create access link', 'tempogrant-temporary-login' ); ?>
					</button>
				<?php endif; ?>
			</div>
			<hr class="wp-header-end">

			<div id="tempogrant-notices" aria-live="polite">
				<?php
				$this->print_flash();
				if ( 'settings' === $tab ) {
					settings_errors();
				}
				?>
			</div>

			<nav class="nav-tab-wrapper tempogrant-tabs" aria-label="<?php esc_attr_e( 'Temporary Access sections', 'tempogrant-temporary-login' ); ?>">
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
			include TEMPOGRANT_DIR . 'templates/admin/empty-state.php';
		} else {
			include TEMPOGRANT_DIR . 'templates/admin/summary.php';
			?>
			<form method="get" class="tempogrant-list-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php
				$table->views();
				$table->search_box( __( 'Search', 'tempogrant-temporary-login' ), 'tempogrant-search' );
				$table->display();
				?>
			</form>
			<?php
		}
		include TEMPOGRANT_DIR . 'templates/admin/dialogs.php';
	}

	/**
	 * Notice offering to import legacy users.
	 *
	 * @return void
	 */
	private function render_legacy_notice() {
		$count = count( Legacy_Importer::pending_user_ids() );
		?>
		<div class="notice notice-info tempogrant-legacy-notice">
			<p>
				<?php
				/* translators: %d: number of users. */
				echo esc_html( sprintf( _n( 'Found %d temporary user created by “Temporary Login Without Password”.', 'Found %d temporary users created by “Temporary Login Without Password”.', $count, 'tempogrant-temporary-login' ), $count ) );
				?>
				<?php if ( ! Legacy_Importer::actor_may_import( get_current_user_id() ) ) : ?>
					<?php esc_html_e( 'A network administrator can import them.', 'tempogrant-temporary-login' ); ?>
				<?php elseif ( Legacy_Importer::legacy_active() ) : ?>
					<?php esc_html_e( 'Deactivate that plugin, then import them here.', 'tempogrant-temporary-login' ); ?>
				<?php endif; ?>
			</p>
			<?php if ( ! Legacy_Importer::legacy_active() && Legacy_Importer::actor_may_import( get_current_user_id() ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'tempogrant_tools' ); ?>
					<input type="hidden" name="action" value="tempogrant_tools">
					<input type="hidden" name="tool" value="import_legacy">
					<input type="hidden" name="_back" value="<?php echo esc_url( self::page_url() ); ?>">
					<p><button type="submit" class="button"><?php esc_html_e( 'Import them now', 'tempogrant-temporary-login' ); ?></button>
					<span class="description"><?php esc_html_e( 'Their old links stop working; you can generate new ones afterwards.', 'tempogrant-temporary-login' ); ?></span></p>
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
		<form method="get" class="tempogrant-list-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<input type="hidden" name="tab" value="activity">
			<?php $table->display(); ?>
		</form>
		<?php
	}
}
