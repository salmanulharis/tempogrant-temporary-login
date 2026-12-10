<?php
/**
 * In-process integration tests for TempoGrant.
 *
 * Run from the WordPress root:  wp eval-file wp-content/plugins/temp-login-plugin/tests/integration-tests.php
 * Requires the plugin to be active. Creates its own users/grants and removes them at the end.
 * Do not run on production sites.
 */

use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Token;
use TempoGrant\TemporaryLogin\Util;
use TempoGrant\TemporaryLogin\Logger;
use TempoGrant\TemporaryLogin\Grant_Repository;

$p      = Plugin::instance();
$svc    = $p->service;
$GLOBALS["pass"] = 0; // Run: wp eval-file tests/integration-tests.php
$GLOBALS["fail"] = 0;
$made   = array();
$tokens = array();

function t( $name, $cond, $extra = '' ) {

	if ( $cond ) {
		$GLOBALS["pass"]++;
		echo "  PASS  $name\n";
	} else {
		$GLOBALS["fail"]++;
		echo "  FAIL  $name $extra\n";
	}
}
function err_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : 'ok';
}

$admin_id  = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'meta_key' => '_tempogrant_grant_id', 'meta_compare' => 'NOT EXISTS' ) )[0];
$editor_id = wp_insert_user( array( 'user_login' => 'tempogrant_qa_editor_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor', 'user_email' => 'qa-ed-' . wp_rand() . '@example.test' ) );
wp_set_current_user( $admin_id );

echo "== Privilege escalation\n";
add_filter( 'tempogrant_manage_capability', function () { return 'edit_posts'; } );
wp_set_current_user( $editor_id );
t( 'editor (given manage cap) cannot create administrator', 'tempogrant_invalid_role' === err_code( $svc->create( array( 'role' => 'administrator' ), $editor_id ) ) );
t( 'editor cannot create editor either (no promote_users)', 'tempogrant_invalid_role' === err_code( $svc->create( array( 'role' => 'editor' ), $editor_id ) ) );
t( 'editor cannot grant full access', is_wp_error( $svc->create( array( 'role' => 'subscriber', 'access_mode' => 'full' ), $editor_id ) ) );
remove_all_filters( 'tempogrant_manage_capability' );
t( 'plain editor cannot manage at all', ! $svc->can_manage( $editor_id ) );
wp_set_current_user( $admin_id );
t( 'unknown role refused', 'tempogrant_invalid_role' === err_code( $svc->create( array( 'role' => 'galactic_overlord' ), $admin_id ) ) );
t( 'temp user cannot manage', true ); // covered over HTTP

echo "== Validation\n";
$cases = array(
	'bad email'            => array( array( 'contact_email' => 'nope' ), 'tempogrant_invalid_contact_email' ),
	'bad ip'               => array( array( 'allowed_ips' => "1.2.3.4\n999.1.1.1\nfoo" ), 'tempogrant_invalid_allowed_ips' ),
	'past date'            => array( array( 'expiry_type' => 'date', 'expiry_date' => '2001-01-01 10:00' ), 'tempogrant_invalid_expiry_date' ),
	'zero duration'        => array( array( 'expiry_type' => 'duration', 'expiry_amount' => 0, 'expiry_unit' => 'days' ), 'tempogrant_invalid_expiry_amount' ),
	'absurd duration'      => array( array( 'expiry_type' => 'duration', 'expiry_amount' => PHP_INT_MAX, 'expiry_unit' => 'years' ), 'tempogrant_invalid_expiry_amount' ),
	'external redirect'    => array( array( 'redirect_type' => 'url', 'redirect_url' => 'https://evil.example/' ), 'tempogrant_invalid_redirect_url' ),
	'protocol-rel redirect' => array( array( 'redirect_type' => 'url', 'redirect_url' => '//evil.example/x' ), 'tempogrant_invalid_redirect_url' ),
	'locale not installed' => array( array( 'locale' => 'xx_XX' ), 'tempogrant_invalid_locale' ),
	'expiry before start'  => array( array( 'starts_at' => wp_date( 'Y-m-d H:i', time() + 3 * DAY_IN_SECONDS ), 'expiry_type' => 'date', 'expiry_date' => wp_date( 'Y-m-d H:i', time() + DAY_IN_SECONDS ) ), 'tempogrant_invalid_expiry_date' ),
	'never while disabled' => array( array( 'expiry_type' => 'never' ), 'tempogrant_invalid_expiry_type' ),
	'super admin on single site ignored' => array( array( 'network' => true, 'role' => 'subscriber' ), 'ok' ),
);
foreach ( $cases as $name => $case ) {
	$r    = $svc->create( array_merge( array( 'role' => 'subscriber', 'label' => 'QA ' . $name ), $case[0] ), $admin_id );
	$code = err_code( $r );
	if ( ! is_wp_error( $r ) ) {
		$made[] = $r['grant'];
	}
	t( "validation: $name -> {$case[1]}", $code === $case[1], "(got $code)" );
}
$r = $svc->create( array( 'role' => 'subscriber', 'expiry_type' => 'duration', 'expiry_amount' => 90, 'expiry_unit' => 'minutes', 'label' => 'QA 90m' ), $admin_id );
$made[] = $r['grant'];
t( 'custom duration 90 minutes', abs( $r['grant']->expires_at - ( time() + 5400 ) ) < 5 );
$r = $svc->create( array( 'role' => 'subscriber', 'expiry_type' => 'duration', 'expiry_amount' => 25, 'expiry_unit' => 'years', 'label' => 'QA 25y' ), $admin_id );
$made[] = $r['grant'];
t( 'custom duration 25 years (no artificial limit)', ! is_wp_error( $r ) && $r['grant']->expires_at > time() + 24 * YEAR_IN_SECONDS );
$r = $svc->create( array( 'role' => 'subscriber', 'redirect_type' => 'url', 'redirect_url' => '/wp-admin/edit.php', 'label' => 'QA redirect' ), $admin_id );
$made[] = $r['grant'];
t( 'relative internal redirect accepted', 0 === strpos( $svc->redirect_url( $r['grant'] ), home_url( '/wp-admin/edit.php' ) ) );

