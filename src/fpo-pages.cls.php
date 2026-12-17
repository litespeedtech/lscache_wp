<?php
/**
 * FPO builds per page: their fingerprints, expiry, stats and rebuilds.
 *
 * @since   8.0
 * @package LiteSpeed
 */

namespace LiteSpeed;

defined( 'WPINC' ) || exit();

/**
 * FPO pages: a page is a `litespeed_url` row; its varies are build rows (one each) and queue rows.
 *
 * @since 7.9.5
 */
class FPO_Pages extends Root {

	const LOG_TAG = '🚀';

	/** `url_file.type` ids (= Data::$_url_file_types). */
	const TYPE_CCSS = 3;
	const TYPE_UCSS = 4;
	const TYPE_HTML = 7;
	const TYPE_SRC  = 8;

	/** Days a replaced or expired FPO build is kept; the other generated files keep `litespeed_url_file_expired_days`. */
	const GRACE_DAYS = 10;

	/** Suffix of a build's asset manifest, beside its `<md5>.html`. */
	const ASSETS_EXT = '.assets.json';

	/** How long a page-change check stays listed after its last step, in seconds. */
	const CHECK_KEEP = 86400;

	/** Most page-change checks listed; the oldest go first. */
	const CHECK_MAX = 100;

	/** Times one vary's page change goes to QUIC.cloud within CHECK_KEEP (filter `litespeed_fpo_change_limit`; 0: no limit). Past it the vary is paused: a page that renders differently on every visit would be rebuilt without end. */
	const CHANGE_LIMIT = 3;

	/** Most varies whose page changes are counted. Those that changed once go first: a page that keeps changing is counted again and stays. */
	const CHANGE_MAX = 1000;

	/** Seconds a build replaced by a PHP patch is kept: long enough for a request that is reading it. */
	const PATCH_GRACE = 3600;

	/** Pages whose builds past their grace period one sweep_expired() call deletes. */
	const SWEEP_PAGES = 50;

	/** How a build was made (kept in its manifest): generated, rebuilt in full, or synced by the plugin or QUIC.cloud. */
	const ACTIONS = [ 'generated', 'rebuilt', 'synced_plugin', 'synced_qc' ];

	/** Why a build was made: its queue row's `why`, or the patch. */
	const CAUSES = [ 'visit', 'missing', 'bulk', 'design', 'sync', 'sync_failed', 'patch', 'nonce' ];

	/**
	 * One spelling per URL: bytes outside a URL's character set percent-encoded, every escape upper-cased.
	 *
	 * @since 7.9.5
	 * @param string $url URL.
	 * @return string
	 */
	public static function canonical_url( $url ) {
		return preg_replace_callback( '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?#%\[\]]|%[0-9A-Fa-f]{2}/', function ( $m ) {
			return '%' === $m[0][0] ? strtoupper( $m[0] ) : rawurlencode( $m[0] );
		}, (string) $url );
	}

