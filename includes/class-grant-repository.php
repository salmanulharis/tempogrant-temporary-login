<?php
/**
 * Persistence for access grants.
 *
 * Grants live in one network-wide table ({base_prefix}tempogrant_grants) with a
 * blog_id column, so single sites and multisite share one code path.
 *
 * Reads used for authorization decisions that must be fresh (token lookup,
 * atomic consumption) bypass the object cache; every write invalidates it.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; caching is handled explicitly below.

/**
 * Grant repository.
 */
final class Grant_Repository {

	const CACHE_GROUP = 'tempogrant_grants';
	const USER_META   = '_tempogrant_grant_id';

	/**
	 * Cache key (inside CACHE_GROUP) holding the plugin's own cache generation.
	 */
	const GENERATION_KEY = 'tempogrant_generation';

	/**
	 * Marker used by Secure Temporary Login 1.0.x (moved to USER_META by the upgrade).
	 */
	const LEGACY_USER_META = '_sectl_grant_id';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'tempogrant_grants';
	}

	/**
	 * Gets a grant by ID (cached).
	 *
	 * @param int  $id    Grant ID.
	 * @param bool $fresh Bypass the cache.
	 * @return Grant|null
	 */
	public function get( $id, $fresh = false ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id < 1 ) {
			return null;
		}
		if ( ! $fresh ) {
			$cached = wp_cache_get( self::cache_key( $id ), self::group() );
			if ( is_array( $cached ) ) {
				return Grant::from_row( $cached );
			}
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		wp_cache_set( self::cache_key( $id ), $row, self::group(), HOUR_IN_SECONDS );
		return Grant::from_row( $row );
	}

	/**
	 * Gets the grant for a temporary user.
	 *
	 * @param int  $user_id User ID.
	 * @param bool $fresh   Bypass the cache.
	 * @return Grant|null
	 */
	public function get_by_user( $user_id, $fresh = false ) {
		$grant_id = (int) get_user_meta( (int) $user_id, self::USER_META, true );
		$grant    = $grant_id ? $this->get( $grant_id, $fresh ) : null;
		return ( $grant && (int) $grant->user_id === (int) $user_id ) ? $grant : null;
	}

	/**
	 * Is this user marked as a temporary user (even if the grant is gone)?
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_temporary_user( $user_id ) {
		if ( $user_id < 1 ) {
			return false;
		}
		// The marker written by Secure Temporary Login counts too, so an account can never escape
		// the restrictions because of an incomplete upgrade.
		return '' !== (string) get_user_meta( (int) $user_id, self::USER_META, true )
			|| '' !== (string) get_user_meta( (int) $user_id, self::LEGACY_USER_META, true );
	}

	/**
	 * Cache key of a grant. Includes the group's generation so invalidate_cache() can retire
	 * every cached grant at once, also in persistent object caches without group flushing.
	 *
	 * @param int $id Grant ID.
	 * @return string
	 */
	private static function cache_key( $id ) {
		return 'grant_' . (int) $id . ':' . self::generation();
	}

	/**
	 * Current cache generation of the group.
	 *
	 * Uses only wp_cache_get()/wp_cache_add() (available in every supported WordPress version).
	 * When no generation is stored yet, the first writer wins via wp_cache_add() and everyone
	 * else re-reads it, so concurrent requests converge on one value.
	 *
	 * @return string
	 */
	private static function generation() {
		$generation = wp_cache_get( self::GENERATION_KEY, self::group() );
		if ( is_string( $generation ) && '' !== $generation ) {
			return $generation;
		}
		$generation = self::new_generation();
		if ( ! wp_cache_add( self::GENERATION_KEY, $generation, self::group() ) ) {
			$stored = wp_cache_get( self::GENERATION_KEY, self::group() );
			if ( is_string( $stored ) && '' !== $stored ) {
				$generation = $stored;
			}
		}
		return $generation;
	}

	/**
	 * The cache group, registered as network-wide before first use, so the generation and the
	 * cached grants are shared by every site also on code paths that run before Plugin::load()
	 * (activation, deactivation, uninstall).
	 *
	 * @return string
	 */
	private static function group() {
		static $registered = false;
		if ( ! $registered ) {
			wp_cache_add_global_groups( array( self::CACHE_GROUP ) );
			$registered = true;
		}
		return self::CACHE_GROUP;
	}

	/**
	 * A new, unique generation value.
	 *
	 * @return string
	 */
	private static function new_generation() {
		return str_replace( '-', '', wp_generate_uuid4() );
	}

	/**
	 * Retires every cached grant by moving the group to a new generation.
	 *
	 * @return void
	 */
	public static function invalidate_cache() {
		wp_cache_set( self::GENERATION_KEY, self::new_generation(), self::group() );
	}

	/**
	 * Finds a grant by token hash. Always reads from the database.
	 *
	 * @param string $hash Token hash.
	 * @return Grant|null
	 */
	public function find_by_token_hash( $hash ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s LIMIT 1', self::table(), $hash ), ARRAY_A );
		if ( ! $row || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}
		return Grant::from_row( $row );
	}

	/**
	 * Inserts a grant.
	 *
	 * @param array $data Column => value.
	 * @return int Insert ID, 0 on failure.
	 */
	public function insert( array $data ) {
		global $wpdb;
		$data = $this->prepare_data( $data );
		$ok   = $wpdb->insert( self::table(), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Updates a grant.
	 *
	 * @param int   $id   Grant ID.
	 * @param array $data Column => value.
	 * @return bool
	 */
	public function update( $id, array $data ) {
		global $wpdb;
		$data               = $this->prepare_data( $data );
		$data['updated_at'] = time();
		$ok                 = $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
		$this->flush( $id );
		return false !== $ok;
	}

	/**
	 * Deletes a grant.
	 *
	 * @param int $id Grant ID.
	 * @return bool
	 */
	public function delete( $id ) {
		global $wpdb;
		$ok = $wpdb->delete( self::table(), array( 'id' => (int) $id ) );
		$this->flush( $id );
		return (bool) $ok;
	}

	/**
	 * Atomically records a link login.
	 *
	 * A single conditional UPDATE re-checks every rule (token, status, schedule,
	 * expiry, usage limit) inside the database, so concurrent requests can never
	 * exceed the usage limit or use a token that was revoked/regenerated a
	 * moment earlier. It also starts the countdown for after-first-use links.
	 *
	 * @param int    $id   Grant ID.
	 * @param string $hash Token hash that must still be current.
	 * @param string $ip   Client IP.
	 * @param int    $now  Timestamp.
	 * @return bool True when this request won the right to sign in.
	 */
	public function consume( $id, $hash, $ip, $now ) {
		global $wpdb;
		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET
					use_count = use_count + 1,
					last_used_at = %d,
					last_ip = %s,
					first_used_at = IF(first_used_at = 0, %d, first_used_at),
					expires_at = IF(expiry_mode = %s AND expires_at = 0, %d + expiry_duration, expires_at)
				WHERE id = %d
					AND token_hash = %s
					AND status = %s
					AND starts_at <= %d
					AND (expires_at = 0 OR expires_at > %d)
					AND (max_uses = 0 OR use_count < max_uses)',
				self::table(),
				$now,
				$ip,
				$now,
				Grant::MODE_FIRST_USE,
				$now,
				(int) $id,
				$hash,
				Grant::STATUS_ACTIVE,
				$now,
				$now
			)
		);
		$this->flush( $id );
		return 1 === (int) $affected;
	}

	/**
	 * Queries grants for list screens.
	 *
	 * @param array $args {
	 *     Query arguments.
	 *
	 *     @type int|null $blog_id  Site ID; null = all sites (network screen).
	 *     @type string   $view     all|active|scheduled|expired|revoked|expiring.
	 *     @type string   $search   Search term.
	 *     @type string   $role     Role slug.
	 *     @type string   $orderby  created_at|expires_at|last_used_at|label.
	 *     @type string   $order    ASC|DESC.
	 *     @type int      $per_page Page size.
	 *     @type int      $page     Page number.
	 * }
	 * @return array{items:Grant[],total:int}
	 */
	public function query( array $args ) {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'blog_id'  => get_current_blog_id(),
				'view'     => 'all',
				'search'   => '',
				'role'     => '',
				'orderby'  => 'created_at',
				'order'    => 'DESC',
				'per_page' => 20,
				'page'     => 1,
			)
		);

		$f     = $this->filters( $args );
		$order = in_array( $args['orderby'], array( 'created_at', 'expires_at', 'last_used_at', 'label' ), true ) ? $args['orderby'] : 'created_at';
		$asc   = 'ASC' === strtoupper( (string) $args['order'] ) ? 1 : 0;
		$limit = max( 1, (int) $args['per_page'] );
		$off   = max( 0, ( (int) $args['page'] - 1 ) * $limit );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE (%d = 1 OR (blog_id = %d AND network = 0))
				AND ( %s = 'all'
					OR (%s = 'active' AND status = 'active' AND starts_at <= %d AND (expires_at = 0 OR expires_at > %d))
					OR (%s = 'scheduled' AND status = 'active' AND starts_at > %d AND (expires_at = 0 OR expires_at > %d))
					OR (%s = 'expiring' AND status = 'active' AND expires_at > %d AND expires_at <= %d)
					OR (%s = 'expired' AND (status = 'expired' OR (status = 'active' AND expires_at > 0 AND expires_at <= %d)))
					OR (%s = 'revoked' AND status = 'revoked') )
				AND (%s = '' OR role = %s)
				AND (%s = '' OR label LIKE %s OR contact_email LIKE %s OR notes LIKE %s OR user_id IN (SELECT ID FROM %i WHERE user_login LIKE %s))
				ORDER BY CASE WHEN %d = 1 THEN %i END ASC, CASE WHEN %d = 0 THEN %i END DESC, id DESC
				LIMIT %d OFFSET %d",
				self::table(),
				$f['all'],
				$f['blog'],
				$f['view'],
				$f['view'],
				$f['now'],
				$f['now'],
				$f['view'],
				$f['now'],
				$f['now'],
				$f['view'],
				$f['now'],
				$f['day'],
				$f['view'],
				$f['now'],
				$f['view'],
				$f['role'],
				$f['role'],
				$f['search'],
				$f['like'],
				$f['like'],
				$f['like'],
				$wpdb->users,
				$f['like'],
				$asc,
				$order,
				$asc,
				$order,
				$limit,
				$off
			),
			ARRAY_A
		);

		return array(
			'items' => array_map( array( Grant::class, 'from_row' ), (array) $rows ),
			'total' => $this->count_matching( $f ),
		);
	}

	/**
	 * Counts per view.
	 *
	 * @param int|null $blog_id Site ID or null for all.
	 * @return array<string,int>
	 */
	public function counts( $blog_id ) {
		$out = array();
		foreach ( array( 'all', 'active', 'scheduled', 'expired', 'revoked', 'expiring' ) as $view ) {
			$out[ $view ] = $this->count( $blog_id, $view );
		}
		return $out;
	}

	/**
	 * Counts grants in a view.
	 *
	 * @param int|null $blog_id Site ID or null for all.
	 * @param string   $view    View.
	 * @return int
	 */
	public function count( $blog_id, $view ) {
		return $this->count_matching(
			$this->filters(
				array(
					'blog_id' => $blog_id,
					'view'    => $view,
				)
			)
		);
	}

	/**
	 * Counts grants matching filters().
	 *
	 * The "%s = 'x' OR …" guards are constant-folded by MySQL, so indexes still apply.
	 *
	 * @param array $f Normalized filters from filters().
	 * @return int
	 */
	private function count_matching( array $f ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE (%d = 1 OR (blog_id = %d AND network = 0))
				AND ( %s = 'all'
					OR (%s = 'active' AND status = 'active' AND starts_at <= %d AND (expires_at = 0 OR expires_at > %d))
					OR (%s = 'scheduled' AND status = 'active' AND starts_at > %d AND (expires_at = 0 OR expires_at > %d))
					OR (%s = 'expiring' AND status = 'active' AND expires_at > %d AND expires_at <= %d)
					OR (%s = 'expired' AND (status = 'expired' OR (status = 'active' AND expires_at > 0 AND expires_at <= %d)))
					OR (%s = 'revoked' AND status = 'revoked') )
				AND (%s = '' OR role = %s)
				AND (%s = '' OR label LIKE %s OR contact_email LIKE %s OR notes LIKE %s OR user_id IN (SELECT ID FROM %i WHERE user_login LIKE %s))",
				self::table(),
				$f['all'],
				$f['blog'],
				$f['view'],
				$f['view'],
				$f['now'],
				$f['now'],
				$f['view'],
				$f['now'],
				$f['now'],
				$f['view'],
				$f['now'],
				$f['day'],
				$f['view'],
				$f['now'],
				$f['view'],
				$f['role'],
				$f['role'],
				$f['search'],
				$f['like'],
				$f['like'],
				$f['like'],
				$wpdb->users,
				$f['like']
			)
		);
	}

	/**
	 * IDs of active grants whose expiry time has passed.
	 *
	 * @param int|null $blog_id Site ID or null for all.
	 * @param int      $now     Timestamp.
	 * @return int[]
	 */
	public function due_for_expiry( $blog_id, $now ) {
		global $wpdb;
		$all = null === $blog_id ? 1 : 0;
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE status = 'active' AND expires_at > 0 AND expires_at <= %d AND (%d = 1 OR blog_id = %d) LIMIT 500",
					self::table(),
					$now,
					$all,
					(int) $blog_id
				)
			)
		);
	}

	/**
	 * IDs of ended grants older than the cutoff (for opt-in cleanup).
	 *
	 * @param int|null $blog_id Site ID or null for all.
	 * @param int      $cutoff  Timestamp.
	 * @return int[]
	 */
	public function ended_before( $blog_id, $cutoff ) {
		global $wpdb;
		$all = null === $blog_id ? 1 : 0;
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE status IN ('expired', 'revoked') AND ended_at > 0 AND ended_at <= %d AND (%d = 1 OR blog_id = %d) LIMIT 200",
					self::table(),
					$cutoff,
					$all,
					(int) $blog_id
				)
			)
		);
	}

	/**
	 * All grant IDs, optionally limited to a site and/or a stored status.
	 *
	 * @param int|null    $blog_id Site ID or null for all.
	 * @param string|null $status  Stored status.
	 * @return int[]
	 */
	public function ids( $blog_id = null, $status = null ) {
		global $wpdb;
		$all    = null === $blog_id ? 1 : 0;
		$status = null === $status ? '' : (string) $status;
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE (%d = 1 OR blog_id = %d) AND (%s = '' OR status = %s)",
					self::table(),
					$all,
					(int) $blog_id,
					$status,
					$status
				)
			)
		);
	}

	/**
	 * Removes all stored encrypted tokens (when link redisplay is turned off).
	 *
	 * @return void
	 */
	public function purge_encrypted_tokens() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE token_enc <> ''", self::table() ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET token_enc = '' WHERE token_enc <> ''", self::table() ) );
		foreach ( (array) $ids as $id ) {
			$this->flush( (int) $id );
		}
	}

	/**
	 * Clears the cache for a grant.
	 *
	 * @param int $id Grant ID.
	 * @return void
	 */
	public function flush( $id ) {
		wp_cache_delete( self::cache_key( (int) $id ), self::group() );
	}

	/**
	 * Normalized list filters.
	 *
	 * @param array $args Query args (blog_id, view, role, search).
	 * @return array{all:int,blog:int,view:string,now:int,day:int,role:string,search:string,like:string}
	 */
	private function filters( array $args ) {
		global $wpdb;
		$now    = time();
		$all    = ! isset( $args['blog_id'] ) || null === $args['blog_id'] ? 1 : 0;
		$search = isset( $args['search'] ) ? (string) $args['search'] : '';
		return array(
			'all'    => $all,
			'blog'   => $all ? 0 : (int) $args['blog_id'],
			'view'   => isset( $args['view'] ) && in_array( $args['view'], array( 'active', 'scheduled', 'expiring', 'expired', 'revoked' ), true ) ? $args['view'] : 'all',
			'now'    => $now,
			'day'    => $now + DAY_IN_SECONDS,
			'role'   => isset( $args['role'] ) ? (string) $args['role'] : '',
			'search' => $search,
			'like'   => '%' . $wpdb->esc_like( $search ) . '%',
		);
	}

	/**
	 * Normalizes column data before writing.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private function prepare_data( array $data ) {
		if ( isset( $data['allowed_ips'] ) && is_array( $data['allowed_ips'] ) ) {
			$data['allowed_ips'] = wp_json_encode( array_values( $data['allowed_ips'] ) );
		}
		foreach ( array( 'network', 'require_confirm' ) as $bool ) {
			if ( isset( $data[ $bool ] ) ) {
				$data[ $bool ] = $data[ $bool ] ? 1 : 0;
			}
		}
		return $data;
	}
}
