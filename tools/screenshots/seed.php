<?php
/**
 * Demo data for the screenshot site (throwaway). Run with: wp eval-file seed.php --user=alex
 * Grants are created through the plugin's own service, expiry and revocation run through the
 * service too; timestamps are then back-dated and a coherent activity history is written in the
 * plugin's log format. IPs use documentation ranges (RFC 5737); e-mails use example.com.
 */
use TempoGrant\TemporaryLogin\Plugin;

global $wpdb;
$p      = Plugin::instance();
$admin  = 1;
$T      = time();
$H      = HOUR_IN_SECONDS;
$D      = DAY_IN_SECONDS;
$grants = $wpdb->base_prefix . 'tempogrant_grants';
$logt   = $wpdb->base_prefix . 'tempogrant_log';

// Site content referenced by the activity history and the landing-page dropdown.
foreach ( array( 'Pricing', 'Checkout', 'About us', 'Contact', 'Accessibility statement' ) as $t ) {
	wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $t, 'post_content' => '' ) );
}
foreach ( array( 'Spring collection: what’s new', 'Studio news: our new workshop' ) as $t ) {
	wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => $t, 'post_content' => '' ) );
}
wp_delete_post( 1, true ); // "Hello world!"
wp_delete_post( 2, true ); // Sample page

$ua_mac   = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';
$ua_win   = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
$ua_admin = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

function tempogrant_demo_create( $p, $input ) {
	$r = $p->service->create( $input, 1 );
	if ( is_wp_error( $r ) ) {
		WP_CLI::error( $input['label'] . ': ' . $r->get_error_message() );
	}
	return $r['grant'];
}
$g          = array();
$g['north'] = tempogrant_demo_create( $p, array( 'label' => 'Northside Studio – Theme fixes', 'contact_email' => 'dev@example.com', 'role' => 'administrator', 'access_mode' => 'full', 'expiry_type' => 'preset', 'expiry_preset' => '1w' ) );
$g['sam']   = tempogrant_demo_create( $p, array( 'label' => 'Sam Ortiz – Plugin conflict test', 'role' => 'administrator', 'access_mode' => 'restricted', 'expiry_type' => 'preset', 'expiry_preset' => '1w' ) );
$g['elena'] = tempogrant_demo_create( $p, array( 'label' => 'Elena Rossi – Accessibility review', 'contact_email' => 'elena@example.com', 'role' => 'editor', 'access_mode' => 'restricted', 'expiry_type' => 'preset', 'expiry_preset' => '1w', 'expiry_start' => 'first_login' ) );
$g['maya']  = tempogrant_demo_create( $p, array( 'label' => 'Maya Chen – Brightline Agency', 'contact_email' => 'maya@example.com', 'role' => 'administrator', 'access_mode' => 'restricted', 'expiry_type' => 'preset', 'expiry_preset' => '1w', 'allowed_ips' => '203.0.113.0/24', 'notes' => 'Ticket #482 – checkout bug' ) );
$g['jonas'] = tempogrant_demo_create( $p, array( 'label' => 'Jonas Reid – SEO audit', 'contact_email' => 'jonas@example.com', 'role' => 'editor', 'access_mode' => 'restricted', 'expiry_type' => 'preset', 'expiry_preset' => '3d', 'max_uses' => 1 ) );
$tomorrow9  = ( new DateTimeImmutable( 'tomorrow 09:00', wp_timezone() ) )->getTimestamp();
$g['lena']  = tempogrant_demo_create( $p, array( 'label' => 'Lena Park – Copywriter', 'role' => 'author', 'access_mode' => 'restricted', 'starts_at' => wp_date( 'Y-m-d\TH:i', $tomorrow9 ), 'expiry_type' => 'preset', 'expiry_preset' => '1w' ) );