	/**
	 * Whether a query has an arg other than those in Drop Query String (`*` matching any characters, as there).
	 *
	 * @since 7.9.5
	 * @param array $keys    Query arg names.
	 * @param array $drop_qs Drop Query String patterns.
	 * @return bool
	 */
	public static function has_other_query( $keys, $drop_qs ) {
		foreach ( (array) $keys as $key ) {
			foreach ( (array) $drop_qs as $pattern ) {
				if ( preg_match( '/^' . str_replace( '\*', '.*', preg_quote( (string) $pattern, '/' ) ) . '\z/', (string) $key ) ) {
					continue 2;
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * A vary's queue key: stored vary, then page identity.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Vary, raw or stored.
	 * @return string
	 */
	public static function queue_key( $url_tag, $vary ) {
		return self::vary_key( $vary ) . ' ' . $url_tag;
	}

	/**
	 * Whether a UCSS/CCSS key is shared by many pages: a page type (`post`, `page`, `front`…) or `404`, not a URL. Every URL home_url() gives has `://`.
	 *
	 * @since 7.9.5
	 * @param string $tag UCSS/CCSS url tag.
	 * @return bool
	 */
	public static function is_shared_tag( $tag ) {
		return false === strpos( (string) $tag, '://' );
	}

	/**
	 * A vary in the form build rows store it (md5 when longer than 32 chars).
	 *
	 * @since 7.9.5
	 * @param string $vary Raw vary.
	 * @return string
	 */
	public static function vary_key( $vary ) {
		$vary = (string) $vary;
		return strlen( $vary ) > 32 ? md5( $vary ) : $vary;
	}

	/**
	 * Which visitor groups a vary stands for, read from its `ismobile`/`webp`/`avif` tokens.
	 *
	 * @since 7.9.5
	 * @param string    $vary   Raw vary (queue row) or stored vary (build row).
	 * @param bool|null $mobile Build row `mobile` column, used only for a hashed vary.
	 * @param bool|null $webp   Build row `webp` column, used only for a hashed vary.
	 * @return array{mobile:bool,nextgen:bool}
	 */
	public static function vary_groups( $vary, $mobile = null, $webp = null ) {
		$tokens = explode( '+', (string) $vary );
		// A long vary is stored as its md5, which has no tokens.
		$hashed = preg_match( '/^[a-f0-9]{32}$/', (string) $vary );
		return [
			'mobile'  => $hashed ? (bool) $mobile : in_array( 'ismobile', $tokens, true ),
			'nextgen' => $hashed ? (bool) $webp : (bool) array_intersect( [ 'webp', 'avif' ], $tokens ),
		];
	}

	/**
	 * Whether FPO serves this vary under the Next-Gen Image Format setting (next-gen when on, plain when off).
	 *
	 * @since 7.9.5
	 * @param string    $vary Raw vary (queue row) or stored vary (build row).
	 * @param bool|null $webp Build row `webp` column, used only for a hashed vary.
	 * @return bool
	 */
	public static function is_served_vary( $vary, $webp = null ) {
		return ( 0 !== (int) FPO::cls()->conf( Base::O_IMG_OPTM_WEBP ) ) === self::vary_groups( $vary, null, $webp )['nextgen'];
	}

	/**
	 * The same vary on the other device; `+ismobile` goes before `+webp`, as the server rules order them.
	 *
	 * @since 7.9.5
	 * @param string $vary Raw vary.
	 * @return string
	 */
	public static function device_sibling( $vary ) {
		$vary = (string) $vary;
		if ( false !== strpos( $vary, '+ismobile' ) ) {
			return str_replace( '+ismobile', '', $vary );
		}
		$pos = strpos( $vary, '+webp' );
		$pos = false === $pos ? strpos( $vary, '+avif' ) : $pos;
		return substr_replace( $vary, '+ismobile', false === $pos ? strlen( $vary ) : $pos, 0 );
	}

	/**
	 * Add a vary's queue row, and its other device's when that one's builds expired with the page's design.
	 *
	 * @since 7.9.5
	 * @param array $queue Queue, changed in place.
	 * @param array $row   Queue row: `url`, `is_mobile`, `is_nextgen`, `vary`, `url_tag`, `why` (a CAUSES value), `why_detail`.
	 * @param int   $max   Queue size limit.
	 * @return string|false Queue key of the vary asked for; false when the queue is full.
	 */
	public function add_varies( &$queue, $row, $max ) {
		$queue_k = self::queue_key( $row['url_tag'], $row['vary'] );
		if ( ! isset( $queue[ $queue_k ] ) ) {
			if ( count( $queue ) >= $max ) {
				self::debug( 'Queue is full - ' . $max );
				return false;
			}
			$queue[ $queue_k ] = $row;
		}

		if ( $this->conf( Base::O_CACHE_MOBILE ) ) {
			$sibling = array_merge( $row, [ 'vary' => self::device_sibling( $row['vary'] ), 'is_mobile' => ! $row['is_mobile'], 'reuse' => 0, 'sync' => 0 ] );
			// The normal services' varies move to the other device too (their default vary is an md5, with no `+` token).
			if ( isset( $row['normal']['varies'] ) ) {
				$sibling['normal']['varies'] = array_map( [ __CLASS__, 'device_sibling' ], (array) $row['normal']['varies'] );
			}
			// Its builds expired with this page's design: a full build, not a sync of its own.
			if ( 'sync' === ( $row['why'] ?? '' ) ) {
				$sibling['why'] = 'design';
			}
			$sibling_k = self::queue_key( $row['url_tag'], $sibling['vary'] );
			if ( ! isset( $queue[ $sibling_k ] ) && count( $queue ) < $max && 'design' === $this->unbuilt_cause( $row['url_tag'], $sibling['vary'] ) ) {
				$queue[ $sibling_k ] = $sibling;
				self::debug2( 'Queued the other device too [vary] ' . $sibling['vary'] );
			}
		}

		return $queue_k;
	}

	/**
	 * Why a vary with no live build is queued: never built, builds expired (design changed), or files lost.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Vary, raw or stored.
	 * @return string `visit`, `design` or `missing` (CAUSES).
	 */
	public function unbuilt_cause( $url_tag, $vary ) {
		global $wpdb;

		$url_id = $this->url_id( $url_tag );
		$tb     = Data::cls()->tb( 'url_file' );
		$min    = $url_id ? $wpdb->get_var( $wpdb->prepare( "SELECT MIN(expired) FROM `$tb` WHERE url_id = %d AND vary = %s AND type = %d", $url_id, self::vary_key( $vary ), self::TYPE_HTML ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null === $min ? 'visit' : ( (int) $min > 0 ? 'design' : 'missing' );
	}

	/**
	 * The `litespeed_url` row id of a page, or 0.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @return int
	 */
	public function url_id( $url_tag ) {
		global $wpdb;

		$tb = Data::cls()->tb( 'url' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `$tb` WHERE url = %s", Data::url_key( $url_tag ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The page URL of a stored `url` column value: a long URL is stored as a hash key, so its fingerprint file holds the real one.
	 *
	 * @since 7.9.5
	 * @param string $url    The stored `url` column value.
	 * @param int    $url_id The `litespeed_url` row id.
	 * @param string $vary   Stored vary.
	 * @return string The page URL; '' when a hashed one cannot be found.
	 */
	private function _row_url( $url, $url_id, $vary ) {
		if ( 0 !== strpos( $url, Data::URL_KEY_HASH_PREFIX ) ) {
			return $url;
		}

		global $wpdb;

		$tb_file  = Data::cls()->tb( 'url_file' );
		$q        = "SELECT filename FROM `$tb_file` WHERE url_id = %d AND vary = %s AND type = %d ORDER BY id DESC LIMIT 1";
		$filename = $wpdb->get_var( $wpdb->prepare( $q, (int) $url_id, $vary, self::TYPE_SRC ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$fp       = $filename ? self::_read_json( $this->_fpo_dir() . $filename . '.json' ) : null;
		return is_string( $fp['url_tag'] ?? null ) ? $fp['url_tag'] : '';
	}

	/**
	 * Stop serving a page's builds after a design change; clean_expired() deletes them later.
	 *
	 * @since 7.9.5
	 * @param int $url_id Page row id.
	 * @return int Rows expired: 0 when another request already did it.
	 */
	public function expire( $url_id ) {
		$n = $this->_expire_rows( [ self::TYPE_HTML, self::TYPE_SRC ], 'url_id = %d', [ (int) $url_id ] );
		if ( $n ) {
			self::debug( 'Expired FPO builds [url_id] ' . (int) $url_id . ' [rows] ' . $n );
		}
		return $n;
	}

	/**
	 * Stop serving one vary's build, like expire(), because its render changed and a sync is queued.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return int Rows expired: 0 when another request already did it.
	 */
	public function expire_vary( $url_tag, $vary ) {
		$url_id = $this->url_id( $url_tag );
		$n      = $url_id ? $this->_expire_rows( [ self::TYPE_HTML, self::TYPE_SRC ], 'url_id = %d AND vary = %s', [ $url_id, self::vary_key( $vary ) ] ) : 0;
		if ( $n ) {
			self::debug( 'Expired an FPO vary for a sync [url_id] ' . $url_id . ' [rows] ' . $n );
		}
		return $n;
	}

	/**
	 * Start the grace period of live rows of some file types, as Data::save_url() does for a replaced file.
	 *
	 * @since 7.9.5
	 * @param array  $types File type ids.
	 * @param string $where SQL condition on the url_file table; default: every row.
	 * @param array  $args  Values for its wpdb::prepare() placeholders; none: `$where` is used as it is.
	 * @return int Rows expired.
	 */
	private function _expire_rows( $types, $where = '1=1', $args = [] ) {
		global $wpdb;

		$tb    = Data::cls()->tb( 'url_file' );
		$ids   = implode( ',', $types );
		$days  = array_diff( $types, [ self::TYPE_HTML, self::TYPE_SRC ] ) ? apply_filters( 'litespeed_url_file_expired_days', 20 ) : self::GRACE_DAYS;
		$until = (int) ( time() + 86400 * $days );
		$where = $args ? $wpdb->prepare( $where, $args ) : $where; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return (int) $wpdb->query( "UPDATE `$tb` SET expired = $until WHERE expired = 0 AND type IN ($ids) AND $where" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete a page's builds whose grace period is over.
	 *
	 * @since 7.9.5
	 * @param int $url_id Page row id.
	 * @return void
	 */
	public function clean_expired( $url_id ) {
		global $wpdb;

		// Data::save_url() gives a build it replaces the grace period of the other generated files: cut it to FPO's.
		$tb    = Data::cls()->tb( 'url_file' );
		$until = time() + 86400 * self::GRACE_DAYS;
		$wpdb->query( $wpdb->prepare( "UPDATE `$tb` SET expired = %d WHERE url_id = %d AND type IN (%d, %d) AND expired > %d", $until, (int) $url_id, self::TYPE_HTML, self::TYPE_SRC, $until ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$n = $this->_delete_builds( 'url_id = %d AND expired BETWEEN 1 AND %d', [ (int) $url_id, time() ] );
		if ( $n ) {
			self::debug2( 'Deleted expired FPO builds [url_id] ' . (int) $url_id . ' [rows] ' . $n );
		}
	}

	/**
	 * Delete the builds past their grace period of up to SWEEP_PAGES pages, as clean_expired() does for a URL saved again.
	 *
	 * @since 7.9.5
	 * @return void
	 */
	public function sweep_expired() {
		global $wpdb;

		$tb  = Data::cls()->tb( 'url_file' );
		$now = time();
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT url_id FROM `$tb` WHERE type IN (%d, %d) AND expired BETWEEN 1 AND %d LIMIT %d", self::TYPE_HTML, self::TYPE_SRC, $now, self::SWEEP_PAGES ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $ids ) {
			return;
		}
		$n = $this->_delete_builds( 'url_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ') AND expired BETWEEN 1 AND %d', [ $now ] );
		self::debug( 'Swept expired FPO builds [pages] ' . count( $ids ) . ' [rows] ' . $n );
	}

	/**
	 * Delete FPO build rows, and each file no remaining row needs (files are named by md5, so rows may share one).
	 *
	 * @since 7.9.5
	 * @param string $where SQL condition on the url_file table.
	 * @param array  $args  Values for its wpdb::prepare() placeholders.
	 * @return int Rows deleted.
	 */
	private function _delete_builds( $where, $args ) {
		global $wpdb;

		$tb_file     = Data::cls()->tb( 'url_file' );
		$tb_url      = Data::cls()->tb( 'url' );
		$ext_by_type = [ self::TYPE_HTML => 'html', self::TYPE_SRC => 'json' ];
		$where       = 'type IN (' . implode( ',', array_keys( $ext_by_type ) ) . ') AND ' . $wpdb->prepare( $where, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$rows = $wpdb->get_results( "SELECT id, filename, type, url_id, vary FROM `$tb_file` WHERE $where", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above.
		if ( ! $rows ) {
			return 0;
		}
		$gone = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );
		$ids  = implode( ',', array_unique( array_map( 'intval', array_column( $rows, 'url_id' ) ) ) );

		// Whether a JS bundle or used CSS is still needed takes every build's manifest, read only outside a visitor's request (a PHP patch gets here): on a large site that is thousands of files.
		// In a visitor's request a build goes only when the same page's remaining builds name its files (a patch keeps them); any other stays, row and files, for a cron or admin run.
		$all = wp_doing_cron() || is_admin() || defined( 'WP_CLI' );
		foreach ( $all ? [] : $rows as $k => $f ) {
			$manifest = self::TYPE_HTML === (int) $f['type'] ? $this->load_assets( $f['filename'] ) : null;
			// A failed read keeps the build too: what its files are shared with is unknown.
			if ( $manifest && ( $this->_unused_assets( array_filter( [ $manifest['js'], $manifest['css'] ] ), "url_id IN ($ids) AND id NOT IN ($gone)" ) || '' !== $wpdb->last_error ) ) {
				unset( $rows[ $k ] );
			}
		}
		if ( ! $rows ) {
			return 0;
		}
		$gone = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );
		if ( false === $wpdb->query( "DELETE FROM `$tb_file` WHERE id IN ($gone)" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- row ids as integers.
			return 0;
		}

		// Each build's HTML or fingerprint file, and an HTML's asset manifest with the JS bundle and used CSS it names.
		$dir    = $this->_fpo_dir();
		$q      = "SELECT COUNT(*) FROM `$tb_file` WHERE filename = %s AND type = %d";
		$assets = [];
		foreach ( $rows as $f ) {
			if ( $wpdb->get_var( $wpdb->prepare( $q, $f['filename'], (int) $f['type'] ) ) || '' !== $wpdb->last_error ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
				continue;
			}
			$ext = $ext_by_type[ $f['type'] ];
			self::_rm( $dir . $f['filename'] . '.' . $ext );
			if ( 'html' === $ext ) {
				$manifest = $this->load_assets( $f['filename'] );
				$assets   = array_merge( $assets, $manifest ? [ $manifest['js'], $manifest['css'] ] : [] );
				self::_rm( $dir . $f['filename'] . self::ASSETS_EXT );
			}
		}

		// Those JS bundles and used CSS go when no remaining build's manifest names them.
		// The same pages' builds first: a rebuild or a patch mostly keeps its files, so one manifest settles it.
		$assets = $this->_unused_assets( array_unique( array_filter( $assets ) ), "url_id IN ($ids)" );
		$assets = $all ? $this->_unused_assets( $assets, "url_id NOT IN ($ids)" ) : [];
		foreach ( $assets as $file ) {
			if ( self::_rm( $dir . $file ) ) {
				self::debug2( 'Deleted unused FPO asset ' . $file );
			}
		}

		// A vary whose last fingerprint row went also loses its builder stylesheet copies.
		$q = "SELECT url FROM `$tb_url` u WHERE id = %d AND NOT EXISTS ( SELECT 1 FROM `$tb_file` WHERE url_id = u.id AND vary = %s AND type = %d )";
		foreach ( $rows as $f ) {
			$url_tag = 'json' === $ext_by_type[ $f['type'] ] ? $wpdb->get_var( $wpdb->prepare( $q, (int) $f['url_id'], $f['vary'], self::TYPE_SRC ) ) : ''; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
			// The fingerprint file of a hashed URL is already gone, so its real URL is unknown here.
			$url_tag = $url_tag ? $this->_row_url( $url_tag, $f['url_id'], $f['vary'] ) : '';
			if ( $url_tag ) {
				$this->drop_sheet_copies( $url_tag, $f['vary'] );
			}
		}

		return count( $rows );
	}

	/**
	 * The JS bundles and used CSS files that no build among some pages' builds names in its manifest.
	 *
	 * @since 7.9.5
	 * @param array  $assets File names.
	 * @param string $where  SQL condition on the url_file table choosing the builds; no outside input.
	 * @return array The file names none of them names; none when the read failed.
	 */
	private function _unused_assets( $assets, $where ) {
		global $wpdb;

		$tb    = Data::cls()->tb( 'url_file' );
		$files = $assets ? (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT filename FROM `$tb` WHERE type = %d AND $where", self::TYPE_HTML ) ) : []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== $wpdb->last_error ) {
			return [];
		}
		foreach ( $files as $filename ) {
			if ( ! $assets ) {
				break;
			}
			$manifest = $this->load_assets( $filename );
			$assets   = $manifest ? array_diff( $assets, [ $manifest['js'], $manifest['css'] ] ) : $assets;
		}
		return $assets;
	}

	/**
	 * Give the build a PHP patch replaced a short grace period (PATCH_GRACE): each patch leaves a copy. Its fingerprint is deleted by save_fingerprint().
	 *
	 * @since 7.9.5
	 * @param string $url_tag  Page identity.
	 * @param string $vary     Raw vary.
	 * @param string $filename The replaced build's file name.
	 * @return void
	 */
	public function shorten_grace( $url_tag, $vary, $filename ) {
		global $wpdb;

		$url_id = $this->url_id( $url_tag );
		if ( ! $url_id || '' === $filename ) {
			return;
		}
		$tb    = Data::cls()->tb( 'url_file' );
		$until = time() + self::PATCH_GRACE;
		$wpdb->query( $wpdb->prepare( "UPDATE `$tb` SET expired = %d WHERE url_id = %d AND vary = %s AND type = %d AND filename = %s AND expired > %d", $until, $url_id, self::vary_key( $vary ), self::TYPE_HTML, $filename, $until ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The post or page a URL shows, for its VPI post meta; 0 for any other page.
	 *
	 * @since 7.9.5
	 * @param string $url Page URL.
	 * @return int
	 */
	public static function post_id( $url ) {
		$post_id = url_to_postid( $url );
		if ( ! $post_id && 'page' === get_option( 'show_on_front' ) && untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			$post_id = get_option( 'page_on_front' );
		}
		return (int) $post_id;
	}

	/**
	 * Drop a page's UCSS and CCSS after a design change, so no rebuild reuses them.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @return void
	 */
	public function clear_kept( $url_tag ) {
		// A shared tag's UCSS/CCSS are every page of its type's, not this page's to drop.
		$url_id = self::is_shared_tag( $url_tag ) ? 0 : $this->url_id( $url_tag );
		if ( $url_id ) {
			$this->_expire_rows( [ self::TYPE_UCSS, self::TYPE_CCSS ], 'url_id = %d', [ $url_id ] );
		}
		// VPI stays (it is the post's own setting), but varies already queued must not reuse it.
		$this->_stop_reuse( $url_tag );
		self::debug( 'Cleared the page UCSS/CCSS: design changed [url] ' . $url_tag );
	}

	/**
	 * Give a page's FPO rows (builds, fingerprints, UCSS, CCSS) and stylesheet copies its new URL, after its slug changed.
	 * The builds keep serving there, with the URL written anew in them (_rewrite_url()). Requests queued for the old URL, which now redirects, are dropped.
	 * When the new URL has rows of its own (a 404 seen there), they expire and the old URL's rows join them.
	 *
	 * @since 7.9.6
	 * @param string $old_tag Old page identity.
	 * @param string $new_tag New page identity.
	 * @return void
	 */
	public function move_url( $old_tag, $new_tag ) {
		global $wpdb;

		$old_id = $this->url_id( $old_tag );
		if ( ! $old_id ) {
			return;
		}
		$queue = FPO::cls()->load_queue( 'fpo' );
		$left  = array_filter( $queue, function ( $row ) use ( $old_tag ) {
			return ( $row['url_tag'] ?? null ) !== $old_tag;
		} );
		if ( count( $left ) !== count( $queue ) ) {
			$this->save_queue( 'fpo', $left );
		}
		$tb     = Data::cls()->tb( 'url_file' );
		$varies = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT vary FROM `$tb` WHERE url_id = %d AND type = %d", $old_id, self::TYPE_SRC ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$new_id = $this->url_id( $new_tag );
		if ( $new_id ) {
			// What the new URL held (a 404, a page once there) is no page's now: it expires, and the old URL's files join its row.
			$this->_expire_rows( [ self::TYPE_HTML, self::TYPE_SRC, self::TYPE_UCSS, self::TYPE_CCSS ], 'url_id = %d', [ $new_id ] );
			$wpdb->update( $tb, [ 'url_id' => $new_id ], [ 'url_id' => $old_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		} else {
			$wpdb->update( Data::cls()->tb( 'url' ), [ 'url' => Data::url_key( $new_tag ) ], [ 'id' => $old_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		foreach ( $varies as $vary ) {
			$copies = $this->_side_file( 'sheets', $old_tag, $vary );
			if ( file_exists( $copies ) ) {
				rename( $copies, $this->_side_file( 'sheets', $new_tag, $vary ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			}
			$this->drop_sync( $old_tag, $vary );
			self::_rm( $this->_side_file( 'queued', $old_tag, $vary ) );
			$this->_rewrite_url( $old_tag, $new_tag, $vary );
		}
		self::debug( 'Moved FPO builds to the new URL [from] ' . $old_tag . ' [to] ' . $new_tag );
	}

	/**
	 * One vary's build and fingerprint with the old URL written as the new one (plain, URL-encoded, JSON-escaped), so the first render at the new URL matches them.
	 * Left as they are when the fingerprint does not match line by line: that render then goes to QUIC.cloud.
	 *
	 * @since 7.9.6
	 * @param string $old_tag Old page identity.
	 * @param string $new_tag New page identity, which the vary's rows now have.
	 * @param string $vary    Stored vary.
	 * @return void
	 */
	private function _rewrite_url( $old_tag, $new_tag, $vary ) {
		$fp     = $this->load_fingerprint( $new_tag, $vary );
		$file   = Data::cls()->load_url_file( $new_tag, $vary, 'fpo' );
		$html   = $file ? File::read( $this->_fpo_dir() . $file . '.html' ) : '';
		$assets = $file ? $this->load_assets( $file ) : null;
		$swap   = [ $old_tag => $new_tag, rawurlencode( $old_tag ) => rawurlencode( $new_tag ), str_replace( '/', '\/', $old_tag ) => str_replace( '/', '\/', $new_tag ) ];
		$base   = $fp ? strtr( self::unpack_base( $fp['base'] ), $swap ) : '';
		$now    = '' === $base || ! $html || ! $assets ? null : FPO_Sync::fingerprint( $base );
		if ( ! $now || count( $now['lines'] ) !== count( $fp['lines'] ) ) {
			return;
		}
		// A stylesheet line keeps its stored hash: a file changed since must still show on the next render.
		foreach ( $now['skel'] as $i => $line ) {
			if ( $now['lines'][ $i ] !== $fp['lines'][ $i ] && preg_match( FPO_Sync::RE_SHEET_LINE, $line ) ) {
				$now['skel'][ $i ]  = $fp['lines'][ $i ];
				$now['lines'][ $i ] = $fp['lines'][ $i ];
			}
		}

		$html = strtr( $html, $swap );
		$md5  = md5( $html );
		if ( ! File::save_atomic( $this->_fpo_dir() . $md5 . '.html', $html ) || ! $this->save_assets( $md5, $assets ) ) {
			return;
		}
		$groups = self::vary_groups( $vary );
		Data::cls()->save_url( $new_tag, $vary, 'fpo', $md5, rtrim( $this->_fpo_dir(), '/' ), $groups['mobile'], $groups['nextgen'] );
		// The rest of the stored fingerprint (its nonces, and anything else it keeps) stays.
		$fp = array_merge( $fp, [ 'design' => md5( implode( "\n", $now['skel'] ) ), 'lines' => $now['lines'], 'items' => $now['items'], 'base' => self::pack_base( $base ) ] );
		$this->save_fingerprint( $new_tag, $vary, $fp, $fp['patches'] );
	}

	/**
	 * Stop queued varies from sending their kept UCSS, CCSS and VPI (`reuse`).
	 *
	 * @since 7.9.5
	 * @param string|null $url_tag Page identity; null for every page.
	 * @return void
	 */
	private function _stop_reuse( $url_tag = null ) {
		$queue = FPO::cls()->load_queue( 'fpo' );
		if ( ! $queue ) {
			return;
		}
		$changed = false;
		foreach ( $queue as $k => $row ) {
			if ( ! empty( $row['reuse'] ) && ( null === $url_tag || ( $row['url_tag'] ?? null ) === $url_tag ) ) {
				$queue[ $k ]['reuse'] = 0;
				$changed              = true;
			}
		}
		if ( $changed ) {
			$this->save_queue( 'fpo', $queue );
		}
	}

	/**
	 * Treat every page as redesigned, because every build links files that just changed (next-gen switch, images destroyed).
	 *
	 * @since 7.9.5
	 * @param string $why What changed, for the log and the purge.
	 * @return void
	 */
	public function all_designs_changed( $why ) {
		$tb  = Data::cls()->tb( 'url_file' );
		$fpo = self::TYPE_HTML . ',' . self::TYPE_SRC;

		// UCSS/CCSS of pages FPO built. Derived table: MySQL can't select from the table it updates.
		$n_css = $this->_expire_rows( [ self::TYPE_UCSS, self::TYPE_CCSS ], "url_id IN ( SELECT url_id FROM ( SELECT DISTINCT url_id FROM `$tb` WHERE type IN ($fpo) ) AS p )" );
		$n     = $this->_expire_rows( [ self::TYPE_HTML ] );
		$this->_expire_rows( [ self::TYPE_SRC ] );
		$this->_stop_reuse();
		self::debug( 'All pages redesigned: ' . $why . ' [builds] ' . $n . ' [css rows] ' . $n_css );

		// Cached pages still carry the old FPO HTML; with FPO off they carry none.
		if ( $n && $this->conf( Base::O_FPO ) ) {
			Purge::purge_all_lscache( 'FPO: ' . $why );
			if ( is_admin() ) {
				/* translators: %d: number of page versions */
				Admin_Display::info( sprintf( _n( 'This change affects every FPO page: %d page version will be rebuilt on its next visit, each with a new QUIC.cloud request.', 'This change affects every FPO page: %d page versions will be rebuilt on their next visit, each with a new QUIC.cloud request.', $n, 'litespeed-cache' ), $n ) );
			}
		}
	}

	/**
	 * Delete everything FPO made: builds (HTML, JS bundle, used CSS copy, asset manifest), fingerprints and the queue.
	 *
	 * @since 7.9.5
	 * @return void
	 */
	public function purge_builds() {
		// Every site's builds only for a network admin; anyone else purges this site's.
		$network = is_multisite() && is_network_admin() && current_user_can( 'manage_network_options' );
		$dir     = LITESPEED_STATIC_DIR . '/fpo/' . ( is_multisite() && ! $network ? get_current_blog_id() : '' );

		$n = 0;
		if ( is_dir( $dir ) ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( preg_match( '/\.(html|js|css|json)$/', $file->getFilename() ) ) {
					wp_delete_file( $file->getPathname() );
					++$n;
				}
			}
		}

		// From network admin every site's files are gone, so clean every site's rows.
		foreach ( $network ? get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) : [ 0 ] as $blog_id ) {
			if ( $blog_id ) {
				switch_to_blog( $blog_id );
			}
			Data::cls()->url_file_clean( 'fpo' );
			Data::cls()->url_file_clean( 'fpo_src' );
			// Fingerprints and snapshots are gone, so no check can go on.
			self::delete_option( 'checks' );
			self::delete_option( 'changes' );
			$this->clear_q( 'fpo', true );
			if ( $blog_id ) {
				restore_current_blog();
			}
		}
		self::debug( 'Purged all FPO builds and fingerprints [files] ' . $n );
	}

	/**
	 * Save a build's asset manifest beside its HTML: the files the HTML depends on, and how the build was made.
	 *
	 * @since 7.9.5
	 * @param string $html_md5 Build HTML filename, without extension.
	 * @param array  $assets   `js` and `css` file names (or ''), `imgs` local paths; when known `action`, `cause` (ACTIONS, CAUSES), `detail`, `stored` (kept from the build a patch or sync came from), `nonce_miss` and `nonce_map` (nonce value => action, for the nonces in the HTML).
	 * @return bool
	 */
	public function save_assets( $html_md5, $assets ) {
		$base = self::_uploads_base();
		$imgs = [];
		foreach ( (array) $assets['imgs'] as $img ) {
			// Relative to this site's uploads, so the public .json holds no server path.
			$img    = wp_normalize_path( (string) $img );
			$imgs[] = '/' !== $base && 0 === strpos( $img, $base ) ? substr( $img, strlen( $base ) ) : $img;
		}
		$manifest = [
			'js'   => (string) $assets['js'],
			'css'  => (string) $assets['css'],
			'imgs' => array_values( array_unique( $imgs ) ),
			'at'   => time(),
			// When QUIC.cloud's build was stored; a patch or sync keeps the value it loaded. 0: unknown.
			'stored' => (int) ( $assets['stored'] ?? ( isset( $assets['at'] ) ? 0 : time() ) ),
		] + array_filter(
			[
				'action'     => in_array( $assets['action'] ?? '', self::ACTIONS, true ) ? $assets['action'] : '',
				'cause'      => in_array( $assets['cause'] ?? '', self::CAUSES, true ) ? $assets['cause'] : '',
				'detail'     => is_string( $assets['detail'] ?? 0 ) ? mb_substr( $assets['detail'], 0, 200, 'UTF-8' ) : '',
				'nonce_miss' => ! empty( $assets['nonce_miss'] ) ? 1 : 0,
				// Which action each nonce in the HTML belongs to (nonces_in()): FPO::_fresh_nonces() refreshes them at any age.
				'nonce_map'  => (array) ( $assets['nonce_map'] ?? [] ),
			]
		);

		$file  = $this->_fpo_dir() . $html_md5 . self::ASSETS_EXT;
		$saved = self::_write_json( $file, $manifest );
		if ( ! $saved ) {
			self::debug( '❌ Failed to save asset manifest [file] ' . $file );
		}
		return $saved;
	}

	/**
	 * A build's asset manifest.
	 *
	 * @since 7.9.5
	 * @param string $html_md5 Build HTML filename, without extension.
	 * @return array|null `js`, `css`, `imgs`, `nonce_map` (empty when none) and, when known, `action`, `cause`, `detail`, `at`, `stored` and `nonce_miss`; null when it is missing or broken.
	 */
	public function load_assets( $html_md5 ) {
		$manifest = self::_read_json( $this->_fpo_dir() . $html_md5 . self::ASSETS_EXT );
		// The public .json may have been edited: only our own file names, no path leaving its folder.
		if ( ! isset( $manifest['js'], $manifest['css'], $manifest['imgs'] ) || ! is_array( $manifest['imgs'] ) || ! is_string( $manifest['js'] ) || ! is_string( $manifest['css'] )
			|| ! preg_match( '/^([a-f0-9]{32}\.js)?$/', $manifest['js'] ) || ! preg_match( '/^([a-f0-9]{32}\.css)?$/', $manifest['css'] ) ) {
			return null;
		}

		// Relative to this site's uploads, unless saved absolute (outside uploads).
		$base = self::_uploads_base();
		foreach ( $manifest['imgs'] as $k => $img ) {
			if ( ! is_string( $img ) || preg_match( '#(^|[\\\\/])\.\.([\\\\/]|$)#', $img ) ) {
				unset( $manifest['imgs'][ $k ] );
			} elseif ( ! path_is_absolute( $img ) ) {
				$manifest['imgs'][ $k ] = $base . $img;
			}
		}
		$manifest['nonce_map'] = self::_nonce_map( $manifest['nonce_map'] ?? [] );
		return $manifest;
	}

	/**
	 * Add nonce values a serve matched to their actions to a build's manifest; nothing is written when all were known.
	 *
	 * @since 7.9.5
	 * @param string $html_md5 Build HTML filename, without extension.
	 * @param array  $pairs    Nonce value => action.
	 * @return bool False when the manifest is missing or could not be saved.
	 */
	public function remember_nonces( $html_md5, $pairs ) {
		$file     = $this->_fpo_dir() . $html_md5 . self::ASSETS_EXT;
		$manifest = self::_read_json( $file );
		if ( ! $manifest ) {
			self::debug( '❌ No asset manifest to keep nonces in [file] ' . $file );
			return false;
		}
		$old = self::_nonce_map( $manifest['nonce_map'] ?? [] );
		$map = self::_nonce_map( array_replace( $old, $pairs ) );
		if ( $map === $old ) {
			return true;
		}
		$manifest['nonce_map'] = $map;
		if ( ! self::_write_json( $file, $manifest ) ) {
			self::debug( '❌ Failed to save nonce map [file] ' . $file );
			return false;
		}
		self::debug2( 'Nonce map: ' . count( $map ) . ' value(s) [build] ' . $html_md5 );
		return true;
	}

	/**
	 * The entries of a nonce map whose value is in an HTML.
	 *
	 * @since 7.9.5
	 * @param array  $map  Nonce value => action, cleaned (load_assets(), sync_nonces()).
	 * @param string $html HTML.
	 * @return array
	 */
	public static function nonces_in( $map, $html ) {
		$out = [];
		foreach ( $map as $nonce => $action ) {
			if ( false !== strpos( $html, (string) $nonce ) ) {
				$out[ $nonce ] = $action;
			}
		}
		return $out;
	}

	/**
	 * A nonce map read back from a file, cleaned: nonce-shaped values to non-empty actions.
	 *
	 * @since 7.9.5
	 * @param mixed $map Nonce value => action.
	 * @return array
	 */
	private static function _nonce_map( $map ) {
		$out = [];
		foreach ( is_array( $map ) ? $map : [] as $nonce => $action ) {
			// A value of ten digits comes back from JSON as an integer key.
			if ( is_scalar( $action ) && '' !== (string) $action && preg_match( '/^[0-9a-f]{10}$/', (string) $nonce ) ) {
				$out[ (string) $nonce ] = (string) $action;
			}
		}
		return $out;
	}

	/**
	 * This site's uploads folder, resolved, with a trailing slash.
	 *
	 * @since 7.9.5
	 * @return string
	 */
	private static function _uploads_base() {
		$uploads = wp_upload_dir( null, false );
		$dir     = ! empty( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		$real    = '' !== $dir ? realpath( $dir ) : false;
		return trailingslashit( wp_normalize_path( $real ? $real : $dir ) );
	}

	/**
	 * Served varies whose builds all expired (design changed), one still in its grace period: the newest build row of each.
	 *
	 * @since 7.9.5
	 * @return array Rows with `url_id`, `vary`, `file_id`.
	 */
	private function _refresh_rows() {
		global $wpdb;

		$tb   = Data::cls()->tb( 'url_file' );
		$q    = "SELECT url_id, vary, MAX(id) AS file_id, MAX(webp) AS webp FROM `$tb` WHERE type = %d GROUP BY url_id, vary HAVING MIN(expired) > 0 AND MAX(expired) > %d";
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $q, self::TYPE_HTML, time() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		return array_filter( $rows, function ( $row ) {
			return self::is_served_vary( $row['vary'], $row['webp'] );
		} );
	}

	/**
	 * Counts for the Summary tab.
	 *
	 * @since 7.9.5
	 * @return array `pages` with an FPO build in use, `varies` in use, `refresh` varies waiting for a rebuild.
	 */
	public function stats() {
		global $wpdb;

		$tb   = Data::cls()->tb( 'url_file' );
		$q    = "SELECT COUNT(DISTINCT url_id) AS pages, COUNT(*) AS varies FROM `$tb` WHERE type = %d AND expired = 0";
		$live = $wpdb->get_row( $wpdb->prepare( $q, self::TYPE_HTML ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		return [ 'pages' => (int) ( $live['pages'] ?? 0 ), 'varies' => (int) ( $live['varies'] ?? 0 ), 'refresh' => count( $this->_refresh_rows() ) ];
	}

	/**
	 * Pages with an FPO build in use, each with its varies: the home page first, then the page whose build or fingerprint row is newest (a new build, or the first visit after it).
	 *
	 * @since 7.9.5
	 * @param int $limit Pages to return.
	 * @return array Page URL => list of vary groups (`mobile`, `nextgen`) ordered by vary, each with its `key` (check_key()), `action`, `cause`, `detail` and `at`.
	 */
	public function optimized( $limit ) {
		global $wpdb;

		// The home page's url tag as FPO::get_url_tag() gives it: per page type, `front` (a static front page) or `home` (latest posts), as Utility::page_type(); else the URL as Utility::request_url() spells it (no trailing slash without pretty permalinks).
		if ( apply_filters( 'litespeed_fpo_per_pagetype', false ) ) {
			$home_tag = 'page' === get_option( 'show_on_front' ) && get_option( 'page_on_front' ) ? 'front' : 'home';
		} else {
			$home_tag = self::canonical_url( get_option( 'permalink_structure' ) ? home_url( '/' ) : home_url() );
		}
		$home    = $this->url_id( $home_tag );
		$tb_url  = Data::cls()->tb( 'url' );
		$tb_file = Data::cls()->tb( 'url_file' );
		// Derived table: MySQL can't use LIMIT in an IN subquery.
		// Newest first by the page's newest build or fingerprint row: a build whose HTML another vary already uses can keep its row (Data::save_url()), but its fingerprint holds the URL and vary, so it is always a new row.
		$q    = "SELECT u.url, f.url_id, f.vary, f.mobile, f.webp, f.filename FROM `$tb_file` f JOIN `$tb_url` u ON u.id = f.url_id
			JOIN ( SELECT url_id, url_id = %d AS home, MAX(id) AS last FROM `$tb_file` WHERE type IN (%d, %d) AND expired = 0 GROUP BY url_id HAVING MAX(type = %d) = 1 ORDER BY home DESC, last DESC LIMIT %d ) AS p ON p.url_id = f.url_id
			WHERE f.type = %d AND f.expired = 0
			ORDER BY p.home DESC, p.last DESC, f.vary";
		$rows = $wpdb->get_results( $wpdb->prepare( $q, $home, self::TYPE_HTML, self::TYPE_SRC, self::TYPE_HTML, (int) $limit, self::TYPE_HTML ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared

		$pages = [];
		foreach ( (array) $rows as $r ) {
			$url = $this->_row_url( $r['url'], $r['url_id'], $r['vary'] );
			if ( '' === $url ) {
				continue;
			}
			$manifest = $this->load_assets( $r['filename'] );

			$pages[ $url ][] = self::vary_groups( $r['vary'], $r['mobile'], $r['webp'] ) + [
				'key'    => self::check_key( $url, $r['vary'] ),
				'action' => in_array( $manifest['action'] ?? '', self::ACTIONS, true ) ? $manifest['action'] : 'generated',
				'cause'  => empty( $manifest['cause'] ) ? '' : $manifest['cause'],
				'detail' => empty( $manifest['detail'] ) ? '' : $manifest['detail'],
				'at'     => (int) ( $manifest['at'] ?? 0 ),
			];
		}
		return $pages;
	}

	/**
	 * Queue every vary whose design changed for a rebuild now, instead of on its next visit.
	 *
	 * @since 7.9.5
	 * @return int Queue keys added, until the queue is full or cannot be saved.
	 */
	public function rebuild_all() {
		$n = 0;
		foreach ( array_column( $this->_refresh_rows(), 'file_id' ) as $file_id ) {
			$added = $this->queue_vary( $file_id );
			if ( false === $added ) {
				break;
			}
			$n += $added;
		}
		self::debug( 'Rebuild now: queued ' . $n );
		return $n;
	}

	/**
	 * Queue a vary again from its build row. No user agent is sent: a build row keeps none.
	 *
	 * @since 7.9.5
	 * @param int $file_id An `fpo` build row id.
	 * @return int|false Queue keys added (0: its URL cannot be restored, or it is already queued); false when the queue is full or could not be saved.
	 */
	public function queue_vary( $file_id ) {
		global $wpdb;

		$tb_url  = Data::cls()->tb( 'url' );
		$tb_file = Data::cls()->tb( 'url_file' );
		$q       = "SELECT f.url_id, f.vary, f.mobile, f.webp, u.url FROM `$tb_file` f JOIN `$tb_url` u ON u.id = f.url_id WHERE f.id = %d AND f.type = %d";
		$row     = $wpdb->get_row( $wpdb->prepare( $q, (int) $file_id, self::TYPE_HTML ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		$url     = $row ? $this->_row_url( $row['url'], $row['url_id'], $row['vary'] ) : '';
		if ( '' === $url ) {
			return 0;
		}

		// The stored vary is already in its 32-char-at-most form, so this is the key serve() would build.
		$item  = [
			'url'        => apply_filters( 'litespeed_fpo_url', $url ),
			'is_mobile'  => (bool) $row['mobile'],
			'is_nextgen' => $row['webp'] ? $this->cls( 'Media' )->webp_support( true ) : '',
			'vary'       => $row['vary'],
			'url_tag'    => $url,
			'why'        => 'bulk',
		];
		$queue = FPO::cls()->load_queue( 'fpo' );
		$max   = FPO::cls()->max_queue_size();
		// Checked here: add_varies() reports a full queue only for a key not yet in it.
		if ( count( $queue ) >= $max ) {
			self::debug( 'Queue is full - ' . $max );
			return false;
		}
		$before = count( $queue );
		$this->add_varies( $queue, $item, $max );
		$added = count( $queue ) - $before;
		if ( ! $added ) {
			return 0;
		}
		if ( ! $this->save_queue( 'fpo', $queue ) ) {
			Admin_Display::error( __( 'The FPO queue could not be saved.', 'litespeed-cache' ) );
			return false;
		}
		self::debug2( 'Re-queued from build row [file_id] ' . (int) $file_id );

		return $added;
	}

	/**
	 * The fingerprint stored beside a vary's live build.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Vary, raw or stored.
	 * @return array|null `design`, `lines`, `items`, `nonces`, `patches`, `base`; null when there is none.
	 */
	public function load_fingerprint( $url_tag, $vary ) {
		$filename = Data::cls()->load_url_file( $url_tag, $vary, 'fpo_src' );
		$fp       = $filename ? self::_read_json( $this->_fpo_dir() . $filename . '.json' ) : null;
		if ( ! isset( $fp['v'], $fp['design'], $fp['lines'], $fp['items'] ) || FPO_Sync::VERSION !== (int) $fp['v'] || ! is_array( $fp['lines'] ) || ! is_array( $fp['items'] ) ) {
			return null;
		}
		return $fp + [ 'patches' => 0, 'base' => '', 'nonces' => [] ];
	}

	/**
	 * Store the fingerprint of the render a vary's live build matches.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param array  $fp      FPO_Sync::fingerprint().
	 * @param int    $patches Times the build had its text updated.
	 * @return bool
	 */
	public function save_fingerprint( $url_tag, $vary, $fp, $patches ) {
		// The page's URL and vary are part of the content, so two varies never share a file.
		$con = wp_json_encode(
			[
				'v'       => FPO_Sync::VERSION,
				'url_tag' => $url_tag,
				'vary'    => $vary,
				'design'  => $fp['design'],
				'lines'   => $fp['lines'],
				'items'   => $fp['items'],
				'nonces'  => array_values( (array) ( $fp['nonces'] ?? [] ) ),
				'patches' => (int) $patches,
				// The render itself (pack_base()), needed to sync on QUIC.cloud; without it the fingerprint only compares.
				'base'    => empty( $fp['base'] ) ? '' : (string) $fp['base'],
			]
		);

		$filecon_md5 = md5( (string) $con );
		$static_file = $this->_fpo_dir() . $filecon_md5 . '.json';
		if ( ! is_string( $con ) || ! File::save_atomic( $static_file, $con ) ) {
			self::debug( '❌ Failed to save fingerprint [file] ' . $static_file );
			return false;
		}

		$groups = self::vary_groups( $vary );
		Data::cls()->save_url( $url_tag, $vary, 'fpo_src', $filecon_md5, dirname( $static_file ), $groups['mobile'], $groups['nextgen'] );

		// Nothing reads a replaced fingerprint: delete it now, not after the grace period.
		$url_id = $this->url_id( $url_tag );
		if ( $url_id ) {
			$this->_delete_builds( 'url_id = %d AND vary = %s AND type = %d AND expired > 0', [ $url_id, self::vary_key( $vary ), self::TYPE_SRC ] );
		}
		return true;
	}

	/**
	 * Drop a vary's fingerprint and the stylesheet copies of its build; a new build matches a new render.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return void
	 */
	public function drop_fingerprint( $url_tag, $vary ) {
		$url_id = $this->url_id( $url_tag );
		if ( $url_id ) {
			$this->_delete_builds( 'url_id = %d AND vary = %s AND type = %d', [ $url_id, self::vary_key( $vary ), self::TYPE_SRC ] );
		}
		$this->drop_sheet_copies( $url_tag, $vary );
	}

	/**
	 * Keep the builder stylesheets a vary's live build was cut from (FPO_Sync::same_sheets()), each with its md5.
	 *
	 * Stored beside the fingerprint, not in it: a patch rewrites the fingerprint, but the build's CSS stays the same.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param array  $sheets  URL path => pack_base() of the CSS. Empty drops the copies.
	 * @return void
	 */
	public function save_sheet_copies( $url_tag, $vary, $sheets ) {
		$md5  = array_map( 'md5', array_filter( array_map( [ __CLASS__, 'unpack_sheet' ], $sheets ), 'is_string' ) );
		$kept = [ 'url_tag' => $url_tag, 'vary' => $vary, 'sheets' => array_intersect_key( $sheets, $md5 ), 'md5' => $md5 ];
		// Without copies every builder stylesheet change counts.
		if ( ! $md5 || ! self::_write_json( $this->_side_file( 'sheets', $url_tag, $vary ), $kept ) ) {
			$this->drop_sheet_copies( $url_tag, $vary );
		}
	}

	/**
	 * The builder stylesheets a vary's live build was cut from, and the verdicts on them remembered for that build.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $build   The build's HTML md5: verdicts of another build are left out.
	 * @return array `md5`: URL path => md5 of the copy; `packed`: URL path => pack_base() of the copy; `known`: FPO_Sync::same_sheets() verdicts.
	 */
	public function load_sheet_copies( $url_tag, $vary, $build ) {
		$kept = self::_read_json( $this->_side_file( 'sheets', $url_tag, $vary ) );
		$out  = [ 'md5' => [], 'packed' => [], 'known' => [] ];
		if ( ! isset( $kept['sheets'], $kept['md5'] ) || ! is_array( $kept['sheets'] ) || ! is_array( $kept['md5'] ) ) {
			return $out;
		}

		foreach ( $kept['md5'] as $path => $md5 ) {
			if ( is_string( $md5 ) && preg_match( '/^[a-f0-9]{32}$/', $md5 ) && is_string( $kept['sheets'][ $path ] ?? 0 ) ) {
				$out['md5'][ $path ]    = $md5;
				$out['packed'][ $path ] = $kept['sheets'][ $path ];
			}
		}
		if ( isset( $kept['verdicts']['build'], $kept['verdicts']['known'] ) && $build === $kept['verdicts']['build'] && is_array( $kept['verdicts']['known'] ) ) {
			$out['known'] = array_filter( $kept['verdicts']['known'], 'is_bool' );
		}
		return $out;
	}

	/**
	 * One kept builder stylesheet copy, read back.
	 *
	 * @since 7.9.5
	 * @param string $packed pack_base() of the copy.
	 * @return string|null Null when it cannot be read, or is over the copy limit.
	 */
	public static function unpack_sheet( $packed ) {
		$css = self::unpack_base( $packed, FPO_Sync::SHEET_COPY_MAX );
		return '' === $css ? null : $css;
	}

	/**
	 * Remember the newest 16 stylesheet verdicts of one build, so a repeat render does not parse them again.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $build   The build's HTML md5.
	 * @param array  $known   Verdicts, `path|copy md5|file md5` => bool.
	 * @return void
	 */
	public function save_sheet_verdicts( $url_tag, $vary, $build, $known ) {
		$file = $this->_side_file( 'sheets', $url_tag, $vary );
		$kept = self::_read_json( $file );
		if ( ! empty( $kept['sheets'] ) ) {
			$kept['verdicts'] = [ 'build' => (string) $build, 'known' => array_slice( $known, -16, null, true ) ];
			self::_write_json( $file, $kept );
		}
	}

	/**
	 * Forget the builder stylesheets a vary's build was cut from.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return void
	 */
	public function drop_sheet_copies( $url_tag, $vary ) {
		self::_rm( $this->_side_file( 'sheets', $url_tag, $vary ) );
	}

	/**
	 * A render as a fingerprint keeps it: compressed, base64.
	 *
	 * @since 7.9.5
	 * @param string $html Render.
	 * @return string Empty when it cannot be packed.
	 */
	public static function pack_base( $html ) {
		$packed = function_exists( 'gzdeflate' ) ? gzdeflate( (string) $html, 6 ) : false;
		return false === $packed ? '' : base64_encode( $packed ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * A render pack_base() kept.
	 *
	 * @since 7.9.5
	 * @param string $packed pack_base() output.
	 * @param int    $max    Most bytes it may inflate to; 0: no limit.
	 * @return string Empty when there is none, it cannot be read, or it is over `$max`.
	 */
	public static function unpack_base( $packed, $max = 0 ) {
		$raw  = '' === (string) $packed ? false : base64_decode( (string) $packed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$html = false === $raw || ! function_exists( 'gzinflate' ) ? false : @gzinflate( $raw, $max ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- warns when over $max.
		return false === $html ? '' : $html;
	}

	/**
	 * A render as a side file keeps it: packed, with its fingerprint (tagged with its format) and builder stylesheets.
	 *
	 * Taken in the rendering request, because a stylesheet's file may change before the result comes back.
	 *
	 * @since 7.9.5
	 * @param string $key    Key the packed render goes under.
	 * @param string $render The render.
	 * @return array `$key`, `fp` (null when the render cannot be read) and `css` (URL path => pack_base() of the CSS).
	 */
	private static function _pack_render( $key, $render ) {
		$has = '' !== (string) $render;
		$fp  = $has ? FPO_Sync::fingerprint( $render ) : null;
		return [
			$key  => self::pack_base( $render ),
			'fp'  => $fp ? array_merge( $fp, [ 'v' => FPO_Sync::VERSION ] ) : null,
			'css' => array_filter( array_map( [ __CLASS__, 'pack_base' ], $has ? FPO_Sync::sheet_copies( $render ) : [] ) ),
		];
	}

	/**
	 * A render _pack_render() kept. Its fingerprint and stylesheets count only in the current format.
	 *
	 * @since 7.9.5
	 * @param array|null $kept The stored record.
	 * @param string     $key  Key the packed render is under.
	 * @return array `render` (empty when there is none), `fp` (null when not kept) and `css` (URL path => pack_base() of the CSS).
	 */
	private static function _unpack_render( $kept, $key ) {
		$fp = $kept['fp'] ?? null;
		$ok = is_array( $fp ) && isset( $fp['v'], $fp['design'], $fp['lines'], $fp['items'] ) && FPO_Sync::VERSION === (int) $fp['v'];
		return [
			'render' => isset( $kept[ $key ] ) ? self::unpack_base( $kept[ $key ] ) : '',
			'fp'     => $ok ? array_diff_key( $fp, [ 'v' => 0 ] ) : null,
			'css'    => $ok && isset( $kept['css'] ) && is_array( $kept['css'] ) ? array_filter( $kept['css'], 'is_string' ) : [],
		];
	}

	/**
	 * Keep what a sync of one vary needs until its result is stored.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $base    pack_base() of the build's render.
	 * @param string $now     The render that showed the change.
	 * @param string $file    The build's filename (its HTML without `.html`); expire_vary() stops serving it, clean_expired() keeps it.
	 * @param array  $same    FPO_Sync::same_sheets() of the render: a synced result reads those sheets as its copies.
	 * @param array  $nonces  The render's nonce values => actions: the sync writes them into the build (sync_nonces()).
	 * @return bool
	 */
	public function save_sync( $url_tag, $vary, $base, $now, $file, $same, $nonces = [] ) {
		$snap = [ 'url_tag' => $url_tag, 'vary' => $vary, 'base' => (string) $base ] + self::_pack_render( 'now', $now ) + [ 'same' => $same, 'file' => (string) $file, 'nonces' => $nonces ];
		return self::_write_json( $this->_side_file( 'sync', $url_tag, $vary ), $snap );
	}

	/**
	 * The nonce map of the render a queued sync of one vary carries: a synced result adds it to its source build's.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return array Nonce value => action; empty when there is no snapshot.
	 */
	public function sync_nonces( $url_tag, $vary ) {
		return self::_nonce_map( $this->_sync( $url_tag, $vary )['nonces'] ?? [] );
	}

	/**
	 * What a queued sync of one vary sends: `base`, `now` and the build's `html`.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return array|null Null when any part is gone: the vary is then built as usual.
	 */
	public function load_sync( $url_tag, $vary ) {
		$snap = $this->_sync( $url_tag, $vary );
		if ( '' === $snap['file'] ) {
			return null;
		}
		$sync = [
			'base' => self::unpack_base( $snap['base'] ?? '' ),
			'now'  => self::unpack_base( $snap['now'] ?? '' ),
			'html' => (string) File::read( $this->_fpo_dir() . $snap['file'] . '.html' ),
		];
		return in_array( '', $sync, true ) ? null : $sync;
	}

	/**
	 * The build a queued sync of one vary was taken from: a synced result takes over its asset manifest.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return string The build's filename; empty when there is no snapshot.
	 */
	public function sync_source( $url_tag, $vary ) {
		return $this->_sync( $url_tag, $vary )['file'];
	}

	/**
	 * Forget one vary's sync: a result was stored, or it is no longer wanted.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return void
	 */
	public function drop_sync( $url_tag, $vary ) {
		self::_rm( $this->_side_file( 'sync', $url_tag, $vary ) );
	}


	/**
	 * One vary's sync snapshot, its `file` '' unless it names a build.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return array Only `file` when there is none or it is broken.
	 */
	private function _sync( $url_tag, $vary ) {
		$snap = (array) self::_read_json( $this->_side_file( 'sync', $url_tag, $vary ) );
		$file = $snap['file'] ?? '';
		return [ 'file' => is_string( $file ) && preg_match( '/^[a-f0-9]{32}$/', $file ) ? $file : '' ] + $snap;
	}

	/**
	 * Keep the render a vary's build was requested with, until its result is stored. A later request replaces it, until the build is sent.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $render  The request's render.
	 * @return bool
	 */
	public function save_queued_render( $url_tag, $vary, $render ) {
		return self::_write_json( $this->_side_file( 'queued', $url_tag, $vary ), [ 'url_tag' => $url_tag, 'vary' => $vary ] + self::_pack_render( 'render', $render ) );
	}

	/**
	 * The render a new build is compared with: the sync's changed render when the result answers a sync, else the one the build was requested with (read once).
	 *
	 * @since 7.9.5
	 * @param string $url_tag  Page identity.
	 * @param string $vary     Raw vary.
	 * @param bool   $use_sync Whether the result answers a sync request: a sync queued while a build was in flight is not in that build.
	 * @return array [ `render` (empty when there is none), `fp` (null when not kept), `css` and `same` (save_sync(), sync only) ; whether it is the sync's ].
	 */
	public function kept_render( $url_tag, $vary, $use_sync ) {
		$file   = $this->_side_file( 'queued', $url_tag, $vary );
		$kept   = self::_read_json( $file );
		$queued = self::_unpack_render( $kept, 'render' );
		self::_rm( $file );

		$snap = $use_sync ? $this->_sync( $url_tag, $vary ) : null;
		$sync = self::_unpack_render( $snap, 'now' );
		if ( '' === $sync['render'] ) {
			return [ $queued, false ];
		}
		$same = $sync['fp'] && isset( $snap['same'] ) && is_array( $snap['same'] ) ? $snap['same'] : [];

		$sync['same'] = array_filter( $same, function ( $e ) {
			return is_string( $e['from'] ?? 0 ) && is_string( $e['to'] ?? 0 ) && preg_match( '/^[a-f0-9]{32}$/', $e['from'] ) && preg_match( '/^[a-f0-9]{32}$/', $e['to'] );
		} );
		return [ $sync, true ];
	}

	/**
	 * Where one vary's side file lives: a `.json` beside the builds (so Purge All takes it), and a dotfile that is never served, as it may hold a visitor's render.
	 *
	 * @since 7.9.5
	 * @param string $prefix  `queued` render, `sync` snapshot or builder `sheets` copies.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return string
	 */
	private function _side_file( $prefix, $url_tag, $vary ) {
		return $this->_fpo_dir() . '.' . $prefix . '-' . self::check_key( $url_tag, $vary ) . '.json';
	}

	/**
	 * This site's FPO folder, with a trailing slash.
	 *
	 * @since 7.9.5
	 * @return string
	 */
	private function _fpo_dir() {
		return LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( 'fpo' );
	}

	/**
	 * A JSON file beside the builds, decoded.
	 *
	 * @since 7.9.5
	 * @param string $file Path.
	 * @return array|null Null when it is missing or holds no array.
	 */
	private static function _read_json( $file ) {
		$data = json_decode( (string) File::read( $file ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Save data as a JSON file beside the builds.
	 *
	 * @since 7.9.5
	 * @param string $file Path.
	 * @param mixed  $data Data.
	 * @return bool
	 */
	private static function _write_json( $file, $data ) {
		$con = wp_json_encode( $data );
		return is_string( $con ) && File::save_atomic( $file, $con );
	}

	/**
	 * Delete a file, if it is there.
	 *
	 * @since 7.9.5
	 * @param string $file Path.
	 * @return bool Whether it was there.
	 */
	private static function _rm( $file ) {
		$exists = file_exists( $file );
		if ( $exists ) {
			wp_delete_file( $file );
		}
		return $exists;
	}

	/**
	 * Note that one vary's page change goes to QUIC.cloud, for paused().
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return void
	 */
	public function note_change( $url_tag, $vary ) {
		$limit = (int) apply_filters( 'litespeed_fpo_change_limit', self::CHANGE_LIMIT );
		if ( $limit <= 0 ) {
			return;
		}

		$changes = $this->_load_changes();
		$key     = self::check_key( $url_tag, $vary );
		$times   = $changes[ $key ] ?? [];
		unset( $changes[ $key ] );
		// Room for this vary: the vary that changed the fewest times goes, the oldest of those first.
		if ( count( $changes ) >= self::CHANGE_MAX ) {
			uasort( $changes, function ( $a, $b ) {
				return count( $b ) - count( $a ) ? count( $b ) - count( $a ) : max( $b ) - max( $a );
			} );
			$changes = array_slice( $changes, 0, self::CHANGE_MAX - 1, true );
		}
		$changes[ $key ] = array_slice( array_merge( $times, [ time() ] ), -$limit );
		// Read on a page change and on the FPO page only: not loaded with every request.
		add_option( self::name( 'changes' ), '', '', 'no' );
		self::update_option( 'changes', $changes );
	}

	/**
	 * When one vary may send a page change to QUIC.cloud again: it sent CHANGE_LIMIT of them within CHECK_KEEP.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return int A timestamp; 0 when the vary is not paused.
	 */
	public function paused( $url_tag, $vary ) {
		return $this->paused_all()[ self::check_key( $url_tag, $vary ) ] ?? 0;
	}

	/**
	 * Every paused vary, for the FPO page.
	 *
	 * @since 7.9.5
	 * @return array check_key() => when its pause ends.
	 */
	public function paused_all() {
		$limit = (int) apply_filters( 'litespeed_fpo_change_limit', self::CHANGE_LIMIT );
		$until = [];
		foreach ( $limit > 0 ? $this->_load_changes() : [] as $key => $times ) {
			if ( count( $times ) >= $limit ) {
				// The oldest of the last `$limit` leaves the window first.
				$until[ $key ] = $times[ count( $times ) - $limit ] + self::CHECK_KEEP;
			}
		}
		return $until;
	}

	/**
	 * The times each vary's page change went to QUIC.cloud within CHECK_KEEP, oldest first.
	 *
	 * @return array check_key() => timestamps.
	 */
	private function _load_changes() {
		$cutoff  = time() - self::CHECK_KEEP;
		$changes = [];
		foreach ( (array) self::get_option( 'changes', [] ) as $key => $times ) {
			$times = array_values( array_filter( (array) $times, function ( $time ) use ( $cutoff ) {
				return is_int( $time ) && $time > $cutoff;
			} ) );
			if ( $times ) {
				sort( $times );
				$changes[ $key ] = $times;
			}
		}
		return $changes;
	}

	/**
	 * Record where one vary's page-change check stands, for the FPO page.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $stage   `sync` (queued for QUIC.cloud) or `rebuild` (a full build queued).
	 * @param string $what    What changed, for the admin page (`design: ...`, `content: ...`).
	 * @return void
	 */
	public function note_check( $url_tag, $vary, $stage, $what = '' ) {
		$checks = $this->_load_checks();
		$key    = self::check_key( $url_tag, $vary );
		$now    = time();
		$groups = self::vary_groups( $vary );
		// A check already finished starts over: this is a new change.
		$open = isset( $checks[ $key ] ) && empty( $checks[ $key ]['done'] ) ? $checks[ $key ] : [];

		$checks[ $key ] = [
			'url'     => $url_tag,
			'mobile'  => (int) $groups['mobile'],
			'nextgen' => (int) $groups['nextgen'],
			'stage'   => $stage,
			'what'    => '' !== $what ? mb_substr( $what, 0, 200, 'UTF-8' ) : ( $open['what'] ?? '' ),
			'since'   => empty( $open['since'] ) ? $now : (int) $open['since'],
			'at'      => $now,
		];
		$this->_save_checks( $checks );
	}

	/**
	 * End one vary's page-change check, if it has one.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $outcome An ACTIONS value, listed for CHECK_KEEP; empty forgets the check.
	 * @return void
	 */
	public function end_check( $url_tag, $vary, $outcome = '' ) {
		$checks = $this->_load_checks();
		$key    = self::check_key( $url_tag, $vary );
		if ( ! isset( $checks[ $key ] ) || ! empty( $checks[ $key ]['done'] ) ) {
			return;
		}

		if ( '' === $outcome ) {
			unset( $checks[ $key ] );
		} else {
			$checks[ $key ] = array_merge( $checks[ $key ], [ 'stage' => $outcome, 'done' => 1, 'at' => time() ] );
		}
		$this->_save_checks( $checks );
	}

	/**
	 * Page-change checks, under way or finished, whose last step is within CHECK_KEEP, newest first.
	 *
	 * @since 7.9.5
	 * @return array check_key() => `url`, `mobile`, `nextgen`, `stage`, `what`, `since`, `at` and, once finished, `done`.
	 */
	public function checks() {
		$checks = $this->_load_checks();
		uasort( $checks, function ( $a, $b ) {
			return $b['at'] - $a['at'];
		} );
		return $checks;
	}

	/**
	 * What changed, as one vary's open check recorded it ('' when none).
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return string
	 */
	public function check_what( $url_tag, $vary ) {
		$check = $this->_load_checks()[ self::check_key( $url_tag, $vary ) ] ?? [];
		return empty( $check['done'] ) ? (string) ( $check['what'] ?? '' ) : '';
	}

	/**
	 * Which vary a check belongs to.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Vary, raw or stored.
	 * @return string
	 */
	public static function check_key( $url_tag, $vary ) {
		return md5( self::queue_key( $url_tag, $vary ) );
	}

	/**
	 * The stored checks, without those whose last step is more than CHECK_KEEP ago, finished or not.
	 *
	 * @return array
	 */
	private function _load_checks() {
		$cutoff = time() - self::CHECK_KEEP;
		return array_filter( (array) self::get_option( 'checks', [] ), function ( $check ) use ( $cutoff ) {
			return is_array( $check ) && isset( $check['url'], $check['stage'], $check['at'] ) && $check['at'] > $cutoff;
		} );
	}

	/**
	 * Store the checks, the newest CHECK_MAX of them.
	 *
	 * @param array $checks check_key() => check.
	 * @return void
	 */
	private function _save_checks( $checks ) {
		if ( count( $checks ) > self::CHECK_MAX ) {
			uasort( $checks, function ( $a, $b ) {
				return $b['at'] - $a['at'];
			} );
			$checks = array_slice( $checks, 0, self::CHECK_MAX, true );
		}
		// As self::update_option() stores it, with autoload off: read on a page change and on the FPO page only.
		$encoded = \json_encode( $checks ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		update_option( self::name( 'checks' ), false === $encoded ? $checks : $encoded, false );
	}
}