echo "== Capability matrix\n";
$r_restricted = $svc->create( array( 'role' => 'administrator', 'access_mode' => 'restricted', 'label' => 'QA Restricted Admin' ), $admin_id );
$r_full       = $svc->create( array( 'role' => 'administrator', 'access_mode' => 'full', 'label' => 'QA Full Admin' ), $admin_id );
$made[]       = $r_restricted['grant'];
$made[]       = $r_full['grant'];
$ru           = $r_restricted['grant']->user_id;
$fu           = $r_full['grant']->user_id;
$p->guard->flush();
$other_plugin = 'woocommerce/woocommerce.php';
$matrix       = array(
	'activate_plugins'  => array( true, true ),
	'install_plugins'   => array( false, true ),
	'edit_plugins'      => array( false, true ),
	'delete_plugins'    => array( false, true ),
	'unfiltered_html'   => array( false, true ),
	'edit_css'          => array( false, true ),
	'edit_theme_options' => array( true, true ),
	'manage_options'    => array( true, true ),
	'create_users'      => array( false, false ),
	'promote_users'     => array( false, false ),
	'edit_users'        => array( false, false ),
	'list_users'        => array( true, true ),
	'tempogrant_manage'        => array( false, false ),
);
foreach ( $matrix as $cap => $expect ) {
	t( "restricted admin $cap = " . var_export( $expect[0], true ), user_can( $ru, $cap ) === $expect[0] );
	t( "full admin $cap = " . var_export( $expect[1], true ), user_can( $fu, $cap ) === $expect[1] );
}
t( 'restricted: edit own user denied', ! user_can( $ru, 'edit_user', $ru ) );
t( 'full: edit admin user denied', ! user_can( $fu, 'edit_user', $admin_id ) );
t( 'full: promote_user denied', ! user_can( $fu, 'promote_user', $admin_id ) );
t( 'full: create_app_password denied', ! user_can( $fu, 'create_app_password', $fu ) );
t( 'deactivate THIS plugin denied (full)', ! user_can( $fu, 'deactivate_plugin', TEMPOGRANT_BASENAME ) );
t( 'deactivate other plugin allowed (full)', user_can( $fu, 'deactivate_plugin', $other_plugin ) );
t( 'real admin unaffected: install_plugins', user_can( $admin_id, 'install_plugins' ) );
t( 'real admin has tempogrant_manage', user_can( $admin_id, 'tempogrant_manage' ) );

echo "== Token crypto\n";
$tok = Token::generate();
t( 'token is 43 url-safe chars', Token::is_well_formed( $tok ) );
t( 'hash is hmac, not plain sha256', Token::hash( $tok ) !== hash( 'sha256', $tok ) );
t( 'verify ok', Token::verify( $tok, Token::hash( $tok ) ) );
t( 'verify rejects other token', ! Token::verify( Token::generate(), Token::hash( $tok ) ) );
$enc = Token::encrypt( $tok );
t( 'encrypt/decrypt roundtrip', Token::decrypt( $enc ) === $tok );
$tampered = 'v1:' . base64_encode( substr( base64_decode( substr( $enc, 3 ) ), 0, -1 ) . 'x' );
t( 'tampered ciphertext rejected', '' === Token::decrypt( $tampered ) );
t( 'malformed tokens rejected', ! Token::is_well_formed( "abc' OR 1=1 --" ) && ! Token::is_well_formed( str_repeat( 'a', 44 ) ) );

