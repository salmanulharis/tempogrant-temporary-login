<?php
/**
 * WooCommerce compatibility.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Integrations;

use TempoGrant\TemporaryLogin\Grant_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce integration.
 */
final class WooCommerce {

	/**
	 * WooCommerce customer analytics data store.
	 */
	const ANALYTICS = '\Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore';

	/**
	 * Registered flag.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Declares compatibility with HPOS and cart/checkout blocks.
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TEMPOGRANT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TEMPOGRANT_FILE, true );
		}
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		// My Account → Account details: temporary accounts cannot set an e-mail or password.
		add_action( 'woocommerce_save_account_details_errors', array( $this, 'protect_account_details' ), 10, 2 );

		// REST API keys are long-lived credentials: never let temporary users create them.
		add_action( 'wp_ajax_woocommerce_update_api_key', array( $this, 'block_api_keys' ), 1 );
		add_action( 'parse_request', array( $this, 'block_app_authorization' ), -1 );

		// Keep temporary users (e.g. with the Customer role) out of WooCommerce customer analytics.
		add_action( 'woocommerce_analytics_update_customer', array( $this, 'exclude_current_user_from_analytics' ) );
		foreach ( array( 'tempogrant_grant_created', 'tempogrant_grant_updated', 'tempogrant_grant_extended', 'tempogrant_grant_reactivated' ) as $hook ) {
			add_action( $hook, array( $this, 'exclude_grant_from_analytics' ) );
		}
	}

	/**
	 * Blocks the /wc-auth/ app-authorization endpoint, which creates REST API keys.
	 *
	 * @param \WP $wp Request.
	 * @return void
	 */
	public function block_app_authorization( $wp ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check that only ever denies access.
		$route = ! empty( $wp->query_vars['wc-auth-route'] ) || ! empty( $_GET['wc-auth-route'] );
		if ( $route && Grant_Repository::is_temporary_user( get_current_user_id() ) ) {
			wp_die( esc_html__( 'Temporary users cannot create API keys.', 'tempogrant-temporary-login' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Removes the analytics row WooCommerce writes for a temporary user browsing the site
	 * (WooCommerce records "last active" customers on their own requests). Only the
	 * temporary user's own row is ever removed.
	 *
	 * @return void
	 */
	public function exclude_current_user_from_analytics() {
		$user_id = get_current_user_id();
		if ( $user_id && Grant_Repository::is_temporary_user( $user_id ) && class_exists( self::ANALYTICS ) ) {
			$store = self::ANALYTICS;
			$store::delete_customer_by_user_id( $user_id );
		}
	}

	/**
	 * Removes any analytics row for a temporary user after its access changes.
	 *
	 * @param \TempoGrant\TemporaryLogin\Grant $grant Grant.
	 * @return void
	 */
	public function exclude_grant_from_analytics( $grant ) {
		if ( class_exists( self::ANALYTICS ) ) {
			$store = self::ANALYTICS;
			$store::delete_customer_by_user_id( (int) $grant->user_id );
		}
	}

	/**
	 * Blocks account detail changes for temporary users.
	 *
	 * @param \WP_Error $errors Errors.
	 * @param object    $user   User data.
	 * @return void
	 */
	public function protect_account_details( $errors, $user ) {
		if ( ! empty( $user->ID ) && Grant_Repository::is_temporary_user( (int) $user->ID ) ) {
			$errors->add( 'tempogrant_locked', __( 'Temporary accounts cannot change their account details.', 'tempogrant-temporary-login' ) );
		}
	}

	/**
	 * Blocks API key creation for temporary users.
	 *
	 * @return void
	 */
	public function block_api_keys() {
		if ( Grant_Repository::is_temporary_user( get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Temporary users cannot create API keys.', 'tempogrant-temporary-login' ) ), 403 );
		}
	}
}
