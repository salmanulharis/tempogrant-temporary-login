<?php
/**
 * Handles temporary login links.
 *
 * Flow: /?tempogrant_access=<token>
 *   1. Shape check, then per-IP rate limit for unknown tokens.
 *   2. Fresh database lookup by keyed hash; rules checked (status, schedule,
 *      expiry, usage limit, IP allowlist, site).
 *   3. A sign-in only ever happens on a POST carrying a valid nonce that is bound to
 *      this browser (CSRF protection on top of the token, which is the credential):
 *      the confirmation page's nonce, or, for links that skip confirmation, the
 *      landing page's nonce. Anything else (a GET, a missing, invalid, expired or
 *      other-browser nonce) shows the confirmation page, so link scanners, previews
 *      and other sites cannot consume a link or sign anyone in.
 *   4. The use is recorded with one atomic conditional UPDATE, which re-checks
 *      every rule; only then is the auth cookie issued.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticator.
 */
final class Authenticator {

	const PARAM = 'tempogrant_access';

	/**
	 * Failed attempts (all addresses together) recorded per rate-limit window.
	 */
	const FLOOD_CEILING = 500;
	const OPEN          = 'tempogrant_login';

	/**
	 * Prefix of the cookie that binds sign-in nonces to one browser (COOKIEHASH is appended).
	 */
	const BROWSER_COOKIE = 'tempogrant_csrf_';

	/**
	 * Parameters of Secure Temporary Login 1.0.x. Links sent before the upgrade use them,
	 * so they stay accepted (mapped to the current names; same tokens, same checks).
	 */
	const LEGACY_PARAMS = array(
		'sectl_login'  => self::OPEN,
		'sectl_access' => self::PARAM,
		'sectl_notice' => 'tempogrant_notice',
	);

	/**
	 * Repository.
	 *
	 * @var Grant_Repository
	 */
	private $repo;