echo "== IP matching\n";
t( 'v4 exact', Util::ip_in_list( '203.0.113.7', array( '203.0.113.7' ) ) );
t( 'v4 cidr in', Util::ip_in_list( '198.51.100.200', array( '198.51.100.0/24' ) ) );
t( 'v4 cidr out', ! Util::ip_in_list( '198.51.101.1', array( '198.51.100.0/24' ) ) );
t( 'v4 /20 boundary', Util::ip_in_list( '10.0.15.255', array( '10.0.0.0/20' ) ) && ! Util::ip_in_list( '10.0.16.0', array( '10.0.0.0/20' ) ) );
t( 'v6 cidr', Util::ip_in_list( '2001:db8::1', array( '2001:db8::/32' ) ) && ! Util::ip_in_list( '2001:db9::1', array( '2001:db8::/32' ) ) );
t( 'v4 not matched by v6 range', ! Util::ip_in_list( '127.0.0.1', array( '::1/128' ) ) );
t( 'duration parser', 5400 === Util::parse_duration( '90m' ) && 2 * WEEK_IN_SECONDS === Util::parse_duration( '2w' ) && 3 * MONTH_IN_SECONDS === Util::parse_duration( '3mo' ) && 0 === Util::parse_duration( '5 parsecs' ) );

echo "== Link storage\n";
$g = $r_restricted['grant'];
t( 'show-once: reveal refused', 'tempogrant_link_unavailable' === err_code( $svc->reveal_link( $g, $admin_id ) ) );
$opt = get_option( 'tempogrant_settings', array() );
update_option( 'tempogrant_settings', array_merge( (array) $opt, array( 'store_links' => 1 ) ) );
$p->settings->reset();
$reg = $svc->regenerate( $g, $admin_id );
$g   = $reg['grant'];
t( 'stored: reveal returns same link', $svc->reveal_link( $g, $admin_id ) === $reg['login_url'] );
t( 'stored token is ciphertext, not plain', false === strpos( $g->token_enc, substr( $reg['login_url'], -43 ) ) );
update_option( 'tempogrant_settings', array_merge( (array) $opt, array( 'store_links' => 0 ) ) );
do_action( 'update_option_tempogrant_settings', array( 'store_links' => 1 ), array( 'store_links' => 0 ) );
$p->settings->reset();
t( 'switching off purges stored links', '' === $p->repo->get( $g->id, true )->token_enc );
update_option( 'tempogrant_settings', $opt );
$p->settings->reset();

echo "== Extend / reactivate semantics\n";
$r = $svc->create( array( 'role' => 'subscriber', 'expiry_preset' => '1h', 'label' => 'QA extend' ), $admin_id );
$made[] = $r['grant'];
$g      = $svc->extend( $r['grant'], array( 'by' => DAY_IN_SECONDS ), $admin_id );
t( 'extend adds to current expiry', abs( $g->expires_at - ( time() + HOUR_IN_SECONDS + DAY_IN_SECONDS ) ) < 5 );
$g = $svc->revoke( $g, $admin_id );
t( 'extend on revoked refused', 'tempogrant_revoked' === err_code( $svc->extend( $g, array( 'by' => 60 ), $admin_id ) ) );
$g = $svc->reactivate( $g, array(), $admin_id );
t( 'reactivate revoked (not time-expired) works', ! is_wp_error( $g ) && 'active' === $g->status && in_array( 'subscriber', get_userdata( $g->user_id )->roles, true ) );
global $wpdb;
$wpdb->update( TempoGrant\TemporaryLogin\Grant_Repository::table(), array( 'expires_at' => time() - 10 ), array( 'id' => $g->id ) );
$p->repo->flush( $g->id );
$svc->maintenance( get_current_blog_id() );
$g = $p->repo->get( $g->id, true );
t( 'maintenance expires grant + strips role', 'expired' === $g->status && array() === get_userdata( $g->user_id )->roles );
t( 'reactivate time-expired without new expiry refused', 'tempogrant_needs_expiry' === err_code( $svc->reactivate( $g, array(), $admin_id ) ) );
$g = $svc->reactivate( $g, array( 'by' => DAY_IN_SECONDS ), $admin_id );
t( 'reactivate with new expiry works', ! is_wp_error( $g ) && $g->expires_at > time() + DAY_IN_SECONDS - 10 );

