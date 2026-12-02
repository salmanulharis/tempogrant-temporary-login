<?php
/**
 * Business rules for access grants.
 *
 * Every entry point (REST, admin screens, WP-CLI, importer) goes through this
 * class, so validation and authorization are enforced in one place.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Grant service.
 */
final class Grant_Service {

	/**
	 * Repository.
	 *
	 * @var Grant_Repository
	 */
	private $repo;

	/**
	 * Accounts.
	 *
	 * @var Account_Manager
	 */
	private $accounts;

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
	 * Notifier.
	 *
	 * @var Notifier
	 */
	private $notifier;

	/**
	 * Constructor.
	 *
	 * @param Grant_Repository $repo     Repository.
	 * @param Account_Manager  $accounts Accounts.
	 * @param Logger           $logger   Logger.
	 * @param Settings         $settings Settings.
	 * @param Notifier         $notifier Notifier.
	 */
	public function __construct( Grant_Repository $repo, Account_Manager $accounts, Logger $logger, Settings $settings, Notifier $notifier ) {
		$this->repo     = $repo;
		$this->accounts = $accounts;
		$this->logger   = $logger;
		$this->settings = $settings;
		$this->notifier = $notifier;
	}

	// Authorization.

	/**
	 * Is the actor the trusted system context (WP-CLI without --user)?
	 *
	 * @param int $actor_id Actor.
	 * @return bool
	 */
	private function is_system( $actor_id ) {
		return 0 === (int) $actor_id && defined( 'WP_CLI' ) && WP_CLI;
	}

	/**
	 * May the actor manage temporary access on the current site?
	 *
	 * @param int $actor_id Actor.
	 * @return bool
	 */
	public function can_manage( $actor_id ) {
		if ( $this->is_system( $actor_id ) ) {
			return true;
		}
		$actor_id = (int) $actor_id;
		return $actor_id > 0 && ! Grant_Repository::is_temporary_user( $actor_id ) && user_can( $actor_id, 'tempogrant_manage' );
	}

	/**
	 * May the actor see / change this grant? Enforces multisite isolation.
	 *
	 * @param int   $actor_id Actor.
	 * @param Grant $grant    Grant.
	 * @return bool
	 */
	public function can_access( $actor_id, Grant $grant ) {
		if ( ! $this->can_manage( $actor_id ) ) {
			return false;
		}
		if ( $this->is_system( $actor_id ) || ( is_multisite() && is_super_admin( (int) $actor_id ) ) ) {
			return true;
		}
		if ( is_multisite() && ( $grant->network || get_current_blog_id() !== (int) $grant->blog_id ) ) {
			return false;
		}
		// Managing access (new links, reactivation, ...) is as powerful as creating it:
		// the actor must be able to assign the role and, for full access, hold manage_options.
		if ( get_role( $grant->role ) && ! $this->can_assign_role( $actor_id, $grant->role ) ) {
			return false;
		}
		return ! $grant->is_full_access() || user_can( (int) $actor_id, 'manage_options' );
	}

	/**
	 * May the actor assign this role? Blocks privilege escalation: the role must
	 * be editable by the actor, the actor must be able to promote users, and the
	 * role may not contain any capability the actor does not hold.
	 *
	 * @param int    $actor_id Actor.
	 * @param string $role     Role slug.
	 * @return bool
	 */
	public function can_assign_role( $actor_id, $role ) {
		$role_obj = get_role( $role );
		if ( ! $role_obj ) {
			return false;
		}
		if ( $this->is_system( $actor_id ) || ( is_multisite() && is_super_admin( (int) $actor_id ) ) ) {
			return true;
		}
		$actor = get_userdata( (int) $actor_id );
		if ( ! $actor || ! user_can( $actor, 'promote_users' ) ) {
			return false;
		}
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$editable = get_editable_roles();
		if ( ! isset( $editable[ $role ] ) ) {
			return false;
		}
		$allowed = true;
		foreach ( (array) $role_obj->capabilities as $cap => $granted ) {
			if ( $granted && empty( $actor->allcaps[ $cap ] ) ) {
				$allowed = false;
				break;
			}
		}

		/**
		 * Filters whether an actor may create temporary access with a role.
		 *
		 * @param bool    $allowed Allowed.
		 * @param string  $role    Role slug.
		 * @param \WP_User $actor   Actor.
		 */
		return (bool) apply_filters( 'tempogrant_can_assign_role', $allowed, $role, $actor );
	}