// Back-date and set usage.
$set = static function ( $grant, array $cols ) use ( $wpdb, $grants ) {
	$wpdb->update( $grants, $cols, array( 'id' => $grant->id ) );
};
$set( $g['north'], array( 'created_at' => $T - 7 * $D - 70 * 60, 'updated_at' => $T - 7 * $D - 70 * 60, 'use_count' => 4, 'first_used_at' => $T - 7 * $D, 'last_used_at' => $T - $D, 'last_ip' => '198.51.100.77', 'expires_at' => $T - 70 * 60 ) );
$set( $g['sam'], array( 'created_at' => $T - 2 * $D, 'updated_at' => $T - 2 * $D, 'use_count' => 2, 'first_used_at' => $T - 2 * $D + 1200, 'last_used_at' => $T - 58 * 60, 'last_ip' => '192.0.2.14', 'expires_at' => $T + 5 * $D ) );
$set( $g['elena'], array( 'created_at' => $T - 2 * $D - 4 * $H, 'updated_at' => $T - 2 * $D - 4 * $H ) );
$set( $g['maya'], array( 'created_at' => $T - $D - 3 * $H, 'updated_at' => $T - $D - 3 * $H, 'use_count' => 3, 'first_used_at' => $T - $D - 2 * $H - 50 * 60, 'last_used_at' => $T - 75 * 60, 'last_ip' => '203.0.113.45', 'expires_at' => $T - $D - 3 * $H + 7 * $D ) );
$set( $g['jonas'], array( 'created_at' => $T - 2 * $D - 4 * $H, 'updated_at' => $T - 2 * $D - 4 * $H, 'expires_at' => $T + 20 * $H ) );
$set( $g['lena'], array( 'created_at' => $T - 5 * $H, 'updated_at' => $T - 5 * $H ) );

// Real state changes through the service: expiry and revocation.
wp_cache_flush();
$p->service->expire( $p->repo->get( $g['north']->id, true ) );
$p->service->revoke( $p->repo->get( $g['sam']->id, true ), $admin );
$set( $g['north'], array( 'ended_at' => $T - 70 * 60, 'updated_at' => $T - 70 * 60 ) );
$set( $g['sam'], array( 'ended_at' => $T - 45 * 60, 'updated_at' => $T - 45 * 60 ) );

