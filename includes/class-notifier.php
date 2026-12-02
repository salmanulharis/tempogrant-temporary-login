<?php
/**
 * E-mail notifications.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Notifier.
 */
final class Notifier {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'tempogrant_login', array( $this, 'on_login' ), 10, 2 );
		add_action( 'tempogrant_login_blocked', array( $this, 'on_blocked' ), 10, 2 );
	}

	/**
	 * Sends a login link to the guest.
	 *
	 * @param Grant  $grant Grant.
	 * @param string $url   Login URL.
	 * @param string $to    Recipient.
	 * @return bool
	 */
	public function send_link( Grant $grant, $url, $to ) {
		$service = Plugin::instance()->service;
		$vars    = array(
			'{name}'       => '' !== $grant->label ? $grant->label : __( 'there', 'tempogrant-temporary-login' ),
			'{site_name}'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{site_url}'   => home_url( '/' ),
			'{role}'       => $service->role_label( $grant ),
			'{expires}'    => $service->expiry_text( $grant ),
			'{login_link}' => $url,
		);
		$subject = strtr( (string) $this->settings->get( 'email_subject' ), $vars );
		$body    = strtr( (string) $this->settings->get( 'email_body' ), $vars );

		// Make sure the link is present even if the template was edited without it.
		if ( false === strpos( $body, $url ) ) {
			$body .= "\n\n" . $url;
		}

		/**
		 * Filters the access link e-mail.
		 *
		 * @param array $mail  { to, subject, body }.
		 * @param Grant $grant Grant.
		 */
		$mail = apply_filters(
			'tempogrant_link_email',
			array(
				'to'      => $to,
				'subject' => $subject,
				'body'    => $body,
			),
			$grant
		);

		return (bool) wp_mail( $mail['to'], $mail['subject'], $mail['body'] );
	}

	/**
	 * Login alert.
	 *
	 * @param Grant $grant Grant.
	 * @param bool  $first First sign-in.
	 * @return void
	 */
	public function on_login( Grant $grant, $first ) {
		if ( ! ( $this->settings->get( 'notify_every_login' ) || ( $first && $this->settings->get( 'notify_first_login' ) ) ) ) {
			return;
		}
		$service = Plugin::instance()->service;
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: 1: site name, 2: person name. */
		$subject = sprintf( __( '[%1$s] %2$s signed in with temporary access', 'tempogrant-temporary-login' ), $site, $grant->display_name() );
		$lines   = array(
			/* translators: %s: person name. */
			sprintf( __( '%s just signed in using a temporary access link.', 'tempogrant-temporary-login' ), $grant->display_name() ),
			'',
			/* translators: %s: role. */
			sprintf( __( 'Role: %s', 'tempogrant-temporary-login' ), $service->role_label( $grant ) ),
			/* translators: %s: expiry description. */
			sprintf( __( 'Expires: %s', 'tempogrant-temporary-login' ), $service->expiry_text( $grant ) ),
			/* translators: %s: IP address. */
			sprintf( __( 'IP address: %s', 'tempogrant-temporary-login' ), Util::client_ip() ),
			'',
			__( 'Manage or revoke access:', 'tempogrant-temporary-login' ),
			Admin\Admin::page_url(),
		);
		$this->notify_admins( $grant, $subject, implode( "\n", $lines ) );
	}

	/**
	 * Blocked-attempt alert.
	 *
	 * @param Grant  $grant  Grant.
	 * @param string $reason Reason key.
	 * @return void
	 */
	public function on_blocked( Grant $grant, $reason ) {
		if ( ! $this->settings->get( 'notify_blocked' ) ) {
			return;
		}
		// At most one alert per grant and reason every 15 minutes.
		$key = 'tempogrant_blk_' . $grant->id . '_' . md5( $reason );
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 15 * MINUTE_IN_SECONDS );

		$labels = Logger::reason_labels();
		$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: 1: site name, 2: person name. */
		$subject = sprintf( __( '[%1$s] Blocked sign-in attempt for %2$s', 'tempogrant-temporary-login' ), $site, $grant->display_name() );
		$lines   = array(
			/* translators: %s: person name. */
			sprintf( __( 'Someone tried to use the temporary access link for %s, but the attempt was blocked.', 'tempogrant-temporary-login' ), $grant->display_name() ),
			'',
			/* translators: %s: reason. */
			sprintf( __( 'Reason: %s', 'tempogrant-temporary-login' ), isset( $labels[ $reason ] ) ? $labels[ $reason ] : $reason ),
			/* translators: %s: IP address. */
			sprintf( __( 'IP address: %s', 'tempogrant-temporary-login' ), Util::client_ip() ),
			'',
			Admin\Admin::page_url(),
		);
		$this->notify_admins( $grant, $subject, implode( "\n", $lines ) );
	}

	/**
	 * Sends a message to the configured administrators.
	 *
	 * @param Grant  $grant   Grant.
	 * @param string $subject Subject.
	 * @param string $body    Body.
	 * @return void
	 */
	private function notify_admins( Grant $grant, $subject, $body ) {
		$to = Util::parse_email_list( (string) $this->settings->get( 'notify_extra' ) );
		if ( $this->settings->get( 'notify_creator' ) && $grant->created_by ) {
			$creator = get_userdata( $grant->created_by );
			if ( $creator && $creator->user_email ) {
				$to[] = $creator->user_email;
			}
		}
		if ( $this->settings->get( 'notify_admin_email' ) || ! $to ) {
			$to[] = get_option( 'admin_email' );
		}
		$to = array_values( array_unique( array_filter( $to ) ) );

		/**
		 * Filters admin notification recipients.
		 *
		 * @param string[] $to    Recipients.
		 * @param Grant    $grant Grant.
		 */
		$to = (array) apply_filters( 'tempogrant_notification_recipients', $to, $grant );
		if ( $to ) {
			wp_mail( $to, $subject, $body );
		}
	}
}