	/**
	 * Roles the actor may choose from (respecting the "visible roles" setting).
	 *
	 * @param int $actor_id Actor.
	 * @return array<string,string> slug => translated name.
	 */
	public function assignable_roles( $actor_id ) {
		$visible = (array) $this->settings->get( 'visible_roles' );
		$out     = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( $visible && ! in_array( $slug, $visible, true ) ) {
				continue;
			}
			if ( $this->can_assign_role( $actor_id, $slug ) ) {
				$out[ $slug ] = translate_user_role( $name );
			}
		}
		return $out;
	}

	// Lifecycle.

	/**
	 * Creates temporary access.
	 *
	 * @param array $input    Raw input (see normalize()).
	 * @param int   $actor_id Actor.
	 * @return array{grant:Grant,login_url:string,emailed:bool}|WP_Error
	 */
	public function create( array $input, $actor_id ) {
		if ( ! $this->can_manage( $actor_id ) ) {
			return $this->forbidden();
		}
		$data = $this->normalize( $input, $actor_id, null );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$user_id = $this->accounts->create_user( $data );
		if ( is_wp_error( $user_id ) ) {
			return new WP_Error( 'tempogrant_user_failed', $user_id->get_error_message(), array( 'status' => 500 ) );
		}

		$token = Token::generate();
		$now   = time();
		$row   = array_merge(
			$data,
			array(
				'user_id'    => $user_id,
				'token_hash' => Token::hash( $token ),
				'token_enc'  => $this->settings->get( 'store_links' ) ? Token::encrypt( $token ) : '',
				'status'     => Grant::STATUS_ACTIVE,
				'created_by' => (int) $actor_id,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$id    = $this->repo->insert( $row );
		if ( ! $id ) {
			$this->delete_orphan_user( $user_id, $data['blog_id'] );
			return new WP_Error( 'tempogrant_db_failed', __( 'The access could not be saved. Please try again.', 'tempogrant-temporary-login' ), array( 'status' => 500 ) );
		}
		update_user_meta( $user_id, Grant_Repository::USER_META, $id );

		$grant = $this->repo->get( $id, true );
		$this->accounts->apply( $grant );
		$this->logger->grant_event( 'created', $grant, $this->summary_details( $grant ), $actor_id );

		$url     = Token::login_url( $token, $grant->blog_id );
		$emailed = false;
		if ( ! empty( $input['send_email'] ) && '' !== $grant->contact_email ) {
			$emailed = $this->notifier->send_link( $grant, $url, $grant->contact_email );
			if ( $emailed ) {
				$this->logger->grant_event( 'link_emailed', $grant, array( 'to' => $grant->contact_email ), $actor_id );
			}
		}

		/**
		 * Fires after temporary access is created.
		 *
		 * @param Grant $grant    Grant.
		 * @param int   $actor_id Actor.
		 */
		do_action( 'tempogrant_grant_created', $grant, $actor_id );

		return array(
			'grant'     => $grant,
			'login_url' => $url,
			'emailed'   => $emailed,
		);
	}

	/**
	 * Updates temporary access (the login link is unchanged).
	 *
	 * @param Grant $grant    Grant.
	 * @param array $input    Raw input.
	 * @param int   $actor_id Actor.
	 * @return Grant|WP_Error
	 */
	public function update( Grant $grant, array $input, $actor_id ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		$data = $this->normalize( $input, $actor_id, $grant );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		unset( $data['blog_id'], $data['network'] );

		// Choosing a new future expiry on expired (not revoked) access brings it back.
		$reactivated    = false;
		$expiry_changed = isset( $input['expiry_type'] ) && 'keep' !== $input['expiry_type'];
		if ( $expiry_changed && Grant::STATUS_EXPIRED === $grant->status && ( 0 === $data['expires_at'] || $data['expires_at'] > time() ) ) {
			$data['status']   = Grant::STATUS_ACTIVE;
			$data['ended_at'] = 0;
			$reactivated      = true;
		}

		$this->repo->update( $grant->id, $data );
		$updated = $this->repo->get( $grant->id, true );

		if ( '' !== $updated->locale ) {
			update_user_meta( $updated->user_id, 'locale', $updated->locale );
		} else {
			delete_user_meta( $updated->user_id, 'locale' );
		}
		if ( '' !== $updated->label ) {
			wp_update_user(
				array(
					'ID'           => $updated->user_id,
					'display_name' => $updated->label,
					'nickname'     => $updated->label,
				)
			);
		}

		$this->accounts->apply( $updated );
		$this->logger->grant_event( $reactivated ? 'reactivated' : 'updated', $updated, $this->summary_details( $updated ), $actor_id );
		do_action( 'tempogrant_grant_updated', $updated, $actor_id );
		return $updated;
	}

	/**
	 * Extends access.
	 *
	 * @param Grant $grant    Grant.
	 * @param array $args     { by: seconds } | { until: timestamp } | { never: true }.
	 * @param int   $actor_id Actor.
	 * @return Grant|WP_Error
	 */
	public function extend( Grant $grant, array $args, $actor_id ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		if ( Grant::STATUS_REVOKED === $grant->status ) {
			return new WP_Error( 'tempogrant_revoked', __( 'This access was revoked. Reactivate it instead.', 'tempogrant-temporary-login' ), array( 'status' => 409 ) );
		}
		$data = $this->compute_extension( $grant, $args );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['status']   = Grant::STATUS_ACTIVE;
		$data['ended_at'] = 0;

		$this->repo->update( $grant->id, $data );
		$updated = $this->repo->get( $grant->id, true );
		$this->accounts->apply( $updated );
		$this->logger->grant_event( 'extended', $updated, array( 'expires' => $this->expiry_text( $updated ) ), $actor_id );
		do_action( 'tempogrant_grant_extended', $updated, $actor_id );
		return $updated;
	}

	/**
	 * Revokes access immediately and ends all sessions.
	 *
	 * @param Grant $grant    Grant.
	 * @param int   $actor_id Actor.
	 * @return Grant|WP_Error
	 */
	public function revoke( Grant $grant, $actor_id ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		if ( Grant::STATUS_REVOKED !== $grant->status ) {
			$this->repo->update(
				$grant->id,
				array(
					'status'   => Grant::STATUS_REVOKED,
					'ended_at' => time(),
				)
			);
		}
		$updated = $this->repo->get( $grant->id, true );
		$this->accounts->disable( $updated );
		$this->logger->grant_event( 'revoked', $updated, array(), $actor_id );
		do_action( 'tempogrant_grant_revoked', $updated, $actor_id );
		return $updated;
	}

	/**
	 * Reactivates revoked or expired access.
	 *
	 * @param Grant $grant    Grant.
	 * @param array $extend   Optional extension args (required when the expiry time has passed).
	 * @param int   $actor_id Actor.
	 * @return Grant|WP_Error
	 */
	public function reactivate( Grant $grant, array $extend, $actor_id ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		$data = array(
			'status'   => Grant::STATUS_ACTIVE,
			'ended_at' => 0,
		);
		if ( $extend ) {
			$ext = $this->compute_extension( $grant, $extend );
			if ( is_wp_error( $ext ) ) {
				return $ext;
			}
			$data = array_merge( $data, $ext );
		} elseif ( $grant->is_time_expired() ) {
			return new WP_Error( 'tempogrant_needs_expiry', __( 'This access has already expired. Choose a new expiry to reactivate it.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
		}
		$this->repo->update( $grant->id, $data );
		$updated = $this->repo->get( $grant->id, true );
		$this->accounts->apply( $updated );
		$this->logger->grant_event( 'reactivated', $updated, array( 'expires' => $this->expiry_text( $updated ) ), $actor_id );
		do_action( 'tempogrant_grant_reactivated', $updated, $actor_id );
		return $updated;
	}

	/**
	 * Replaces the login link. The old link stops working immediately, the usage
	 * counter restarts and all current sessions are ended.
	 *
	 * @param Grant $grant    Grant.
	 * @param int   $actor_id Actor.
	 * @return array{grant:Grant,login_url:string}|WP_Error
	 */
	public function regenerate( Grant $grant, $actor_id ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		$token = Token::generate();
		$this->repo->update(
			$grant->id,
			array(
				'token_hash' => Token::hash( $token ),
				'token_enc'  => $this->settings->get( 'store_links' ) ? Token::encrypt( $token ) : '',
				'use_count'  => 0,
			)
		);
		wp_set_password( wp_generate_password( 64, true, true ), $grant->user_id ); // Invalidates any credential besides the new link.
		$this->accounts->end_sessions( $grant->user_id );
		$updated = $this->repo->get( $grant->id, true );
		$this->logger->grant_event( 'regenerated', $updated, array(), $actor_id );
		do_action( 'tempogrant_grant_regenerated', $updated, $actor_id );
		return array(
			'grant'     => $updated,
			'login_url' => Token::login_url( $token, $updated->blog_id ),
		);
	}

	/**
	 * Returns the stored login link (only when encrypted link storage is enabled).
	 *
	 * @param Grant $grant    Grant.
	 * @param int   $actor_id Actor.
	 * @return string|WP_Error
	 */
	public function reveal_link( Grant $grant, $actor_id ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		$token = $this->settings->get( 'store_links' ) ? Token::decrypt( $grant->token_enc ) : '';
		if ( '' === $token || ! Token::verify( $token, $grant->token_hash ) ) {
			return new WP_Error( 'tempogrant_link_unavailable', __( 'This link is not stored. Generate a new link to share access again.', 'tempogrant-temporary-login' ), array( 'status' => 404 ) );
		}
		$this->logger->grant_event( 'link_viewed', $grant, array(), $actor_id );
		return Token::login_url( $token, $grant->blog_id );
	}

	/**
	 * E-mails the login link to the grant's contact address.
	 *
	 * @param Grant  $grant    Grant.
	 * @param string $token    Token supplied by the creator (needed when links are not stored).
	 * @param int    $actor_id Actor.
	 * @return true|WP_Error
	 */
	public function email_link( Grant $grant, $token, $actor_id ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		if ( '' === $grant->contact_email ) {
			return new WP_Error( 'tempogrant_no_email', __( 'Add an e-mail address to this access first.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
		}
		if ( '' === (string) $token && $this->settings->get( 'store_links' ) ) {
			$token = Token::decrypt( $grant->token_enc );
		}
		if ( ! Token::verify( (string) $token, $grant->token_hash ) ) {
			return new WP_Error( 'tempogrant_link_unavailable', __( 'This link is not stored. Generate a new link to share access again.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
		}
		if ( ! $this->notifier->send_link( $grant, Token::login_url( $token, $grant->blog_id ), $grant->contact_email ) ) {
			return new WP_Error( 'tempogrant_mail_failed', __( 'The e-mail could not be sent. Check your site’s e-mail configuration.', 'tempogrant-temporary-login' ), array( 'status' => 500 ) );
		}
		$this->logger->grant_event( 'link_emailed', $grant, array( 'to' => $grant->contact_email ), $actor_id );
		return true;
	}

	/**
	 * Permanently deletes the temporary user and the grant. Content is reassigned.
	 *
	 * @param Grant $grant       Grant.
	 * @param int   $actor_id    Actor.
	 * @param int   $reassign_to Preferred content owner (0 = setting / automatic).
	 * @return true|WP_Error
	 */
	public function delete( Grant $grant, $actor_id, $reassign_to = 0 ) {
		if ( ! $this->can_access( $actor_id, $grant ) ) {
			return $this->forbidden();
		}
		$reassign_to = $reassign_to ? $reassign_to : (int) $this->settings->get( 'reassign_to' );
		$this->accounts->disable( $grant );
		$this->repo->delete( $grant->id );
		$this->accounts->delete_user( $grant, $reassign_to );
		$this->logger->grant_event( 'deleted', $grant, array(), $actor_id );
		do_action( 'tempogrant_grant_deleted', $grant, $actor_id );
		return true;
	}

	/**
	 * Marks access as expired and disables the account (system action).
	 *
	 * @param Grant $grant Grant.
	 * @return void
	 */
	public function expire( Grant $grant ) {
		if ( Grant::STATUS_ACTIVE === $grant->status ) {
			$this->repo->update(
				$grant->id,
				array(
					'status'   => Grant::STATUS_EXPIRED,
					'ended_at' => $grant->expires_at ? $grant->expires_at : time(),
				)
			);
			$grant = $this->repo->get( $grant->id, true );
			$this->logger->grant_event( 'expired', $grant, array(), 0 );
			do_action( 'tempogrant_grant_expired', $grant );
		}
		$this->accounts->disable( $grant );
	}

	/**
	 * Emergency: revokes every active access on a site (or the network).
	 *
	 * @param int|null $blog_id  Site ID; null = all (super admins only).
	 * @param int      $actor_id Actor.
	 * @return int|WP_Error Number revoked.
	 */
	public function revoke_all( $blog_id, $actor_id ) {
		if ( ! $this->can_manage( $actor_id ) || ( null === $blog_id && is_multisite() && ! $this->is_system( $actor_id ) && ! is_super_admin( (int) $actor_id ) ) ) {
			return $this->forbidden();
		}
		$count = 0;
		foreach ( $this->repo->ids( $blog_id, Grant::STATUS_ACTIVE ) as $id ) {
			$grant = $this->repo->get( $id, true );
			if ( $grant && ( null === $blog_id || ! $grant->network ) && ! is_wp_error( $this->revoke( $grant, $actor_id ) ) ) {
				++$count;
			}
		}
		$this->logger->log(
			'revoked_all',
			array(
				'actor_id' => (int) $actor_id,
				'details'  => array( 'count' => $count ),
			)
		);
		return $count;
	}

	/**
	 * Periodic maintenance for one site: expiry, opt-in cleanup, log pruning.
	 *
	 * @param int|null $blog_id Site ID.
	 * @return void
	 */
	public function maintenance( $blog_id ) {
		foreach ( $this->repo->due_for_expiry( $blog_id, time() ) as $id ) {
			$grant = $this->repo->get( $id, true );
			if ( $grant ) {
				$this->expire( $grant );
			}
		}

		if ( $this->settings->get( 'cleanup_enabled' ) ) {
			$cutoff = time() - max( 0, (int) $this->settings->get( 'cleanup_days' ) ) * DAY_IN_SECONDS;
			foreach ( $this->repo->ended_before( $blog_id, $cutoff ) as $id ) {
				$grant = $this->repo->get( $id, true );
				if ( ! $grant ) {
					continue;
				}
				$this->accounts->delete_user( $grant, (int) $this->settings->get( 'reassign_to' ) );
				$this->repo->delete( $grant->id );
				$this->logger->grant_event( 'deleted', $grant, array( 'automatic' => true ), 0 );
			}
		}

		$this->logger->prune( $blog_id );
	}

	// Presentation helpers.

	/**
	 * Human readable expiry.
	 *
	 * @param Grant $grant Grant.
	 * @return string
	 */
	public function expiry_text( Grant $grant ) {
		if ( Grant::MODE_NEVER === $grant->expiry_mode ) {
			return __( 'Never expires', 'tempogrant-temporary-login' );
		}
		if ( Grant::MODE_FIRST_USE === $grant->expiry_mode && 0 === $grant->expires_at ) {
			/* translators: %s: duration, e.g. "3 days". */
			return sprintf( __( '%s after first sign-in', 'tempogrant-temporary-login' ), Util::format_duration( $grant->expiry_duration ) );
		}
		return Util::format_datetime( $grant->expires_at );
	}

	/**
	 * Role display name.
	 *
	 * @param Grant $grant Grant.
	 * @return string
	 */
	public function role_label( Grant $grant ) {
		if ( $grant->network ) {
			return __( 'Super Admin', 'tempogrant-temporary-login' );
		}
		$names = wp_roles()->get_names();
		return isset( $names[ $grant->role ] ) ? translate_user_role( $names[ $grant->role ] ) : $grant->role;
	}

	/**
	 * Resolves the post-login destination URL.
	 *
	 * @param Grant $grant Grant.
	 * @return string
	 */
	public function redirect_url( Grant $grant ) {
		$target = $grant->redirect_to;
		$url    = admin_url();
		if ( 'home' === $target ) {
			$url = home_url( '/' );
		} elseif ( 'myaccount' === $target && function_exists( 'wc_get_page_permalink' ) ) {
			$url = wc_get_page_permalink( 'myaccount' );
		} elseif ( 0 === strpos( $target, 'page:' ) ) {
			$link = get_permalink( (int) substr( $target, 5 ) );
			$url  = $link ? $link : $url;
		} elseif ( 0 === strpos( $target, 'url:' ) ) {
			$url = substr( $target, 4 );
		}
		$url = wp_validate_redirect( $url, admin_url() );

		/**
		 * Filters where a temporary user lands after signing in.
		 *
		 * @param string $url   URL (validated to be on this site).
		 * @param Grant  $grant Grant.
		 */
		return wp_validate_redirect( (string) apply_filters( 'tempogrant_login_redirect', $url, $grant ), admin_url() );
	}

	/**
	 * Public, token-free representation for the REST API / admin UI.
	 *
	 * @param Grant $grant Grant.
	 * @return array
	 */
	public function describe( Grant $grant ) {
		$user     = get_userdata( $grant->user_id );
		$redirect = array(
			'type' => 'dashboard',
			'page' => 0,
			'url'  => '',
		);
		if ( in_array( $grant->redirect_to, array( 'home', 'myaccount', 'dashboard' ), true ) ) {
			$redirect['type'] = $grant->redirect_to;
		} elseif ( 0 === strpos( $grant->redirect_to, 'page:' ) ) {
			$redirect = array(
				'type' => 'page',
				'page' => (int) substr( $grant->redirect_to, 5 ),
				'url'  => '',
			);
		} elseif ( 0 === strpos( $grant->redirect_to, 'url:' ) ) {
			$redirect = array(
				'type' => 'url',
				'page' => 0,
				'url'  => substr( $grant->redirect_to, 4 ),
			);
		}

		return array(
			'id'               => $grant->id,
			'user_id'          => $grant->user_id,
			'username'         => $user ? $user->user_login : '',
			'label'            => $grant->label,
			'display_name'     => $grant->display_name(),
			'contact_email'    => $grant->contact_email,
			'notes'            => $grant->notes,
			'role'             => $grant->role,
			'role_label'       => $this->role_label( $grant ),
			'access_mode'      => $grant->access_mode,
			'network'          => $grant->network,
			'blog_id'          => $grant->blog_id,
			'status'           => $grant->status,
			'state'            => $grant->state(),
			'starts_at'        => $grant->starts_at,
			'starts_at_local'  => Util::to_local_input( $grant->starts_at ),
			'expires_at'       => $grant->expires_at,
			'expires_at_local' => Util::to_local_input( $grant->expires_at ),
			'expiry_mode'      => $grant->expiry_mode,
			'expiry_duration'  => $grant->expiry_duration,
			'expiry_text'      => $this->expiry_text( $grant ),
			'is_time_expired'  => $grant->is_time_expired(),
			'max_uses'         => $grant->max_uses,
			'use_count'        => $grant->use_count,
			'allowed_ips'      => implode( "\n", $grant->allowed_ips ),
			'redirect_type'    => $redirect['type'],
			'redirect_page'    => $redirect['page'],
			'redirect_url'     => $redirect['url'],
			'require_confirm'  => $grant->require_confirm,
			'locale'           => $grant->locale,
			'created_at'       => $grant->created_at,
			'first_used_at'    => $grant->first_used_at,
			'last_used_at'     => $grant->last_used_at,
			'has_stored_link'  => $this->settings->get( 'store_links' ) && '' !== $grant->token_enc,
		);
	}

	// Input normalization.

	/**
	 * Validates and normalizes input into grant columns.
	 *
	 * Accepted keys: label, contact_email, notes, role, access_mode, network,
	 * expiry_type (preset|duration|date|never|keep), expiry_preset, expiry_amount,
	 * expiry_unit, expiry_date, expiry_start (now|first_login), starts_at,
	 * max_uses, allowed_ips, redirect_type, redirect_page, redirect_url,
	 * locale, require_confirm.
	 *
	 * @param array      $input    Raw input.
	 * @param int        $actor_id Actor.
	 * @param Grant|null $existing Existing grant when updating.
	 * @return array|WP_Error
	 */
	public function normalize( array $input, $actor_id, $existing ) {
		$now      = time();
		$settings = $this->settings;
		$has      = static function ( $key ) use ( $input ) {
			return array_key_exists( $key, $input ) && null !== $input[ $key ];
		};
		$out      = array();

		// Identity.
		$out['label'] = $has( 'label' ) ? mb_substr( sanitize_text_field( (string) $input['label'] ), 0, 191 ) : ( $existing ? $existing->label : '' );
		$email        = $has( 'contact_email' ) ? trim( (string) $input['contact_email'] ) : ( $existing ? $existing->contact_email : '' );
		if ( '' !== $email && ! is_email( $email ) ) {
			return $this->field_error( 'contact_email', __( 'Enter a valid e-mail address, or leave it empty.', 'tempogrant-temporary-login' ) );
		}
		$out['contact_email'] = '' === $email ? '' : sanitize_email( $email );
		$out['notes']         = $has( 'notes' ) ? mb_substr( sanitize_textarea_field( (string) $input['notes'] ), 0, 2000 ) : ( $existing ? $existing->notes : '' );

		// Scope.
		$network = $existing ? $existing->network : ( ! empty( $input['network'] ) && is_multisite() );
		if ( $network && ! $existing ) {
			if ( ! $this->is_system( $actor_id ) && ! is_super_admin( (int) $actor_id ) ) {
				return $this->field_error( 'network', __( 'Only network administrators can grant Super Admin access.', 'tempogrant-temporary-login' ), 403 );
			}
			if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( ! is_plugin_active_for_network( TEMPOGRANT_BASENAME ) ) {
				return $this->field_error( 'network', __( 'Super Admin access requires the plugin to be network activated.', 'tempogrant-temporary-login' ) );
			}
		}
		$out['network'] = $network;
		$out['blog_id'] = $existing ? $existing->blog_id : ( $network ? get_main_site_id() : get_current_blog_id() );

		// Role and access level.
		if ( $network ) {
			$out['role'] = 'administrator';
		} else {
			$role = $has( 'role' ) ? sanitize_key( (string) $input['role'] ) : ( $existing ? $existing->role : (string) $settings->get( 'default_role' ) );
			if ( ( ! $existing || $role !== $existing->role ) && ! $this->can_assign_role( $actor_id, $role ) ) {
				return $this->field_error( 'role', __( 'You are not allowed to assign this role.', 'tempogrant-temporary-login' ), 403 );
			}
			$out['role'] = $role;
		}

		$mode = $has( 'access_mode' ) ? (string) $input['access_mode'] : ( $existing ? $existing->access_mode : (string) $settings->get( 'default_access_mode' ) );
		$mode = Grant::ACCESS_FULL === $mode ? Grant::ACCESS_FULL : Grant::ACCESS_RESTRICT;
		if ( Grant::ACCESS_FULL === $mode && ( ! $existing || Grant::ACCESS_FULL !== $existing->access_mode ) && ! $this->is_system( $actor_id ) && ! user_can( (int) $actor_id, 'manage_options' ) ) {
			return $this->field_error( 'access_mode', __( 'Only administrators can grant full access.', 'tempogrant-temporary-login' ), 403 );
		}
		$out['access_mode'] = $mode;

		// Start.
		$starts = $existing ? $existing->starts_at : 0;
		if ( $has( 'starts_at' ) ) {
			$raw    = trim( (string) $input['starts_at'] );
			$starts = '' === $raw ? 0 : Util::parse_local_datetime( $raw );
			if ( '' !== $raw && ! $starts ) {
				return $this->field_error( 'starts_at', __( 'Enter a valid start date and time.', 'tempogrant-temporary-login' ) );
			}
			if ( $starts && $starts <= $now ) {
				$starts = 0;
			}
		}
		$out['starts_at'] = $starts;

		// Expiry.
		$expiry = $this->normalize_expiry( $input, $existing, $starts, $now );
		if ( is_wp_error( $expiry ) ) {
			return $expiry;
		}
		$out = array_merge( $out, $expiry );

		// Limits.
		$out['max_uses'] = $has( 'max_uses' ) ? min( 1000000, absint( $input['max_uses'] ) ) : ( $existing ? $existing->max_uses : 0 );

		if ( $has( 'allowed_ips' ) ) {
			$ips = Util::parse_ip_list( $input['allowed_ips'] );
			if ( $ips['invalid'] ) {
				/* translators: %s: comma separated list of invalid entries. */
				return $this->field_error( 'allowed_ips', sprintf( __( 'These entries are not valid IP addresses or ranges: %s', 'tempogrant-temporary-login' ), implode( ', ', array_map( 'sanitize_text_field', $ips['invalid'] ) ) ) );
			}
			$out['allowed_ips'] = $ips['valid'];
		} else {
			$out['allowed_ips'] = $existing ? $existing->allowed_ips : array();
		}

		// Behaviour.
		$redirect = $this->normalize_redirect( $input, $existing );
		if ( is_wp_error( $redirect ) ) {
			return $redirect;
		}
		$out['redirect_to'] = $redirect;

		$locale = $has( 'locale' ) ? sanitize_text_field( (string) $input['locale'] ) : ( $existing ? $existing->locale : '' );
		if ( '' !== $locale && 'en_US' !== $locale && ! in_array( $locale, get_available_languages(), true ) ) {
			return $this->field_error( 'locale', __( 'That language is not installed on this site.', 'tempogrant-temporary-login' ) );
		}
		$out['locale'] = $locale;

		if ( $has( 'require_confirm' ) ) {
			$out['require_confirm'] = rest_sanitize_boolean( $input['require_confirm'] );
		} else {
			$out['require_confirm'] = $existing ? $existing->require_confirm : (bool) $settings->get( 'require_confirm' );
		}

		/**
		 * Filters normalized grant data before it is saved.
		 *
		 * @param array      $out      Normalized data.
		 * @param array      $input    Raw input.
		 * @param Grant|null $existing Existing grant.
		 */
		return apply_filters( 'tempogrant_normalize_grant', $out, $input, $existing );
	}

	/**
	 * Normalizes expiry input.
	 *
	 * @param array      $input    Input.
	 * @param Grant|null $existing Existing grant.
	 * @param int        $starts   Start timestamp.
	 * @param int        $now      Now.
	 * @return array|WP_Error
	 */
	private function normalize_expiry( array $input, $existing, $starts, $now ) {
		$type = isset( $input['expiry_type'] ) ? (string) $input['expiry_type'] : ( $existing ? 'keep' : 'preset' );

		if ( 'keep' === $type && $existing ) {
			if ( Grant::MODE_FIXED === $existing->expiry_mode && $starts && $existing->expires_at <= $starts ) {
				return $this->field_error( 'starts_at', __( 'Access must start before it expires.', 'tempogrant-temporary-login' ) );
			}
			return array(
				'expiry_mode'     => $existing->expiry_mode,
				'expires_at'      => $existing->expires_at,
				'expiry_duration' => $existing->expiry_duration,
			);
		}

		if ( 'never' === $type ) {
			if ( ! $this->settings->get( 'allow_never' ) ) {
				return $this->field_error( 'expiry_type', __( '"Never expires" is disabled in the settings.', 'tempogrant-temporary-login' ) );
			}
			return array(
				'expiry_mode'     => Grant::MODE_NEVER,
				'expires_at'      => 0,
				'expiry_duration' => 0,
			);
		}

		if ( 'date' === $type ) {
			$ts = Util::parse_local_datetime( isset( $input['expiry_date'] ) ? (string) $input['expiry_date'] : '' );
			if ( ! $ts || $ts <= $now ) {
				return $this->field_error( 'expiry_date', __( 'Choose an expiry date and time in the future.', 'tempogrant-temporary-login' ) );
			}
			if ( $starts && $ts <= $starts ) {
				return $this->field_error( 'expiry_date', __( 'The expiry must be after the start time.', 'tempogrant-temporary-login' ) );
			}
			return array(
				'expiry_mode'     => Grant::MODE_FIXED,
				'expires_at'      => $ts,
				'expiry_duration' => 0,
			);
		}

		if ( 'duration' === $type ) {
			$units   = Util::duration_units();
			$unit    = isset( $input['expiry_unit'], $units[ $input['expiry_unit'] ] ) ? $units[ $input['expiry_unit'] ] : 0;
			$seconds = Util::multiply_seconds( isset( $input['expiry_amount'] ) ? (int) $input['expiry_amount'] : 0, $unit );
			if ( ! $seconds ) {
				return $this->field_error( 'expiry_amount', __( 'Enter a whole number greater than zero.', 'tempogrant-temporary-login' ) );
			}
		} else {
			$presets = Util::expiry_presets();
			$key     = isset( $input['expiry_preset'] ) ? (string) $input['expiry_preset'] : (string) $this->settings->get( 'default_expiry' );
			if ( ! isset( $presets[ $key ] ) ) {
				return $this->field_error( 'expiry_preset', __( 'Choose when access should expire.', 'tempogrant-temporary-login' ) );
			}
			$seconds = (int) $presets[ $key ]['seconds'];
		}

		if ( isset( $input['expiry_start'] ) && 'first_login' === $input['expiry_start'] ) {
			$expires = 0;
			// Already used? The countdown started at that first sign-in (never "no expiry").
			if ( $existing && $existing->first_used_at ) {
				$expires = $existing->first_used_at + $seconds;
			}
			return array(
				'expiry_mode'     => Grant::MODE_FIRST_USE,
				'expires_at'      => $expires,
				'expiry_duration' => $seconds,
			);
		}

		return array(
			'expiry_mode'     => Grant::MODE_FIXED,
			'expires_at'      => max( $now, $starts ) + $seconds,
			'expiry_duration' => 0,
		);
	}

	/**
	 * Normalizes the redirect destination.
	 *
	 * @param array      $input    Input.
	 * @param Grant|null $existing Existing grant.
	 * @return string|WP_Error
	 */
	private function normalize_redirect( array $input, $existing ) {
		if ( ! isset( $input['redirect_type'] ) ) {
			return $existing ? $existing->redirect_to : 'dashboard';
		}
		switch ( (string) $input['redirect_type'] ) {
			case 'home':
				return 'home';
			case 'myaccount':
				return 'myaccount';
			case 'page':
				$page = isset( $input['redirect_page'] ) ? absint( $input['redirect_page'] ) : 0;
				if ( ! $page || ! get_post( $page ) ) {
					return $this->field_error( 'redirect_page', __( 'Choose a page.', 'tempogrant-temporary-login' ) );
				}
				return 'page:' . $page;
			case 'url':
				$raw = isset( $input['redirect_url'] ) ? trim( (string) $input['redirect_url'] ) : '';
				if ( 0 === strpos( $raw, '//' ) || 0 === strpos( $raw, '\\' ) ) {
					return $this->field_error( 'redirect_url', __( 'Enter an address on this site.', 'tempogrant-temporary-login' ) );
				}
				$url  = esc_url_raw( $raw );
				$url  = 0 === strpos( $url, '/' ) ? home_url( $url ) : $url;
				$host = wp_parse_url( home_url(), PHP_URL_HOST );
				if ( '' === $url || wp_parse_url( $url, PHP_URL_HOST ) !== $host || '' === wp_validate_redirect( $url, '' ) ) {
					return $this->field_error( 'redirect_url', __( 'Enter an address on this site.', 'tempogrant-temporary-login' ) );
				}
				return 'url:' . $url;
			default:
				return 'dashboard';
		}
	}

	/**
	 * Computes new expiry columns for an extension.
	 *
	 * @param Grant $grant Grant.
	 * @param array $args  Args.
	 * @return array|WP_Error
	 */
	private function compute_extension( Grant $grant, array $args ) {
		$now = time();
		if ( ! empty( $args['never'] ) ) {
			if ( ! $this->settings->get( 'allow_never' ) ) {
				return new WP_Error( 'tempogrant_never_disabled', __( '"Never expires" is disabled in the settings.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
			}
			return array(
				'expiry_mode'     => Grant::MODE_NEVER,
				'expires_at'      => 0,
				'expiry_duration' => 0,
			);
		}
		if ( ! empty( $args['until'] ) ) {
			$until = (int) $args['until'];
			if ( $until <= $now ) {
				return new WP_Error( 'tempogrant_invalid_date', __( 'Choose a date and time in the future.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
			}
			return array(
				'expiry_mode'     => Grant::MODE_FIXED,
				'expires_at'      => $until,
				'expiry_duration' => 0,
			);
		}
		$by = isset( $args['by'] ) ? (int) $args['by'] : 0;
		if ( $by < 1 ) {
			return new WP_Error( 'tempogrant_invalid_duration', __( 'Choose how long to extend access.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
		}
		if ( Grant::MODE_FIRST_USE === $grant->expiry_mode && 0 === $grant->expires_at && Grant::STATUS_ACTIVE === $grant->status ) {
			return array( 'expiry_duration' => $grant->expiry_duration + $by );
		}
		if ( Grant::MODE_NEVER === $grant->expiry_mode && Grant::STATUS_ACTIVE === $grant->status ) {
			return new WP_Error( 'tempogrant_never_expires', __( 'This access never expires.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
		}
		return array(
			'expiry_mode'     => Grant::MODE_FIXED,
			'expires_at'      => max( $now, $grant->expires_at ) + $by,
			'expiry_duration' => 0,
		);
	}

	/**
	 * Log details summarizing a grant.
	 *
	 * @param Grant $grant Grant.
	 * @return array
	 */
	private function summary_details( Grant $grant ) {
		return array(
			'role'    => $this->role_label( $grant ),
			'access'  => $grant->access_mode,
			'expires' => $this->expiry_text( $grant ),
		);
	}

	/**
	 * Deletes a user created for a grant that failed to save.
	 *
	 * @param int $user_id User ID.
	 * @param int $blog_id Site ID.
	 * @return void
	 */
	private function delete_orphan_user( $user_id, $blog_id ) {
		$grant          = new Grant();
		$grant->user_id = (int) $user_id;
		$grant->blog_id = (int) $blog_id;
		$this->accounts->delete_user( $grant, 0 );
	}

	/**
	 * Field validation error.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private function field_error( $field, $message, $status = 400 ) {
		return new WP_Error(
			'tempogrant_invalid_' . $field,
			$message,
			array(
				'status' => $status,
				'field'  => $field,
			)
		);
	}

	/**
	 * Generic authorization error (404 to avoid disclosing other sites' grants).
	 *
	 * @return WP_Error
	 */
	private function forbidden() {
		return new WP_Error( 'tempogrant_forbidden', __( 'Sorry, you are not allowed to do that.', 'tempogrant-temporary-login' ), array( 'status' => 403 ) );
	}
}
