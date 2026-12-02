<?php
/**
 * List of temporary access grants.
 *
 * Never renders login links or tokens; copying a stored link happens through
 * an authenticated REST request when the admin clicks "Copy link".
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Admin;

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Plugin;
use TempoGrant\TemporaryLogin\Util;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Grants list table.
 */
final class Grants_List_Table extends \WP_List_Table {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * View counts.
	 *
	 * @var array
	 */
	private $counts;

	/**
	 * Network screen.
	 *
	 * @var bool
	 */
	private $network;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 * @param array  $counts View counts.
	 */
	public function __construct( Plugin $plugin, array $counts ) {
		$this->plugin  = $plugin;
		$this->counts  = $counts;
		$this->network = is_network_admin();
		parent::__construct(
			array(
				'singular' => 'grant',
				'plural'   => 'grants',
				'ajax'     => false,
				'screen'   => get_current_screen(),
			)
		);
	}

	/**
	 * Request parameter helper.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function param( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		return isset( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
	}

	/**
	 * Current view.
	 *
	 * @return string
	 */
	private function view() {
		$view = sanitize_key( $this->param( 'view' ) );
		return in_array( $view, array( 'active', 'scheduled', 'expiring', 'expired', 'revoked' ), true ) ? $view : 'all';
	}

	/**
	 * Loads items.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page    = $this->get_items_per_page( 'tempogrant_per_page', 20 );
		$orderby     = sanitize_key( $this->param( 'orderby' ) );
		$result      = $this->plugin->repo->query(
			array(
				'blog_id'  => $this->network ? null : get_current_blog_id(),
				'view'     => $this->view(),
				'search'   => $this->param( 's' ),
				'role'     => sanitize_key( $this->param( 'role' ) ),
				'orderby'  => 'person' === $orderby ? 'label' : ( $orderby ? $orderby : 'created_at' ),
				'order'    => 'asc' === strtolower( $this->param( 'order' ) ) ? 'ASC' : 'DESC',
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		$this->items = $result['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'person' );
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		$columns = array(
			'cb'       => '<input type="checkbox">',
			'person'   => __( 'Person', 'tempogrant-temporary-login' ),
			'role'     => __( 'Role & access', 'tempogrant-temporary-login' ),
			'status'   => __( 'Status', 'tempogrant-temporary-login' ),
			'expires'  => __( 'Expires', 'tempogrant-temporary-login' ),
			'activity' => __( 'Last sign-in', 'tempogrant-temporary-login' ),
			'created'  => __( 'Created', 'tempogrant-temporary-login' ),
		);
		if ( $this->network ) {
			$columns = array_slice( $columns, 0, 2, true ) + array( 'site' => __( 'Site', 'tempogrant-temporary-login' ) ) + array_slice( $columns, 2, null, true );
		}
		return $columns;
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'person'   => array( 'person', false ),
			'expires'  => array( 'expires_at', false ),
			'activity' => array( 'last_used_at', true ),
			'created'  => array( 'created_at', true ),
		);
	}

	/**
	 * Status views.
	 *
	 * @return array
	 */
	protected function get_views() {
		$labels  = array(
			/* translators: %s: count. */
			'all'       => _nx_noop( 'All <span class="count">(%s)</span>', 'All <span class="count">(%s)</span>', 'access view', 'tempogrant-temporary-login' ),
			/* translators: %s: count. */
			'active'    => _nx_noop( 'Active <span class="count">(%s)</span>', 'Active <span class="count">(%s)</span>', 'access view', 'tempogrant-temporary-login' ),
			/* translators: %s: count. */
			'scheduled' => _nx_noop( 'Scheduled <span class="count">(%s)</span>', 'Scheduled <span class="count">(%s)</span>', 'access view', 'tempogrant-temporary-login' ),
			/* translators: %s: count. */
			'expired'   => _nx_noop( 'Expired <span class="count">(%s)</span>', 'Expired <span class="count">(%s)</span>', 'access view', 'tempogrant-temporary-login' ),
			/* translators: %s: count. */
			'revoked'   => _nx_noop( 'Revoked <span class="count">(%s)</span>', 'Revoked <span class="count">(%s)</span>', 'access view', 'tempogrant-temporary-login' ),
		);
		$current = $this->view();
		$views   = array();
		foreach ( $labels as $key => $noop ) {
			if ( 'all' !== $key && empty( $this->counts[ $key ] ) ) {
				continue;
			}
			$url           = Admin::page_url( 'all' === $key ? array() : array( 'view' => $key ) );
			$text          = sprintf( translate_nooped_plural( $noop, $this->counts[ $key ], 'tempogrant-temporary-login' ), number_format_i18n( $this->counts[ $key ] ) );
			$views[ $key ] = sprintf( '<a href="%s"%s>%s</a>', esc_url( $url ), $current === $key ? ' class="current" aria-current="page"' : '', wp_kses( $text, array( 'span' => array( 'class' => true ) ) ) );
		}
		return $views;
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return array(
			'revoke'     => __( 'Revoke access', 'tempogrant-temporary-login' ),
			'extend_1d'  => __( 'Extend by 1 day', 'tempogrant-temporary-login' ),
			'extend_7d'  => __( 'Extend by 7 days', 'tempogrant-temporary-login' ),
			'extend_30d' => __( 'Extend by 30 days', 'tempogrant-temporary-login' ),
			'delete'     => __( 'Delete permanently', 'tempogrant-temporary-login' ),
		);
	}

