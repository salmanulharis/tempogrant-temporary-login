<?php
/**
 * Screenshot environment only (throwaway site): keeps the dashboard free of widgets that
 * would show network errors because outbound HTTP is blocked, and hides the welcome panel.
 */
add_action(
	'wp_dashboard_setup',
	static function () {
		remove_meta_box( 'dashboard_primary', 'dashboard', 'side' );
		remove_meta_box( 'dashboard_site_health', 'dashboard', 'normal' );
		remove_meta_box( 'dashboard_php_nag', 'dashboard', 'normal' );
		remove_meta_box( 'dashboard_browser_nag', 'dashboard', 'normal' );
	},
	99
);
remove_action( 'welcome_panel', 'wp_welcome_panel' );
add_filter( 'show_welcome_panel', '__return_false' );
add_action(
	'admin_init',
	static function () {
		remove_action( 'admin_notices', 'update_nag', 3 );
		remove_action( 'welcome_panel', 'wp_welcome_panel' );
	}
);
add_filter( 'get_user_metadata', static function ( $v, $id, $key ) { return 'show_welcome_panel' === $key ? array( 0 ) : $v; }, 10, 3 );