	/**
	 * Service.
	 *
	 * @var Grant_Service
	 */
	private $service;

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
	 * Constructor.
	 *
	 * @param Grant_Repository $repo     Repository.
	 * @param Grant_Service    $service  Service.
	 * @param Account_Manager  $accounts Accounts.
	 * @param Logger           $logger   Logger.
	 */
	public function __construct( Grant_Repository $repo, Grant_Service $service, Account_Manager $accounts, Logger $logger ) {
		$this->repo     = $repo;
		$this->service  = $service;
		$this->accounts = $accounts;
		$this->logger   = $logger;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'maybe_handle' ), 1 );
	}

	/**
	 * Entry point.
	 *
	 * @return void
	 */
	public function maybe_handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- The token is the credential; POST is additionally nonce-checked below.
		foreach ( self::LEGACY_PARAMS as $legacy => $current ) {
			if ( isset( $_GET[ $legacy ] ) && ! isset( $_GET[ $current ] ) ) {
				$_GET[ $current ]     = $_GET[ $legacy ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Renamed only; validated where read.
				$_REQUEST[ $current ] = $_GET[ $legacy ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Renamed only; validated where read.
			}
			if ( isset( $_POST[ $legacy ] ) && ! isset( $_POST[ $current ] ) ) {
				$_POST[ $current ]    = $_POST[ $legacy ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Renamed only; validated where read.
				$_REQUEST[ $current ] = $_POST[ $legacy ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Renamed only; validated where read.
			}
		}
		if ( isset( $_GET['tempogrant_notice'] ) && ! isset( $_REQUEST[ self::PARAM ] ) ) {
			$notice = sanitize_key( wp_unslash( $_GET['tempogrant_notice'] ) );
			if ( in_array( $notice, array( 'ended', 'ip' ), true ) && ! is_user_logged_in() ) {
				$this->render_message( 'ip' === $notice ? 'ip_not_allowed' : 'ended', 200 );
			}
			return;
		}
		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		if ( $is_post && isset( $_REQUEST[ self::PARAM ] ) && self::is_cross_site_request() ) {
			// A form on another site must not be able to sign a visitor into someone else's temporary account.
			$this->send_headers();
			$this->render_message( 'invalid', 403 );
		}

		// Links look like /?tempogrant_login=1#<token> (/?sectl_login=1#<token> in Secure Temporary Login 1.0.x). The fragment is never sent to the server, so the
		// token stays out of access logs, proxies and Referer headers. This token-free landing page
		// reads it in the browser, removes it from the address bar and history, and POSTs it.
		if ( ! $is_post && isset( $_GET[ self::OPEN ] ) && ! isset( $_GET[ self::PARAM ] ) ) {
			$this->send_headers();
			$this->render_open_page();
		}
		if ( ! isset( $_REQUEST[ self::PARAM ] ) ) {
			return;
		}
		// POST + confirmation nonce = confirmed sign-in. POST + landing-page nonce = link opened.
		// Both nonces are verified in handle(). GET ?tempogrant_access=<token> (links pasted in that
		// older form) only ever shows the confirmation page: a GET never signs anyone in.
		$confirmed = $is_post && isset( $_POST['_tempogrant_nonce'] );
		$token     = $is_post && isset( $_POST[ self::PARAM ] ) ? wp_unslash( $_POST[ self::PARAM ] ) : wp_unslash( $_GET[ self::PARAM ] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by Token::is_well_formed().
		$opened    = $is_post && isset( $_POST['_tempogrant_open'] ) ? sanitize_text_field( wp_unslash( $_POST['_tempogrant_open'] ) ) : '';
		// phpcs:enable

		$this->send_headers();
		$this->handle( is_string( $token ) ? $token : '', $confirmed, $opened );
	}

	/**
	 * Secret that binds sign-in nonces to this browser.
	 *
	 * WordPress nonces of signed-out visitors are the same for everyone (user 0, no session), so
	 * on their own they would not stop another site from replaying a nonce it fetched itself. A
	 * random value in an HttpOnly cookie, mixed into the nonce action, makes every nonce valid only
	 * in the browser it was issued to. Signed-in users' nonces are also bound to their session.
	 *
	 * @param bool $create Set the cookie when it is missing (only before output, on our own pages).
	 * @return string 32 hex characters, or '' when missing and not created.
	 */
	private function browser_binding( $create ) {
		$name  = self::BROWSER_COOKIE . COOKIEHASH;
		$value = isset( $_COOKIE[ $name ] ) ? sanitize_key( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $value ) ) {
			return $value;
		}
		if ( ! $create || headers_sent() ) {
			return '';
		}
		$value = bin2hex( random_bytes( 16 ) );
		setcookie(
			$name,
			$value,
			array(
				'expires'  => 0,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ $name ] = $value;
		return $value;
	}

	/**
	 * Nonce action bound to this browser.
	 *
	 * @param string $action  Base action.
	 * @param string $binding Browser binding.
	 * @return string
	 */
	private static function bound_action( $action, $binding ) {
		return $action . '|' . $binding;
	}

	/**
	 * Verifies a nonce bound to this browser. Fails when the binding cookie is missing.
	 *
	 * @param string $nonce  Nonce.
	 * @param string $action Base action.
	 * @return bool
	 */
	private function verify_bound_nonce( $nonce, $action ) {
		$binding = $this->browser_binding( false );
		return '' !== $binding && '' !== $nonce && false !== wp_verify_nonce( $nonce, self::bound_action( $action, $binding ) );
	}

	/**
	 * Whether the request was sent by a page on another site: Fetch Metadata when the browser sends it,
	 * otherwise the Origin header. `Origin: null` is not decisive (browsers send it for same-origin forms
	 * on pages with `Referrer-Policy: no-referrer`, such as the sign-in page). Requests without either
	 * header (old browsers, scripts) are not treated as cross-site.
	 *
	 * @return bool
	 */
	private static function is_cross_site_request() {
		if ( isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) {
			return 'cross-site' === sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) );
		}
		if ( ! isset( $_SERVER['HTTP_ORIGIN'] ) ) {
			return false;
		}
		$origin = strtolower( trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) ) );
		if ( 'null' === $origin ) {
			return false;
		}
		$home = wp_parse_url( home_url( '/' ) );
		$from = wp_parse_url( $origin );
		return ! is_array( $from ) || ! isset( $from['host'], $home['host'] ) || strtolower( $from['host'] ) !== strtolower( $home['host'] );
	}

	/**
	 * Token-free landing page that forwards the token from the URL fragment.
	 *
	 * @return void
	 */
	private function render_open_page() {
		wp_register_script( 'tempogrant-access', TEMPOGRANT_URL . 'assets/js/access.js', array(), TEMPOGRANT_VERSION, true );
		$this->render(
			array(
				'state'      => 'open',
				'status'     => 200,
				'title'      => __( 'Signing in', 'tempogrant-temporary-login' ),
				'action_url' => home_url( '/' ),
				'nonce'      => wp_create_nonce( self::bound_action( 'tempogrant_open', $this->browser_binding( true ) ) ),
			)
		);
	}

	/**
	 * Main handler.
	 *
	 * @param string $token     Token.
	 * @param bool   $confirmed Confirmation submitted (POST with the confirmation nonce).
	 * @param string $opened    Landing-page nonce (POST from the landing page), or ''.
	 * @return void
	 */
	private function handle( $token, $confirmed, $opened = '' ) {
		$ip = Util::client_ip();

		// A valid link is never refused because of other people's failed attempts from the
		// same address (shared offices, proxies); the lockout only stops guessing.
		$grant = Token::is_well_formed( $token ) ? $this->repo->find_by_token_hash( Token::hash( $token ) ) : null;
		$wrong = $grant && is_multisite() && ! $grant->network && get_current_blog_id() !== (int) $grant->blog_id;

		if ( ! $grant || $wrong ) {
			if ( $this->is_rate_limited( $ip ) ) {
				$this->render_message( 'rate_limited', 429 );
			}
			$this->register_failure( $ip, $wrong ? 'wrong_site' : 'invalid_token', $grant );
			$this->render_message( 'invalid', 403 );
		}

		$reason = $grant->login_block_reason( $ip );
		if ( '' !== $reason ) {
			$this->blocked( $grant, $reason );
		}

		$current = wp_get_current_user();
		if ( $current->exists() && (int) $current->ID === (int) $grant->user_id ) {
			// Already signed in as this temporary user: just continue.
			wp_safe_redirect( $this->service->redirect_url( $grant ) );
			exit;
		}

		if ( $confirmed ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This is the nonce verification.
			$nonce = isset( $_POST['_tempogrant_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_tempogrant_nonce'] ) ) : '';
			if ( ! $this->verify_bound_nonce( $nonce, 'tempogrant_confirm_' . $grant->id ) ) {
				$this->render_confirmation( $grant, $token, __( 'Your confirmation expired. Please try again. If this keeps happening, allow cookies for this site.', 'tempogrant-temporary-login' ) );
			}
			$this->login( $grant, $token, $ip );
		}

		// Without the confirmation step, only a POST from the landing page with its valid nonce
		// signs in. Always confirm when someone else is signed in: a link embedded in another page
		// must never silently sign an administrator out and into a temporary account.
		if ( $grant->require_confirm || $current->exists() || ! $this->verify_bound_nonce( $opened, 'tempogrant_open' ) ) {
			$this->render_confirmation( $grant, $token, '' );
		}

		$this->login( $grant, $token, $ip );
	}

	/**
	 * Records the use atomically and signs the user in.
	 *
	 * @param Grant  $grant Grant.
	 * @param string $token Token.
	 * @param string $ip    Client IP.
	 * @return void
	 */
	private function login( Grant $grant, $token, $ip ) {
		if ( ! $this->repo->consume( $grant->id, Token::hash( $token ), $ip, time() ) ) {
			// Lost a race (limit reached, revoked or regenerated in the meantime).
			$fresh  = $this->repo->get( $grant->id, true );
			$reason = $fresh ? $fresh->login_block_reason( $ip ) : 'revoked';
			$this->blocked( $fresh ? $fresh : $grant, '' !== $reason ? $reason : 'limit_reached' );
		}

		$grant = $this->repo->get( $grant->id, true );
		$first = 1 === $grant->use_count && $grant->first_used_at === $grant->last_used_at;

		if ( is_user_logged_in() ) {
			wp_logout();
		}

		$this->accounts->enable( $grant );

		// Revoked or changed between consume() and enable()? Undo and refuse.
		$check = $this->repo->get( $grant->id, true );
		if ( ! $check || ! $check->is_session_valid() ) {
			if ( $check ) {
				$this->accounts->disable( $check );
			}
			$this->render_message( $check && Grant::STATUS_REVOKED === $check->status ? 'revoked' : 'expired', 403 );
		}

		$user = get_userdata( $grant->user_id );
		if ( ! $user ) {
			$this->render_message( 'invalid', 403 );
		}

		wp_set_current_user( $user->ID );
		// Tag the session: Guard accepts sessions of temporary users only when they came from a link.
		$tag = static function ( $info ) use ( $grant ) {
			$info[ Guard::SESSION_KEY ] = (int) $grant->id;
			return $info;
		};
		add_filter( 'attach_session_information', $tag );
		wp_set_auth_cookie( $user->ID, false, is_ssl() );
		remove_filter( 'attach_session_information', $tag );

		$this->logger->grant_event(
			'login',
			$grant,
			array(
				'first' => $first,
				'uses'  => $grant->use_count,
			),
			$user->ID
		);

		/** This action is documented in wp-includes/user.php */
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core action, fired so other plugins see the sign-in.

		/**
		 * Fires after a temporary user signs in with a link.
		 *
		 * @param Grant $grant Grant.
		 * @param bool  $first Whether this was the first sign-in.
		 */
		do_action( 'tempogrant_login', $grant, $first );

		wp_safe_redirect( $this->service->redirect_url( $grant ) );
		exit;
	}

	/**
	 * Handles a known link that cannot be used right now.
	 *
	 * @param Grant  $grant  Grant.
	 * @param string $reason Reason key.
	 * @return void
	 */
	private function blocked( Grant $grant, $reason ) {
		if ( 'expired' === $reason && Grant::STATUS_ACTIVE === $grant->status ) {
			$this->service->expire( $grant );
		}
		$this->logger->grant_event( 'login_failed', $grant, array( 'reason' => $reason ), 0 );

		/**
		 * Fires when a valid link is used but sign-in is refused.
		 *
		 * @param Grant  $grant  Grant.
		 * @param string $reason Reason key.
		 */
		do_action( 'tempogrant_login_blocked', $grant, $reason );

		$this->render_message( $reason, 403, $grant );
	}

	/**
	 * Counts a failed attempt for an IP and logs it (log entries are capped per window).
	 *
	 * @param string     $ip     IP.
	 * @param string     $reason Reason.
	 * @param Grant|null $grant  Grant (wrong-site case).
	 * @return void
	 */
	private function register_failure( $ip, $reason, $grant ) {
		$key   = 'tempogrant_rl_' . md5( (string) $ip );
		$state = get_transient( $key );
		$all   = (int) get_transient( 'tempogrant_rl_all' );
		if ( false === $state && $all >= self::FLOOD_CEILING ) {
			return; // Flood from many addresses: stop writing log rows and per-address state for this window.
		}
		set_transient( 'tempogrant_rl_all', $all + 1, $this->rate_window() );
		$state = is_array( $state ) ? $state : array(
			'count' => 0,
			'start' => time(),
		);
		++$state['count'];
		set_transient( $key, $state, $this->rate_window() );

		if ( $state['count'] <= $this->rate_limit() ) {
			$this->logger->log(
				'login_failed',
				array(
					'grant_id' => 0,
					'actor_id' => 0,
					'details'  => array( 'reason' => $reason ),
				)
			);
		} elseif ( $state['count'] === $this->rate_limit() + 1 ) {
			$this->logger->log(
				'login_failed',
				array(
					'actor_id' => 0,
					'details'  => array( 'reason' => 'rate_limited' ),
				)
			);
		}
		unset( $grant );
	}

	/**
	 * Is the IP locked out after too many unknown-token attempts?
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	private function is_rate_limited( $ip ) {
		$state = get_transient( 'tempogrant_rl_' . md5( (string) $ip ) );
		return is_array( $state ) && $state['count'] >= $this->rate_limit();
	}

	/**
	 * Failed attempts allowed per window.
	 *
	 * @return int
	 */
	private function rate_limit() {
		/**
		 * Filters how many unknown-link attempts an IP may make per window.
		 *
		 * @param int $limit Attempts. Default 10.
		 */
		return max( 1, (int) apply_filters( 'tempogrant_rate_limit_attempts', 10 ) );
	}

	/**
	 * Rate limit window.
	 *
	 * @return int
	 */
	private function rate_window() {
		/**
		 * Filters the rate limit window in seconds.
		 *
		 * @param int $seconds Seconds. Default 15 minutes.
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'tempogrant_rate_limit_window', 15 * MINUTE_IN_SECONDS ) );
	}

	/**
	 * Security headers for every response of the endpoint.
	 *
	 * @return void
	 */
	private function send_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin constant.
		}
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' ); // no-store: WordPress < 6.3 omits it.
			header( 'Referrer-Policy: no-referrer' );
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'X-Frame-Options: DENY' );
			header( "Content-Security-Policy: frame-ancestors 'none'" );
			header( 'X-Content-Type-Options: nosniff' );
		}
	}

	/**
	 * Renders the confirmation page.
	 *
	 * @param Grant  $grant Grant.
	 * @param string $token Token.
	 * @param string $error Error message.
	 * @return void
	 */
	private function render_confirmation( Grant $grant, $token, $error ) {
		$current = wp_get_current_user();
		$this->render(
			array(
				'state'      => 'confirm',
				'status'     => 200,
				'title'      => __( 'Confirm sign-in', 'tempogrant-temporary-login' ),
				'grant'      => $grant,
				'name'       => $grant->display_name(),
				'role'       => $this->service->role_label( $grant ),
				'expires'    => $this->expiry_phrase( $grant ),
				'token'      => $token,
				'nonce'      => wp_create_nonce( self::bound_action( 'tempogrant_confirm_' . $grant->id, $this->browser_binding( true ) ) ),
				'current'    => $current->exists() ? $current->display_name : '',
				'error'      => $error,
				'action_url' => home_url( '/' ),
			)
		);
	}

	/**
	 * Renders an informational / error page.
	 *
	 * @param string     $reason Reason key.
	 * @param int        $status HTTP status.
	 * @param Grant|null $grant  Grant (for reason-specific details).
	 * @return void
	 */
	private function render_message( $reason, $status, $grant = null ) {
		$messages = array(
			'invalid'        => array( __( 'Link not valid', 'tempogrant-temporary-login' ), __( 'This sign-in link is invalid or no longer exists. Ask the site administrator for a new link.', 'tempogrant-temporary-login' ) ),
			'revoked'        => array( __( 'Access revoked', 'tempogrant-temporary-login' ), __( 'This temporary access has been revoked by the site administrator.', 'tempogrant-temporary-login' ) ),
			'expired'        => array( __( 'Access expired', 'tempogrant-temporary-login' ), __( 'This temporary access has expired. Ask the site administrator to extend it.', 'tempogrant-temporary-login' ) ),
			'not_started'    => array( __( 'Not available yet', 'tempogrant-temporary-login' ), __( 'This temporary access has not started yet.', 'tempogrant-temporary-login' ) ),
			'limit_reached'  => array( __( 'Link already used', 'tempogrant-temporary-login' ), __( 'This link has reached its usage limit. Ask the site administrator for a new link.', 'tempogrant-temporary-login' ) ),
			'ip_not_allowed' => array( __( 'Access restricted', 'tempogrant-temporary-login' ), __( 'This link cannot be used from your network location.', 'tempogrant-temporary-login' ) ),
			'rate_limited'   => array( __( 'Too many attempts', 'tempogrant-temporary-login' ), __( 'Too many invalid sign-in links were tried from your network. Please wait a few minutes and try again.', 'tempogrant-temporary-login' ) ),
			'ended'          => array( __( 'Session ended', 'tempogrant-temporary-login' ), __( 'Your temporary access has ended. Thanks for your help!', 'tempogrant-temporary-login' ) ),
		);
		$msg      = isset( $messages[ $reason ] ) ? $messages[ $reason ] : $messages['invalid'];
		$detail   = '';
		if ( $grant && 'not_started' === $reason ) {
			/* translators: %s: date and time. */
			$detail = sprintf( __( 'You can sign in from %s.', 'tempogrant-temporary-login' ), Util::format_datetime( $grant->starts_at ) );
		}
		$this->render(
			array(
				'state'   => 'message',
				'status'  => $status,
				'reason'  => $reason,
				'title'   => $msg[0],
				'message' => $msg[1],
				'detail'  => $detail,
			)
		);
	}

	/**
	 * "Access expires in 3 days (on …)".
	 *
	 * @param Grant $grant Grant.
	 * @return string
	 */
	private function expiry_phrase( Grant $grant ) {
		if ( Grant::MODE_NEVER === $grant->expiry_mode ) {
			return __( 'Access does not expire automatically.', 'tempogrant-temporary-login' );
		}
		if ( Grant::MODE_FIRST_USE === $grant->expiry_mode && 0 === $grant->expires_at ) {
			/* translators: %s: duration. */
			return sprintf( __( 'Access lasts %s from this first sign-in.', 'tempogrant-temporary-login' ), Util::format_duration( $grant->expiry_duration ) );
		}
		/* translators: 1: relative time, 2: date and time. */
		return sprintf( __( 'Access expires %1$s (%2$s).', 'tempogrant-temporary-login' ), Util::relative_time( $grant->expires_at ), Util::format_datetime( $grant->expires_at ) );
	}

	/**
	 * Outputs the standalone access page template and exits.
	 *
	 * @param array $view View data.
	 * @return void
	 */
	private function render( array $view ) {
		status_header( (int) $view['status'] );
		wp_register_style( 'tempogrant-access', TEMPOGRANT_URL . 'assets/css/access.css', array(), TEMPOGRANT_VERSION );
		include TEMPOGRANT_DIR . 'templates/access-page.php';
		exit;
	}
}
