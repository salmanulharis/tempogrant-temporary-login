<?php
/**
 * WP-CLI commands.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\CLI;

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Integrations\Legacy_Importer;
use TempoGrant\TemporaryLogin\Installer;
use TempoGrant\TemporaryLogin\Migration;
use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Util;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manage temporary access links.
 *
 * Runs as the user given with --user, or as a trusted system actor when no
 * user is given (shell access already implies full control of the site).
 *
 * ## EXAMPLES
 *
 *     wp tempogrant create --role=editor --name="Jane (Acme Support)" --expires=3d
 *     wp tempogrant list --status=active
 *     wp tempogrant extend 12 --by=1d
 *     wp tempogrant revoke 12
 *     wp tempogrant migration status
 */
final class Command {

	/**
	 * Lists temporary access.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter: all, active, scheduled, expired, revoked.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - ids
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$plugin = $this->plugin();
		$result = $plugin->repo->query(
			array(
				'blog_id'  => is_multisite() && is_network_admin() ? null : get_current_blog_id(),
				'view'     => $assoc_args['status'],
				'per_page' => 10000,
			)
		);
		if ( 'ids' === $assoc_args['format'] ) {
			WP_CLI::line(
				implode(
					' ',
					array_map(
						static function ( Grant $g ) {
							return $g->id;
						},
						$result['items']
					)
				)
			);
			return;
		}
		$rows = array();
		foreach ( $result['items'] as $grant ) {
			$d      = $plugin->service->describe( $grant );
			$rows[] = array(
				'id'         => $d['id'],
				'name'       => $d['display_name'],
				'username'   => $d['username'],
				'role'       => $d['role_label'],
				'access'     => $d['access_mode'],
				'state'      => $d['state'],
				'expires'    => $d['expiry_text'],
				'uses'       => $d['max_uses'] ? $d['use_count'] . '/' . $d['max_uses'] : (string) $d['use_count'],
				'last_login' => $d['last_used_at'] ? Util::format_datetime( $d['last_used_at'] ) : '',
			);
		}
		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'id', 'name', 'username', 'role', 'access', 'state', 'expires', 'uses', 'last_login' ) );
	}

	/**
	 * Creates temporary access and prints the login link (shown once).
	 *
	 * ## OPTIONS
	 *
	 * [--role=<role>]
	 * : Role slug. Defaults to the configured default role.
	 *
	 * [--name=<name>]
	 * : Who the access is for.
	 *
	 * [--email=<email>]
	 * : Contact e-mail (used only to send the link).
	 *
	 * [--expires=<when>]
	 * : Duration such as 2h, 3d, 2w, 6mo; a date such as "2026-12-31 18:00" (site timezone); or "never".
	 * ---
	 * default: 1w
	 * ---
	 *
	 * [--after-first-login]
	 * : Start the countdown at the first sign-in instead of now.
	 *
	 * [--starts=<date>]
	 * : Access becomes usable at this date/time (site timezone).
	 *
	 * [--access=<level>]
	 * : restricted (default) or full.
	 *
	 * [--max-uses=<n>]
	 * : Maximum number of sign-ins with the link (0 = unlimited).
	 *
	 * [--ip=<list>]
	 * : Comma separated IP addresses / CIDR ranges allowed to use the link.
	 *
	 * [--skip-confirmation]
	 * : Sign in directly without the confirmation page (links may be consumed by e-mail scanners).
	 *
	 * [--super-admin]
	 * : Grant network-wide Super Admin access (multisite, network-activated only).
	 *
	 * [--notes=<text>]
	 * : Internal notes.
	 *
	 * [--send-email]
	 * : E-mail the link to --email.
	 *
	 * [--porcelain]
	 * : Output only the login link.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function create( $args, $assoc_args ) {
		$input = array(
			'label'           => isset( $assoc_args['name'] ) ? $assoc_args['name'] : '',
			'contact_email'   => isset( $assoc_args['email'] ) ? $assoc_args['email'] : '',
			'notes'           => isset( $assoc_args['notes'] ) ? $assoc_args['notes'] : '',
			'access_mode'     => isset( $assoc_args['access'] ) ? $assoc_args['access'] : null,
			'max_uses'        => isset( $assoc_args['max-uses'] ) ? (int) $assoc_args['max-uses'] : 0,
			'allowed_ips'     => isset( $assoc_args['ip'] ) ? $assoc_args['ip'] : '',
			'starts_at'       => isset( $assoc_args['starts'] ) ? $assoc_args['starts'] : '',
			'network'         => WP_CLI\Utils\get_flag_value( $assoc_args, 'super-admin', false ),
			'send_email'      => WP_CLI\Utils\get_flag_value( $assoc_args, 'send-email', false ),
			'require_confirm' => ! WP_CLI\Utils\get_flag_value( $assoc_args, 'skip-confirmation', false ),
		);
		if ( isset( $assoc_args['role'] ) ) {
			$input['role'] = $assoc_args['role'];
		}
		$input = array_merge( $input, $this->parse_expiry( $assoc_args['expires'] ) );
		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'after-first-login', false ) ) {
			$input['expiry_start'] = 'first_login';
		}

		$result = $this->plugin()->service->create( $input, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'porcelain', false ) ) {
			WP_CLI::line( $result['login_url'] );
			return;
		}
		$d = $this->plugin()->service->describe( $result['grant'] );
		WP_CLI::success( sprintf( 'Created access #%d for %s (%s, %s access). Expires: %s', $d['id'], $d['display_name'], $d['role_label'], $d['access_mode'], $d['expiry_text'] ) );
		WP_CLI::line( 'Login link (shown once): ' . $result['login_url'] );
	}

	/**
	 * Extends access.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Access ID(s).
	 *
	 * [--by=<duration>]
	 * : Add a duration such as 1h, 1d, 2w.
	 *
	 * [--until=<date>]
	 * : Set an exact expiry (site timezone).
	 *
	 * [--never]
	 * : Remove the expiry (must be allowed in settings).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function extend( $args, $assoc_args ) {
		$ext = $this->parse_extension( $assoc_args );
		foreach ( $args as $id ) {
			$result = $this->plugin()->service->extend( $this->grant( $id ), $ext, get_current_user_id() );
			$this->report( $result, sprintf( 'Extended #%d.', $id ) );
		}
	}

	/**
	 * Revokes access immediately and ends sessions.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Access ID(s).
	 *
	 * [--all]
	 * : Revoke every active access on this site.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function revoke( $args, $assoc_args ) {
		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false ) ) {
			$count = $this->plugin()->service->revoke_all( get_current_blog_id(), get_current_user_id() );
			$this->report( $count, sprintf( 'Revoked %d access link(s).', is_int( $count ) ? $count : 0 ) );
			return;
		}
		foreach ( $args as $id ) {
			$this->report( $this->plugin()->service->revoke( $this->grant( $id ), get_current_user_id() ), sprintf( 'Revoked #%d.', $id ) );
		}
	}

	/**
	 * Reactivates revoked or expired access.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Access ID.
	 *
	 * [--by=<duration>]
	 * : New duration from now (required when the expiry has passed).
	 *
	 * [--until=<date>]
	 * : New exact expiry.
	 *
	 * [--never]
	 * : No expiry.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function reactivate( $args, $assoc_args ) {
		$ext = ( isset( $assoc_args['by'] ) || isset( $assoc_args['until'] ) || isset( $assoc_args['never'] ) ) ? $this->parse_extension( $assoc_args ) : array();
		$this->report( $this->plugin()->service->reactivate( $this->grant( $args[0] ), $ext, get_current_user_id() ), sprintf( 'Reactivated #%d.', $args[0] ) );
	}

	/**
	 * Generates a new login link (the old one stops working, sessions end).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Access ID.
	 *
	 * [--porcelain]
	 * : Output only the link.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function regenerate( $args, $assoc_args ) {
		$result = $this->plugin()->service->regenerate( $this->grant( $args[0] ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'porcelain', false ) ) {
			WP_CLI::line( $result['login_url'] );
			return;
		}
		WP_CLI::success( 'New login link (shown once): ' . $result['login_url'] );
	}

	/**
	 * Permanently deletes temporary users. Their content is reassigned.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Access ID(s).
	 *
	 * [--reassign=<user-id>]
	 * : User who receives the content (defaults to the setting / creator / first admin).
	 *
	 * [--yes]
	 * : Skip confirmation.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function delete( $args, $assoc_args ) {
		WP_CLI::confirm( sprintf( 'Permanently delete %d temporary user(s)?', count( $args ) ), $assoc_args );
		$reassign = isset( $assoc_args['reassign'] ) ? (int) $assoc_args['reassign'] : 0;
		foreach ( $args as $id ) {
			$this->report( $this->plugin()->service->delete( $this->grant( $id ), get_current_user_id(), $reassign ), sprintf( 'Deleted #%d.', $id ) );
		}
	}

	/**
	 * Runs maintenance now: expiry, opt-in cleanup and log pruning.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function cleanup( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP-CLI signature.
		$this->plugin()->service->maintenance( get_current_blog_id() );
		WP_CLI::success( 'Maintenance complete.' );
	}

	/**
	 * Imports users from "Temporary Login Without Password".
	 *
	 * @subcommand import-legacy
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function import_legacy( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		$this->plugin();
		$count = ( new Legacy_Importer() )->import( get_current_user_id() );
		$this->report( $count, sprintf( 'Imported %d user(s). Generate new links for anyone who still needs access.', is_int( $count ) ? $count : 0 ) );
	}

	/**
	 * Upgrade from Secure Temporary Login (the plugin's previous name).
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status: show the upgrade state. run: approve and perform the upgrade (same as the "Upgrade now" button).
	 * rollback: move the data back for Secure Temporary Login 1.0.x and deactivate TempoGrant.
	 * ---
	 * options:
	 *   - status
	 *   - run
	 *   - rollback
	 * ---
	 *
	 * [--yes]
	 * : Skip the rollback confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tempogrant migration status
	 *     wp db export before-rollback.sql && wp tempogrant migration rollback
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 * @return void
	 */
	public function migration( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'rollback' === $action ) {
			WP_CLI::confirm( 'Move all temporary access back to Secure Temporary Login 1.0.x and deactivate TempoGrant? Take a database backup first (wp db export).', $assoc_args );
			$result = Migration::rollback();
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
			WP_CLI::success( 'Rolled back. TempoGrant is deactivated. Activate Secure Temporary Login 1.0.x now (it may already be active) so expiry stays enforced.' );
			return;
		}
		if ( 'run' === $action && is_multisite() && Migration::coverage_problem() ) {
			WP_CLI::error( 'Network-activate TempoGrant first (or activate it on every site where Secure Temporary Login is active).' );
		}
		$was_ready = Migration::is_ready();
		$state     = 'run' === $action ? Migration::refresh( true ) : Migration::state();
		if ( 'run' === $action && 'ready' === $state && ! $was_ready ) {
			Installer::take_over();
		}
		$record = get_site_option( Migration::STATE_OPTION, array() );
		WP_CLI::line( 'State: ' . $state );
		WP_CLI::line( 'Secure Temporary Login data present: ' . ( Migration::legacy_data_present() ? 'yes' : 'no' ) );
		$copies = Migration::active_legacy_plugins();
		WP_CLI::line( 'Active copies of Secure Temporary Login: ' . ( $copies ? implode( ', ', $copies ) : 'none' ) );
		if ( is_array( $record ) && $record ) {
			foreach ( $record as $key => $value ) {
				$shown = in_array( $key, array( 'started_at', 'finished', 'rolled_back_at' ), true ) ? gmdate( 'Y-m-d H:i:s', (int) $value ) . ' UTC' : (string) $value;
				WP_CLI::line( sprintf( '%s: %s', $key, $shown ) );
			}
		}
		if ( 'run' === $action && 'ready' !== $state ) {
			WP_CLI::error( 'The upgrade did not complete (state: ' . $state . ').' );
		}
	}

	/**
	 * The plugin, once it manages access on this site.
	 *
	 * @return Plugin
	 */
	private function plugin() {
		if ( ! Migration::is_ready() ) {
			WP_CLI::error( 'TempoGrant is not managing temporary access yet (upgrade state: ' . Migration::state() . '). See: wp tempogrant migration status' );
		}
		return Plugin::instance();
	}

	/**
	 * Loads a grant or exits.
	 *
	 * @param mixed $id ID.
	 * @return Grant
	 */
	private function grant( $id ) {
		$grant = $this->plugin()->repo->get( (int) $id, true );
		if ( ! $grant || ! $this->plugin()->service->can_access( get_current_user_id(), $grant ) ) {
			WP_CLI::error( sprintf( 'Access #%s not found.', $id ) );
		}
		return $grant;
	}

	/**
	 * Converts --expires into service input.
	 *
	 * @param string $value Value.
	 * @return array
	 */
	private function parse_expiry( $value ) {
		$value = trim( (string) $value );
		if ( 'never' === strtolower( $value ) ) {
			return array( 'expiry_type' => 'never' );
		}
		$seconds = Util::parse_duration( $value );
		if ( $seconds ) {
			return array( 'expiry_type' => 'duration' ) + $this->seconds_input( $seconds );
		}
		if ( Util::parse_local_datetime( $value ) ) {
			return array(
				'expiry_type' => 'date',
				'expiry_date' => $value,
			);
		}
		WP_CLI::error( sprintf( 'Could not understand --expires=%s. Use e.g. 2h, 3d, 2w, "2026-12-31 18:00" or never.', $value ) );
		return array();
	}

	/**
	 * Expresses seconds as an amount in minutes (always exact).
	 *
	 * @param int $seconds Seconds.
	 * @return array
	 */
	private function seconds_input( $seconds ) {
		return array(
			'expiry_amount' => (int) ceil( $seconds / MINUTE_IN_SECONDS ),
			'expiry_unit'   => 'minutes',
		);
	}

	/**
	 * Converts --by/--until/--never into extension args.
	 *
	 * @param array $assoc_args Assoc.
	 * @return array
	 */
	private function parse_extension( array $assoc_args ) {
		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'never', false ) ) {
			return array( 'never' => true );
		}
		if ( isset( $assoc_args['until'] ) ) {
			$ts = Util::parse_local_datetime( $assoc_args['until'] );
			if ( ! $ts ) {
				WP_CLI::error( 'Invalid --until date.' );
			}
			return array( 'until' => $ts );
		}
		$by = Util::parse_duration( isset( $assoc_args['by'] ) ? $assoc_args['by'] : '' );
		if ( ! $by ) {
			WP_CLI::error( 'Provide --by=<duration> (e.g. 1d), --until=<date> or --never.' );
		}
		return array( 'by' => $by );
	}

	/**
	 * Prints a result.
	 *
	 * @param mixed  $result  Result.
	 * @param string $success Success message.
	 * @return void
	 */
	private function report( $result, $success ) {
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message(), false );
			return;
		}
		WP_CLI::success( $success );
	}
}
