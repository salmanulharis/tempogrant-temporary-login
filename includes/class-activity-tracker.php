<?php
/**
 * Records key actions performed by temporary users.
 *
 * Only active while the current user is a temporary user, so it adds no
 * overhead for everyone else. Stores names and IDs only, never content.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Activity tracker.
 */
final class Activity_Tracker {

	/**
	 * Guard.
	 *
	 * @var Guard
	 */
	private $guard;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Current grant.
	 *
	 * @var Grant|null
	 */
	private $grant = null;

	/**
	 * De-duplication within one request.
	 *
	 * @var array
	 */
	private $seen = array();

	/**
	 * Options worth recording when changed.
	 *
	 * @var string[]
	 */
	private $watched_options = array( 'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'permalink_structure', 'show_on_front', 'page_on_front', 'WPLANG', 'timezone_string', 'blog_public' );

	/**
	 * Constructor.
	 *
	 * @param Guard    $guard    Guard.
	 * @param Logger   $logger   Logger.
	 * @param Settings $settings Settings.
	 */
	public function __construct( Guard $guard, Logger $logger, Settings $settings ) {
		$this->guard    = $guard;
		$this->logger   = $logger;
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'maybe_track' ), 20 );
		add_action( 'wp_logout', array( $this, 'on_logout' ) );
	}

	/**
	 * Attaches tracking hooks for temporary users.
	 *
	 * @return void
	 */
	public function maybe_track() {
		$this->grant = $this->guard->current_grant();
		if ( ! $this->grant || ! $this->settings->get( 'track_activity' ) ) {
			return;
		}

		add_action( 'transition_post_status', array( $this, 'on_post_status' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_post_deleted' ) );
		add_action( 'add_attachment', array( $this, 'on_attachment_added' ) );
		add_action( 'activated_plugin', array( $this, 'on_plugin' ), 10, 1 );
		add_action( 'deactivated_plugin', array( $this, 'on_plugin_deactivated' ), 10, 1 );
		add_action( 'deleted_plugin', array( $this, 'on_plugin_deleted' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrade' ), 10, 2 );
		add_action( 'switch_theme', array( $this, 'on_theme_switch' ) );
		add_action( 'updated_option', array( $this, 'on_option' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status' ), 10, 3 );
		add_action( 'woocommerce_settings_saved', array( $this, 'on_wc_settings' ) );

		/**
		 * Fires when activity tracking is attached for a temporary user. Use it
		 * to register additional hooks that call Activity_Tracker::record().
		 *
		 * @param Activity_Tracker $tracker Tracker.
		 * @param Grant            $grant   Grant.
		 */
		do_action( 'tempogrant_track_activity', $this, $this->grant );
	}

	/**
	 * Records an activity entry.
	 *
	 * @param string $action  Machine action, e.g. "post_published".
	 * @param string $summary Human summary.
	 * @param array  $extra   Extra details.
	 * @return void
	 */
	public function record( $action, $summary, array $extra = array() ) {
		if ( ! $this->grant ) {
			return;
		}
		$key = md5( $action . '|' . $summary );
		if ( isset( $this->seen[ $key ] ) ) {
			return;
		}
		$this->seen[ $key ] = true;
		$this->logger->grant_event(
			'activity',
			$this->grant,
			array_merge(
				array(
					'action'  => sanitize_key( $action ),
					'summary' => mb_substr( wp_strip_all_tags( $summary ), 0, 300 ),
				),
				$extra
			),
			$this->grant->user_id
		);
	}

	/**
	 * Post status transitions.
	 *
	 * @param string   $new_status New.
	 * @param string   $old_status Old.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public function on_post_status( $new_status, $old_status, $post ) {
		if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || in_array( $post->post_type, array( 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'wp_global_styles' ), true ) || 'auto-draft' === $new_status ) {
			return;
		}
		$type  = get_post_type_object( $post->post_type );
		$label = $type ? $type->labels->singular_name : $post->post_type;
		$title = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'tempogrant-temporary-login' );

		if ( 'trash' === $new_status ) {
			$action = 'post_trashed';
			/* translators: 1: post type, 2: title. */
			$text = __( 'Trashed %1$s “%2$s”', 'tempogrant-temporary-login' );
		} elseif ( 'publish' === $new_status && 'publish' !== $old_status ) {
			$action = 'post_published';
			/* translators: 1: post type, 2: title. */
			$text = __( 'Published %1$s “%2$s”', 'tempogrant-temporary-login' );
		} elseif ( in_array( $old_status, array( 'new', 'auto-draft' ), true ) ) {
			$action = 'post_created';
			/* translators: 1: post type, 2: title. */
			$text = __( 'Created %1$s “%2$s”', 'tempogrant-temporary-login' );
		} else {
			$action = 'post_updated';
			/* translators: 1: post type, 2: title. */
			$text = __( 'Updated %1$s “%2$s”', 'tempogrant-temporary-login' );
		}
		$this->record( $action, sprintf( $text, $label, $title ), array( 'object_id' => $post->ID ) );
	}

	/**
	 * Permanent post deletion.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function on_post_deleted( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || wp_is_post_revision( $post ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		/* translators: %s: title. */
		$this->record( 'post_deleted', sprintf( __( 'Permanently deleted “%s”', 'tempogrant-temporary-login' ), $post->post_title ), array( 'object_id' => $post_id ) );
	}

	/**
	 * Media upload.
	 *
	 * @param int $post_id Attachment ID.
	 * @return void
	 */
	public function on_attachment_added( $post_id ) {
		/* translators: %s: file name. */
		$this->record( 'media_uploaded', sprintf( __( 'Uploaded media “%s”', 'tempogrant-temporary-login' ), get_the_title( $post_id ) ), array( 'object_id' => $post_id ) );
	}

	/**
	 * Plugin activated.
	 *
	 * @param string $plugin Plugin file.
	 * @return void
	 */
	public function on_plugin( $plugin ) {
		/* translators: %s: plugin name. */
		$this->record( 'plugin_activated', sprintf( __( 'Activated plugin %s', 'tempogrant-temporary-login' ), $this->plugin_name( $plugin ) ) );
	}

	/**
	 * Plugin deactivated.
	 *
	 * @param string $plugin Plugin file.
	 * @return void
	 */
	public function on_plugin_deactivated( $plugin ) {
		/* translators: %s: plugin name. */
		$this->record( 'plugin_deactivated', sprintf( __( 'Deactivated plugin %s', 'tempogrant-temporary-login' ), $this->plugin_name( $plugin ) ) );
	}

	/**
	 * Plugin deleted.
	 *
	 * @param string $plugin  Plugin file.
	 * @param bool   $deleted Success.
	 * @return void
	 */
	public function on_plugin_deleted( $plugin, $deleted ) {
		if ( $deleted ) {
			/* translators: %s: plugin file. */
			$this->record( 'plugin_deleted', sprintf( __( 'Deleted plugin %s', 'tempogrant-temporary-login' ), $plugin ) );
		}
	}

	/**
	 * Installs and updates.
	 *
	 * @param \WP_Upgrader $upgrader Upgrader.
	 * @param array        $data     Data.
	 * @return void
	 */
	public function on_upgrade( $upgrader, $data ) {
		$type   = isset( $data['type'] ) ? $data['type'] : '';
		$action = isset( $data['action'] ) ? $data['action'] : '';
		$items  = array();
		if ( 'plugin' === $type ) {
			$items = isset( $data['plugins'] ) ? (array) $data['plugins'] : array();
			if ( 'install' === $action && $upgrader && method_exists( $upgrader, 'plugin_info' ) ) {
				$items = array( (string) $upgrader->plugin_info() );
			}
			$items = array_map( array( $this, 'plugin_name' ), array_filter( $items ) );
		} elseif ( 'theme' === $type ) {
			$items = isset( $data['themes'] ) ? (array) $data['themes'] : array();
		} elseif ( 'core' === $type ) {
			$items = array( 'WordPress' );
		}
		/* translators: 1: action (install/update), 2: type, 3: names. */
		$this->record( $type . '_' . $action, sprintf( __( '%1$s %2$s: %3$s', 'tempogrant-temporary-login' ), ucfirst( $action ), $type, implode( ', ', $items ) ) );
	}

	/**
	 * Theme switched.
	 *
	 * @param string $name Theme name.
	 * @return void
	 */
	public function on_theme_switch( $name ) {
		/* translators: %s: theme name. */
		$this->record( 'theme_switched', sprintf( __( 'Switched theme to %s', 'tempogrant-temporary-login' ), $name ) );
	}

	/**
	 * Watched option changed.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public function on_option( $option ) {
		if ( in_array( $option, $this->watched_options, true ) ) {
			/* translators: %s: option name. */
			$this->record( 'option_updated', sprintf( __( 'Changed setting “%s”', 'tempogrant-temporary-login' ), $option ) );
		}
	}

	/**
	 * WooCommerce order status changed.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     From.
	 * @param string $to       To.
	 * @return void
	 */
	public function on_order_status( $order_id, $from, $to ) {
		/* translators: 1: order number, 2: old status, 3: new status. */
		$this->record( 'order_status', sprintf( __( 'Changed order #%1$d from %2$s to %3$s', 'tempogrant-temporary-login' ), $order_id, $from, $to ), array( 'object_id' => (int) $order_id ) );
	}

	/**
	 * WooCommerce settings saved.
	 *
	 * @return void
	 */
	public function on_wc_settings() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; WooCommerce verified the request.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		/* translators: %s: settings tab. */
		$this->record( 'wc_settings', sprintf( __( 'Saved WooCommerce settings (%s)', 'tempogrant-temporary-login' ), $tab ) );
	}

	/**
	 * Logout of a temporary user.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function on_logout( $user_id ) {
		$grant = $this->guard->grant_for_user( (int) $user_id );
		if ( $grant ) {
			$this->logger->grant_event( 'logout', $grant, array(), (int) $user_id );
		}
	}

	/**
	 * Plugin display name from its file.
	 *
	 * @param string $plugin Plugin file.
	 * @return string
	 */
	private function plugin_name( $plugin ) {
		$file = WP_PLUGIN_DIR . '/' . $plugin;
		if ( is_readable( $file ) ) {
			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$data = get_plugin_data( $file, false, false );
			if ( ! empty( $data['Name'] ) ) {
				return $data['Name'];
			}
		}
		return (string) $plugin;
	}
}
