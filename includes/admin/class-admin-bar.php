<?php
/**
 * Toolbar indicator for temporary users.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Admin;

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Grant_Service;
use TempoGrant\TemporaryLogin\Guard;
use TempoGrant\TemporaryLogin\Util;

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
				'id'     => 'tempogrant-access',
				'parent' => 'top-secondary',
				'title'  => '<span class="ab-icon dashicons dashicons-clock" aria-hidden="true"></span><span class="ab-label" data-tempogrant-expires="' . esc_attr( (string) $grant->expires_at ) . '">' . esc_html( $remaining ) . '</span>',
				'meta'   => array(
					'class' => 'tempogrant-ab',
					'title' => $this->service->expiry_text( $grant ),
				),
			)
		);
		$bar->add_node(
			array(
				'id'     => 'tempogrant-access-expires',
				'parent' => 'tempogrant-access',
				/* translators: %s: expiry description. */
				'title'  => esc_html( sprintf( __( 'Expires: %s', 'tempogrant-temporary-login' ), $this->service->expiry_text( $grant ) ) ),
			)
		);
		$bar->add_node(
			array(
				'id'     => 'tempogrant-access-end',
				'parent' => 'tempogrant-access',
				'title'  => esc_html__( 'End my session now', 'tempogrant-temporary-login' ),
				'href'   => wp_logout_url( add_query_arg( 'tempogrant_notice', 'ended', home_url( '/' ) ) ),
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
			return __( 'Temporary access', 'tempogrant-temporary-login' );
		}
		/* translators: %s: remaining time, e.g. "2 hours". */
		return sprintf( __( 'Temporary access · %s left', 'tempogrant-temporary-login' ), human_time_diff( time(), $grant->expires_at ) );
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
		wp_add_inline_style( 'admin-bar', '#wpadminbar .tempogrant-ab > .ab-item{background:#996800;color:#fff}#wpadminbar .tempogrant-ab > .ab-item .ab-icon:before{color:#fff;top:2px}#wpadminbar .tempogrant-ab.tempogrant-ab--urgent > .ab-item{background:#b32d2e}' );
		if ( $grant->expires_at > 0 ) {
			wp_enqueue_script( 'tempogrant-admin-bar', TEMPOGRANT_URL . 'assets/js/admin-bar.js', array( 'wp-i18n' ), TEMPOGRANT_VERSION, true );
			wp_set_script_translations( 'tempogrant-admin-bar', 'tempogrant-temporary-login', TEMPOGRANT_DIR . 'languages' );
		}
	}
}
