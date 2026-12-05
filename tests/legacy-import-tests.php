<?php
/**
 * Regression tests for the "Temporary Login Without Password" importer (WordPress.org review).
 *
 * The reference plugin (temporary-login-without-password 1.9.12) stores `_wtlwp_expire` as a GMT timestamp, or,
 * for the "after access" options, as the option key (e.g. "day_after_access") that it replaces with
 * "first use + duration" the first time the link is used; disabling an account sets it to "now".
 *
 * Run from the WordPress root (single site, plugin active, "Temporary Login Without Password" NOT active):
 *   wp eval-file wp-content/plugins/tempogrant-temporary-login/tests/legacy-import-tests.php
 * Creates its own users and grants and removes them at the end. Do not run on production sites.
 */

use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Grant_Repository;
use TempoGrant\TemporaryLogin\Integrations\Legacy_Importer;

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;
function lt( $name, $cond, $extra = '' ) {
	if ( $cond ) {
		$GLOBALS['pass']++;
		echo "  PASS  $name\n";
	} else {
		$GLOBALS['fail']++;
		echo "  FAIL  $name $extra\n";
	}
}

$p     = Plugin::instance();
$now   = time();
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'meta_key' => Grant_Repository::USER_META, 'meta_compare' => 'NOT EXISTS' ) )[0];
wp_set_current_user( $admin );
$durations = array( 'hour' => HOUR_IN_SECONDS, '3_hours' => 3 * HOUR_IN_SECONDS, 'day' => DAY_IN_SECONDS, '3_days' => 3 * DAY_IN_SECONDS, 'week' => WEEK_IN_SECONDS, 'month' => MONTH_IN_SECONDS );

echo "== Expiry derivation (Legacy_Importer::legacy_expiry)\n";
$e = static function ( $expire, $last = 0, $count = 0 ) use ( $now ) {
	return Legacy_Importer::legacy_expiry( $expire, $last, $count, $now );
};
$r = $e( (string) ( $now + 3600 ) );
lt( 'future timestamp: active, fixed, same expiry', Grant::STATUS_ACTIVE === $r['status'] && Grant::MODE_FIXED === $r['mode'] && $now + 3600 === $r['expires_at'] );
$r = $e( $now + 3600 );
lt( 'future timestamp stored as int: active', Grant::STATUS_ACTIVE === $r['status'] && $now + 3600 === $r['expires_at'] );
$r = $e( ( $now + 3600 ) . '.75' );
lt( 'future timestamp with a fraction (old plugin adds a float): active, rounded down', Grant::STATUS_ACTIVE === $r['status'] && $now + 3600 === $r['expires_at'] );
$r = $e( (float) ( $now + 3600 ) );
lt( 'future timestamp stored as float: active', Grant::STATUS_ACTIVE === $r['status'] && $now + 3600 === $r['expires_at'] );
$r = $e( (string) ( $now - 60 ), $now - 600, 2 );
lt( 'past timestamp: expired at that time', Grant::STATUS_EXPIRED === $r['status'] && $now - 60 === $r['expires_at'] && 'expired' === $r['reason'] );
$r = $e( (string) $now );
lt( 'timestamp = now (account disabled in the old plugin): expired', Grant::STATUS_EXPIRED === $r['status'] );
foreach ( $durations as $key => $seconds ) {
	$r = $e( $key . '_after_access' );
	lt( "unused {$key}_after_access: countdown pending, duration $seconds s", Grant::STATUS_ACTIVE === $r['status'] && Grant::MODE_FIRST_USE === $r['mode'] && 0 === $r['expires_at'] && $seconds === $r['duration'] );
	$r = $e( $key . '_after_access', $now - 120, 1 );
	lt( "used {$key}_after_access: expired, countdown never restarted", Grant::STATUS_EXPIRED === $r['status'] && Grant::MODE_FIXED === $r['mode'] && 0 === $r['duration'] && 'ambiguous' === $r['reason'] );
}
$r = $e( 'day_after_access', 0, 3 );
lt( 'after-access key with a login count but no last-login time: expired', Grant::STATUS_EXPIRED === $r['status'] );
$r = $e( 'day_after_access', $now - 120, 0 );
lt( 'after-access key with a last-login time but no count: expired', Grant::STATUS_EXPIRED === $r['status'] );
$r = $e( 'fortnight_after_access' );
lt( 'unknown after-access option (custom tlwp_expiry_options key): expired, no invented duration', Grant::STATUS_EXPIRED === $r['status'] && 0 === $r['duration'] );
foreach ( array( "''" => '', "'0'" => '0', '0 (int)' => 0, 'null' => null, 'false' => false, "'abc'" => 'abc', "'-5'" => '-5', "'1e12'" => '1e12', "'{$now}abc'" => $now . 'abc', 'milliseconds' => (string) ( ( $now + 3600 ) * 1000 ), 'array' => array( $now + 3600 ), "'custom_date'" => 'custom_date', "'_after_access'" => '_after_access', "'Day_After_Access'" => 'Day_After_Access' ) as $label => $value ) {
	$r = $e( $value );
	lt( "malformed or missing value $label: expired (fails closed)", Grant::STATUS_EXPIRED === $r['status'] && Grant::MODE_FIXED === $r['mode'] && 'ambiguous' === $r['reason'] );
}