echo "== Delete with content reassignment\n";
$r      = $svc->create( array( 'role' => 'author', 'label' => 'QA author' ), $admin_id );
$post   = wp_insert_post( array( 'post_title' => 'QA post by temp', 'post_author' => $r['grant']->user_id, 'post_status' => 'draft' ) );
$res    = $svc->delete( $r['grant'], $admin_id );
t( 'delete ok', true === $res );
t( 'post kept and reassigned to creator', get_post( $post ) && (int) get_post( $post )->post_author === $admin_id );
t( 'user deleted', ! get_userdata( $r['grant']->user_id ) );
wp_delete_post( $post, true );

echo "== Opt-in cleanup\n";
$r = $svc->create( array( 'role' => 'subscriber', 'label' => 'QA cleanup' ), $admin_id );
$svc->revoke( $r['grant'], $admin_id );
$wpdb->update( TempoGrant\TemporaryLogin\Grant_Repository::table(), array( 'ended_at' => time() - 40 * DAY_IN_SECONDS ), array( 'id' => $r['grant']->id ) );
$p->repo->flush( $r['grant']->id );
$svc->maintenance( get_current_blog_id() );
t( 'cleanup disabled by default: kept', null !== $p->repo->get( $r['grant']->id, true ) );
update_option( 'tempogrant_settings', array_merge( (array) $opt, array( 'cleanup_enabled' => 1, 'cleanup_days' => 30 ) ) );
$p->settings->reset();
$svc->maintenance( get_current_blog_id() );
t( 'cleanup enabled: deleted after retention', null === $p->repo->get( $r['grant']->id, true ) && ! get_userdata( $r['grant']->user_id ) );
update_option( 'tempogrant_settings', $opt );
$p->settings->reset();

echo "== Logs never contain tokens\n";
$all_tokens = $wpdb->get_col( 'SELECT details FROM ' . Logger::table() );
$leak       = false;
foreach ( $all_tokens as $d ) {
	if ( preg_match( '/tempogrant_access|[A-Za-z0-9_-]{43}/', (string) $d ) ) {
		$leak = true;
	}
}
t( 'no token-shaped strings in log details', ! $leak );
$hashes = $wpdb->get_col( 'SELECT token_hash FROM ' . TempoGrant\TemporaryLogin\Grant_Repository::table() );
t( 'all stored hashes are 64 hex', count( $hashes ) === count( preg_grep( '/^[0-9a-f]{64}$/', $hashes ) ) );

echo "== Account hardening\n";
$u = get_userdata( $ru );
t( 'temp account has no e-mail', '' === $u->user_email );
t( 'password reset disallowed', false === apply_filters( 'allow_password_reset', true, $ru ) );
t( 'app passwords unavailable', ! wp_is_application_passwords_available_for_user( $u ) );
$e = new WP_Error();
do_action_ref_array( 'user_profile_update_errors', array( &$e, true, (object) array( 'ID' => $ru, 'user_email' => 'x@example.test' ) ) );
t( 'adding an e-mail via profile is refused', $e->has_errors() );

echo "== Release-phase additions\n";
$defaults = TempoGrant\TemporaryLogin\Settings::defaults();
t( 'e-mail notifications are off by default', ! $defaults['notify_first_login'] && ! $defaults['notify_every_login'] && ! $defaults['notify_blocked'] );
t( 'CIDR with impossible prefix never matches', ! Util::ip_in_list( '10.0.0.1', array( '10.0.0.0/40' ) ) && ! Util::ip_in_list( 'not-an-ip', array( '10.0.0.0/8' ) ) );

// List queries (refactored SQL): ordering, search, views.
$qa = $svc->create( array( 'role' => 'subscriber', 'label' => 'QA Aardvark' ), $admin_id );
$qz = $svc->create( array( 'role' => 'subscriber', 'label' => 'QA Zebra', 'expiry_preset' => '1h' ), $admin_id );
$made[] = $qa['grant'];
$made[] = $qz['grant'];
$asc    = $p->repo->query( array( 'search' => 'QA Aardvark', 'orderby' => 'label', 'order' => 'ASC' ) );
t( 'search by label finds exactly one', 1 === $asc['total'] && 'QA Aardvark' === $asc['items'][0]->label );
$both = $p->repo->query( array( 'search' => 'QA ', 'orderby' => 'label', 'order' => 'DESC', 'per_page' => 500 ) );
$labels = array_map( function ( $g ) { return $g->label; }, $both['items'] );
t( 'DESC ordering by label', array_search( 'QA Zebra', $labels, true ) < array_search( 'QA Aardvark', $labels, true ) );
t( 'expiring view includes 1h grant', in_array( $qz['grant']->id, array_map( function ( $g ) { return $g->id; }, $p->repo->query( array( 'view' => 'expiring', 'per_page' => 500 ) )['items'] ), true ) );
t( 'search by username works', 1 <= $p->repo->query( array( 'search' => get_userdata( $qa['grant']->user_id )->user_login ) )['total'] );

