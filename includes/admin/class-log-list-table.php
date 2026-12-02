<?php
/**
 * Activity log list.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Admin;

use TempoGrant\TemporaryLogin\Logger;
use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Util;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Log list table.
 */
final class Log_List_Table extends \WP_List_Table {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		parent::__construct(
			array(
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
				'screen'   => get_current_screen(),
			)
		);
	}

	/**
	 * Request parameter.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function param( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		return isset( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
	}

	/**
	 * Allowed event filters.
	 *
	 * @return array
	 */
	private function filters() {
		return array(
			''         => __( 'All events', 'tempogrant-temporary-login' ),
			'security' => __( 'Sign-ins & security', 'tempogrant-temporary-login' ),
			'activity' => __( 'Actions by temporary users', 'tempogrant-temporary-login' ),
		) + Logger::event_labels();
	}

	/**
	 * Loads items.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$event       = $this->param( 'event' );
		$event       = array_key_exists( $event, $this->filters() ) ? $event : '';
		$per         = 50;
		$data        = $this->plugin->logger->query(
			array(
				'blog_id'  => is_network_admin() ? null : get_current_blog_id(),
				'grant_id' => absint( $this->param( 'grant' ) ),
				'event'    => $event,
				'per_page' => $per,
				'page'     => $this->get_pagenum(),
			)
		);
		$this->items = $data['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $data['total'],
				'per_page'    => $per,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'event' );
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'time'    => __( 'Time', 'tempogrant-temporary-login' ),
			'event'   => __( 'Event', 'tempogrant-temporary-login' ),
			'person'  => __( 'Temporary user', 'tempogrant-temporary-login' ),
			'details' => __( 'Details', 'tempogrant-temporary-login' ),
			'by'      => __( 'Performed by', 'tempogrant-temporary-login' ),
			'ip'      => __( 'IP address', 'tempogrant-temporary-login' ),
		);
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which top|bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$current = $this->param( 'event' );
		$grant   = absint( $this->param( 'grant' ) );
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="tempogrant-filter-event"><?php esc_html_e( 'Filter by event', 'tempogrant-temporary-login' ); ?></label>
			<select name="event" id="tempogrant-filter-event">
				<?php foreach ( $this->filters() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $current, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php if ( $grant ) : ?>
				<input type="hidden" name="grant" value="<?php echo esc_attr( (string) $grant ); ?>">
			<?php endif; ?>
			<?php submit_button( __( 'Filter', 'tempogrant-temporary-login' ), '', 'filter_action', false ); ?>
			<?php if ( $grant ) : ?>
				<a class="button-link tempogrant-clear-filter" href="<?php echo esc_url( Admin::page_url( array( 'tab' => 'activity' ) ) ); ?>"><?php esc_html_e( 'Show all people', 'tempogrant-temporary-login' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Empty message.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'Nothing has been logged yet. Sign-ins, changes to access and key actions of temporary users will appear here.', 'tempogrant-temporary-login' );
	}

	/**
	 * Time column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_time( $item ) {
		$ts = (int) $item['created_at'];
		return '<span title="' . esc_attr( Util::format_datetime( $ts ) ) . '">' . esc_html( Util::relative_time( $ts ) ) . '</span><div class="tempogrant-sub">' . esc_html( Util::format_datetime( $ts ) ) . '</div>';
	}

	/**
	 * Event column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_event( $item ) {
		$labels = Logger::event_labels();
		$event  = (string) $item['event'];
		$tone   = in_array( $event, array( 'login_failed', 'revoked', 'revoked_all', 'deleted', 'session_ended', 'blocked_change' ), true ) ? 'bad' : ( in_array( $event, array( 'login', 'created', 'extended', 'reactivated' ), true ) ? 'good' : 'neutral' );
		return '<span class="tempogrant-event tempogrant-event--' . esc_attr( $tone ) . '">' . esc_html( isset( $labels[ $event ] ) ? $labels[ $event ] : $event ) . '</span>';
	}

	/**
	 * Person column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_person( $item ) {
		$name = isset( $item['details']['name'] ) ? (string) $item['details']['name'] : '';
		if ( '' === $name ) {
			return '<span class="tempogrant-muted">—</span>';
		}
		if ( (int) $item['grant_id'] ) {
			return '<a href="' . esc_url(
				Admin::page_url(
					array(
						'tab'   => 'activity',
						'grant' => (int) $item['grant_id'],
					)
				)
			) . '">' . esc_html( $name ) . '</a>';
		}
		return esc_html( $name );
	}

	/**
	 * Details column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_details( $item ) {
		$d       = (array) $item['details'];
		$reasons = Logger::reason_labels();
		$parts   = array();
		if ( isset( $d['summary'] ) ) {
			$parts[] = 'blocked_change' === $item['event'] ? Logger::blocked_label( $d['summary'] ) : (string) $d['summary'];
		}
		if ( isset( $d['reason'] ) ) {
			$parts[] = isset( $reasons[ $d['reason'] ] ) ? $reasons[ $d['reason'] ] : (string) $d['reason'];
		}
		if ( isset( $d['role'] ) ) {
			/* translators: %s: role. */
			$parts[] = sprintf( __( 'Role: %s', 'tempogrant-temporary-login' ), $d['role'] );
		}
		if ( isset( $d['access'] ) ) {
			$parts[] = 'full' === $d['access'] ? __( 'Full access', 'tempogrant-temporary-login' ) : __( 'Restricted access', 'tempogrant-temporary-login' );
		}
		if ( isset( $d['expires'] ) ) {
			/* translators: %s: expiry description. */
			$parts[] = sprintf( __( 'Expires: %s', 'tempogrant-temporary-login' ), $d['expires'] );
		}
		if ( ! empty( $d['first'] ) ) {
			$parts[] = __( 'First sign-in', 'tempogrant-temporary-login' );
		}
		if ( isset( $d['to'] ) ) {
			/* translators: %s: e-mail. */
			$parts[] = sprintf( __( 'To: %s', 'tempogrant-temporary-login' ), $d['to'] );
		}
		if ( isset( $d['count'] ) ) {
			/* translators: %d: count. */
			$parts[] = sprintf( __( '%d affected', 'tempogrant-temporary-login' ), (int) $d['count'] );
		}
		if ( ! empty( $d['automatic'] ) ) {
			$parts[] = __( 'Automatic cleanup', 'tempogrant-temporary-login' );
		}
		if ( ! empty( $d['external'] ) ) {
			$parts[] = __( 'Changed from the Users screen', 'tempogrant-temporary-login' );
		}
		return $parts ? esc_html( implode( ' · ', $parts ) ) : '<span class="tempogrant-muted">—</span>';
	}

	/**
	 * Actor column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_by( $item ) {
		$actor = (int) $item['actor_id'];
		if ( ! $actor ) {
			return '<span class="tempogrant-muted">' . esc_html( 'WP-CLI' === $item['user_agent'] ? 'WP-CLI' : __( 'System / visitor', 'tempogrant-temporary-login' ) ) . '</span>';
		}
		$user = get_userdata( $actor );
		if ( $user ) {
			return esc_html( $user->display_name );
		}
		// The temporary user acting on its own behalf, after the account was deleted.
		if ( $actor === (int) $item['user_id'] && ! empty( $item['details']['name'] ) ) {
			return esc_html( (string) $item['details']['name'] );
		}
		return '<span class="tempogrant-muted">' . esc_html__( 'Deleted user', 'tempogrant-temporary-login' ) . '</span>';
	}

	/**
	 * IP column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_ip( $item ) {
		$ua = (string) $item['user_agent'];
		return '<code>' . esc_html( $item['ip'] ? $item['ip'] : '—' ) . '</code>' . ( $ua && 'WP-CLI' !== $ua ? '<div class="tempogrant-sub tempogrant-ua" title="' . esc_attr( $ua ) . '">' . esc_html( mb_substr( $ua, 0, 48 ) ) . ( mb_strlen( $ua ) > 48 ? '…' : '' ) . '</div>' : '' );
	}
}
