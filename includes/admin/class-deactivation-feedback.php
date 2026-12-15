<?php
/**
 * Optional deactivation feedback.
 *
 * When an administrator clicks "Deactivate" (or "Network Deactivate") for TempoGrant on the Plugins screen, a
 * dialog asks why. Answering is optional: "Skip & deactivate" deactivates straight away, and the dialog can be
 * closed to keep the plugin active. Nothing is sent unless the administrator clicks "Send & deactivate", and the
 * site address and their e-mail address are added only if they tick the contact checkbox.
 *
 * Deactivation never waits for the remote service: the server acknowledges the answer at once and contacts the
 * endpoint only after its response has been sent; the browser follows WordPress' own deactivation link as soon as
 * the acknowledgement arrives, and after 1.5 seconds at the latest. Skipping or cancelling involves no request at
 * all. If the script, the request or the endpoint fails, deactivation works exactly as without this feature. Bulk
 * deactivation is not intercepted.
 *
 * Destination: a Google Apps Script web app of the plugin developer (techbysh) that appends the answer to a
 * Google Sheet. Disclosed in readme.txt → External services and in the developer's privacy policy
 * (PRIVACY_POLICY_URL), linked from the dialog. Nothing is stored on the site.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Admin;

use TempoGrant\TemporaryLogin\Grant_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Deactivation feedback dialog and its AJAX handler.
 */
final class Deactivation_Feedback {

	/**
	 * Google Apps Script web app that receives the answers (shared with the developer's other plugins; each row
	 * names the plugin).
	 */
	const ENDPOINT_URL = 'https://script.google.com/macros/s/AKfycbxH4AIQgQpxVqcGsIutXYaWL5Nx-Wg5AVsaLbfo2_I5MhWrjUzrK9V0Rjam5M077X7b/exec';

	/**
	 * Token checked by the Apps Script. It is public (this file is public) and only filters out stray requests.
	 */
	const TOKEN = 'RObugXJsyrGIlwX4UEpXS591iPqcrkNftrZZBoWn';

	/**
	 * The developer's privacy policy for its WordPress plugins: how the answers are used, kept and deleted.
	 */
	const PRIVACY_POLICY_URL = 'https://www.techbysh.com/policy/wordpress-plugins/';

	/**
	 * Plugin identifier sent with every answer: the WordPress.org slug, fixed so that the endpoint's allowlist
	 * accepts it even when the plugin was installed in a folder with another name.
	 */
	const PLUGIN_SLUG = 'tempogrant-temporary-login';

	/**
	 * AJAX action and nonce action.
	 */
	const ACTION = 'tempogrant_deactivation_feedback';

	/**
	 * Maximum length of the free-text answer.
	 */
	const DETAILS_MAX = 1000;

	/**
	 * Answer waiting to be sent at shutdown.
	 *
	 * @var array
	 */
	private $payload = array();

	/**
	 * Registers the hooks (admin requests only, including admin-ajax.php).
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_footer-plugins.php', array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Whether the feature is enabled on this site.
	 *
	 * @return bool
	 */
	private function enabled() {
		/**
		 * Filters whether TempoGrant asks for feedback when it is deactivated.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'tempogrant_deactivation_feedback_enabled', true );
	}

	/**
	 * Whether the current user may see the dialog on this Plugins screen: TempoGrant must be deactivatable here by
	 * this user, and temporary users never see it.
	 *
	 * @return bool
	 */
	private function applies() {
		if ( ! $this->enabled() || Grant_Repository::is_temporary_user( get_current_user_id() ) ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_network_admin() ) {
			return is_plugin_active_for_network( TEMPOGRANT_BASENAME ) && current_user_can( 'manage_network_plugins' );
		}
		if ( is_multisite() && is_plugin_active_for_network( TEMPOGRANT_BASENAME ) ) {
			return false; // Only the network admin can deactivate a network-activated plugin.
		}
		return current_user_can( 'deactivate_plugin', TEMPOGRANT_BASENAME );
	}

	/**
	 * Enqueues the dialog script and styles on the Plugins screen only.
	 *
	 * @param string $hook_suffix Admin page.
	 * @return void
	 */
	public function assets( $hook_suffix ) {
		if ( 'plugins.php' !== $hook_suffix || ! $this->applies() ) {
			return;
		}
		wp_enqueue_style( 'tempogrant-deactivation-feedback', TEMPOGRANT_URL . 'assets/css/deactivation-feedback.css', array(), TEMPOGRANT_VERSION );
		wp_enqueue_script( 'tempogrant-deactivation-feedback', TEMPOGRANT_URL . 'assets/js/deactivation-feedback.js', array(), TEMPOGRANT_VERSION, true );
		wp_localize_script(
			'tempogrant-deactivation-feedback',
			'tempograntFeedback',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'action'   => self::ACTION,
				'nonce'    => wp_create_nonce( self::ACTION ),
				'basename' => TEMPOGRANT_BASENAME,
			)
		);
	}