echo "== Import of legacy accounts\n";
$users = array();
$make  = static function ( $slug, array $meta, $role = 'editor' ) use ( &$users ) {
	$id = wp_insert_user( array( 'user_login' => 'tlwp_qa_' . $slug . '_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => $role, 'user_email' => 'tlwp-' . $slug . '-' . wp_rand() . '@example.test', 'first_name' => 'Legacy', 'last_name' => $slug ) );
	update_user_meta( $id, '_wtlwp_user', true );
	update_user_meta( $id, '_wtlwp_token', bin2hex( random_bytes( 32 ) ) );
	update_user_meta( $id, '_wtlwp_created', time() - DAY_IN_SECONDS );
	foreach ( $meta as $k => $v ) {
		update_user_meta( $id, $k, $v );
	}
	$users[ $slug ] = $id;
	return $id;
};
$make( 'fixed_active', array( '_wtlwp_expire' => (string) ( $now + DAY_IN_SECONDS ) ) );
$make( 'fixed_used', array( '_wtlwp_expire' => (string) ( $now + DAY_IN_SECONDS ), '_wtlwp_last_login' => $now - 300, '_wtlwp_login_count' => 3 ) );
$make( 'fixed_expired', array( '_wtlwp_expire' => (string) ( $now - HOUR_IN_SECONDS ), '_wtlwp_last_login' => $now - 2 * HOUR_IN_SECONDS, '_wtlwp_login_count' => 1 ) );
$make( 'disabled', array( '_wtlwp_expire' => (string) ( $now - 5 ) ) );
$make( 'after_unused', array( '_wtlwp_expire' => 'week_after_access' ) );
$make( 'after_used', array( '_wtlwp_expire' => 'day_after_access', '_wtlwp_last_login' => $now - 600, '_wtlwp_login_count' => 1 ) );
$make( 'after_unknown', array( '_wtlwp_expire' => 'fortnight_after_access' ) );
$make( 'missing', array() );
$make( 'malformed', array( '_wtlwp_expire' => 'garbage' ) );
$make( 'limit_reached', array( '_wtlwp_expire' => (string) ( $now + DAY_IN_SECONDS ), '_wtlwp_max_login_limit' => 1, '_wtlwp_login_count' => 1, '_wtlwp_last_login' => $now - 60 ) );
// A legacy account whose role the old plugin removed on deactivation (kept in its backup option).
$no_role = $make( 'fixed_no_role', array( '_wtlwp_expire' => (string) ( $now + DAY_IN_SECONDS ) ), '' );
$backup  = get_option( 'temporary_logins_data', array() );
$backup  = is_array( $backup ) ? $backup : array();
$backup[ $no_role ] = 'author';
update_option( 'temporary_logins_data', $backup );

$pending = Legacy_Importer::pending_user_ids();
lt( 'all legacy accounts detected', ! array_diff( array_values( $users ), $pending ) );
$count = ( new Legacy_Importer() )->import( $admin );
lt( 'import reports every account', ! is_wp_error( $count ) && $count >= count( $users ), is_wp_error( $count ) ? $count->get_error_message() : "($count)" );

$g = array();
foreach ( $users as $slug => $id ) {
	$g[ $slug ] = $p->repo->get_by_user( $id, true );
	clean_user_cache( $id );
}
$roles = static function ( $slug ) use ( $users ) {
	clean_user_cache( $users[ $slug ] );
	return (array) get_userdata( $users[ $slug ] )->roles;
};
lt( 'every account has a grant', count( array_filter( $g ) ) === count( $users ) );

lt( 'fixed, unused: active with the same expiry', Grant::STATUS_ACTIVE === $g['fixed_active']->status && $now + DAY_IN_SECONDS === $g['fixed_active']->expires_at && 0 === $g['fixed_active']->first_used_at );
lt( 'fixed, unused: keeps its role', array( 'editor' ) === $roles( 'fixed_active' ) );
lt( 'fixed, used: active, usage history kept', Grant::STATUS_ACTIVE === $g['fixed_used']->status && 3 === $g['fixed_used']->use_count && $now - 300 === $g['fixed_used']->last_used_at && $now - 300 === $g['fixed_used']->first_used_at );
lt( 'fixed, expired: expired, never reactivated', Grant::STATUS_EXPIRED === $g['fixed_expired']->status && $now - HOUR_IN_SECONDS === $g['fixed_expired']->expires_at && $now - HOUR_IN_SECONDS === $g['fixed_expired']->ended_at );
lt( 'fixed, expired: role removed', array() === $roles( 'fixed_expired' ) );
lt( 'disabled in the old plugin: expired, role removed', Grant::STATUS_EXPIRED === $g['disabled']->status && array() === $roles( 'disabled' ) );
lt( 'after access, unused: countdown pending (no expiry yet), one week', Grant::STATUS_ACTIVE === $g['after_unused']->status && Grant::MODE_FIRST_USE === $g['after_unused']->expiry_mode && 0 === $g['after_unused']->expires_at && WEEK_IN_SECONDS === $g['after_unused']->expiry_duration );
lt( 'after access, used: expired (the reviewer\'s case), role removed', Grant::STATUS_EXPIRED === $g['after_used']->status && 0 === $g['after_used']->expiry_duration && array() === $roles( 'after_used' ) );
lt( 'after access, used: usage history kept', 1 === $g['after_used']->use_count && $now - 600 === $g['after_used']->last_used_at );
lt( 'after access, used: the reason is shown to administrators', false !== strpos( $g['after_used']->notes, 'Imported as expired' ) );
lt( 'after access, used: the session check refuses it', ! $g['after_used']->is_session_valid() && ! $g['after_used']->should_hold_role() );
lt( 'after access, unknown option: expired', Grant::STATUS_EXPIRED === $g['after_unknown']->status );
lt( 'missing expiry: expired (fails closed)', Grant::STATUS_EXPIRED === $g['missing']->status && array() === $roles( 'missing' ) );
lt( 'malformed expiry: expired (fails closed)', Grant::STATUS_EXPIRED === $g['malformed']->status );
lt( 'usage limit reached: sign-in refused', 'limit_reached' === $g['limit_reached']->login_block_reason( '127.0.0.1' ) );
lt( 'role restored from the old plugin\'s backup for a valid account', array( 'author' ) === $roles( 'fixed_no_role' ) && 'author' === $g['fixed_no_role']->role );
$left = get_option( 'temporary_logins_data', array() );
lt( 'imported accounts removed from the old plugin\'s role backup', ! isset( $left[ $no_role ] ) );
lt( 'legacy metadata and plain-text tokens removed', '' === get_user_meta( $users['fixed_active'], '_wtlwp_token', true ) && '' === get_user_meta( $users['after_used'], '_wtlwp_expire', true ) && '' === get_user_meta( $users['after_used'], '_wtlwp_user', true ) );
lt( 'e-mail address removed from imported accounts', '' === get_userdata( $users['fixed_active'] )->user_email );

echo "== Countdown behaviour after import\n";
global $wpdb;
$hash = static function ( Grant $grant ) use ( $wpdb ) {
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT token_hash FROM %i WHERE id = %d', Grant_Repository::table(), $grant->id ) );
};
$used = $g['after_used'];
$consumed = $p->repo->consume( $used->id, $hash( $used ), '127.0.0.1', $now + 10 );
$after    = $p->repo->get( $used->id, true );
lt( 'used after-access account cannot be consumed (countdown not restarted)', ! $consumed && $used->expires_at === $after->expires_at && $used->use_count === $after->use_count && Grant::STATUS_EXPIRED === $after->status );
$fresh = $g['after_unused'];
lt( 'unused after-access account starts its countdown at its first use', $p->repo->consume( $fresh->id, $hash( $fresh ), '127.0.0.1', $now + 10 ) && $now + 10 + WEEK_IN_SECONDS === $p->repo->get( $fresh->id, true )->expires_at );
lt( 'a second use does not restart that countdown', $p->repo->consume( $fresh->id, $hash( $fresh ), '127.0.0.1', $now + 500 ) && $now + 10 + WEEK_IN_SECONDS === $p->repo->get( $fresh->id, true )->expires_at );
$expired = $g['fixed_expired'];
lt( 'expired account cannot be consumed', ! $p->repo->consume( $expired->id, $hash( $expired ), '127.0.0.1', $now ) );

echo "== Repeated import\n";
$snapshot = static function () use ( $wpdb, $users ) {
	$ids = implode( ',', array_map( 'intval', $users ) );
	return $wpdb->get_results( 'SELECT * FROM ' . Grant_Repository::table() . " WHERE user_id IN ($ids) ORDER BY id", ARRAY_A ); // phpcs:ignore
};
$before = $snapshot();
$again  = ( new Legacy_Importer() )->import( $admin );
lt( 'second import imports nothing', 0 === $again, "($again)" );
lt( 'second import changes no grant', $before === $snapshot() );
lt( 'no duplicate grants', count( $before ) === count( $users ) );
// Legacy metadata appearing again (old plugin reinstalled and re-run on the same account) must not create a second grant.
update_user_meta( $users['fixed_expired'], '_wtlwp_user', true );
update_user_meta( $users['fixed_expired'], '_wtlwp_expire', (string) ( $now + WEEK_IN_SECONDS ) );
lt( 'an already imported account is not offered again', ! in_array( $users['fixed_expired'], Legacy_Importer::pending_user_ids(), true ) );
$third = ( new Legacy_Importer() )->import( $admin );
lt( 'and is not reimported or reactivated', 0 === $third && Grant::STATUS_EXPIRED === $p->repo->get_by_user( $users['fixed_expired'], true )->status );

echo "== Authorization\n";
$editor = wp_insert_user( array( 'user_login' => 'tlwp_qa_editor_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor', 'user_email' => 'tlwp-ed-' . wp_rand() . '@example.test' ) );
$r      = ( new Legacy_Importer() )->import( $editor );
lt( 'a user who cannot manage temporary access cannot import', is_wp_error( $r ) && 'tempogrant_forbidden' === $r->get_error_code() );
$r = ( new Legacy_Importer() )->import( (int) $g['fixed_active']->user_id );
lt( 'a temporary user cannot import', is_wp_error( $r ) && 'tempogrant_forbidden' === $r->get_error_code() );

// Cleanup.
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $users as $id ) {
	$grant = $p->repo->get_by_user( $id, true );
	if ( $grant ) {
		$p->service->delete( $grant, $admin );
	}
	if ( get_userdata( $id ) ) {
		wp_delete_user( $id );
	}
}
wp_delete_user( $editor );
$backup = get_option( 'temporary_logins_data', array() );
unset( $backup[ $no_role ] );
update_option( 'temporary_logins_data', $backup );

echo "\nLEGACY IMPORT RESULT: " . $GLOBALS['pass'] . ' passed, ' . $GLOBALS['fail'] . " failed\n";