// Activity history in the plugin's log format (replaces the entries written just now).
$wpdb->query( "DELETE FROM {$logt}" );
wp_cache_flush();
$pending = array(); // Inserted in time order below, as real entries would be.
$row     = static function ( $key, $event, $at, array $details = array(), $actor = 1, $ip = '198.51.100.24', $ua = '' ) use ( &$pending, $g, $p, $ua_admin ) {
	$grant     = $p->repo->get( $g[ $key ]->id, true );
	$pending[] = array(
			'blog_id'    => 1,
			'grant_id'   => $grant->id,
			'user_id'    => $grant->user_id,
			'actor_id'   => 'self' === $actor ? $grant->user_id : (int) $actor,
			'event'      => $event,
			'details'    => wp_json_encode( array_merge( array( 'name' => $grant->display_name() ), $details ) ),
			'ip'         => $ip,
			'user_agent' => $ua ? $ua : $ua_admin,
			'created_at' => $at,
	);
};
$created = static function ( $role, $access, $expires ) {
	return array( 'role' => $role, 'access' => $access, 'expires' => $expires );
};
// Northside Studio: full access, expired just over an hour ago.
$row( 'north', 'created', $T - 7 * $D - 70 * 60, $created( 'Administrator', 'full', '1 week' ) );
$row( 'north', 'login', $T - 7 * $D, array( 'first' => true, 'uses' => 1 ), 'self', '198.51.100.77', $ua_win );
$row( 'north', 'activity', $T - 7 * $D + $H, array( 'action' => 'theme_switched', 'summary' => 'Switched theme to Twenty Twenty-Five' ), 'self', '198.51.100.77', $ua_win );
$row( 'north', 'login', $T - $D, array( 'uses' => 4 ), 'self', '198.51.100.77', $ua_win );
$row( 'north', 'expired', $T - 70 * 60, array(), 0, '', 'WP-Cron' );
// Elena Rossi: waiting for first sign-in.
$row( 'elena', 'created', $T - 2 * $D - 4 * $H, $created( 'Editor', 'restricted', '1 week after first sign-in' ) );
$row( 'elena', 'link_emailed', $T - 2 * $D - 4 * $H + 30, array( 'to' => 'elena@example.com' ) );
// Sam Ortiz: revoked after a blocked change.
$row( 'sam', 'created', $T - 2 * $D, $created( 'Administrator', 'restricted', '1 week' ) );
$row( 'sam', 'login', $T - 2 * $D + 1200, array( 'first' => true, 'uses' => 1 ), 'self', '192.0.2.14', $ua_win );
$row( 'sam', 'activity', $T - 2 * $D + 1800, array( 'action' => 'plugin_deactivated', 'summary' => 'Deactivated plugin Image Optimizer' ), 'self', '192.0.2.14', $ua_win );
$row( 'sam', 'activity', $T - 2 * $D + 2400, array( 'action' => 'plugin_activated', 'summary' => 'Activated plugin Image Optimizer' ), 'self', '192.0.2.14', $ua_win );
$row( 'sam', 'login', $T - 58 * 60, array( 'uses' => 2 ), 'self', '192.0.2.14', $ua_win );
$row( 'sam', 'blocked_change', $T - 50 * 60, array( 'summary' => 'option:default_role' ), 'self', '192.0.2.14', $ua_win );
$row( 'sam', 'revoked', $T - 45 * 60 );
// Jonas Reid: single-use link, not used yet, expires within 24 hours.
$row( 'jonas', 'created', $T - 2 * $D - 4 * $H, $created( 'Editor', 'restricted', '3 days' ) );
$row( 'jonas', 'link_emailed', $T - 2 * $D - 4 * $H + 25, array( 'to' => 'jonas@example.com' ) );
// Maya Chen: active, IP allowlist.
$row( 'maya', 'created', $T - $D - 3 * $H, $created( 'Administrator', 'restricted', '1 week' ) );
$row( 'maya', 'link_emailed', $T - $D - 3 * $H + 40, array( 'to' => 'maya@example.com' ) );
$row( 'maya', 'login', $T - $D - 2 * $H - 50 * 60, array( 'first' => true, 'uses' => 1 ), 'self', '203.0.113.45', $ua_mac );
$row( 'maya', 'activity', $T - $D - 2 * $H, array( 'action' => 'post_updated', 'summary' => 'Updated page “Checkout”' ), 'self', '203.0.113.45', $ua_mac );
$row( 'maya', 'login_failed', $T - 65 * 60, array( 'reason' => 'ip_not_allowed' ), 0, '192.0.2.88', $ua_mac );
$row( 'maya', 'login', $T - 75 * 60, array( 'uses' => 3 ), 'self', '203.0.113.45', $ua_mac );
$row( 'maya', 'activity', $T - 30 * 60, array( 'action' => 'post_updated', 'summary' => 'Updated page “Pricing”' ), 'self', '203.0.113.45', $ua_mac );
$row( 'maya', 'activity', $T - 20 * 60, array( 'action' => 'post_published', 'summary' => 'Published post “Spring collection: what’s new”' ), 'self', '203.0.113.45', $ua_mac );
// Lena Park: scheduled for tomorrow.
$row( 'lena', 'created', $T - 5 * $H, $created( 'Author', 'restricted', '1 week' ) );

usort( $pending, static function ( $x, $y ) { return $x['created_at'] <=> $y['created_at']; } );
foreach ( $pending as $entry ) {
	$wpdb->insert( $logt, $entry );
}

wp_cache_flush();
foreach ( $wpdb->get_results( "SELECT id,label,status,role,access_mode,use_count,expiry_mode FROM {$grants} ORDER BY id" ) as $r ) {
	WP_CLI::line( implode( ' | ', (array) $r ) );
}
WP_CLI::line( 'log rows: ' . $wpdb->get_var( "SELECT COUNT(*) FROM {$logt}" ) );