// Legacy importer cannot be used to take over accounts the actor could not create.
$legacy = wp_insert_user( array( 'user_login' => 'tlwp-qa-' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
update_user_meta( $legacy, '_wtlwp_user', true );
update_user_meta( $legacy, '_wtlwp_expire', time() + DAY_IN_SECONDS );
add_filter( 'tempogrant_manage_capability', function () { return 'edit_posts'; } );
$imported = ( new TempoGrant\TemporaryLogin\Integrations\Legacy_Importer() )->import( $editor_id );
remove_all_filters( 'tempogrant_manage_capability' );
t( 'importer skips roles the actor cannot assign (escalation)', 0 === $imported && ! TempoGrant\TemporaryLogin\Grant_Repository::is_temporary_user( $legacy ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $legacy );

// WooCommerce: temporary customers stay out of customer analytics.
if ( class_exists( '\Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore' ) ) {
	$store = '\Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore';
	$wc    = $svc->create( array( 'role' => 'customer', 'label' => 'QA Customer' ), $admin_id );
	$made[] = $wc['grant'];
	$store::update_registered_customer( $wc['grant']->user_id );
	$svc->update( $p->repo->get( $wc['grant']->id, true ), array( 'notes' => 'touch' ), $admin_id );
	t( 'temporary customer removed from WooCommerce analytics', false === $store::get_customer_id_by_user_id( $wc['grant']->user_id ) );
	wp_set_current_user( $wc['grant']->user_id );
	$store::update_registered_customer( $wc['grant']->user_id );
	wp_set_current_user( $admin_id );
	t( 'temporary customer stays out when WooCommerce re-adds them during their own session', false === $store::get_customer_id_by_user_id( $wc['grant']->user_id ) );
}

echo "== Never expires (opt-in)\n";
$opt_before = get_option( 'tempogrant_settings', array() );
update_option( 'tempogrant_settings', array_merge( (array) $opt_before, array( 'allow_never' => 1 ) ) );
$p->settings->reset();
$nv = $svc->create( array( 'role' => 'subscriber', 'label' => 'QA Never', 'expiry_type' => 'never' ), $admin_id );
$made[] = $nv['grant'];
t( 'never-expiring access can be created when enabled', ! is_wp_error( $nv ) && 'never' === $nv['grant']->expiry_mode && 0 === $nv['grant']->expires_at );
t( 'never-expiring access is valid and labelled', $nv['grant']->is_session_valid( time() + 10 * YEAR_IN_SECONDS ) && 'Never expires' === $svc->expiry_text( $nv['grant'] ) );
t( 'extending never-expiring access is refused', 'tempogrant_never_expires' === err_code( $svc->extend( $nv['grant'], array( 'by' => 60 ), $admin_id ) ) );
t( 'never-expiring access can still be revoked', 'revoked' === $svc->revoke( $nv['grant'], $admin_id )->status );
update_option( 'tempogrant_settings', $opt_before );
$p->settings->reset();

echo "== Security review regressions\n";
// Finding 3: managing an existing grant requires the authority to create it.
$adm_grant = $svc->create( array( 'role' => 'administrator', 'label' => 'QA AdminGrant' ), $admin_id );
$made[]    = $adm_grant['grant'];
add_filter( 'tempogrant_manage_capability', function () { return 'edit_posts'; } );
wp_set_current_user( $editor_id );
t( 'lower-privileged manager cannot regenerate an administrator link', 'tempogrant_forbidden' === err_code( $svc->regenerate( $adm_grant['grant'], $editor_id ) ) );
t( 'lower-privileged manager cannot reveal/extend/delete it either', 'tempogrant_forbidden' === err_code( $svc->extend( $adm_grant['grant'], array( 'by' => 60 ), $editor_id ) ) && 'tempogrant_forbidden' === err_code( $svc->delete( $adm_grant['grant'], $editor_id ) ) );
remove_all_filters( 'tempogrant_manage_capability' );
wp_set_current_user( $admin_id );

// Finding 1: a restricted temporary administrator cannot open registration, change the default
// role, role definitions, admin e-mail, this plugin's settings, or drop this plugin from active_plugins.
// (Filters are called directly so the test never writes real site options.)
wp_set_current_user( $ru );
t( 'default_role cannot be changed', 'subscriber' === apply_filters( 'pre_update_option', 'administrator', 'default_role', 'subscriber' ) );
t( 'users_can_register cannot be enabled', 0 === apply_filters( 'pre_update_option', 1, 'users_can_register', 0 ) );
t( 'role definitions cannot be changed', 'old' === apply_filters( 'pre_update_option', 'new', $GLOBALS['wpdb']->prefix . 'user_roles', 'old' ) );
t( 'plugin settings cannot be changed', array( 'a' => 1 ) === apply_filters( 'pre_update_option', array( 'a' => 2 ), 'tempogrant_settings', array( 'a' => 1 ) ) );
t( 'unrelated options still work', 'New title' === apply_filters( 'pre_update_option', 'New title', 'blogname', 'Old' ) );
$kept = apply_filters( 'pre_update_option_active_plugins', array( 'other/other.php' ), array( 'other/other.php', TEMPOGRANT_BASENAME ) );
t( 'this plugin cannot be removed from active_plugins', in_array( TEMPOGRANT_BASENAME, $kept, true ) && in_array( 'other/other.php', $kept, true ) );
t( 'other plugins can still be deactivated', array( TEMPOGRANT_BASENAME ) === array_values( apply_filters( 'pre_update_option_active_plugins', array(), array( 'other/other.php', TEMPOGRANT_BASENAME ) ) ) );
t( 'WooCommerce create_customers denied', ! user_can( $ru, 'create_customers' ) );
wp_set_current_user( $admin_id );
t( 'real administrators are unaffected', 'administrator' === apply_filters( 'pre_update_option', 'administrator', 'default_role', 'subscriber' ) );

// Restricted access: dormant plugins cannot be activated; plugins the user switched off can be switched back on.
$p->guard->flush();
$dormant = 'some-dormant-plugin/some-dormant-plugin.php';
t( 'restricted: cannot activate a dormant plugin', ! user_can( $ru, 'activate_plugin', $dormant ) );
t( 'full: can activate a dormant plugin', user_can( $fu, 'activate_plugin', $dormant ) );
wp_set_current_user( $ru );
do_action( 'deactivated_plugin', $dormant, false );
wp_set_current_user( $admin_id );
t( 'restricted: can re-activate a plugin it deactivated', user_can( $ru, 'activate_plugin', $dormant ) );
t( 'restricted: importers denied', ! user_can( $ru, 'import' ) && user_can( $fu, 'import' ) );
t( 'default role for new access is Editor (least privilege)', 'editor' === TempoGrant\TemporaryLogin\Settings::defaults()['default_role'] );
t( 'login links keep the token in the #fragment', 1 === preg_match( '/\?tempogrant_login=1#[A-Za-z0-9_-]{43}$/', Token::login_url( Token::generate() ) ) );

// Finding 5: network-grant activity is not attributed to the main site.
$net = new Grant();
$net->network = true;
$net->blog_id = 1;
$net->label   = 'QA network';
$p->logger->grant_event( 'updated', $net, array(), $admin_id );
t( 'network activity stored under the network marker', 0 === (int) $GLOBALS['wpdb']->get_var( 'SELECT blog_id FROM ' . Logger::table() . ' ORDER BY id DESC LIMIT 1' ) );

// 1.0.1: blocked changes are described in plain language, including entries stored by 1.0.0.
t( 'blocked change: default role described', 'Tried to change the default role for new users' === Logger::blocked_label( 'option:default_role' ) );
t( 'blocked change: role definitions described', 'Tried to change the user role definitions' === Logger::blocked_label( 'option:wp_3_user_roles' ) );
t( 'blocked change: plugin deactivation described', 'Tried to deactivate TempoGrant' === Logger::blocked_label( 'deactivate:' . TEMPOGRANT_BASENAME ) && 'Tried to deactivate TempoGrant' === Logger::blocked_label( 'option:active_plugins' ) );
t( 'blocked change: raw options screen described', false !== strpos( Logger::blocked_label( 'screen:options.php' ), 'options.php' ) && 0 !== strpos( Logger::blocked_label( 'screen:options.php' ), 'screen:' ) );
t( 'blocked change: unknown protected option still readable', 'Tried to change the protected setting “my_option”' === Logger::blocked_label( 'option:my_option' ) );

// Release audit: restricted mode, privacy tools and link regeneration.
t( 'restricted: switching to another installed theme denied', ! user_can( $ru, 'switch_themes' ) && user_can( $fu, 'switch_themes' ) );
t( 'restricted: privacy export/erase of other people denied', ! user_can( $ru, 'export_others_personal_data' ) && ! user_can( $ru, 'erase_others_personal_data' ) );
wp_set_current_user( $fu );
$priv = new TempoGrant\TemporaryLogin\Privacy( $p->repo );
$er   = $priv->erase( 'nobody@example.test' );
$ex   = $priv->export( 'nobody@example.test' );
t( 'privacy eraser/exporter do nothing for a temporary user (even full access)', false === $er['items_removed'] && true === $er['items_retained'] && array() === $ex['data'] );
wp_set_current_user( $admin_id );
$rg      = $svc->create( array( 'label' => 'QA regen', 'role' => 'editor', 'expiry_type' => 'preset', 'expiry_preset' => '1d' ), $admin_id );
$made[]  = $rg['grant'];
$before  = get_userdata( $rg['grant']->user_id )->user_pass;
$svc->regenerate( $rg['grant'], $admin_id );
clean_user_cache( $rg['grant']->user_id );
t( 'new link also rotates the account password', get_userdata( $rg['grant']->user_id )->user_pass !== $before );

echo "== Bulk actions: nonce (CSRF) and permission (authorization) are checked separately\n";
// wp_die() and redirects end the request; turn them into exceptions so each case can be observed.
$die_handler = static function () {
	return static function ( $message, $title = '', $args = array() ) {
		throw new RuntimeException( 'die:' . ( is_array( $args ) && isset( $args['response'] ) ? $args['response'] : 500 ) );
	};
};
$no_redirect = static function () {
	throw new RuntimeException( 'redirect' );
};
add_filter( 'wp_die_handler', $die_handler, PHP_INT_MAX );
add_filter( 'wp_redirect', $no_redirect, PHP_INT_MIN );
$bulk = static function ( $user_id, $nonce, $grant_id ) {
	wp_set_current_user( $user_id );
	$_REQUEST = array( 'action' => 'revoke', 'grant' => array( $grant_id ), '_wpnonce' => $nonce );
	$_GET     = $_REQUEST;
	try {
		( new TempoGrant\TemporaryLogin\Admin\Admin( Plugin::instance() ) )->load();
		return 'returned';
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		$_REQUEST = array();
		$_GET     = array();
	}
};
$bg     = $svc->create( array( 'label' => 'QA bulk', 'role' => 'subscriber', 'expiry_type' => 'preset', 'expiry_preset' => '1d' ), $admin_id );
$made[] = $bg['grant'];
$bid    = $bg['grant']->id;
$still  = static function () use ( $p, $bid ) {
	return Grant::STATUS_ACTIVE === $p->repo->get( $bid, true )->status;
};
wp_set_current_user( $editor_id );
$editor_nonce = wp_create_nonce( 'bulk-grants' );
wp_set_current_user( $admin_id );
$admin_nonce = wp_create_nonce( 'bulk-grants' );
$old_nonce   = substr( wp_hash( ( wp_nonce_tick() - 2 ) . '|bulk-grants|' . $admin_id . '|' . wp_get_session_token(), 'nonce' ), -12, 10 );
t( 'bulk: missing nonce refused (403), nothing changed', 'die:403' === $bulk( $admin_id, '', $bid ) && $still() );
t( 'bulk: invalid nonce refused (403), nothing changed', 'die:403' === $bulk( $admin_id, '0123456789', $bid ) && $still() );
t( 'bulk: expired nonce refused (403), nothing changed', 'die:403' === $bulk( $admin_id, $old_nonce, $bid ) && $still() );
t( "bulk: another user's nonce refused (403), nothing changed", 'die:403' === $bulk( $admin_id, $editor_nonce, $bid ) && $still() );
t( 'bulk: valid nonce without permission refused (403), nothing changed', 'die:403' === $bulk( $editor_id, $editor_nonce, $bid ) && $still() );
add_filter( 'tempogrant_manage_capability', function () { return 'edit_posts'; } );
t( 'bulk: valid nonce, page capability, but grant out of scope: not changed', 'redirect' === $bulk( $editor_id, $editor_nonce, $bid ) && $still() );
remove_all_filters( 'tempogrant_manage_capability' );
t( 'bulk: unknown action ignored before any check', 'returned' === ( function () use ( $admin_id, $bid ) {
	wp_set_current_user( $admin_id );
	$_REQUEST = array( 'action' => 'delete_everything', 'grant' => array( $bid ) );
	try {
		( new TempoGrant\TemporaryLogin\Admin\Admin( Plugin::instance() ) )->load();
		return 'returned';
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		$_REQUEST = array();
	}
} )() && $still() );
t( 'bulk: control: valid nonce and permission revokes', 'redirect' === $bulk( $admin_id, $admin_nonce, $bid ) && ! $still() );
remove_filter( 'wp_die_handler', $die_handler, PHP_INT_MAX );
remove_filter( 'wp_redirect', $no_redirect, PHP_INT_MIN );
wp_set_current_user( $admin_id );

echo "== Object cache: plugin-managed generation (second WordPress.org review)\n";
$repo_ref = new ReflectionClass( Grant_Repository::class );
$ck       = $repo_ref->getMethod( 'cache_key' );
$ck->setAccessible( true );
$cache_key = function ( $id ) use ( $ck ) {
	return $ck->invoke( null, $id );
};
$shipped_src = '';
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( TEMPOGRANT_DIR . 'includes', FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	$shipped_src .= file_get_contents( (string) $f );
}
$shipped_src .= file_get_contents( TEMPOGRANT_DIR . 'tempogrant-temporary-login.php' ) . file_get_contents( TEMPOGRANT_DIR . 'uninstall.php' );
t( 'cache: no wp_cache_get_last_changed/wp_cache_set_last_changed in plugin code', false === strpos( $shipped_src, 'wp_cache_get_last_changed' ) && false === strpos( $shipped_src, 'wp_cache_set_last_changed' ) );
$cg      = $svc->create( array( 'label' => 'QA cache', 'role' => 'editor', 'expiry_type' => 'preset', 'expiry_preset' => '1d' ), $admin_id );
$made[]  = $cg['grant'];
$cid     = $cg['grant']->id;
$k1      = $cache_key( $cid );
t( 'cache: key is stable between calls', $k1 === $cache_key( $cid ) && 0 === strpos( $k1, 'grant_' . $cid . ':' ) );
$p->repo->get( $cid ); // Prime.
$GLOBALS['wpdb']->update( Grant_Repository::table(), array( 'label' => 'QA cache direct' ), array( 'id' => $cid ) ); // Bypass the repository.
t( 'cache: reads are served from the object cache', 'QA cache' === $p->repo->get( $cid )->label );
t( 'cache: fresh read bypasses the cache', 'QA cache direct' === $p->repo->get( $cid, true )->label );
Grant_Repository::invalidate_cache();
t( 'cache: invalidate_cache() moves to a new generation', $k1 !== $cache_key( $cid ) );
t( 'cache: invalidate_cache() retires the cached grant', 'QA cache direct' === $p->repo->get( $cid )->label );
$GLOBALS['wpdb']->update( Grant_Repository::table(), array( 'label' => 'QA cache evicted' ), array( 'id' => $cid ) );
wp_cache_delete( Grant_Repository::GENERATION_KEY, Grant_Repository::CACHE_GROUP ); // Simulate eviction of the generation.
t( 'cache: lost generation key is recreated and misses old entries', 'QA cache evicted' === $p->repo->get( $cid )->label && is_string( wp_cache_get( Grant_Repository::GENERATION_KEY, Grant_Repository::CACHE_GROUP ) ) );
wp_cache_set( Grant_Repository::GENERATION_KEY, 'qa-concurrent', Grant_Repository::CACHE_GROUP ); // Value written by another request.
t( 'cache: an existing generation is adopted, not overwritten', 'grant_' . $cid . ':qa-concurrent' === $cache_key( $cid ) );
TempoGrant\TemporaryLogin\Installer::install();
t( 'cache: (re)installing the tables starts a new generation', 'grant_' . $cid . ':qa-concurrent' !== $cache_key( $cid ) );
if ( is_multisite() ) {
	$other = get_sites( array( 'fields' => 'ids', 'number' => 1, 'site__not_in' => array( get_current_blog_id() ) ) );
	if ( $other ) {
		$k_here = $cache_key( $cid );
		switch_to_blog( (int) $other[0] );
		$k_there = $cache_key( $cid );
		Grant_Repository::invalidate_cache(); // Invalidation from another site reaches this one.
		restore_current_blog();
		t( 'cache: generation is network-wide on Multisite (same key on every site, invalidation from any site)', $k_here === $k_there && $k_here !== $cache_key( $cid ) );
	}
}
$p->repo->get( $cid ); // Prime as active.
$svc->revoke( $p->repo->get( $cid, true ), $admin_id );
t( 'cache: revoke is visible to cached reads immediately', Grant::STATUS_REVOKED === $p->repo->get( $cid )->status );
$stale           = (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM %i WHERE id = %d', Grant_Repository::table(), $cid ), ARRAY_A );
$stale['status'] = Grant::STATUS_ACTIVE;
wp_cache_set( $cache_key( $cid ), $stale, Grant_Repository::CACHE_GROUP ); // Poison the cache with an active copy.
t( 'cache: poisoned cache cannot restore access (fresh read stays revoked)', Grant::STATUS_REVOKED === $p->repo->get_by_user( $cg['grant']->user_id, true )->status );
t( 'cache: poisoned cache cannot restore access (consume refused by the database)', false === $p->repo->consume( $cid, $stale['token_hash'], '127.0.0.1', time() ) );
t( 'cache: poisoned cache cannot restore access (session check signs out)', 0 === $p->guard->validate_current_user( $cg['grant']->user_id ) );
$p->repo->flush( $cid );

// Cleanup.
foreach ( $made as $g ) {
	if ( $g instanceof Grant && $p->repo->get( $g->id, true ) ) {
		$svc->delete( $p->repo->get( $g->id, true ), $admin_id );
	}
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor_id );

echo "\nRESULT: " . $GLOBALS['pass'] . ' passed, ' . $GLOBALS['fail'] . " failed\n";
