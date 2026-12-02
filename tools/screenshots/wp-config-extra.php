define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_HOME', 'https://example.com' );
define( 'WP_SITEURL', 'https://example.com' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
// Screenshot demo site. It is only reachable as https://example.com through the capture proxy,
// which adds X-Sectl-Shots. The URL prefix under the local web server is removed so WordPress
// sees itself at the root; X-Demo-Ip sets a documentation-range client IP (RFC 5737).
if ( ! empty( $_SERVER['HTTP_X_SECTL_SHOTS'] ) ) {
	$sectl_prefix           = '__DEMO_PATH__';
	$_SERVER['HTTPS']       = 'on';
	$_SERVER['SERVER_PORT'] = 443;
	$_SERVER['HTTP_HOST']   = 'example.com';
	$_SERVER['SERVER_NAME'] = 'example.com';
	foreach ( array( 'REQUEST_URI', 'SCRIPT_NAME', 'PHP_SELF' ) as $sectl_k ) {
		if ( isset( $_SERVER[ $sectl_k ] ) && 0 === strpos( $_SERVER[ $sectl_k ], $sectl_prefix ) ) {
			$_SERVER[ $sectl_k ] = substr( $_SERVER[ $sectl_k ], strlen( $sectl_prefix ) );
			if ( '' === $_SERVER[ $sectl_k ] ) {
				$_SERVER[ $sectl_k ] = '/';
			}
		}
	}
	$sectl_ip               = isset( $_SERVER['HTTP_X_DEMO_IP'] ) ? $_SERVER['HTTP_X_DEMO_IP'] : '';
	$_SERVER['REMOTE_ADDR'] = filter_var( $sectl_ip, FILTER_VALIDATE_IP ) ? $sectl_ip : '198.51.100.24';
}