	/**
	 * Role filter.
	 *
	 * @param string $which top|bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$current = sanitize_key( $this->param( 'role' ) );
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="tempogrant-filter-role"><?php esc_html_e( 'Filter by role', 'tempogrant-temporary-login' ); ?></label>
			<select name="role" id="tempogrant-filter-role">
				<option value=""><?php esc_html_e( 'All roles', 'tempogrant-temporary-login' ); ?></option>
				<?php foreach ( wp_roles()->get_names() as $slug => $name ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $current, $slug ); ?>><?php echo esc_html( translate_user_role( $name ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php if ( 'all' !== $this->view() ) : ?>
				<input type="hidden" name="view" value="<?php echo esc_attr( $this->view() ); ?>">
			<?php endif; ?>
			<?php submit_button( __( 'Filter', 'tempogrant-temporary-login' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	/**
	 * Empty result message.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No temporary access matches your filters.', 'tempogrant-temporary-login' );
	}

	/**
	 * Checkbox column.
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf(
			'<label class="screen-reader-text" for="tempogrant-cb-%1$d">%2$s</label><input type="checkbox" id="tempogrant-cb-%1$d" name="grant[]" value="%1$d">',
			(int) $item->id,
			/* translators: %s: person name. */
			esc_html( sprintf( __( 'Select %s', 'tempogrant-temporary-login' ), $item->display_name() ) )
		);
	}

	/**
	 * Person column (primary) with row actions.
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_person( $item ) {
		$user = get_userdata( $item->user_id );
		$out  = '<strong class="tempogrant-person">' . esc_html( $item->display_name() ) . '</strong>';
		$meta = array();
		if ( $user && '' !== $item->label ) {
			$meta[] = '<span class="tempogrant-username">' . esc_html( $user->user_login ) . '</span>';
		}
		if ( '' !== $item->contact_email ) {
			$meta[] = '<span class="tempogrant-email">' . esc_html( $item->contact_email ) . '</span>';
		}
		if ( $meta ) {
			$out .= '<div class="tempogrant-sub">' . implode( ' · ', $meta ) . '</div>';
		}
		if ( '' !== $item->notes ) {
			$out .= '<div class="tempogrant-notes" title="' . esc_attr( $item->notes ) . '">' . esc_html( wp_trim_words( $item->notes, 14 ) ) . '</div>';
		}
		return $out . $this->row_actions( $this->actions_for( $item ) );
	}

	/**
	 * Row actions.
	 *
	 * @param Grant $item Grant.
	 * @return array
	 */
	private function actions_for( Grant $item ) {
		$state   = $item->state();
		$name    = $item->display_name();
		$expiry  = $this->plugin->service->expiry_text( $item );
		$button  = static function ( $action, $label, $item, $name, $css_class = '' ) use ( $expiry ) {
			return sprintf(
				'<button type="button" class="button-link tempogrant-row-action %1$s" data-tempogrant-action="%2$s" data-id="%3$d" data-name="%4$s" data-expiry="%5$s">%6$s</button>',
				esc_attr( $css_class ),
				esc_attr( $action ),
				(int) $item->id,
				esc_attr( $name ),
				esc_attr( $expiry ),
				esc_html( $label )
			);
		};
		$actions = array();

		$actions['edit'] = $button( 'edit', __( 'Edit', 'tempogrant-temporary-login' ), $item, $name );
		if ( in_array( $state, array( Grant::STATE_ACTIVE, Grant::STATE_SCHEDULED ), true ) ) {
			if ( $this->plugin->settings->get( 'store_links' ) && '' !== $item->token_enc ) {
				$actions['copy'] = $button( 'copy', __( 'Copy link', 'tempogrant-temporary-login' ), $item, $name );
			}
			$actions['regenerate'] = $button( 'regenerate', __( 'New link', 'tempogrant-temporary-login' ), $item, $name );
			if ( Grant::MODE_NEVER !== $item->expiry_mode ) {
				$actions['extend'] = $button( 'extend', __( 'Extend', 'tempogrant-temporary-login' ), $item, $name );
			}
			$actions['revoke'] = $button( 'revoke', __( 'Revoke', 'tempogrant-temporary-login' ), $item, $name, 'tempogrant-danger-text' );
		} else {
			$actions['reactivate'] = sprintf(
				'<button type="button" class="button-link tempogrant-row-action" data-tempogrant-action="reactivate" data-id="%1$d" data-name="%2$s" data-expired="%3$d">%4$s</button>',
				(int) $item->id,
				esc_attr( $name ),
				$item->is_time_expired() ? 1 : 0,
				esc_html__( 'Reactivate', 'tempogrant-temporary-login' )
			);
		}
		$actions['log']    = '<a href="' . esc_url(
			Admin::page_url(
				array(
					'tab'   => 'activity',
					'grant' => $item->id,
				)
			)
		) . '">' . esc_html__( 'Activity', 'tempogrant-temporary-login' ) . '</a>';
		$actions['delete'] = $button( 'delete', __( 'Delete', 'tempogrant-temporary-login' ), $item, $name, 'tempogrant-danger-text' );
		return $actions;
	}

	/**
	 * Site column (network screen).
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_site( $item ) {
		if ( $item->network ) {
			return '<em>' . esc_html__( 'Entire network', 'tempogrant-temporary-login' ) . '</em>';
		}
		$details = get_site( $item->blog_id );
		return $details ? esc_html( $details->blogname ? $details->blogname : $details->domain . $details->path ) : '#' . (int) $item->blog_id;
	}

	/**
	 * Role column.
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_role( $item ) {
		$badge = $item->is_full_access()
			? '<span class="tempogrant-badge tempogrant-badge--full">' . esc_html__( 'Full access', 'tempogrant-temporary-login' ) . '</span>'
			: '<span class="tempogrant-badge">' . esc_html__( 'Restricted', 'tempogrant-temporary-login' ) . '</span>';
		return '<span class="tempogrant-role">' . esc_html( $this->plugin->service->role_label( $item ) ) . '</span><br>' . $badge;
	}

	/**
	 * Status column.
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_status( $item ) {
		$labels = array(
			Grant::STATE_ACTIVE    => __( 'Active', 'tempogrant-temporary-login' ),
			Grant::STATE_SCHEDULED => __( 'Scheduled', 'tempogrant-temporary-login' ),
			Grant::STATE_EXPIRED   => __( 'Expired', 'tempogrant-temporary-login' ),
			Grant::STATE_REVOKED   => __( 'Revoked', 'tempogrant-temporary-login' ),
		);
		$state  = $item->state();
		$out    = '<span class="tempogrant-pill tempogrant-pill--' . esc_attr( $state ) . '">' . esc_html( $labels[ $state ] ) . '</span>';
		if ( Grant::STATE_ACTIVE === $state && $item->is_exhausted() ) {
			$out .= '<div class="tempogrant-sub">' . esc_html__( 'Usage limit reached', 'tempogrant-temporary-login' ) . '</div>';
		} elseif ( Grant::STATE_SCHEDULED === $state ) {
			/* translators: %s: relative time. */
			$out .= '<div class="tempogrant-sub">' . esc_html( sprintf( __( 'Starts %s', 'tempogrant-temporary-login' ), Util::relative_time( $item->starts_at ) ) ) . '</div>';
		}
		return $out;
	}

	/**
	 * Expiry column.
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_expires( $item ) {
		if ( Grant::MODE_NEVER === $item->expiry_mode ) {
			return '<span class="tempogrant-warning-text"><span class="dashicons dashicons-warning" aria-hidden="true"></span>' . esc_html__( 'Never expires', 'tempogrant-temporary-login' ) . '</span>';
		}
		if ( Grant::MODE_FIRST_USE === $item->expiry_mode && 0 === $item->expires_at ) {
			return esc_html( $this->plugin->service->expiry_text( $item ) );
		}
		$soon = $item->expires_at > time() && $item->expires_at - time() < DAY_IN_SECONDS && Grant::STATUS_ACTIVE === $item->status;
		$out  = '<time datetime="' . esc_attr( gmdate( 'c', $item->expires_at ) ) . '" title="' . esc_attr( Util::format_datetime( $item->expires_at ) ) . '"' . ( $soon ? ' class="tempogrant-soon"' : '' ) . '>';
		$out .= esc_html( Util::relative_time( $item->expires_at ) ) . '</time>';
		$out .= '<div class="tempogrant-sub">' . esc_html( Util::format_datetime( $item->expires_at ) ) . '</div>';
		return $out;
	}

	/**
	 * Last sign-in / usage column.
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_activity( $item ) {
		$out = $item->last_used_at
			? '<span title="' . esc_attr( Util::format_datetime( $item->last_used_at ) ) . '">' . esc_html( Util::relative_time( $item->last_used_at ) ) . '</span>'
			: '<span class="tempogrant-muted">' . esc_html__( 'Never signed in', 'tempogrant-temporary-login' ) . '</span>';
		if ( $item->max_uses ) {
			/* translators: 1: uses, 2: limit. */
			$uses = sprintf( __( '%1$s of %2$s uses', 'tempogrant-temporary-login' ), number_format_i18n( $item->use_count ), number_format_i18n( $item->max_uses ) );
		} else {
			/* translators: %s: number of sign-ins. */
			$uses = sprintf( _n( '%s sign-in', '%s sign-ins', $item->use_count, 'tempogrant-temporary-login' ), number_format_i18n( $item->use_count ) );
		}
		return $out . '<div class="tempogrant-sub">' . esc_html( $uses ) . '</div>';
	}

	/**
	 * Created column.
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_created( $item ) {
		$by  = $item->created_by ? get_userdata( $item->created_by ) : null;
		$out = '<span title="' . esc_attr( Util::format_datetime( $item->created_at ) ) . '">' . esc_html( wp_date( get_option( 'date_format' ), $item->created_at ) ) . '</span>';
		/* translators: %s: user name. */
		$out .= '<div class="tempogrant-sub">' . esc_html( $by ? sprintf( __( 'by %s', 'tempogrant-temporary-login' ), $by->display_name ) : __( 'by WP-CLI', 'tempogrant-temporary-login' ) ) . '</div>';
		return $out;
	}

	/**
	 * Row classes.
	 *
	 * @param Grant $item Grant.
	 * @return void
	 */
	public function single_row( $item ) {
		echo '<tr class="tempogrant-row tempogrant-row--' . esc_attr( $item->state() ) . '" id="tempogrant-grant-' . (int) $item->id . '">';
		$this->single_row_columns( $item );
		echo '</tr>';
	}
}
