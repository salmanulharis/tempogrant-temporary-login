<?php
/**
 * Toolbar indicator for temporary users.
 *
 * @package SecureTempLogin
 */

namespace SecureTempLogin\Admin;

use SecureTempLogin\Grant;
use SecureTempLogin\Grant_Service;
use SecureTempLogin\Guard;
use SecureTempLogin\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Admin bar.
 */
final class Admin_Bar {

	/**
	 * Guard.
	 *
	 * @var Guard
	 */
	private $guard;

	/**
	 * Service.
	 *
	 * @var Grant_Service
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param Guard         $guard   Guard.
	 * @param Grant_Service $service Service.
	 */
	public function __construct( Guard $guard, Grant_Service $service ) {
		$this->guard   = $guard;
		$this->service = $service;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_bar_menu', array( $this, 'nodes' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Adds the indicator and removes profile links.
	 *
	 * @param \WP_Admin_Bar $bar Bar.
	 * @return void
	 */
	public function nodes( $bar ) {
		$grant = $this->guard->current_grant();
		if ( ! $grant ) {
			return;
		}
		$bar->remove_node( 'edit-profile' );
		$account = $bar->get_node( 'my-account' );
		if ( $account ) {
			$account->href = false;
			$bar->add_node( (array) $account );
		}

		$remaining = $this->remaining_label( $grant );
		$bar->add_node(
			array(
				'id'     => 'sectl-access',
				'parent' => 'top-secondary',
				'title'  => '<span class="ab-icon dashicons dashicons-clock" aria-hidden="true"></span><span class="ab-label" data-sectl-expires="' . esc_attr( (string) $grant->expires_at ) . '">' . esc_html( $remaining ) . '</span>',
				'meta'   => array(
					'class' => 'sectl-ab',
					'title' => $this->service->expiry_text( $grant ),
				),
			)
		);
		$bar->add_node(
			array(
				'id'     => 'sectl-access-expires',
				'parent' => 'sectl-access',
				/* translators: %s: expiry description. */
				'title'  => esc_html( sprintf( __( 'Expires: %s', 'secure-temporary-login' ), $this->service->expiry_text( $grant ) ) ),
			)
		);
		$bar->add_node(
			array(
				'id'     => 'sectl-access-end',
				'parent' => 'sectl-access',
				'title'  => esc_html__( 'End my session now', 'secure-temporary-login' ),
				'href'   => wp_logout_url( add_query_arg( 'sectl_notice', 'ended', home_url( '/' ) ) ),
			)
		);
	}

	/**
	 * Toolbar label.
	 *
	 * @param Grant $grant Grant.
	 * @return string
	 */
	private function remaining_label( Grant $grant ) {
		if ( $grant->expires_at <= 0 ) {
			return __( 'Temporary access', 'secure-temporary-login' );
		}
		/* translators: %s: remaining time, e.g. "2 hours". */
		return sprintf( __( 'Temporary access · %s left', 'secure-temporary-login' ), human_time_diff( time(), $grant->expires_at ) );
	}

	/**
	 * Toolbar styles and live countdown.
	 *
	 * @return void
	 */
	public function assets() {
		$grant = $this->guard->current_grant();
		if ( ! $grant || ! is_admin_bar_showing() ) {
			return;
		}
		wp_add_inline_style( 'admin-bar', '#wpadminbar .sectl-ab > .ab-item{background:#996800;color:#fff}#wpadminbar .sectl-ab > .ab-item .ab-icon:before{color:#fff;top:2px}#wpadminbar .sectl-ab.sectl-ab--urgent > .ab-item{background:#b32d2e}' );
		if ( $grant->expires_at > 0 ) {
			wp_enqueue_script( 'sectl-admin-bar', SECTL_URL . 'assets/js/admin-bar.js', array( 'wp-i18n' ), SECTL_VERSION, true );
			wp_set_script_translations( 'sectl-admin-bar', 'secure-temporary-login', SECTL_DIR . 'languages' );
		}
	}
}
