<?php
/**
 * Privacy: suggested policy text, personal data exporter and eraser.
 *
 * @package SecureTempLogin
 */

namespace SecureTempLogin;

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
				__( 'Secure Temporary Login', 'secure-temporary-login' ),
				'<p>' . esc_html__( 'When you are given temporary access to this site, we store your name and e-mail address (if provided), the times you signed in, your IP address and browser user agent, and a record of key actions you performed, for security auditing. This information is kept for the retention period configured by the site administrator.', 'secure-temporary-login' ) . '</p>'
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
		$exporters['secure-temporary-login'] = array(
			'exporter_friendly_name' => __( 'Temporary access', 'secure-temporary-login' ),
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
		$erasers['secure-temporary-login'] = array(
			'eraser_friendly_name' => __( 'Temporary access', 'secure-temporary-login' ),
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
		$items = array();
		foreach ( $this->grants_for( $email ) as $row ) {
			$items[] = array(
				'group_id'    => 'sectl-access',
				'group_label' => __( 'Temporary access', 'secure-temporary-login' ),
				'item_id'     => 'sectl-access-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Name', 'secure-temporary-login' ),
						'value' => $row['label'],
					),
					array(
						'name'  => __( 'E-mail', 'secure-temporary-login' ),
						'value' => $row['contact_email'],
					),
					array(
						'name'  => __( 'Role', 'secure-temporary-login' ),
						'value' => $row['role'],
					),
					array(
						'name'  => __( 'Created', 'secure-temporary-login' ),
						'value' => Util::format_datetime( (int) $row['created_at'] ),
					),
					array(
						'name'  => __( 'Last sign-in', 'secure-temporary-login' ),
						'value' => Util::format_datetime( (int) $row['last_used_at'] ),
					),
					array(
						'name'  => __( 'Last IP address', 'secure-temporary-login' ),
						'value' => $row['last_ip'],
					),
				),
			);
			$logs    = $wpdb->get_results( $wpdb->prepare( 'SELECT id, event, ip, user_agent, created_at FROM %i WHERE grant_id = %d ORDER BY id ASC LIMIT 1000', Logger::table(), (int) $row['id'] ), ARRAY_A );
			foreach ( (array) $logs as $log ) {
				$items[] = array(
					'group_id'    => 'sectl-log',
					'group_label' => __( 'Temporary access log', 'secure-temporary-login' ),
					'item_id'     => 'sectl-log-' . $log['id'],
					'data'        => array(
						array(
							'name'  => __( 'Event', 'secure-temporary-login' ),
							'value' => $log['event'],
						),
						array(
							'name'  => __( 'Date', 'secure-temporary-login' ),
							'value' => Util::format_datetime( (int) $log['created_at'] ),
						),
						array(
							'name'  => __( 'IP address', 'secure-temporary-login' ),
							'value' => $log['ip'],
						),
						array(
							'name'  => __( 'User agent', 'secure-temporary-login' ),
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
