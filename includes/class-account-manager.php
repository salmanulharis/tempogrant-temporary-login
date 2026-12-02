<?php
/**
 * Manages the WordPress user accounts behind access grants.
 *
 * Invariant: a temporary account holds its role only while its grant is
 * active and unexpired. Disabling an account removes the role (and super
 * admin), rotates the random password (which invalidates every auth cookie),
 * destroys all sessions and deletes any application passwords.
 *
 * Temporary accounts never store an e-mail address, so the core password
 * reset flow cannot be used to regain access, even with the plugin removed.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Account manager.
 */
final class Account_Manager {

	/**
	 * Creates the WordPress user for a new grant (no role yet).
	 *
	 * @param array $data { label, locale, blog_id }.
	 * @return int|\WP_Error User ID.
	 */
	public function create_user( array $data ) {
		$label    = isset( $data['label'] ) ? (string) $data['label'] : '';
		$username = $this->unique_username( $label );

		$switched = $this->switch_to( isset( $data['blog_id'] ) ? (int) $data['blog_id'] : 0 );

		$parts   = preg_split( '/\s+/', trim( $label ), 2 );
		$user_id = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_pass'    => wp_generate_password( 64, true, true ),
				'user_email'   => '',
				'display_name' => '' !== $label ? $label : $username,
				'nickname'     => '' !== $label ? $label : $username,
				'first_name'   => isset( $parts[0] ) ? $parts[0] : '',
				'last_name'    => isset( $parts[1] ) ? $parts[1] : '',
				'role'         => '',
				'locale'       => isset( $data['locale'] ) ? (string) $data['locale'] : '',
			)
		);

		if ( ! is_wp_error( $user_id ) ) {
			update_user_meta( $user_id, 'show_welcome_panel', 0 );
			update_user_meta( $user_id, 'default_password_nag', false );
		}

		$this->restore( $switched );
		return $user_id;
	}

	/**
	 * Brings the account in line with the grant: role while valid, disabled otherwise.
	 *
	 * @param Grant $grant Grant.
	 * @return void
	 */
	public function apply( Grant $grant ) {
		if ( $grant->should_hold_role() ) {
			$this->enable( $grant );
		} else {
			$this->disable( $grant );
		}
	}

	/**
	 * Gives the account its role (and super admin for network grants).
	 *
	 * @param Grant $grant Grant.
	 * @return void
	 */
	public function enable( Grant $grant ) {
		$user = get_userdata( $grant->user_id );
		if ( ! $user ) {
			return;
		}
		$switched = $this->switch_to( $grant->blog_id );
		$user->for_site( get_current_blog_id() );
		if ( ! in_array( $grant->role, (array) $user->roles, true ) || count( (array) $user->roles ) > 1 ) {
			$user->set_role( $grant->role );
		}
		if ( '' !== $grant->locale ) {
			update_user_meta( $grant->user_id, 'locale', $grant->locale );
		}
		$this->restore( $switched );

		if ( $grant->network && is_multisite() && ! is_super_admin( $grant->user_id ) ) {
			grant_super_admin( $grant->user_id );
		}
	}

	/**
	 * Fully disables the account: no role, no super admin, no sessions, new random password.
	 *
	 * @param Grant $grant Grant.
	 * @return void
	 */
	public function disable( Grant $grant ) {
		$user = get_userdata( $grant->user_id );
		if ( ! $user ) {
			return;
		}

		if ( is_multisite() && is_super_admin( $grant->user_id ) ) {
			revoke_super_admin( $grant->user_id );
		}

		$switched = $this->switch_to( $grant->blog_id );
		$user->for_site( get_current_blog_id() );
		if ( ! empty( $user->roles ) ) {
			$user->set_role( '' );
		}
		$this->restore( $switched );

		// A new password changes the auth cookie "pass frag", invalidating every cookie at once.
		wp_set_password( wp_generate_password( 64, true, true ), $grant->user_id );
		$this->end_sessions( $grant->user_id );
	}

	/**
	 * Destroys all sessions and application passwords of a user.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function end_sessions( $user_id ) {
		\WP_Session_Tokens::get_instance( (int) $user_id )->destroy_all();
		if ( class_exists( '\WP_Application_Passwords' ) ) {
			\WP_Application_Passwords::delete_all_application_passwords( (int) $user_id );
		}
		clean_user_cache( (int) $user_id );
	}

	/**
	 * Permanently deletes the account. Content is always reassigned, never deleted.
	 *
	 * @param Grant $grant       Grant.
	 * @param int   $reassign_to Preferred user to receive content (0 = automatic).
	 * @return bool
	 */
	public function delete_user( Grant $grant, $reassign_to = 0 ) {
		$user_id = (int) $grant->user_id;
		if ( ! get_userdata( $user_id ) ) {
			return true;
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$this->end_sessions( $user_id );
		$reassign = $this->reassign_target( $grant, (int) $reassign_to );

		if ( ! is_multisite() ) {
			return (bool) wp_delete_user( $user_id, $reassign ? $reassign : null );
		}

		require_once ABSPATH . 'wp-admin/includes/ms.php'; // Provides network user deletion.
		if ( is_super_admin( $user_id ) ) {
			revoke_super_admin( $user_id );
		}
		// Reassign content on every site the account touched, then remove it from the network.
		foreach ( get_blogs_of_user( $user_id, true ) as $site ) {
			$target = (int) $site->userblog_id === (int) $grant->blog_id ? $reassign : $this->first_admin( (int) $site->userblog_id );
			remove_user_from_blog( $user_id, (int) $site->userblog_id, $target ? $target : 0 );
		}
		return (bool) wpmu_delete_user( $user_id );
	}

	/**
	 * Chooses a safe user to receive content on the grant's site.
	 *
	 * Preference: configured user → grant creator → first administrator.
	 *
	 * @param Grant $grant     Grant.
	 * @param int   $preferred Preferred user ID.
	 * @return int
	 */
	public function reassign_target( Grant $grant, $preferred = 0 ) {
		foreach ( array( (int) $preferred, (int) $grant->created_by ) as $candidate ) {
			if ( $candidate > 0 && $candidate !== (int) $grant->user_id && get_userdata( $candidate ) && ! Grant_Repository::is_temporary_user( $candidate )
				&& ( ! is_multisite() || is_user_member_of_blog( $candidate, $grant->blog_id ) ) ) {
				return $candidate;
			}
		}
		return $this->first_admin( $grant->blog_id );
	}

	/**
	 * First non-temporary administrator of a site.
	 *
	 * @param int $blog_id Site ID.
	 * @return int
	 */
	private function first_admin( $blog_id ) {
		$users = get_users(
			array(
				'blog_id' => $blog_id ? $blog_id : get_current_blog_id(),
				'role'    => 'administrator',
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 20,
				'fields'  => 'ID',
			)
		);
		foreach ( $users as $id ) {
			if ( ! Grant_Repository::is_temporary_user( (int) $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Generates a unique, non-guessable username such as "tempogrant-jane-k3x9q2".
	 *
	 * @param string $label Display label.
	 * @return string
	 */
	private function unique_username( $label ) {
		$slug = sanitize_title( remove_accents( $label ) );
		$slug = substr( preg_replace( '/[^a-z0-9]/', '', (string) $slug ), 0, 20 );
		do {
			$suffix   = strtolower( wp_generate_password( 6, false, false ) );
			$username = sanitize_user( 'tempogrant-' . ( '' !== $slug ? $slug . '-' : '' ) . $suffix, true );
		} while ( username_exists( $username ) );
		return $username;
	}

	/**
	 * Switches to a site when needed.
	 *
	 * @param int $blog_id Site ID.
	 * @return bool Whether a switch happened.
	 */
	private function switch_to( $blog_id ) {
		if ( is_multisite() && $blog_id && get_current_blog_id() !== (int) $blog_id ) {
			switch_to_blog( (int) $blog_id );
			return true;
		}
		return false;
	}

	/**
	 * Restores the site after switch_to().
	 *
	 * @param bool $switched Whether a switch happened.
	 * @return void
	 */
	private function restore( $switched ) {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}