	/**
	 * Reasons: key => array( label, detail field label or '' ).
	 *
	 * The keys are shared with the developer's other plugins, so answers can be compared.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private function reasons() {
		return array(
			'temporary'        => array( __( 'It is temporary: I am troubleshooting', 'tempogrant-temporary-login' ), '' ),
			'no_longer_needed' => array( __( 'I no longer need to give temporary access', 'tempogrant-temporary-login' ), '' ),
			'not_working'      => array( __( 'It did not work as expected', 'tempogrant-temporary-login' ), __( 'What went wrong?', 'tempogrant-temporary-login' ) ),
			'broke_site'       => array( __( 'It caused a problem or a conflict on my site', 'tempogrant-temporary-login' ), __( 'What happened, and with which plugin or theme?', 'tempogrant-temporary-login' ) ),
			'missing_feature'  => array( __( 'It is missing a feature I need', 'tempogrant-temporary-login' ), __( 'Which feature?', 'tempogrant-temporary-login' ) ),
			'too_complicated'  => array( __( 'It is too hard to use', 'tempogrant-temporary-login' ), __( 'What was confusing?', 'tempogrant-temporary-login' ) ),
			'better_plugin'    => array( __( 'I found a better plugin', 'tempogrant-temporary-login' ), __( 'Which plugin?', 'tempogrant-temporary-login' ) ),
			'other'            => array( __( 'Other', 'tempogrant-temporary-login' ), __( 'Please tell us more', 'tempogrant-temporary-login' ) ),
		);
	}

	/**
	 * Prints the dialog in the Plugins screen footer.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! $this->applies() ) {
			return;
		}
		$user = wp_get_current_user();
		?>
		<dialog id="tempogrant-feedback" class="tempogrant-feedback" aria-labelledby="tempogrant-feedback-title" aria-describedby="tempogrant-feedback-intro">
			<form class="tempogrant-feedback__form" method="dialog" novalidate>
				<header class="tempogrant-feedback__header">
					<h2 id="tempogrant-feedback-title"><?php esc_html_e( 'Before you deactivate TempoGrant', 'tempogrant-temporary-login' ); ?></h2>
					<button type="button" class="tempogrant-feedback__close" data-tempogrant-feedback-cancel aria-label="<?php esc_attr_e( 'Cancel and keep TempoGrant active', 'tempogrant-temporary-login' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
				</header>

				<div class="tempogrant-feedback__body">
					<p id="tempogrant-feedback-intro" class="tempogrant-feedback__intro"><?php esc_html_e( 'If you have a moment, tell us why. It is optional: TempoGrant is deactivated either way.', 'tempogrant-temporary-login' ); ?></p>

					<fieldset class="tempogrant-feedback__reasons">
						<legend class="screen-reader-text"><?php esc_html_e( 'Reason for deactivating', 'tempogrant-temporary-login' ); ?></legend>
						<?php foreach ( $this->reasons() as $key => $reason ) : ?>
							<div class="tempogrant-feedback__reason">
								<label class="tempogrant-feedback__choice">
									<input type="radio" name="tempogrant_feedback_reason" value="<?php echo esc_attr( $key ); ?>">
									<span><?php echo esc_html( $reason[0] ); ?></span>
								</label>
								<?php if ( '' !== $reason[1] ) : ?>
									<div class="tempogrant-feedback__detail" data-tempogrant-feedback-detail="<?php echo esc_attr( $key ); ?>" hidden>
										<label for="tempogrant-feedback-detail-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $reason[1] ); ?> <span class="tempogrant-feedback__optional"><?php esc_html_e( '(optional)', 'tempogrant-temporary-login' ); ?></span></label>
										<textarea id="tempogrant-feedback-detail-<?php echo esc_attr( $key ); ?>" rows="3" maxlength="<?php echo esc_attr( (string) self::DETAILS_MAX ); ?>"></textarea>
									</div>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</fieldset>

					<label class="tempogrant-feedback__consent">
						<input type="checkbox" name="tempogrant_feedback_contact" value="1">
						<span>
							<?php
							printf(
								/* translators: %s: the current user's e-mail address. */
								esc_html__( 'You may reply to me at %s. This also sends the address of this site.', 'tempogrant-temporary-login' ),
								'<strong>' . esc_html( $user->user_email ) . '</strong>'
							);
							?>
						</span>
					</label>

					<p class="tempogrant-feedback__privacy">
						<?php
						printf(
							/* translators: 1: link to the TempoGrant developer's privacy policy, 2: link to Google's privacy policy. */
							esc_html__( '“Send & deactivate” sends your answer, the TempoGrant, WordPress and PHP versions, the site language and whether this is a multisite network to the TempoGrant developer (techbysh) through Google Apps Script. Nothing is stored on this site, and nothing is sent if you skip. How the developer uses, keeps and deletes answers: %1$s. Google: %2$s.', 'tempogrant-temporary-login' ),
							'<a href="' . esc_url( self::PRIVACY_POLICY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Techbysh plugin privacy policy', 'tempogrant-temporary-login' ) . '</a>',
							'<a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google privacy policy', 'tempogrant-temporary-login' ) . '</a>'
						);
						?>
					</p>
				</div>

				<footer class="tempogrant-feedback__footer">
					<button type="button" class="button-link tempogrant-feedback__cancel" data-tempogrant-feedback-cancel><?php esc_html_e( 'Cancel', 'tempogrant-temporary-login' ); ?></button>
					<span class="tempogrant-feedback__status" role="status"></span>
					<a class="button tempogrant-feedback__skip" href="#" data-tempogrant-feedback-skip><?php esc_html_e( 'Skip & deactivate', 'tempogrant-temporary-login' ); ?></a>
					<button type="submit" class="button button-primary tempogrant-feedback__send" data-busy-text="<?php esc_attr_e( 'Deactivating…', 'tempogrant-temporary-login' ); ?>" disabled><?php esc_html_e( 'Send & deactivate', 'tempogrant-temporary-login' ); ?></button>
				</footer>
			</form>
		</dialog>
		<?php
	}

	/**
	 * AJAX: validates the answer and queues it for sending after the response.
	 *
	 * The reply never claims delivery: the endpoint is contacted only after the browser has its answer, and its
	 * reply is not read (so deactivation never waits for it). "status" is "queued" (will be sent once, delivery
	 * not confirmed) or "not_sent" (throttled or emptied by the payload filter); "sent" is always false.
	 *
	 * @return void
	 */
	public function handle() {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! $this->enabled()
			|| Grant_Repository::is_temporary_user( get_current_user_id() )
			|| ! ( current_user_can( 'activate_plugins' ) || current_user_can( 'manage_network_plugins' ) )
		) {
			wp_send_json_error( null, 403 );
		}

		$reasons = $this->reasons();
		$reason  = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		if ( ! isset( $reasons[ $reason ] ) ) {
			wp_send_json_error( null, 400 );
		}
		$details = '';
		if ( '' !== $reasons[ $reason ][1] && isset( $_POST['details'] ) ) {
			$details = sanitize_textarea_field( wp_unslash( $_POST['details'] ) );
			$details = trim( function_exists( 'mb_substr' ) ? mb_substr( $details, 0, self::DETAILS_MAX ) : substr( $details, 0, self::DETAILS_MAX ) );
		}
		$contact = isset( $_POST['contact'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['contact'] ) );

		// One answer per user per minute: a repeated click or a script cannot flood the endpoint.
		$throttle = 'tempogrant_feedback_' . get_current_user_id();
		if ( get_transient( $throttle ) ) {
			wp_send_json_success(
				array(
					'status' => 'not_sent',
					'sent'   => false,
				)
			);
		}
		set_transient( $throttle, 1, MINUTE_IN_SECONDS );

		$payload = array(
			'token'          => self::TOKEN,
			'plugin'         => self::PLUGIN_SLUG,
			'plugin_version' => TEMPOGRANT_VERSION,
			'reason'         => $reason,
			'details'        => $details,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'locale'         => get_locale(),
			'multisite'      => is_multisite() ? 'yes' : 'no',
			'active_theme'   => '', // Not collected by TempoGrant; the column is kept for the shared sheet.
			'site_url'       => $contact ? home_url( '/' ) : '',
			'admin_email'    => $contact ? (string) wp_get_current_user()->user_email : '', // The person who agreed, not the site's admin e-mail.
		);

		/**
		 * Filters the deactivation feedback before it is sent. Return an empty array to send nothing.
		 *
		 * @param array $payload Form fields posted to the endpoint.
		 */
		$payload = apply_filters( 'tempogrant_deactivation_feedback_payload', $payload );

		if ( ! is_array( $payload ) || ! $payload ) {
			wp_send_json_success(
				array(
					'status' => 'not_sent',
					'sent'   => false,
				)
			);
		}
		$this->payload = $payload;
		// Answer the browser first (it is waiting to deactivate), then contact the endpoint.
		add_action( 'shutdown', array( $this, 'send' ), 0 );
		wp_send_json_success(
			array(
				'status' => 'queued',
				'sent'   => false,
			)
		);
	}

	/**
	 * Sends the answer after the AJAX response, so neither the browser nor deactivation waits for the endpoint.
	 *
	 * @return void
	 */
	public function send() {
		if ( ! $this->payload ) {
			return;
		}
		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request(); // PHP-FPM: delivers the response now.
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		wp_remote_post(
			self::ENDPOINT_URL,
			array(
				'body'        => $this->payload,
				'timeout'     => 5,
				'redirection' => 0, // Apps Script answers with a redirect after the row is saved.
				'user-agent'  => 'TempoGrant/' . TEMPOGRANT_VERSION, // Core's default user agent contains the site address.
			)
		);
		$this->payload = array();
	}
}
