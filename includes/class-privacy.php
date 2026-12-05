<?php
/**
 * Privacy: suggested policy text, personal data exporter and eraser.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables, privacy tools only.

/**
 * Privacy tools.
 */
final class Privacy {

	/**
	 * Repository.
	 *
	 * @var Grant_Repository
	 */
	private $repo;

	/**
	 * Constructor.
	 *
	 * @param Grant_Repository $repo Repository.
	 */
	public function __construct( Grant_Repository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * Suggested privacy policy content.
	 *
	 * @return void
	 */
	public function policy_text() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				__( 'TempoGrant', 'tempogrant-temporary-login' ),
				'<p>' . esc_html__( 'When you are given temporary access to this site, we store your name and e-mail address (if provided), the times you signed in, your IP address and browser user agent, and a record of key actions you performed, for security auditing. This information is kept for the retention period configured by the site administrator.', 'tempogrant-temporary-login' ) . '</p>'
					. '<p>' . esc_html__( 'Opening a temporary sign-in link sets a strictly necessary security cookie that contains only a random value. It protects the sign-in against cross-site request forgery and is deleted when you close your browser.', 'tempogrant-temporary-login' ) . '</p>'
			);
		}
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ) {
		$exporters['tempogrant-temporary-login'] = array(
			'exporter_friendly_name' => __( 'Temporary access', 'tempogrant-temporary-login' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ) {
		$erasers['tempogrant-temporary-login'] = array(
			'eraser_friendly_name' => __( 'Temporary access', 'tempogrant-temporary-login' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Grants with this contact address.
	 *
	 * @param string $email E-mail.
	 * @return array
	 */
	private function grants_for( $email ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, label, contact_email, role, created_at, last_used_at, last_ip FROM %i WHERE contact_email = %s', Grant_Repository::table(), $email ), ARRAY_A );
	}

	/**
	 * Exports data.
	 *
	 * @param string $email E-mail.
	 * @return array
	 */
	public function export( $email ) {
		global $wpdb;
		if ( Grant_Repository::is_temporary_user( get_current_user_id() ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$items = array();
		foreach ( $this->grants_for( $email ) as $row ) {
			$items[] = array(
				'group_id'    => 'tempogrant-access',
				'group_label' => __( 'Temporary access', 'tempogrant-temporary-login' ),
				'item_id'     => 'tempogrant-access-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Name', 'tempogrant-temporary-login' ),
						'value' => $row['label'],
					),
					array(
						'name'  => __( 'E-mail', 'tempogrant-temporary-login' ),
						'value' => $row['contact_email'],
					),
					array(
						'name'  => __( 'Role', 'tempogrant-temporary-login' ),
						'value' => $row['role'],
					),
					array(
						'name'  => __( 'Created', 'tempogrant-temporary-login' ),
						'value' => Util::format_datetime( (int) $row['created_at'] ),
					),
					array(
						'name'  => __( 'Last sign-in', 'tempogrant-temporary-login' ),
						'value' => Util::format_datetime( (int) $row['last_used_at'] ),
					),
					array(
						'name'  => __( 'Last IP address', 'tempogrant-temporary-login' ),
						'value' => $row['last_ip'],
					),
				),
			);
			$logs    = $wpdb->get_results( $wpdb->prepare( 'SELECT id, event, ip, user_agent, created_at FROM %i WHERE grant_id = %d ORDER BY id ASC LIMIT 1000', Logger::table(), (int) $row['id'] ), ARRAY_A );
			foreach ( (array) $logs as $log ) {
				$items[] = array(
					'group_id'    => 'tempogrant-log',
					'group_label' => __( 'Temporary access log', 'tempogrant-temporary-login' ),
					'item_id'     => 'tempogrant-log-' . $log['id'],
					'data'        => array(
						array(
							'name'  => __( 'Event', 'tempogrant-temporary-login' ),
							'value' => $log['event'],
						),
						array(
							'name'  => __( 'Date', 'tempogrant-temporary-login' ),
							'value' => Util::format_datetime( (int) $log['created_at'] ),
						),
						array(
							'name'  => __( 'IP address', 'tempogrant-temporary-login' ),
							'value' => $log['ip'],
						),
						array(
							'name'  => __( 'User agent', 'tempogrant-temporary-login' ),
							'value' => $log['user_agent'],
						),
					),
				);
			}
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erases personal data (keeps anonymous audit entries).
	 *
	 * @param string $email E-mail.
	 * @return array
	 */
	public function erase( $email ) {
		global $wpdb;
		if ( Grant_Repository::is_temporary_user( get_current_user_id() ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'Temporary access data cannot be erased by a temporary user.', 'tempogrant-temporary-login' ) ),
				'done'           => true,
			);
		}
		$removed = false;
		foreach ( $this->grants_for( $email ) as $row ) {
			$wpdb->update(
				Grant_Repository::table(),
				array(
					'label'         => '',
					'contact_email' => '',
					'last_ip'       => '',
				),
				array( 'id' => (int) $row['id'] )
			);
			$wpdb->update(
				Logger::table(),
				array(
					'ip'         => '',
					'user_agent' => '',
				),
				array( 'grant_id' => (int) $row['id'] )
			);
			$this->repo->flush( (int) $row['id'] );
			$removed = true;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
