<?php
/**
 * The FPO class for full page optimization.
 *
 * Sends entire page (HTML/JS/CSS/Images) to cloud for optimization.
 *
 * @since   8.0
 * @package LiteSpeed
 */

namespace LiteSpeed;

defined( 'WPINC' ) || exit();

/**
 * FPO - Full Page Optimization class.
 *
 * @since 7.9.5
 */
class FPO extends Cloud_Queue_Svc {

	const LOG_TAG = '🚀';

	const TYPE_REBUILD  = 'rebuild';
	const TYPE_RUN_CRON = 'run_cron';

	/** Img_Optm `_summary` key counting the images FPO builds saved; Destroy clears it, Soft Reset keeps it. */
	const SUMMARY_FPO_IMGS = 'fpo_imgs';

	/** Settings FPO turns on while it is on (Mobile Cache stays the owner's choice). */
	const REQUIRED = [ self::O_CACHE, self::O_CACHE_BROWSER, self::O_MEDIA_ADD_MISSING_SIZES ];

	/** The latest nonce ticks a build value missing from its nonce map is looked up in, besides the ticks the build was stored in (_fresh_nonces()). */
	const NONCE_TICKS = 100;

	/**
	 * The custom vary cookies Vary last finalized (`litespeed_vary_curr_cookies`).
	 *
	 * @var array
	 */
	private static $_vary_cookies = [];

	/**
	 * Published posts being saved: post id => URL before the save (url_before()).
	 *
	 * @var array
	 */
	private static $_old_urls = [];

	/**
	 * The nonce actions this render turned into ESI blocks.
	 *
	 * @var array
	 */
	private static $_esi_nonces = [];

	/**
	 * Every nonce action of this logged-out render: created or verified, and the ESI nonces (serve() runs `nonce_user_logged_out` for each).
	 *
	 * @var array
	 */
	private static $_nonces = [];

	/**
	 * Whether this render has an ESI block that is not a nonce.
	 *
	 * @var bool
	 */
	private static $_esi_other = false;

	/**
	 * Whether this render has an FPO slot as ESI (FPO_Blocks).
	 *
	 * @var bool
	 */
	private static $_esi_slots = false;

	/**
	 * Whether this request's page-change check found a design change.
	 *
	 * @var bool
	 */
	private $_design_changed = false;

	/**
	 * When this request's vary may send a page change to QUIC.cloud again (FPO_Pages::paused()); 0: it is not paused.
	 *
	 * @var int
	 */
	private $_paused = 0;

	/**
	 * This request's local stylesheets as a sync may show them (FPO_Sync::sheet_changes(), set by _same_sheets()).
	 *
	 * @var array
	 */
	private $_sheets = [];

	/**
	 * The build's builder stylesheet copies with this request's renamed element ids (_rename_ids()), as FPO_Pages::load_sheet_copies() gives them; null when none.
	 *
	 * @var array|null
	 */
	private $_renamed = null;

	/**
	 * The queue item this cron run sent last: queue key => item.
	 *
	 * @var array
	 */
	private $_last_sent = [];

	/**
	 * Runs the queue under the run lock (Cloud_Queue_Svc::_cron_handler()). A failed result drops its page; a request that did not leave stays queued.
	 *
	 * @since 7.9.5
	 * @param bool $manual Admin-started run: skips the 300s in-flight check at the start.
	 * @return void
	 */
	protected function _run_queue( $manual ) {
		$this->_last_sent = [];
		// Builds past their grace period go even when the queue is empty (the parent returns at once then).
		$this->cls( 'FPO_Pages' )->sweep_expired();
		parent::_run_queue( $manual );
		// A request QUIC.cloud did not take (its cool-down, an unfinished earlier request) is still queued: a later render replaces its kept render again.
		// Not one answered with try_later: QUIC.cloud builds the page as it was sent, so its kept render stays the baseline.
		$queue = $this->_last_sent ? $this->load_queue( 'fpo' ) : [];
		foreach ( array_keys( $this->_last_sent ) as $queue_k ) {
			if ( isset( $queue[ $queue_k ]['sent'] ) && empty( $queue[ $queue_k ]['try_later'] ) ) {
				unset( $queue[ $queue_k ]['sent'] );
				$this->save_queue( 'fpo', $queue );
			}
		}
	}

	/**
	 * Service name in admin notices.
	 *
	 * @since 7.9.5
	 * @return string
	 */
	protected function _svc_label() {
		return 'FPO';
	}

	/**
	 * Init.
	 *
	 * @since 7.9.5
	 */
	public function __construct() {
		$this->_summary = self::get_summary();
	}

	/**
	 * Hook FPO into the plugin; static callbacks, so the instance is built only when needed.
	 *
	 * @since 7.9.5
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'litespeed_purgeable_folder', [ __CLASS__, 'purgeable_folder' ], 10, 2 );
		add_action( 'litespeed_frontend_shortcut', [ __CLASS__, 'purge_menu' ] );
		add_action( 'litespeed_backend_shortcut', [ __CLASS__, 'purge_menu' ] );
		add_action( 'update_option_' . Conf::name( self::O_IMG_OPTM_WEBP ), [ __CLASS__, 'nextgen_changed' ], 10, 2 );
		add_action( 'update_option_' . Conf::name( self::O_FPO ), [ __CLASS__, 'toggled' ], 10, 2 );
		foreach ( [ self::O_CDN, self::O_CDN_MAPPING, self::O_CDN_ORI, self::O_CDN_ORI_DIR, self::O_CDN_EXC, self::O_CDN_ATTR ] as $id ) {
			add_action( 'update_option_' . Conf::name( $id ), [ __CLASS__, 'cdn_changed' ], 10, 2 );
		}
		add_action( 'update_option_permalink_structure', [ __CLASS__, 'permalinks_changed' ], 10, 2 );
		// Trashing renames the slug before `pre_post_update`.
		add_action( 'wp_trash_post', [ __CLASS__, 'url_before' ] );
		add_action( 'pre_post_update', [ __CLASS__, 'url_before' ] );
		add_action( 'wp_after_insert_post', [ __CLASS__, 'url_changed' ] );

		// What serve() needs of a request, only while FPO is on.
		if ( Conf::cls()->conf( self::O_FPO ) && ! ( defined( 'LITESPEED_DISABLE_ALL' ) && LITESPEED_DISABLE_ALL ) ) {
			add_filter( 'litespeed_vary_curr_cookies', [ __CLASS__, 'vary_cookies' ], PHP_INT_MAX );
			add_filter( 'litespeed_esi_params', [ __CLASS__, 'esi_block' ], PHP_INT_MAX, 2 );
			add_filter( 'nonce_user_logged_out', [ __CLASS__, 'nonce_action' ], PHP_INT_MAX, 2 );
			// Decided before the cache headers are sent.
			add_action( 'litespeed_control_finalize', [ static::cls(), 'keep_out_of_cache' ] );
			add_action( 'litespeed_fpo_pause_end', [ __CLASS__, 'pause_end' ] );
		}
	}

	/**
	 * `litespeed_esi_params`: note each ESI block of this render, for serve().
	 *
	 * @since 7.9.5
	 * @param array  $params   Block parameters.
	 * @param string $block_id Block ID.
	 * @return array The parameters, unchanged.
	 */
	public static function esi_block( $params, $block_id ) {
		if ( 'nonce' === $block_id && isset( $params['action'] ) && is_scalar( $params['action'] ) ) {
			self::$_esi_nonces[ (string) $params['action'] ] = $params['action'];
		} elseif ( FPO_Blocks::ESI_ID === $block_id ) {
			self::$_esi_slots = true;
		} else {
			self::$_esi_other = true;
		}
		return $params;
	}

	/**
	 * `nonce_user_logged_out`: note each nonce action this render creates, for serve().
	 *
	 * @since 7.9.5
	 * @param int|string $uid    The logged-out visitor's ID.
	 * @param mixed      $action Nonce action.
	 * @return int|string The ID, unchanged.
	 */
	public static function nonce_action( $uid, $action = -1 ) {
		if ( is_scalar( $action ) ) {
			self::$_nonces[ (string) $action ] = $action;
		}
		return $uid;
	}

	/**
	 * This render's nonce values with their actions; an ESI nonce marker is no value.
	 *
	 * @since 7.9.5
	 * @return array Nonce value => action.
	 */
	private static function _render_nonces() {
		$map = [];
		foreach ( self::$_nonces + self::$_esi_nonces as $key => $action ) {
			$nonce = (string) wp_create_nonce( $action );
			if ( preg_match( '/^[0-9a-f]{10}$/', $nonce ) ) {
				$map[ $nonce ] = (string) $key;
			}
		}
		return $map;
	}

	/**
	 * Refresh a build's nonces: it holds those of QUIC.cloud's fetch, or of a later PHP patch or sync, which expire.
	 * Each is swapped for this render's value for its action: the current nonce, or the marker that becomes an ESI nonce block.
	 * A value in the build's nonce map is swapped at any age; any other is looked up by nonce tick, and what is found is added to the map.
	 *
	 * @since 7.9.5
	 * @param string $html   Stored FPO HTML.
	 * @param string $buffer This render.
	 * @param int    $stored When the build was stored.
	 * @param array  $map    The build's nonce map (FPO_Pages::save_assets()).
	 * @return string|false False: an ESI nonce this render prints is not in the build, so it cannot be refreshed.
	 */
	private function _fresh_nonces( $html, $buffer, $stored, $map ) {
		// The build's nonce-shaped values, read once: only those are looked up.
		preg_match_all( '/(?<![0-9a-f])[0-9a-f]{10}(?![0-9a-f])/', $html, $m );
		$found = array_flip( $m[0] );

		$actions = self::$_nonces + self::$_esi_nonces;
		$swap    = [];
		$hit     = [];
		// Mapped values: only for an action this render has, as before (serve() checked its visitor has no nonces of their own).
		foreach ( array_intersect_key( (array) $map, $found ) as $old => $action ) {
			if ( isset( $actions[ $action ] ) ) {
				$swap[ $old ]   = wp_create_nonce( $actions[ $action ] );
				$hit[ $action ] = true;
			}
		}

		$unmapped = array_diff_key( $found, (array) $map );
		$learned  = [];
		foreach ( $unmapped ? $actions : [] as $key => $action ) {
			$half = (int) apply_filters( 'nonce_life', DAY_IN_SECONDS, $action ) / 2;
			if ( $half <= 0 ) {
				continue;
			}
			// The tick the build was stored in and the two before it (the fetch came earlier), then the latest ticks: a PHP patch or a sync writes the nonce of its own tick.
			// The fetch is logged out with no session (serve() refuses a visitor with an identity).
			$first = (int) ceil( $stored / $half ) - 2;
			$last  = (int) wp_nonce_tick( $action );
			$ticks = range( $first, $first + 2 );
			if ( $last > $first + 2 ) {
				$ticks = array_merge( $ticks, range( max( $first + 3, $last - self::NONCE_TICKS + 1 ), $last ) );
			}
			foreach ( $ticks as $tick ) {
				$old = substr( wp_hash( $tick . '|' . $action . '|0|', 'nonce' ), -12, 10 );
				if ( isset( $unmapped[ $old ] ) ) {
					$swap[ $old ]    = wp_create_nonce( $action );
					$hit[ $key ]     = true;
					$learned[ $old ] = $key;
				}
			}
		}
		self::debug2( 'Nonces refreshed: ' . count( $hit ) . ' of ' . count( $actions ) . ' actions' );
		// A build file is named by its content's md5: this HTML is that build, or the one a patch of this request just stored.
		if ( $learned ) {
			$this->cls( 'FPO_Pages' )->remember_nonces( md5( $html ), $learned );
		}
		// An ESI nonce this render prints must be in the build: as a nonce that was swapped, or already as its marker (a PHP patch wrote it).
		foreach ( array_diff_key( self::$_esi_nonces, $hit ) as $action ) {
			$marker = (string) wp_create_nonce( $action );
			if ( '' !== $marker && false !== strpos( $buffer, $marker ) && false === strpos( $html, $marker ) ) {
				return false;
			}
		}
		return $swap ? strtr( $html, $swap ) : $html;
	}

	/**
	 * `litespeed_purgeable_folder`: FPO saves the UCSS, CCSS and VPI of the pages it builds, so their purges are hidden while it is on.
	 *
	 * @since 7.9.5
	 * @param bool   $has  Whether the folder exists.
	 * @param string $type Cache folder.
	 * @return bool
	 */
	public static function purgeable_folder( $has, $type ) {
		return in_array( $type, [ 'ucss', 'ccss', 'vpi' ], true ) && Conf::cls()->conf( self::O_FPO ) ? false : $has;
	}

	/**
	 * Admin bar "Purge All - FPO", frontend and backend, while there are builds.
	 *
	 * @since 7.9.5
	 * @return void
	 */
	public static function purge_menu() {
		global $wp_admin_bar;

		if ( GUI::cls()->has_cache_folder( 'fpo' ) ) {
			$wp_admin_bar->add_menu(
				[
					'parent' => 'litespeed-menu',
					'id'     => 'litespeed-purge-fpo',
					'title'  => __( 'Purge All', 'litespeed-cache' ) . ' - FPO',
					'href'   => Utility::build_url( Router::ACTION_PURGE, Purge::TYPE_PURGE_ALL_FPO, false, doing_action( 'litespeed_frontend_shortcut' ) ? '_ori' : null ),
					'meta'   => [ 'tabindex' => '0' ],
				]
			);
		}
	}

	/**
	 * FPO switched on or off: pages cached with or without its HTML must not stay.
	 *
	 * @since 7.9.5
	 * @param mixed $old Old value.
	 * @param mixed $val New value.
	 * @return void
	 */
	public static function toggled( $old, $val ) {
		if ( (int) $old !== (int) $val ) {
			Purge::purge_all_lscache();
		}
	}

	/**
	 * Whether WP Cron is not running the FPO queue: its event is overdue by more than one run.
	 *
	 * `DISABLE_WP_CRON` alone says nothing: a server cron may run WP Cron instead.
	 *
	 * @since 7.9.6
	 * @return bool
	 */
	public static function cron_stalled() {
		$next = wp_next_scheduled( 'litespeed_task_fpo' );
		return $next && $next < time() - 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * `litespeed_fpo_pause_end` (a one-time cron event): a paused vary's page was cached without FPO; purge it so its next render is checked again.
	 *
	 * @since 7.9.5
	 * @param string $url Page URL.
	 * @return void
	 */
	public static function pause_end( $url ) {
		if ( is_string( $url ) && '' !== $url ) {
			self::debug( 'Pause ended, page purged [url] ' . $url );
			Purge::cls()->purge_url( $url, true, true );
		}
	}

	/**
	 * Next-Gen Image Format saved: FPO builds and their CSS link the old format's images.
	 *
	 * @since 7.9.5
	 * @param mixed $old Old value.
	 * @param mixed $val New value.
	 * @return void
	 */
	public static function nextgen_changed( $old, $val ) {
		if ( (int) $old !== (int) $val ) {
			FPO_Pages::cls()->all_designs_changed( 'next-gen image format changed' );
		}
	}

	/**
	 * A CDN setting saved: FPO builds and their CSS link the old CDN URLs.
	 *
	 * @since 7.9.5
	 * @param mixed $old Old value.
	 * @param mixed $val New value.
	 * @return void
	 */
	public static function cdn_changed( $old, $val ) {
		// Any of them but the switch, edited while the CDN is off, changes no URL.
		$is_switch = 'update_option_' . Conf::name( self::O_CDN ) === current_filter();
		// phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- a stored `1` and a saved `true` are the same setting.
		if ( $old != $val && ( $is_switch || Conf::cls()->conf( self::O_CDN ) ) ) {
			FPO_Pages::cls()->all_designs_changed( 'CDN settings changed' );
		}
	}

	/**
	 * Permalink structure saved: every page has a new URL, so every build and queued request is an old URL's.
	 *
	 * @since 7.9.6
	 * @param mixed $old Old value.
	 * @param mixed $val New value.
	 * @return void
	 */
	public static function permalinks_changed( $old, $val ) {
		if ( (string) $old !== (string) $val ) {
			FPO_Pages::cls()->all_designs_changed( 'permalink structure changed' );
			FPO_Pages::cls()->url_gone();
		}
	}

	/**
	 * Before a published post is saved: keep its URL for url_changed().
	 *
	 * @since 7.9.6
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function url_before( $post_id ) {
		if ( 'publish' === get_post_status( $post_id ) && ! isset( self::$_old_urls[ $post_id ] ) ) {
			self::$_old_urls[ $post_id ] = get_permalink( $post_id );
		}
	}

	/**
	 * After a post is saved, its terms included: with another URL (slug, parent, category, status), the builds of its old URL go.
	 *
	 * @since 7.9.6
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function url_changed( $post_id ) {
		$old = self::$_old_urls[ $post_id ] ?? false;
		unset( self::$_old_urls[ $post_id ] );
		if ( $old && get_permalink( $post_id ) !== $old ) {
			FPO_Pages::cls()->url_gone( FPO_Pages::canonical_url( trailingslashit( $old ) ) );
		}
	}

	/**
	 * `litespeed_vary_curr_cookies`, last: keep this request's custom vary cookies for _page_vary().
	 *
	 * @since 7.9.5
	 * @param array $cookies Vary cookies.
	 * @return array Unchanged.
	 */
	public static function vary_cookies( $cookies ) {
		self::$_vary_cookies = (array) $cookies;
		return $cookies;
	}

	/**
	 * The note under a setting FPO turns on (Admin_Display::_check_overwritten()).
	 *
	 * @since 7.9.5
	 * @return void
	 */
	public static function forced_note() {
		/* translators: 1: ON, 2: feature name */
		echo '<font class="litespeed-warning">' . wp_kses_post( '⚠️ ' . sprintf( __( 'This setting is %1$s because %2$s needs it!', 'litespeed-cache' ), '<code>' . esc_html__( 'ON', 'litespeed-cache' ) . '</code>', esc_html( Lang::title( self::O_FPO ) ) ) ) . '</font>';
	}

	/**
	 * Print a queue row's vary group: ` (Vary Group: 📱 <next-gen>)`, nothing when both are empty.
	 *
	 * @since 7.9.5
	 * @param bool   $has_mobile Mobile row.
	 * @param string $next_gen   Next-gen format HTML, or '' for none.
	 * @return void
	 */
	public static function vary_group( $has_mobile, $next_gen ) {
		if ( $has_mobile || '' !== $next_gen ) {
			echo ' (' . esc_html__( 'Vary Group', 'litespeed-cache' ) . ':'
				. ( $has_mobile ? ' <span data-balloon-pos="up" aria-label="mobile">📱</span>' : '' )
				. ( '' !== $next_gen ? ' ' . wp_kses_post( $next_gen ) : '' )
				. ')';
		}
	}

	/**
	 * Cron entry point for the FPO queue: each run sends every due page vary, until QUIC.cloud pauses it.
	 *
	 * @since 7.9.5
	 * @return void
	 */
	public static function cron_push() {
		if ( static::cls()->can_run() ) {
			self::debug2( 'FPO CRON PUSH started' );
			static::cron();
		}
	}

	/**
	 * Whether the queue may send requests. With FPO off, a leftover queue would buy builds serve() never serves; same with the cache off.
	 *
	 * @since 7.9.5
	 * @return bool
	 */
	public function can_run() {
		return $this->conf( self::O_FPO ) && $this->conf( self::_CACHE );
	}

	/**
	 * Admin action handler: rebuild the pages whose design changed, clear the queue, run it, run its cron.
	 *
	 * @since 7.9.5
	 * @return string|void Notice to show.
	 */
	public function handler() {
		$type  = Router::verify_type();
		$pages = $this->cls( 'FPO_Pages' );
		// Back to the bare page: the default redirect keeps every query arg.
		$back = admin_url( 'admin.php?page=litespeed-fpo' );

		switch ( $type ) {
			case self::TYPE_REBUILD:
				$n = $pages->rebuild_all();
				/* translators: %d: number of page versions queued */
				Admin_Display::success( sprintf( _n( '%d page version queued for a new FPO build.', '%d page versions queued for a new FPO build.', $n, 'litespeed-cache' ), $n ) );
				break;

			case self::TYPE_RUN_CRON:
				// The "Run Cron now" button. A task whose feature is off has no callback.
				self::debug2( 'Run cron now [name] litespeed_task_fpo' );
				do_action( 'litespeed_task_fpo' );
				return __( 'Cron tasks ran.', 'litespeed-cache' );

			case self::TYPE_GEN:
				// Run Queue Manually and the dashboard's Force cron: a leftover queue sends nothing while FPO or the cache is off.
				if ( ! $this->can_run() ) {
					Admin_Display::info( __( 'FPO or the page cache is off: the FPO queue is not sent.', 'litespeed-cache' ) );
					break;
				}
				parent::handler();
				return;

			default:
				parent::handler();
				return;
		}

		Admin::redirect( $back );
	}

	/**
	 * Turn on the settings FPO needs through their `litespeed_conf_load_option_*` filters; stored values are untouched.
	 * Only turns a setting on: one already on keeps its value.
	 *
	 * @since 7.9.5
	 * @param Conf $conf Settings, loaded.
	 * @return void
	 */
	public static function force_required( $conf ) {
		foreach ( self::REQUIRED as $id ) {
			add_filter( 'litespeed_conf_load_option_' . $id, function ( $setting ) use ( $conf ) {
				return $setting || ! $conf->conf( self::O_FPO ) ? $setting : true;
			} );
		}
	}

	/**
	 * The same settings turned on in a raw options array, for code that reads the stored array instead of conf() (`.htaccess` rules).
	 *
	 * @since 7.9.5
	 * @param array $cfg Options, as stored.
	 * @return array
	 */
	public static function with_required( $cfg ) {
		if ( ! empty( $cfg[ self::O_FPO ] ) ) {
			foreach ( self::REQUIRED as $id ) {
				if ( empty( $cfg[ $id ] ) ) {
					$cfg[ $id ] = true;
				}
			}
		}
		return $cfg;
	}

	/**
	 * Whether FPO is what turns this setting on: FPO is on, the setting off.
	 *
	 * @since 7.9.5
	 * @param string $id Option id.
	 * @return bool
	 */
	public static function forces( $id ) {
		$conf = static::cls();
		return in_array( $id, self::REQUIRED, true ) && $conf->conf( self::O_FPO ) && ! $conf->conf( $id, true );
	}

	/**
	 * The queue, read under a shared lock: save_queue() empties the file before it writes, and an unlocked read would see it empty.
	 *
	 * @since 7.9.5
	 * @param string $type Queue type.
	 * @return array
	 */
	public function load_queue( $type ) {
		$file = LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( $type ) . '.litespeed_conf.dat';
		$fp   = file_exists( $file ) ? fopen( $file, 'r' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() needs the handle.
		if ( ! $fp ) {
			return [];
		}
		flock( $fp, LOCK_SH );
		$queue = json_decode( (string) stream_get_contents( $fp ), true );
		flock( $fp, LOCK_UN );
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return is_array( $queue ) ? $queue : [];
	}

	/**
	 * Svc id slug — drives queue type, Cloud::SVC_FPO, and summary key prefix.
	 *
	 * @return string
	 */
	protected function _svc_id() {
		return 'fpo';
	}

	/**
	 * Response field carrying the optimization payload (nested object).
	 *
	 * @return string
	 */
	protected function _data_key() {
		return 'data_fpo';
	}

	/**
	 * FPO processes whole pages — needs a longer PHP execution window.
	 *
	 * @return int
	 */
	protected function _php_time_limit() {
		return 1200;
	}

	/**
	 * Reject malformed legacy queue rows before dispatch.
	 *
	 * @since 7.9.1
	 *
	 * @param string $queue_k Queue key.
	 * @param array  $v       Queue item.
	 * @return bool
	 */
	protected function _valid_queue_item( $queue_k, $v ) {
		foreach ( [ 'url', 'url_tag', 'vary' ] as $key ) {
			if ( ! is_array( $v ) || ! isset( $v[ $key ] ) || ! is_string( $v[ $key ] ) ) {
				return false;
			}
		}

		// A file (script, stylesheet, image, feed…) is never a page to optimize, however it got queued.
		if ( self::is_file_url( $v['url'] ) || self::is_file_url( $v['url_tag'] ) ) {
			return self::_bail( 'Not sent: file URL [url] ' . $v['url'] );
		}

		// Last: a row queued under another Next-Gen Image Format setting would be kept under a vary nobody is served.
		return '' !== $queue_k && '' !== $v['url'] && '' !== $v['url_tag'] &&
			( empty( $v['is_nextgen'] ) || in_array( $v['is_nextgen'], [ 'webp', 'avif' ], true ) ) &&
			( FPO_Pages::is_served_vary( $v['vary'], ! empty( $v['is_nextgen'] ) ) || self::_bail( 'Not sent: queued under another Next-Gen Image Format setting [k] ' . $queue_k ) );
	}

	/**
	 * The home page is sent without local credit: QUIC.cloud decides if its build is free.
	 * One home page per site: the default language's (WPML, Polylang), whatever language the request is in.
	 *
	 * @since 7.9.5
	 * @param array $v Queue item.
	 * @return bool
	 */
	protected function _free_item( $v ) {
		$home = apply_filters( 'wpml_permalink', home_url( '/' ), apply_filters( 'wpml_default_language', null ) );

		return untrailingslashit( $v['url_tag'] ) === untrailingslashit( FPO_Pages::canonical_url( $home ) );
	}

	/**
	 * Whether a URL names a file rather than a page.
	 *
	 * @since 7.9.5
	 * @param string $url URL or path.
	 * @return bool
	 */
	public static function is_file_url( $url ) {
		// Without the trailing slash Utility::request_url() adds under pretty permalinks: it would hide the extension.
		$ext = strtolower( pathinfo( untrailingslashit( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) ), PATHINFO_EXTENSION ) );

		// Slugs have no dot: a page URL only has an extension from the permalink structure (`/%postname%.html`) or `index.php`.
		return '' !== $ext && ! in_array( $ext, [ 'php', strtolower( pathinfo( untrailingslashit( (string) get_option( 'permalink_structure' ) ), PATHINFO_EXTENSION ) ) ], true );
	}

	/**
	 * Build the request body for Cloud::post, and mark the queue item as sent (_queue_vary()).
	 *
	 * @param string $queue_k Queue key.
	 * @param array  $v       Queue item.
	 * @return array
	 */
	protected function _build_payload( $queue_k, $v ) {
		$this->_last_sent = [ $queue_k => $v ];

		// From here QUIC.cloud builds the page as it is now: a later render no longer replaces the one the build is compared with (_queue_vary()).
		$queue = $this->load_queue( 'fpo' );
		if ( isset( $queue[ $queue_k ] ) ) {
			$queue[ $queue_k ]['sent'] = time();
			$this->save_queue( 'fpo', $queue );
		}

		$data = [
			'url'        => $v['url'],
			'queue_k'    => $queue_k,
			'is_mobile'  => ! empty( $v['is_mobile'] ) ? 1 : 0,
			// The setting's format: '' (Next-Gen off) means no image work.
			'is_nextgen' => $this->cls( 'Media' )->webp_support( true ),
			'optm_ori'   => $this->conf( self::O_IMG_OPTM_ORI ) ? 1 : 0,
			'homepg'     => $this->_free_item( $v ) ? 1 : 0,
			'fetch_once' => 1,
		];

		// Why this build is asked for (an FPO_Pages::CAUSES value) and what changed, as the FPO page lists it: QUIC.cloud logs it beside its own reason.
		foreach ( [ 'why', 'why_detail' ] as $key ) {
			if ( ! empty( $v[ $key ] ) ) {
				$data[ $key ] = (string) $v[ $key ];
			}
		}

		// The image sizes, so the service can build an `<img>` srcset from files WordPress already made.
		if ( '' !== $data['is_nextgen'] && $this->_img_sizes() ) {
			$data['img_sizes'] = $this->_img_sizes();
		}

		// The page's UCSS, CCSS and VPI, when its design is unchanged: QUIC.cloud reuses them.
		// Each is sent only when it exists: a missing one is generated as usual.
		if ( ! empty( $v['reuse'] ) ) {
			$kept = [];
			foreach ( [ 'ucss', 'ccss' ] as $type ) {
				// Not under a shared tag (page type, `404`): it may be another page's CSS, so QUIC.cloud makes this page's own.
				$css = FPO_Pages::is_shared_tag( $v['url_tag'] ) ? '' : $this->_usable_css( $type, $v['url_tag'], $v['vary'] );
				if ( '' !== (string) $css ) {
					$kept[ $type ] = $css;
				}
			}

			// The post the visitor's request showed, as the normal VPI reads it; a row queued without it (Rebuild) by its URL.
			$post_id = isset( $v['normal']['post_id'] ) ? (int) $v['normal']['post_id'] : FPO_Pages::post_id( $v['url'] );
			$vpi     = $post_id ? Utility::sanitize_lines( get_post_meta( $post_id, ! empty( $v['is_mobile'] ) ? VPI::POST_META_MOBILE : VPI::POST_META, true ), 'basename' ) : [];
			// Not the placeholders a VPI result can hold: `data:` URIs and its "empty result".
			$vpi = preg_grep( '/^(?:data:|(?:empty result)?\z)/', $vpi, PREG_GREP_INVERT );
			if ( $vpi ) {
				$kept['vpi'] = array_values( $vpi );
			}

			self::debug2( 'Reusing kept ' . ( $kept ? implode( '/', array_keys( $kept ) ) : 'nothing' ) . ' [url] ' . $v['url_tag'] );
			$data = array_merge( $data, $kept );
		}

		// A change PHP could not patch: send the render the build matches, the render with the change, and the build's HTML.
		if ( ! empty( $v['sync'] ) ) {
			$sync = $this->cls( 'FPO_Pages' )->load_sync( $v['url_tag'], $v['vary'] );
			if ( $sync ) {
				$data['sync'] = $sync;
			}
			self::debug2( ( $sync ? 'Sync requested' : 'Sync snapshot missing, a build is requested instead' ) . ' [url] ' . $v['url_tag'] );
		}

		return $data;
	}

	/**
	 * Fan out the nested optimization payload to four save targets.
	 *
	 * @param array  $fpo      data_fpo payload.
	 * @param string $queue_k Queue key.
	 * @param array  $v       Queue item.
	 * @return bool False when nothing was stored (abort), true otherwise.
	 */
	protected function _save_result( $fpo, $queue_k, $v ) {
		if ( ! is_array( $fpo ) || empty( $fpo['html'] ) || ! is_string( $fpo['html'] ) ) {
			// A failed build carries the service's reason where the page would be: log the start of it.
			self::debug( '❌ No HTML in data_fpo' . self::_more( '. [got] ' . substr( is_string( $fpo ) ? $fpo : (string) wp_json_encode( $fpo ), 0, 300 ) ) );
			return false;
		}
		if ( isset( $fpo['imgs'] ) && ! is_array( $fpo['imgs'] ) ) {
			return false;
		}
		foreach ( [ 'ucss', 'ccss' ] as $field ) {
			if ( isset( $fpo[ $field ] ) && ! is_string( $fpo[ $field ] ) ) {
				return false;
			}
		}

		$is_mobile  = ! empty( $v['is_mobile'] );
		$is_nextgen = $this->cls( 'Media' )->webp_support( true );

		// No next-gen format: no image work was asked for, so strip any `.webp`/`.avif` links the service added.
		if ( '' === $is_nextgen ) {
			unset( $fpo['imgs'] );
			foreach ( [ 'html', 'ucss', 'ccss' ] as $field ) {
				if ( ! empty( $fpo[ $field ] ) ) {
					$fpo[ $field ] = preg_replace( '~' . FPO_Sync::NEXTGEN_SUFFIX . '(?![A-Za-z0-9])~i', '.$1', (string) $fpo[ $field ] );
				}
			}
		}

		// The service's build time, under its own key: _send_req() overwrites last_spent with the local round-trip.
		if ( ! empty( $fpo['took_ms'] ) ) {
			$this->_summary['last_took_ms_fpo'] = (int) $fpo['took_ms'];
			self::debug2( 'took_ms ' . (int) $fpo['took_ms'] . ' [k] ' . $queue_k );
		}

		$pages  = $this->cls( 'FPO_Pages' );
		$assets = [ 'js' => '', 'css' => '', 'imgs' => [] ];
		// A synced result takes over its source build's manifest, so clean_expired() keeps those files.
		if ( ! empty( $fpo['synced'] ) ) {
			$source = $pages->sync_source( $v['url_tag'], $v['vary'] );
			$assets = $source ? $pages->load_assets( $source ) : null;
			if ( ! $assets ) {
				return self::_bail( '❌ Synced result without the build it came from; result not stored [k] ' . $queue_k );
			}
			self::debug2( 'Synced result keeps the assets of [build] ' . $source );
		}
		// The level QUIC.cloud served the page at (`full`, `no-js-delay`, …), for the debug log only.
		if ( isset( $fpo['level'] ) && is_string( $fpo['level'] ) && preg_match( '/^[a-z][a-z-]{0,31}\z/', $fpo['level'] ) ) {
			self::debug( 'level ' . $fpo['level'] . ' [k] ' . $queue_k );
		}
		if ( ! $this->_save_sidecars( $fpo, $assets, $queue_k ) ) {
			return false;
		}

		// Images before the HTML; an unsaved one is linked back to its original.
		$imgs = ! empty( $fpo['imgs'] ) ? $this->_save_imgs( $fpo['imgs'] ) : [ 'saved' => $assets['imgs'], 'restore' => [], 'count' => 0 ];
		if ( false === $imgs ) {
			return false;
		}
		$assets['imgs'] = $imgs['saved'];
		$this->_relink_unsaved( $fpo, $imgs['restore'], $is_nextgen, $queue_k );

		foreach ( [ 'ucss', 'ccss' ] as $type ) {
			if ( ! empty( $fpo[ $type ] ) && ! $this->_write_css( $type, $fpo[ $type ], $v, $is_mobile, $is_nextgen ) ) {
				return false;
			}
		}

		if ( ! $this->_save_con( $fpo['html'], $assets, $queue_k, $is_mobile, $is_nextgen, $v, ! empty( $fpo['synced'] ) ) ) {
			return false;
		}

		// Count the build's images in Image Optimization's summary.
		if ( $imgs['count'] ) {
			Img_Optm::save_summary( [ self::SUMMARY_FPO_IMGS => (int) Img_Optm::get_summary( self::SUMMARY_FPO_IMGS ) + $imgs['count'] ], true );
		}
		if ( isset( $fpo['vpi'] ) ) {
			$this->_save_vpi( $fpo['vpi'], $v, $is_mobile );
		}

		$pages->end_check( $v['url_tag'], $v['vary'], empty( $fpo['synced'] ) ? 'rebuilt' : 'synced_qc' );
		$pages->drop_sync( $v['url_tag'], $v['vary'] );
		$url_id = $pages->url_id( $v['url_tag'] );
		if ( $url_id ) {
			$pages->clean_expired( $url_id );
		}

		return true;
	}

	/**
	 * Store a build's UCSS or CCSS under FPO's own key and under the keys the normal service reads for the page (the row's `normal`), so it needs no request of its own.
	 * A per-URL key is replaced; a shared key (page type, `404`) is only filled when it has no usable CSS, since another page's CSS may be there.
	 *
	 * @since 7.9.5
	 * @param string $type       `ucss` or `ccss`.
	 * @param string $css        The build's CSS.
	 * @param array  $v          Queue item.
	 * @param bool   $is_mobile  Whether the build is for mobile.
	 * @param string $is_nextgen Next-Gen format of this build.
	 * @return bool False when FPO's own per-URL key was not saved (the result fails).
	 */
	private function _write_css( $type, $css, $v, $is_mobile, $is_nextgen ) {
		// Queue key => [ tag, vary ] the normal service reads; none when its URI Excludes hit the page, or for a row queued without a request (Rebuild).
		$normal = [];
		if ( ! empty( $v['normal'][ $type ] ) ) {
			foreach ( (array) ( $v['normal']['varies'] ?? [] ) as $vary ) {
				$normal[ FPO_Pages::queue_key( $v['normal'][ $type ], $vary ) ] = [ (string) $v['normal'][ $type ], (string) $vary ];
			}
		}
		$own_k = FPO_Pages::queue_key( $v['url_tag'], $v['vary'] );
		// FPO's own key first. When it is a shared tag only FPO's reuse would read it, and reuse skips shared tags: with `normal` known it is written only as a normal key.
		$keys  = isset( $v['normal'] ) && FPO_Pages::is_shared_tag( $v['url_tag'] ) && ! isset( $normal[ $own_k ] ) ? [] : [ $own_k => [ $v['url_tag'], $v['vary'] ] ];
		$keys += $normal;

		$has_rules = File::css_has_rules( $css );
		foreach ( $keys as $queue_k => $key ) {
			list( $tag, $vary ) = $key;
			$shared             = FPO_Pages::is_shared_tag( $tag );
			// Never an error comment where a normal service reads: its load() takes it for this key's result and never queues a page of it again.
			if ( ! $has_rules && ( $shared || isset( $normal[ $queue_k ] ) ) ) {
				continue;
			}
			$usable = $shared ? $this->_usable_css( $type, $tag, $vary ) : '';
			// A failed read is not a missing key: the shared CSS may be there, so it is left as it is.
			if ( null === $usable ) {
				self::debug( '❌ ' . $type . ' not read, left as it is [key] ' . $queue_k );
				continue;
			}
			if ( '' !== $usable ) {
				continue;
			}
			if ( $this->_save_css_con( $type, $css, $tag, $vary, $queue_k, $is_mobile, $is_nextgen ) ) {
				continue;
			}
			// FPO's own per-URL key fails the result, as before; the build itself is stored either way, so another key's failure is only logged.
			if ( $own_k === $queue_k && ! $shared ) {
				return false;
			}
			self::debug( '❌ ' . $type . ' not saved under [key] ' . $queue_k );
		}

		return true;
	}

	/**
	 * The stored UCSS or CCSS of a key when it holds rules; '' when there is no row, its file is gone, or it holds only comments (a generation error).
	 *
	 * @since 7.9.5
	 * @param string $type `ucss` or `ccss`.
	 * @param string $tag  Url tag.
	 * @param string $vary Vary.
	 * @return string|null Null when the row lookup failed (a database error): unknown, not missing.
	 */
	private function _usable_css( $type, $tag, $vary ) {
		global $wpdb;

		$filename = $this->cls( 'Data' )->load_url_file( $tag, $vary, $type );
		// load_url_file() gives false for no row and for a failed query alike; wpdb clears last_error at each query, so a set one is this lookup's.
		if ( ! $filename && ! empty( $wpdb->last_error ) ) {
			self::debug( '❌ Failed to read the ' . $type . ' row [url] ' . $tag . ' [err] ' . $wpdb->last_error );
			return null;
		}
		$css = $filename ? trim( (string) File::read( LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( $type ) . $filename . '.css' ) ) : '';
		return File::css_has_rules( $css ) ? $css : '';
	}

	/**
	 * Save the JS bundle and the external used-CSS file, and repoint the HTML; a failed pull stores nothing.
	 *
	 * @since 7.9.5
	 * @param array  &$fpo     data_fpo payload.
	 * @param array  &$assets Build manifest.
	 * @param string $queue_k Queue key.
	 * @return bool False when a file could not be saved (abort), true otherwise.
	 */
	private function _save_sidecars( &$fpo, &$assets, $queue_k ) {
		// Save the JS bundle and the external used-CSS file, and repoint the HTML; a failed pull stores nothing.
		foreach ( [ 'js' => 'JS bundle', 'css' => 'Used CSS' ] as $ext => $label ) {
			if ( empty( $fpo[ $ext . '_url' ] ) ) {
				continue;
			}
			$con = $this->_fetch_con( $fpo[ $ext . '_url' ], $fpo[ $ext . '_sha256' ] ?? '' );
			// An empty body would share md5('') with every page: fail.
			if ( '' === trim( (string) $con ) ) {
				self::debug2( '❌ Failed to fetch ' . $ext . '_url [k] ' . $queue_k );
				return self::_bail( '❌ ' . $label . ' not saved; result not stored [k] ' . $queue_k );
			}

			$name        = $this->_build_filepath_prefix( 'fpo' ) . md5( $con ) . '.' . $ext;
			$static_file = LITESPEED_STATIC_DIR . $name;
			$ok          = File::save( $static_file, $con, true );
			// Never repoint the HTML at a file that was not written.
			if ( false === $ok || ! file_exists( $static_file ) ) {
				self::debug( '❌ Failed to save ' . $ext . ' [file] ' . $static_file . ' [err] ' . wp_json_encode( $ok ) );
				return self::_bail( '❌ ' . $label . ' not saved; result not stored [k] ' . $queue_k );
			}
			self::debug2( 'Saved ' . $ext . ': ' . $static_file );

			$fpo['html']    = str_replace( $fpo[ $ext . '_url' ], LITESPEED_STATIC_URL . $name, $fpo['html'] );
			$assets[ $ext ] = basename( $name );
		}

		return true;
	}

	/**
	 * Link the images that were not saved back to their originals in the HTML and CSS.
	 *
	 * @since 7.9.5
	 * @param array  &$fpo        data_fpo payload.
	 * @param array  $restore    Unsaved images by source URL, with the formats requested.
	 * @param string $is_nextgen Next-Gen format of this build.
	 * @param string $queue_k    Queue key.
	 * @return void
	 */
	private function _relink_unsaved( &$fpo, $restore, $is_nextgen, $queue_k ) {
		$restored = 0;
		foreach ( $restore as $src => $formats ) {
			// The page links one format, the one this build was requested in.
			if ( ! in_array( $is_nextgen, $formats, true ) ) {
				continue;
			}
			// Undo the service's ".<format>" suffix by file name; a same-named file elsewhere is a safe mismatch.
			$path = (string) wp_parse_url( (string) $src, PHP_URL_PATH );
			$name = false === strrpos( $path, '/' ) ? $path : substr( $path, strrpos( $path, '/' ) + 1 );
			// The reference may be encoded even when the service reported it decoded.
			$forms = '' === $name ? [] : array_unique( [ $name, rawurldecode( $name ), rawurlencode( rawurldecode( $name ) ) ] );
			foreach ( [ 'html', 'ucss', 'ccss' ] as $field ) {
				foreach ( empty( $fpo[ $field ] ) ? [] : $forms as $form ) {
					$fpo[ $field ] = str_replace( $form . '.' . $is_nextgen, $form, $fpo[ $field ] );
				}
			}
			++$restored;
		}
		if ( $restored ) {
			self::debug2( 'Linked ' . $restored . ' unsaved image(s) back to their originals [k] ' . $queue_k );
		}
	}

	/**
	 * Save the viewport images in the page's post meta, as VPI does; a page without a post is skipped.
	 *
	 * @since 7.9.5
	 * @param mixed $vpi       The vpi value of data_fpo.
	 * @param array $v         Queue item.
	 * @param bool  $is_mobile Whether the build is for mobile.
	 * @return void
	 */
	private function _save_vpi( $vpi, $v, $is_mobile ) {
		// Save the viewport images in the page's post meta, as VPI does; a page without a post is skipped.
		// The post the visitor's request showed, as the normal VPI reads it (Metabox::query_post_id()); a row queued without it (Rebuild) by its URL.
		$post_id = null;
		if ( is_array( $vpi ) && array_filter( $vpi, 'is_string' ) === $vpi ) {
			$post_id = isset( $v['normal']['post_id'] ) ? (int) $v['normal']['post_id'] : FPO_Pages::post_id( $v['url'] );
		}
		if ( null === $post_id ) {
			self::debug( '❌ Malformed vpi in data_fpo, not saved' );
		} elseif ( ! $post_id ) {
			self::debug2( 'No post for the page, vpi not saved [url] ' . $v['url'] );
		} else {
			$name = $is_mobile ? VPI::POST_META_MOBILE : VPI::POST_META;
			$this->cls( 'Metabox' )->save( $post_id, $name, array_map( 'urldecode', $vpi ) );
			self::debug2( 'Saved vpi [post_id] ' . $post_id . ' [meta] ' . $name );
		}
	}

	/**
	 * Cache tag for every stored page an FPO build can replace: by url_tag alone, so no sibling vary is left stale.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity from get_url_tag().
	 * @return string
	 */
	public static function page_tag( $url_tag ) {
		return 'FPO.' . md5( $url_tag );
	}

	/**
	 * A file, not a page: the browser's Sec-Fetch-Dest says so (not "empty": prefetchers send it), or the URL has a file extension.
	 *
	 * @since 7.9.5
	 * @param bool $by_header Whether Sec-Fetch-Dest counts; false: by the URL alone.
	 * @return bool
	 */
	private static function _is_static_file_request( $by_header = true ) {
		$dest = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) ) : '';

		// The raw path, not Utility::request_url(): its trailing slash under pretty permalinks hides the extension.
		return ( $by_header && ! in_array( $dest, [ '', 'document', 'iframe', 'frame', 'empty' ], true ) ) || self::is_file_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Generate URL tag for FPO.
	 *
	 * @since 7.9.5
	 *
	 * @param string $request_url Current request URL.
	 * @return string The URL tag.
	 */
	public static function get_url_tag( $request_url ) {
		if ( apply_filters( 'litespeed_fpo_per_pagetype', false ) ) {
			return Utility::page_type();
		}

		return $request_url;
	}

	/**
	 * Whether this request has a live build, decided at init for Guest Mode; serve() still decides at render time.
	 *
	 * @since 7.9.5
	 * @param bool $any_dest Whatever Sec-Fetch-Dest says: whether the page URL has one (keep_out_of_cache()).
	 * @return bool
	 */
	public function has_build( $any_dest = false ) {
		if ( ! $this->conf( self::O_FPO ) || Router::is_logged_in() || self::_is_static_file_request( ! $any_dest ) ) {
			return false;
		}

		// The page URL as Utility::request_url() will give it once WordPress has parsed the request: at init `$wp->request` is still empty.
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $path ) {
			return false;
		}
		// Relative to the home path (a subfolder site: `/one/`).
		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '' !== $home_path && '/' !== $home_path && 0 === strpos( $path, $home_path ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}

		// Pretty permalinks only: _page_vary() refuses plain ones.
		$page_vary = $this->_page_vary( trailingslashit( home_url( ltrim( $path, '/' ) ) ), false );
		$filename  = $page_vary ? $this->cls( 'Data' )->load_url_file( $page_vary[0], $page_vary[1], 'fpo' ) : '';
		return $filename && file_exists( LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( 'fpo' ) . $filename . '.html' ) && $this->_assets_intact( $filename );
	}

	/**
	 * The vary a page request is served or queued as, after the checks has_build() and serve() share.
	 *
	 * @since 7.9.5
	 * @param string $request_url Request URL.
	 * @param bool   $log         Log why FPO does not run (serve() only: has_build() runs on every request).
	 * @return array|false `[ url_tag, vary ]`, or false when FPO does not run on this request.
	 */
	private function _page_vary( $request_url, $log = true ) {
		// Plain permalinks put the query in the page URL: each `?x=N` would be a new FPO page.
		if ( ! get_option( 'permalink_structure' ) ) {
			return self::_skip( 'FPO bypassed: no pretty permalinks', $log );
		}

		// The request URL leaves the query out: only args LSCache drops too (Drop Query String) keep it the same page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $_GET && FPO_Pages::has_other_query( array_keys( $_GET ), (array) $this->conf( self::O_CACHE_DROP_QS ) ) ) {
			return self::_skip( 'FPO bypassed: query string', $log );
		}

		$excludes = apply_filters( 'litespeed_fpo_uri_exc', $this->conf( self::O_FPO_EXC ) );
		$hit      = isset( $_SERVER['REQUEST_URI'] ) ? REST::str_hit_uri( wp_unslash( $_SERVER['REQUEST_URI'] ), $excludes ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( $hit ) {
			return self::_skip( 'FPO bypassed: hit FPO URI Excludes: ' . $hit, $log );
		}

		// One spelling per page: a visitor may spell its escapes another way.
		$url_tag = self::get_url_tag( FPO_Pages::canonical_url( $request_url ) );
		// Guest Mode plays no part in a page's varies: a guest and a visitor share one build.
		self::$_vary_cookies = [];
		$vary                = $this->cls( 'Vary' )->finalize_full_varies( true );

		// A vary per visitor-chosen value (currency, language) would never be reused: such a visitor gets the normal page.
		// The registered ones too (WooCommerce Cart Vary, the Vary Cookies setting): the server keys the cache on them without this request naming them.
		$registered = (array) apply_filters( 'litespeed_vary_cookies', (array) $this->conf( self::O_CACHE_VARY_COOKIES ) );
		$has_value  = false;
		foreach ( array_filter( array_merge( self::$_vary_cookies, $registered ), 'is_string' ) as $name ) {
			// As Vary reads them: an empty or "0" cookie is no value.
			$has_value = $has_value || ! empty( $_COOKIE[ $name ] );
		}
		if ( $has_value && ! apply_filters( 'litespeed_fpo_queue_vary_cookies', false ) ) {
			return self::_skip( 'FPO bypassed: custom vary cookie value', $log );
		}
		// A default vary entry (a currency picked by cookie or session): QUIC.cloud renders without cookies, so its build would not be this visitor's page.
		if ( apply_filters( 'litespeed_vary', [] ) ) {
			return self::_skip( 'FPO bypassed: default vary entry', $log );
		}

		// A commenter's render carries their name, email and pending comment. LSCache caches it under its own vary, which the one above leaves out.
		if ( 'commenter' === Vary::has_vary() ) {
			return self::_skip( 'FPO bypassed: commenter', $log );
		}

		if ( ! FPO_Pages::is_served_vary( $vary ) ) {
			return self::_skip( 'FPO bypassed: vary not served under the current Next-Gen setting', $log );
		}

		return [ $url_tag, $vary ];
	}

	/**
	 * `litespeed_control_finalize`: keep a response that gets a page without its FPO build out of the public cache.
	 * A request for another destination than a document (`Sec-Fetch-Dest: image` on a page URL): serve() refuses it, and the page without FPO would be cached for every visitor.
	 *
	 * @since 7.9.5
	 * @return void
	 */
	public function keep_out_of_cache() {
		$other_dest = self::_is_static_file_request() && ! self::_is_static_file_request( false );
		if ( $other_dest && $this->has_build( true ) ) {
			// Hard: a Force Cache URI would cache it over a plain no-cache.
			Control::set_nocache_hard( 'FPO not a document request' );
		}
	}

	/**
	 * Serve optimized page from cache if available.
	 *
	 * Called during buffer finalization as the first priority check.
	 * If FPO HTML is found, returns it to skip all other optimization hooks.
	 *
	 * @since 7.9.5
	 *
	 * @param string $buffer The page WordPress rendered for this request.
	 * @return string|false The optimized HTML content, or false if not available.
	 */
	public function serve( $buffer = '' ) {
		$bypass = $this->_bypass_reason();
		if ( '' !== $bypass ) {
			return self::_skip( 'serve() bypassed: ' . $bypass );
		}
		// This render's nonces are no page change: left out of every comparison (_fresh_nonces() refreshes them in the build).
		FPO_Sync::ignore_nonces( array_map( 'wp_create_nonce', self::$_nonces ) );
		// Every missing URL renders the same 404 template: one build under one URL serves them all.
		// A fixed URL, not the visitor's: Rebuild requests a page by its kept URL, and a missing URL may become a real page.
		$request_url = is_404() ? home_url( '/fpo-404/' ) : Utility::request_url();
		$page_vary   = $this->_page_vary( $request_url );
		if ( ! $page_vary ) {
			return false;
		}
		list( $url_tag, $vary ) = $page_vary;

		$pages    = $this->cls( 'FPO_Pages' );
		$filename = $this->cls( 'Data' )->load_url_file( $url_tag, $vary, 'fpo' );

		// Tag every render a build can replace by page, not Tag::get_uri_tag() (its format differs per request).
		Tag::add( self::page_tag( $url_tag ) );

		// When the build was stored, to find its nonces by; older builds only have their last save.
		$stored = 0;
		$assets = null;
		if ( $filename && ( self::$_nonces || self::$_esi_nonces ) ) {
			$assets = $pages->load_assets( $filename );
			$stored = (int) ( $assets['stored'] ?? 0 );
			if ( ! $stored && self::$_esi_nonces ) {
				// ESI nonces must not be left to expire in a cached page: build it again.
				self::debug( 'Build without a store time on a page with ESI nonces: rebuilding [url] ' . $url_tag );
				$pages->expire_vary( $url_tag, $vary );
				$filename = '';
			} elseif ( ! $stored ) {
				$stored = (int) ( $assets['at'] ?? 0 );
			}
		}

		if ( $filename && $this->_assets_intact( $filename ) ) {
			$served = $this->_serve_build( $filename, $buffer, $request_url, $url_tag, $vary, $stored, $assets );
			if ( null !== $served ) {
				return $served;
			}
		}

		// No build in use: queue one, or a sync when the vary's sync snapshot is still kept.
		$sync = '' !== $pages->sync_source( $url_tag, $vary );
		$why  = $sync ? 'sync' : $pages->unbuilt_cause( $url_tag, $vary );
		if ( $this->_queue_vary( $request_url, $url_tag, $vary, ! $sync && $this->_same_design( $buffer, $url_tag, $vary ), $buffer, $why, $pages->check_what( $url_tag, $vary ) ) ) {
			Core::comment( 'FPO in queue' );
		}

		return false;
	}

	/**
	 * The reason this request is not served an FPO build, or an empty string when it may be.
	 *
	 * @since 7.9.5
	 * @return string
	 */
	private function _bypass_reason() {
		// Only a full HTML document (Core::send_headers_force() ran check_is_html()): never REST/AJAX JSON, feeds or ESI fragments.
		if ( ! defined( 'LITESPEED_IS_HTML' ) ) {
			return 'not an HTML document';
		}
		// Core calls serve() on every output-handler call. A second call with a document open is the rest of a buffer another plugin flushed early, not a page.
		// (A call before the document, as ob_clean() makes, was answered above and does not count.)
		static $seen = false;
		if ( $seen ) {
			return 'buffer flushed before the end';
		}
		$seen = true;
		// Cache control is final once Core::send_headers() ran (shutdown). Another plugin flushing the buffer before that would get here ahead of LiteSpeed's no-cache decisions.
		// With output already sent, send_headers() returned before making them.
		if ( ! defined( 'LITESPEED_DID_send_headers' ) || headers_sent() ) {
			return 'cache control not final';
		}
		// A missing file answered with WordPress's 404 page: never queued under the file's URL.
		if ( self::_is_static_file_request() ) {
			return 'static file URL';
		}
		// QUIC.cloud's own fetch gets the ordinary render, uncached (Control::output()): no build, no comparison, no queue.
		if ( self::is_qc_fetch() ) {
			return 'QC fetch';
		}
		// Not cacheable: the stored HTML would outlive the request it was personalized for.
		if ( ! Control::is_cacheable() ) {
			return 'not cacheable';
		}
		// Control::output() makes this constant a no-cache header without changing is_cacheable().
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.NotLowercase
		if ( defined( 'DONOTCACHEPAGE' ) && apply_filters( 'litespeed_const_DONOTCACHEPAGE', DONOTCACHEPAGE ) ) {
			return 'DONOTCACHEPAGE';
		}
		// Private cache is one visitor's own page (a commenter, a Private Cached URI): never compared with or patched into the shared build.
		if ( Control::is_private() ) {
			return 'private cache';
		}
		// No main query (wp-login.php with Cache Login Page on): the request URL would resolve to the home page.
		if ( ! did_action( 'wp' ) ) {
			return 'not a page request';
		}
		// ESI blocks: a build would keep the blocks of the fetch it was made from. Nonce blocks are put back when it is served (_fresh_nonces()), slot blocks too (FPO_Blocks::serve()).
		if ( ESI::has_esi() && ( self::$_esi_other || ( ! self::$_esi_nonces && ! self::$_esi_slots ) ) ) {
			return 'page has ESI blocks other than nonces';
		}
		// A logged-out visitor with an identity of their own (a WooCommerce guest session): their nonces and ESI markers are theirs alone, and a patch would write them into the shared build.
		foreach ( self::$_nonces + self::$_esi_nonces as $action ) {
			if ( wp_get_session_token() || apply_filters( 'nonce_user_logged_out', 0, $action ) ) {
				return 'visitor has their own nonces';
			}
		}
		// Logged-out pages only: a cached logged-in view would be built once per user vary, for nobody else.
		if ( Router::is_logged_in() ) {
			return 'logged in';
		}
		// A comment page past the last one renders the post again: each number would be a new FPO page.
		$cpage = (int) get_query_var( 'cpage' );
		if ( $cpage > 1 && $cpage > ( get_option( 'page_comments' ) ? ceil( get_comments_number() / max( 1, (int) get_option( 'comments_per_page' ) ) ) : 1 ) ) {
			return 'comment page out of range';
		}

		return '';
	}

	/**
	 * Serve the stored build file of a page, or handle the request when its HTML changed.
	 *
	 * @since 7.9.5
	 * @param string     $filename    Build file name.
	 * @param string     $buffer      This render.
	 * @param string     $request_url Request URL.
	 * @param string     $url_tag     Page identity.
	 * @param string     $vary        Raw vary.
	 * @param int        $stored      When the build was stored.
	 * @param array|null $assets      The build manifest, when it was loaded.
	 * @return string|false|null The HTML to serve, false when nothing is served, or null when there is no usable build file.
	 */
	private function _serve_build( $filename, $buffer, $request_url, $url_tag, $vary, $stored, $assets ) {
		$pages           = $this->cls( 'FPO_Pages' );
		$filepath_prefix = $this->_build_filepath_prefix( 'fpo' );
		$static_file     = LITESPEED_STATIC_DIR . $filepath_prefix . $filename . '.html';

		if ( file_exists( $static_file ) ) {
			$html = File::read( $static_file );
			if ( $html ) {
				// The 404 build is served as is: each missing URL's render differs a little, and comparing them would patch back and forth.
				if ( ! is_404() ) {
					$html = $this->_sync( $html, $buffer, $url_tag, $vary );
				}
				if ( false === $html ) {
					// A cron request queues nothing: the build stays until a page view shows the change.
					if ( ! self::_can_queue() ) {
						return false;
					}
					// Changed too often (_to_qc()): the build stays, unused, and nothing is queued until its pause ends.
					if ( $this->_paused ) {
						// This response is cached without FPO: purge it when the pause ends, or it would stay for the cache's whole TTL.
						if ( ! wp_next_scheduled( 'litespeed_fpo_pause_end', [ $request_url ] ) ) {
							wp_schedule_single_event( $this->_paused + MINUTE_IN_SECONDS, 'litespeed_fpo_pause_end', [ $request_url ] );
						}
						Core::comment( 'FPO paused: page changed too often' );
						return false;
					}
					// A design change: the old design's kept UCSS/CCSS no longer fit.
					$design = $this->_design_changed;
					if ( $design ) {
						$pages->clear_kept( $url_tag );
					}
					// QUIC.cloud carries the change into the build, or rebuilds it; visitors get the page without FPO meanwhile.
					if ( $this->_queue_sync( $request_url, $url_tag, $vary, $buffer, $filename ) ) {
						Core::comment( 'FPO sync queued: page changed' );
						return false;
					}
					// Sync refused: rebuild.
					$pages->note_check( $url_tag, $vary, 'rebuild' );
					// Counted by the request that takes the builds out of service: a second one rendering at the same moment finds none left.
					if ( $pages->expire( $pages->url_id( $url_tag ) ) ) {
						$pages->note_change( $url_tag, $vary );
					}
					if ( ! $design ) {
						$pages->clear_kept( $url_tag );
					}
					// Its other varies are still cached with their FPO HTML; drop them too.
					Purge::add( self::page_tag( $url_tag ) );
					$this->_queue_vary( $request_url, $url_tag, $vary, false, $buffer, 'design', $pages->check_what( $url_tag, $vary ) );
					Core::comment( 'FPO rebuild queued: page changed' );
					return false;
				}
				// A patch made in this request keeps the store time.
				$fresh = $stored ? $this->_fresh_nonces( $html, $buffer, $stored, $assets['nonce_map'] ?? [] ) : $html;
				// A build whose nonces cannot be refreshed is never served: rebuilt once per build; a build made by that rebuild waits for the next design change.
				if ( false === $fresh ) {
					self::debug( 'Not served: an ESI nonce of the page is not in its build [url] ' . $url_tag );
					if ( empty( $assets['nonce_miss'] ) && $this->_queue_vary( $request_url, $url_tag, $vary, true, $buffer, 'nonce' ) ) {
						$pages->expire_vary( $url_tag, $vary );
						Core::comment( 'FPO rebuild queued: nonces not found' );
					}
					return false;
				}
				// The build's slot shells hold fallbacks only: this render's ESI includes and loader fill them.
				$fresh = FPO_Blocks::serve( $fresh, $buffer );
				self::debug( 'serve() hit' . self::_more( ': ' . $filepath_prefix . $filename . '.html' ) );
				Core::comment( 'FPO served ✅' );
				return $fresh;
			}
			self::debug( 'serve() empty file: ' . $static_file );
		} else {
			self::debug( 'serve() file missing: ' . $static_file );
		}

		return null;
	}

	/**
	 * Queue a sync from the vary's snapshot; the vary stops serving its build meanwhile.
	 *
	 * @since 7.9.5
	 * @param string $request_url Request URL.
	 * @param string $url_tag     Page identity.
	 * @param string $vary        Raw vary.
	 * @param string $buffer      This render, which showed the change.
	 * @param string $filename    The build serving this vary.
	 * @return bool Whether a sync replaces the rebuild; false leaves the caller to rebuild.
	 */
	private function _queue_sync( $request_url, $url_tag, $vary, $buffer, $filename ) {
		$pages = $this->cls( 'FPO_Pages' );
		$fp    = $pages->load_fingerprint( $url_tag, $vary );
		if ( ! $fp || '' === $fp['base'] ) {
			return false;
		}
		// A PHP patch of another request replaced the build this one read: its file is only kept a short while (FPO_Pages::shorten_grace()).
		if ( $filename !== $this->cls( 'Data' )->load_url_file( $url_tag, $vary, 'fpo' ) ) {
			return self::_bail( 'sync: the build was replaced meanwhile, rebuilding instead [url] ' . $url_tag );
		}
		// QUIC.cloud sees no change in a sheet edited under the same URL and would keep the old used CSS: the result gets its new rules in PHP (_patch_synced_sheets()).
		// A sheet whose change cannot be patched is rebuilt.
		$base    = FPO_Pages::unpack_base( $fp['base'] );
		$patched = $this->_sheets['changed'] ? $this->_sheets_patchable( $this->_sheets['changed'], $base, $buffer, $filename, $url_tag, $vary ) : [];
		if ( null === $patched ) {
			return self::_bail( 'sync: a stylesheet changed under the same URL, rebuilding instead' . self::_more( ': ' . implode( ', ', array_slice( $this->_sheets['changed'], 0, 3 ) ) ) );
		}
		// Undo a `?ver=` bump over an unchanged or patched file and proven next-gen copies, so the URLs match the build's; else QUIC.cloud refuses the sync.
		$now = FPO_Sync::align_images( $base, FPO_Sync::align_stylesheets( $base, $buffer, $this->_sheets['allow'], $patched ) );
		if ( ! $pages->save_sync( $url_tag, $vary, $fp['base'], $now, $filename, $this->_sheets['same'], self::_render_nonces() ) ) {
			return self::_bail( '❌ Sync snapshot not saved, rebuilding instead [url] ' . $url_tag );
		}

		if ( $this->_queue_vary( $request_url, $url_tag, $vary, false, '', 'sync', $pages->check_what( $url_tag, $vary ) ) ) {
			self::debug( 'Sync queued [url] ' . $url_tag );
		}
		$pages->note_check( $url_tag, $vary, 'sync' );
		// Counted by the request that takes the build out of service: a second one rendering at the same moment finds none left.
		if ( $pages->expire_vary( $url_tag, $vary ) ) {
			$pages->note_change( $url_tag, $vary );
		}

		return true;
	}

	/**
	 * Builder stylesheets changed under their URL that a synced result can get in PHP: each has a copy, and its change can be patched (FPO_Sync::sheet_patch()).
	 *
	 * @since 7.9.6
	 * @param array  $changed  sheet_changes() `changed`: URL paths, or a line whose path cannot be read.
	 * @param string $base     The render the build matches.
	 * @param string $buffer   This render.
	 * @param string $filename The build serving this vary.
	 * @param string $url_tag  Page identity.
	 * @param string $vary     Raw vary.
	 * @return array|null The URL paths; null when any of them only a rebuild can bring in.
	 */
	private function _sheets_patchable( $changed, $base, $buffer, $filename, $url_tag, $vary ) {
		$html = File::read( LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( 'fpo' ) . $filename . '.html' );
		$kept = $this->cls( 'FPO_Pages' )->load_sheet_copies( $url_tag, $vary, '' );
		$set  = $html ? FPO_Sync::rule_context( $base, $buffer, $html ) : null;
		foreach ( $changed as $path ) {
			$copy = isset( $kept['packed'][ $path ] ) ? FPO_Pages::unpack_sheet( $kept['packed'][ $path ] ) : null;
			$id   = FPO_Sync::sheet_id( $path );
			if ( null === $set || null === $copy || ! preg_match( '~#([0-9a-f]{32})$~', $id, $m ) || null === FPO_Sync::sheet_patch( $path, $copy, $m[1], $set ) ) {
				return null;
			}
		}
		return array_values( $changed );
	}

	/**
	 * Send kept UCSS/CCSS/VPI only when a fingerprint proves the design unchanged; a different design clears them.
	 *
	 * @since 7.9.5
	 * @param string $buffer  This render.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return bool
	 */
	private function _same_design( $buffer, $url_tag, $vary ) {
		if ( isset( $this->load_queue( 'fpo' )[ FPO_Pages::queue_key( $url_tag, $vary ) ] ) ) {
			return false;
		}

		$pages = $this->cls( 'FPO_Pages' );
		$old   = $pages->load_fingerprint( $url_tag, $vary );
		if ( ! $old ) {
			return self::_skip( 'Kept UCSS/CCSS/VPI not sent: no fingerprint to compare with' );
		}
		$now = '' !== (string) $buffer ? FPO_Sync::fingerprint( $buffer ) : null;
		if ( ! $now ) {
			return false;
		}
		if ( $old['design'] !== $now['design'] ) {
			// Changed while the page had no build: no build to expire, but they no longer fit.
			$pages->clear_kept( $url_tag );
			$pages->drop_fingerprint( $url_tag, $vary );
			return false;
		}

		self::debug2( 'Kept UCSS/CCSS/VPI reused: same design' );
		return true;
	}

	/**
	 * Queue this request's vary of a page for a build. A vary already queued keeps its request (QUIC.cloud may be building it), unless a sync or a nonce rebuild takes it over.
	 *
	 * @since 7.9.5
	 * @param string $request_url Request URL.
	 * @param string $url_tag     Page identity.
	 * @param string $vary        Raw vary.
	 * @param bool   $reuse       Send the page's UCSS, CCSS and VPI with the request: its design has not changed since they were made.
	 * @param string $buffer      This request's render, kept as the render the build is compared with (_save_con()) until the request is sent; empty when there is none.
	 * @param string $why         Why it is queued, an FPO_Pages::CAUSES value kept with its build; `sync` asks QUIC.cloud to carry a page change into the build.
	 * @param string $why_detail  The change behind it, when there is one.
	 * @return bool Whether the vary is queued.
	 */
	private function _queue_vary( $request_url, $url_tag, $vary, $reuse, $buffer, $why, $why_detail = '' ) {
		if ( ! self::_can_queue() ) {
			return false;
		}

		$queue_k      = FPO_Pages::queue_key( $url_tag, $vary );
		$item         = [
			'url'        => apply_filters( 'litespeed_fpo_url', $request_url ),
			'is_mobile'  => $this->_separate_mobile(),
			// The setting's format, not the browser's: '' means no image work.
			'is_nextgen' => $this->cls( 'Media' )->webp_support( true ),
			'vary'       => $vary,
			'url_tag'    => $url_tag,
			'reuse'      => $reuse ? 1 : 0,
			'sync'       => 'sync' === $why ? 1 : 0,
			'queued_at'  => time(),
			'why'        => $why,
			'why_detail' => mb_substr( (string) $why_detail, 0, 200, 'UTF-8' ),
			// Kept by a new row only: a queued row keeps the keys of the request that added it.
			'normal'     => $this->_normal_keys(),
		];
		$this->_queue = $this->load_queue( 'fpo' );
		$before       = $this->_queue;
		$row          = $before[ $queue_k ] ?? null;
		if ( null === $row ) {
			if ( ! $this->_enqueue( $queue_k, $item, $request_url ) ) {
				return false;
			}
		} elseif ( $item['sync'] ) {
			// A sync (never with reuse) replaces its request: a result QUIC.cloud was asked for before is not waited for.
			foreach ( [ 'reuse', 'sync', 'why', 'why_detail' ] as $key ) {
				$this->_queue[ $queue_k ][ $key ] = $item[ $key ];
			}
			unset( $this->_queue[ $queue_k ]['try_later'] );
		} elseif ( 'nonce' === $why ) {
			// The queued build is the one that refreshes the nonces.
			$this->_queue[ $queue_k ]['why'] = 'nonce';
		}
		// The other device's vary too: with a new or changed request, and on a design change (its builds expired with this one's).
		if ( $this->_queue[ $queue_k ] !== $row || 'design' === $why ) {
			$this->cls( 'FPO_Pages' )->add_varies( $this->_queue, $item, $this->_max_queue_size() );
		}
		// A queued vary is asked for again by every uncached render: the queue is saved only when this one changed it.
		if ( $this->_queue !== $before ) {
			// Not saved is not queued: a caller must not expire the build for it.
			if ( ! $this->save_queue( 'fpo', $this->_queue ) ) {
				return false;
			}
			$did = null === $row ? 'Added' : ( $this->_queue[ $queue_k ] !== $row ? 'Updated' : 'Added the other device of' );
			self::debug( $did . ' FPO queue item [why] ' . $why . ' [request] ' . substr( hash( 'sha256', $queue_k ), 0, 12 ) );
		}
		// Not once sent: a change made since then is not in the build, and must show as a change on the next render.
		// A mark an hour old is left from a run that died: QUIC.cloud is not building from it. One answered with try_later is waited for, however long.
		$sent = (int) ( $this->_queue[ $queue_k ]['sent'] ?? 0 );
		if ( '' !== (string) $buffer && ( ! $sent || ( time() - $sent > HOUR_IN_SECONDS && empty( $this->_queue[ $queue_k ]['try_later'] ) ) ) ) {
			$this->cls( 'FPO_Pages' )->save_queued_render( $url_tag, $vary, $buffer );
		}

		return true;
	}

	/**
	 * The keys the normal UCSS, CCSS and VPI read this request's page under, for _write_css() and the VPI post: only this request's WordPress query knows them, not the cron run.
	 *
	 * @since 7.9.5
	 * @return array `ucss` and `ccss` url tags (`ucss` '' when UCSS URI Excludes hit the page), `varies`, `post_id`.
	 */
	private function _normal_keys() {
		// The URL the visitor asked for, as Optimize gives it to UCSS: not the fixed URL of the 404 build.
		$request_url = Utility::request_url();
		$vary        = $this->cls( 'Vary' );

		return [
			'ucss'    => $this->cls( 'UCSS' )->excluded( $request_url ) ? '' : UCSS::get_url_tag( $request_url ),
			'ccss'    => $this->cls( 'CSS' )->gen_ccss_file_tag( $request_url ),
			// A guest request's vary, and a returning visitor's under Guest Mode: one vary when Guest Mode is off.
			'varies'  => array_values( array_unique( [ $vary->finalize_full_varies( true ), $vary->finalize_full_varies( false, true ) ] ) ),
			'post_id' => Metabox::query_post_id(),
		];
	}

	/**
	 * Whether this request may queue a page: a page view or a crawler's, not a cron request.
	 *
	 * @since 7.9.5
	 * @return bool
	 */
	private static function _can_queue() {
		// A cron request is not a page view: never queue its URL.
		if ( wp_doing_cron() ) {
			return self::_skip( 'Queue bypassed: doing cron' );
		}

		return true;
	}

	/**
	 * The queue size limit, for code queueing varies outside this class.
	 *
	 * @since 7.9.5
	 * @return int
	 */
	public function max_queue_size() {
		return $this->_max_queue_size();
	}

	/**
	 * Whether this request is QUIC.cloud's FPO page fetch: never cached (Control::output()) and never served or compared by FPO (_bypass_reason()).
	 * Signed with the WPAPI key (Cloud::verify_fpo_fetch()). Until QUIC.cloud sends the signature, a `qcbot` UA with no `X-QC-FPO-Sig` header still counts with QUIC.cloud CDN off, where such requests were never cached.
	 *
	 * @since 7.9.5
	 * @return bool
	 */
	public static function is_qc_fetch() {
		static $is_qc_fetch = null;
		if ( null === $is_qc_fetch ) {
			$conf = Conf::cls();
			if ( ! $conf->conf( self::O_FPO ) || ( defined( 'LITESPEED_DISABLE_ALL' ) && LITESPEED_DISABLE_ALL ) ) {
				$is_qc_fetch = false;
			} elseif ( isset( $_SERVER['HTTP_X_QC_FPO_SIG'] ) ) {
				$is_qc_fetch = Cloud::cls()->verify_fpo_fetch();
				self::debug( $is_qc_fetch ? '🔒 QC fetch: signed' : 'QC fetch signature refused: treated as a visitor' );
			} elseif ( self::_is_qcbot() ) {
				$is_qc_fetch = ! $conf->conf( self::O_CDN_QUIC );
				self::debug( $is_qc_fetch ? 'QC fetch: qcbot UA without signature (QUIC.cloud CDN off)' : 'qcbot UA without signature, QUIC.cloud CDN on: treated as a visitor' );
			} else {
				$is_qc_fetch = false;
			}
		}
		return $is_qc_fetch;
	}

	/**
	 * Whether this request is QUIC.cloud's own fetcher (`qcbot/1.0`).
	 *
	 * @since 7.9.5
	 * @return bool
	 */
	private static function _is_qcbot() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) && false !== stripos( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ), 'qcbot' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Bring a build in step with this render of its page, compared with the fingerprint of the render the build matches.
	 * A design change, or a content change PHP cannot patch, goes to QUIC.cloud from the render that shows it (_to_qc()).
	 *
	 * @since 7.9.5
	 * @param string $html    Stored FPO HTML.
	 * @param string $buffer  This render.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param bool   $rename  Whether Elementor element ids renamed since the build may be taken into it (_rename_ids()).
	 * @return string|false The HTML to serve; false when the page changed in a way only QUIC.cloud can carry into the build.
	 */
	private function _sync( $html, $buffer, $url_tag, $vary, $rename = true ) {
		$now = '' !== (string) $buffer ? FPO_Sync::fingerprint( $buffer ) : null;

		if ( ! $now ) {
			self::debug2( 'sync skipped: render not readable' );
			return $html;
		}
		// Elementor regenerated its CSS (an update, Regenerate CSS & Data): this render differs from the next ones, which are compared.
		if ( FPO_Sync::writes_builder_css( $buffer ) ) {
			self::debug( 'sync skipped: Elementor wrote its CSS during this render' );
			return $html;
		}

		$pages = $this->cls( 'FPO_Pages' );
		$old   = $pages->load_fingerprint( $url_tag, $vary );

		// No fingerprint yet (the build's first serve): this render becomes it.
		if ( ! $old ) {
			$now['base'] = FPO_Pages::pack_base( $buffer );
			$pages->save_fingerprint( $url_tag, $vary, $now, 0 );
			// This render is no build's: stylesheet copies left from another baseline would not be its CSS.
			$pages->drop_sheet_copies( $url_tag, $vary );
			// A check left open against a fingerprint of an older format has nothing to confirm against now.
			$pages->end_check( $url_tag, $vary );
			self::debug2( 'sync: fingerprint recorded' );
			return $html;
		}

		// The nonces of the render the build matches are not this render's.
		FPO_Sync::ignore_nonces( $old['nonces'] );

		// Elementor gave the elements new ids: compared, and patched, as if the build had them; anything else that changed still goes its own way.
		$orig           = $html;
		$this->_renamed = null;
		if ( $rename && $old['design'] !== $now['design'] && '' !== $old['base'] ) {
			list( $html, $old ) = $this->_rename_ids( $html, $buffer, $old, $url_tag, $vary );
		}

		$now        = $this->_same_sheets( $html, $buffer, $old, $now, $url_tag, $vary );
		$now['css'] = $old['css'];
		// A builder stylesheet changed under its URL and nothing else of the design: the build gets its new rules here.
		$css = $old['design'] !== $now['design'] ? $this->_css_patch( $html, $buffer, $old, $now, $url_tag, $vary ) : null;
		if ( null !== $css ) {
			list( $html, $now ) = $css;
		} elseif ( $old['design'] !== $now['design'] ) {
			// Nothing of the renamed state is kept for QUIC.cloud: compared again as stored.
			if ( $this->_renamed ) {
				return $this->_sync( $orig, $buffer, $url_tag, $vary, false );
			}
			$where = ( count( $old['lines'] ) - count( $now['lines'] ) ) . ' line(s) removed at the end';
			foreach ( $now['lines'] as $i => $hash ) {
				if ( ! isset( $old['lines'][ $i ] ) || $old['lines'][ $i ] !== $hash ) {
					$where = 'at line ' . $i . ': ' . mb_substr( $now['skel'][ $i ], 0, 300, 'UTF-8' );
					break;
				}
			}
			self::debug( 'sync: design changed' . self::_more( ' ' . $where ) );
			if ( defined( 'LSCWP_LOG' ) ) {
				foreach ( FPO_Sync::changed_sheets( $old['lines'], $now ) as $note ) {
					self::debug2( 'sync: stylesheet changed ' . $note );
				}
			}
			$this->_design_changed = true;
			return $this->_to_qc( $url_tag, $vary, 'design: ' . $where );
		}

		$changed = FPO_Sync::changed_item( $old['items'], $now['items'] );

		// Only per-render values differed (an image's id): the build as is, or as its stylesheet patch left it.
		if ( null === $changed ) {
			return null === $css && ! $this->_renamed ? $html : $this->_save_patch( $html, $buffer, $old, $now, $url_tag, $vary, null === $css ? 'ids' : 'css' );
		}

		self::debug( 'sync: content changed' . self::_more( ': ' . $changed ) );
		$patched = $this->_patch( $html, $buffer, $old, $now, $url_tag, $vary, $changed, null !== $css || $this->_renamed );
		if ( false !== $patched ) {
			return $patched;
		}
		if ( $this->_renamed ) {
			return $this->_sync( $orig, $buffer, $url_tag, $vary, false );
		}
		return $this->_to_qc( $url_tag, $vary, 'content: ' . $changed );
	}

	/**
	 * The build and its stored fingerprint with the element ids Elementor renamed since (FPO_Sync::id_renames()), and _renamed set to its stylesheet copies renamed alike.
	 * A sheet line of the fingerprint read as its copy is read as the renamed copy; the others keep their hash.
	 *
	 * @since 7.9.6
	 * @param string $html    Stored FPO HTML.
	 * @param string $buffer  This render.
	 * @param array  $old     Stored fingerprint.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return array [ $html, $old ], as given when no ids were renamed.
	 */
	private function _rename_ids( $html, $buffer, $old, $url_tag, $vary ) {
		$base = FPO_Pages::unpack_base( $old['base'] );
		$map  = FPO_Sync::id_renames( $base, $buffer );
		$base = $map ? FPO_Sync::rename_ids( $base, $map ) : '';
		$fp   = '' === $base ? null : FPO_Sync::fingerprint( $base );
		if ( ! $fp || count( $fp['lines'] ) !== count( $old['lines'] ) ) {
			return [ $html, $old ];
		}

		$kept    = $this->cls( 'FPO_Pages' )->load_sheet_copies( $url_tag, $vary, '' );
		$renamed = [ 'md5' => [], 'packed' => [], 'known' => [], 'map' => $map ];
		foreach ( $kept['packed'] as $path => $packed ) {
			$css = FPO_Pages::unpack_sheet( $packed );
			if ( null === $css ) {
				return [ $html, $old ];
			}
			$css                        = FPO_Sync::rename_ids( $css, $map );
			$renamed['md5'][ $path ]    = md5( $css );
			$renamed['packed'][ $path ] = FPO_Pages::pack_base( $css );
		}
		foreach ( $fp['skel'] as $i => $line ) {
			if ( $fp['lines'][ $i ] === $old['lines'][ $i ] || ! preg_match( FPO_Sync::RE_SHEET_LINE, $line, $m ) ) {
				continue;
			}
			if ( isset( $renamed['md5'][ $m[1] ] ) && substr( md5( substr( $line, 0, -32 ) . $kept['md5'][ $m[1] ] ), 0, 8 ) === $old['lines'][ $i ] ) {
				$fp['skel'][ $i ]  = substr( $line, 0, -32 ) . $renamed['md5'][ $m[1] ];
				$fp['lines'][ $i ] = substr( md5( $fp['skel'][ $i ] ), 0, 8 );
			} else {
				// Its stored hash, not this file: a sheet patched since compares as changed, so its patch is made again.
				$fp['skel'][ $i ]  = $old['lines'][ $i ];
				$fp['lines'][ $i ] = $old['lines'][ $i ];
			}
		}

		$this->_renamed = $renamed;
		self::debug( 'sync: Elementor element ids renamed since the build: ' . count( $map ) );
		$old = array_merge( $old, [ 'design' => md5( implode( "\n", $fp['skel'] ) ), 'lines' => $fp['lines'], 'items' => $fp['items'], 'base' => FPO_Pages::pack_base( $base ) ] );
		return [ FPO_Sync::rename_ids( $html, $map ), $old ];
	}

	/**
	 * This render's fingerprint, with each builder stylesheet whose change styles nothing on the page read as its stored copy.
	 * Also notes local stylesheets changed under the same URL, which QUIC.cloud cannot see (_queue_sync() rebuilds those it cannot patch).
	 *
	 * @since 7.9.5
	 * @param string $html    Stored FPO HTML.
	 * @param string $buffer  This render.
	 * @param array  $old     Stored fingerprint.
	 * @param array  $now     This render's fingerprint.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return array $now, its unchanged sheets read as their copies.
	 */
	private function _same_sheets( $html, $buffer, $old, $now, $url_tag, $vary ) {
		$same = [];
		// Needs the build's render (`base`); a fingerprint without one compares no rules.
		if ( $old['design'] !== $now['design'] && '' !== $old['base'] ) {
			$pages = $this->cls( 'FPO_Pages' );
			$build = md5( $html );
			$kept  = $this->_renamed ?? $pages->load_sheet_copies( $url_tag, $vary, $build );
			if ( $kept['md5'] ) {
				$known = $kept['known'];
				$notes = defined( 'LSCWP_LOG' ) ? [] : null;
				$same  = FPO_Sync::same_sheets(
					$now,
					$kept['md5'],
					function ( $path ) use ( $kept ) {
						return FPO_Pages::unpack_sheet( $kept['packed'][ $path ] );
					},
					function () use ( $html, $buffer, $old ) {
						return FPO_Sync::rule_context( FPO_Pages::unpack_base( $old['base'] ), $buffer, $html );
					},
					$known,
					$notes
				);
				if ( $known !== $kept['known'] ) {
					$pages->save_sheet_verdicts( $url_tag, $vary, $build, $known );
				}
				foreach ( (array) $notes as $note ) {
					self::debug2( 'sync: builder stylesheet rules ' . $note );
				}
			}
		}

		$now           = FPO_Sync::with_sheets( $now, $same );
		$this->_sheets = FPO_Sync::sheet_changes( $old['lines'], $now, $same ) + [ 'same' => $same ];
		return $now;
	}

	/**
	 * Bring builder stylesheets changed under their URL into the build in PHP, when nothing else of the design changed.
	 * Each sheet's patch is its new rules since the copy the build was cut from (FPO_Sync::sheet_patch()), written after the build's own CSS.
	 *
	 * @since 7.9.6
	 * @param string $html    Stored FPO HTML.
	 * @param string $buffer  This render.
	 * @param array  $old     Stored fingerprint.
	 * @param array  $now     This render's fingerprint, after _same_sheets().
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return array|null [ patched HTML, $now with the patched sheets in `css` ]; null when only QUIC.cloud can bring the change in.
	 */
	private function _css_patch( $html, $buffer, $old, $now, $url_tag, $vary ) {
		if ( count( $old['lines'] ) !== count( $now['lines'] ) || '' === $old['base'] ) {
			return null;
		}
		$kept  = $this->_renamed ?? $this->cls( 'FPO_Pages' )->load_sheet_copies( $url_tag, $vary, md5( $html ) );
		$set   = null;
		$paths = [];
		foreach ( $now['lines'] as $i => $hash ) {
			if ( $old['lines'][ $i ] === $hash ) {
				continue;
			}
			// Only a builder sheet's line, which was the same sheet before: as its copy, or as a file patched in since.
			if ( ! preg_match( FPO_Sync::RE_SHEET_LINE, $now['skel'][ $i ], $m ) || ! isset( $kept['md5'][ $m[1] ] )
				|| ( substr( md5( substr( $now['skel'][ $i ], 0, -32 ) . $kept['md5'][ $m[1] ] ), 0, 8 ) !== $old['lines'][ $i ] && ! in_array( $m[1], $old['css'], true ) ) ) {
				return null;
			}
			$set   = $set ?? FPO_Sync::rule_context( FPO_Pages::unpack_base( $old['base'] ), $buffer, $html );
			$copy  = FPO_Pages::unpack_sheet( $kept['packed'][ $m[1] ] );
			$rules = null === $set || null === $copy ? null : FPO_Sync::sheet_patch( $m[1], $copy, $m[2], $set );
			$html  = null === $rules ? null : FPO_Sync::put_sheet_patch( $html, $m[1], $rules );
			if ( null === $html ) {
				self::debug( 'sync: a builder stylesheet change only QUIC.cloud can bring in: ' . $m[1] );
				return null;
			}
			$paths[] = $m[1];
		}
		if ( ! $paths ) {
			return null;
		}
		$now['css'] = array_values( array_unique( array_merge( $old['css'], $paths ) ) );
		self::debug( 'sync: builder stylesheets written in PHP: ' . implode( ', ', $paths ) );
		return [ $html, $now ];
	}

	/**
	 * Write a content-only change into the stored build: the patched HTML becomes the vary's build, this render its fingerprint.
	 *
	 * @since 7.9.5
	 * @param string $html    Stored FPO HTML.
	 * @param string $buffer  This render.
	 * @param array  $old     Stored fingerprint.
	 * @param array  $now     This render's fingerprint.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $changed The first changed item, for the check list.
	 * @param bool   $sheets  Whether $html carries a stylesheet patch of this request (_css_patch()), to store even with no content to write.
	 * @return string|false The HTML to serve, or false when the change cannot be placed: it goes the QUIC.cloud way.
	 */
	private function _patch( $html, $buffer, $old, $now, $url_tag, $vary, $changed, $sheets = false ) {
		$patched = FPO_Sync::patch( $html, $old['items'], $now['items'], \Closure::fromCallable( [ $this, '_nextgen_img' ] ) );

		if ( false === $patched ) {
			return self::_bail( 'sync: a content change could not be placed in the FPO HTML' . self::_more( ': ' . FPO_Sync::$why ) );
		}
		// Only per-render values differed: nothing to store.
		if ( $patched === $html && ! $sheets ) {
			return $html;
		}
		return $this->_save_patch( $patched, $buffer, $old, $now, $url_tag, $vary, 'content: ' . $changed );
	}

	/**
	 * Store a build patched in PHP as the vary's build, this render as its fingerprint.
	 *
	 * @since 7.9.6
	 * @param string $patched Patched FPO HTML.
	 * @param string $buffer  This render.
	 * @param array  $old     Stored fingerprint.
	 * @param array  $now     This render's fingerprint.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $detail  What was patched (`content: …`, `css`), for the build's manifest.
	 * @return string|false The HTML to serve; false when it cannot be stored: it goes the QUIC.cloud way.
	 */
	private function _save_patch( $patched, $buffer, $old, $now, $url_tag, $vary, $detail ) {
		// Stored with the assets of the build it was patched from. No purge: this request serves it.
		$pages = $this->cls( 'FPO_Pages' );
		$md5   = md5( $patched );
		$file  = LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( 'fpo' ) . $md5 . '.html';
		if ( ! File::save_atomic( $file, $patched ) ) {
			return self::_bail( '❌ Failed to save patched build [file] ' . $file );
		}
		$data     = $this->cls( 'Data' );
		$replaced = (string) $data->load_url_file( $url_tag, $vary, 'fpo' );
		$assets   = $pages->load_assets( $replaced );
		// The old build's nonce map, for the values the patch kept; the ones this render wrote are in the current tick, so this request's serve adds them (_fresh_nonces()).
		if ( ! $assets || ! $pages->save_assets( $md5, array_merge( $assets, [ 'action' => 'synced_plugin', 'cause' => 'patch', 'detail' => $detail, 'nonce_map' => FPO_Pages::nonces_in( $assets['nonce_map'], $patched ) ] ) ) ) {
			return self::_bail( '❌ No asset manifest for the patched build [file] ' . $file );
		}
		$groups = FPO_Pages::vary_groups( $vary );
		$data->save_url( $url_tag, $vary, 'fpo', $md5, dirname( $file ), $groups['mobile'], $groups['nextgen'] );

		$patches     = (int) $old['patches'] + 1;
		$now['base'] = FPO_Pages::pack_base( $buffer );
		$pages->save_fingerprint( $url_tag, $vary, $now, $patches );
		// The copies the build was cut from, and the UCSS and CCSS served with it, with its renamed element ids.
		if ( $this->_renamed ) {
			$pages->save_sheet_copies( $url_tag, $vary, $this->_renamed['packed'] );
			$this->_rename_css( $url_tag, $vary, $this->_renamed['map'], $groups );
		}
		// The build a patch replaces is no sync's source, and the patched build keeps its JS, CSS and images: not a rebuilt build's grace period.
		$pages->shorten_grace( $url_tag, $vary, $replaced );
		$pages->end_check( $url_tag, $vary, 'synced_plugin' );

		self::debug( 'sync: ' . strtok( $detail, ':' ) . ' updated in PHP [patches] ' . $patches );

		return $patched;
	}

	/**
	 * Rename element ids in the UCSS and CCSS stored for this page (_write_css()): under FPO's key and the keys the normal services read, each file that names one.
	 *
	 * @since 7.9.6
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param array  $map     Old id => new id.
	 * @param array  $groups  FPO_Pages::vary_groups() of the vary.
	 */
	private function _rename_css( $url_tag, $vary, $map, $groups ) {
		$normal = $this->_normal_keys();
		// Also the vary this request's own CSS is read under (CSS::_ccss()).
		$varies = array_unique( array_merge( $normal['varies'], [ $this->cls( 'Vary' )->finalize_full_varies() ] ) );
		foreach ( [ 'ucss', 'ccss' ] as $type ) {
			$keys = [ [ $url_tag, $vary ] ];
			foreach ( '' !== $normal[ $type ] ? $varies : [] as $normal_vary ) {
				$keys[] = [ $normal[ $type ], $normal_vary ];
			}
			foreach ( $keys as $key ) {
				$file = $this->cls( 'Data' )->load_url_file( $key[0], $key[1], $type );
				$css  = $file ? (string) File::read( LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( $type ) . $file . '.css' ) : '';
				$new  = '' === $css ? '' : FPO_Sync::rename_ids( $css, $map );
				if ( $new !== $css && ! $this->_save_css_con( $type, $new, $key[0], $key[1], FPO_Pages::queue_key( $key[0], $key[1] ), $groups['mobile'], $groups['nextgen'] ) ) {
					self::debug( '❌ ' . $type . ' with renamed element ids not saved [key] ' . $key[0] );
				}
			}
		}
	}

	/**
	 * A page change that goes to QUIC.cloud: note what changed, for the request serve() queues.
	 * The request is queued by the render that needs it, as with CCSS and UCSS.
	 *
	 * @since 7.9.5
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @param string $what    The change, for the FPO page's list of checks.
	 * @return false As _sync() returns it.
	 */
	private function _to_qc( $url_tag, $vary, $what ) {
		// A cron request queues nothing, so there is no check to note.
		if ( ! self::_can_queue() ) {
			return false;
		}

		// A page that renders differently on every visit would go to QUIC.cloud on each one: past the limit its vary waits, served without FPO.
		$pages = $this->cls( 'FPO_Pages' );
		$until = $pages->paused( $url_tag, $vary );
		if ( $until ) {
			$this->_paused = $until;
			self::debug( 'sync: paused, the page changed too often; not sent to QUIC.cloud before ' . gmdate( 'Y-m-d H:i:s', $until ) . ' UTC [url] ' . $url_tag );
			return false;
		}
		$pages->note_check( $url_tag, $vary, 'sync', $what );

		return false;
	}

	/**
	 * An `<img>` of this render as a patched build links it: next-gen where the file exists.
	 *
	 * @since 7.9.5
	 * @param string $tag `<img>` tag.
	 * @return string
	 */
	private function _nextgen_img( $tag ) {
		$media = $this->cls( 'Media' );
		$attrs = FPO_Sync::attrs( $tag );

		foreach ( FPO_Sync::IMG_URL_ATTRS as $name ) {
			if ( ! empty( $attrs[ $name ] ) && 0 !== strpos( $attrs[ $name ], 'data:' ) ) {
				$new = FPO_Sync::set_attr( $tag, $name, $media->webp_url( $attrs[ $name ] ) );
				$tag = false === $new ? $tag : $new;
			}
		}
		foreach ( [ 'srcset', 'data-srcset' ] as $name ) {
			if ( empty( $attrs[ $name ] ) ) {
				continue;
			}
			$srcs = [];
			foreach ( explode( ',', $attrs[ $name ] ) as $src ) {
				$parts  = preg_split( '~\s+~', trim( $src ), 2 );
				$srcs[] = $media->webp_url( $parts[0] ) . ( isset( $parts[1] ) ? ' ' . $parts[1] : '' );
			}
			$new = FPO_Sync::set_attr( $tag, $name, implode( ', ', $srcs ) );
			$tag = false === $new ? $tag : $new;
		}

		return $tag;
	}

	/**
	 * Every file the build's manifest lists still exists; a missing one costs a rebuild instead of a broken page.
	 *
	 * @since 7.9.5
	 * @param string $filename Build HTML filename, without extension.
	 * @return bool
	 */
	private function _assets_intact( $filename ) {
		$assets = $this->cls( 'FPO_Pages' )->load_assets( $filename );
		if ( ! $assets ) {
			return self::_bail( 'serve() bypassed: no asset manifest for ' . $filename );
		}

		$dir = LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( 'fpo' );
		foreach ( [ $assets['js'], $assets['css'] ] as $file ) {
			if ( $file && ! file_exists( $dir . $file ) ) {
				return self::_bail( 'serve() bypassed: missing ' . $dir . $file );
			}
		}

		// The images this build saved beside their originals; those the site had already optimized are only linked, not listed.
		foreach ( $assets['imgs'] as $img ) {
			if ( ! file_exists( $img ) ) {
				return self::_bail( 'serve() bypassed: image missing ' . $img );
			}
		}

		return true;
	}

	/**
	 * Download and save optimized images locally.
	 *
	 * Each image entry has src and any requested ori/webp/avif artifact.
	 * Optimized images are saved beside their WordPress image targets.
	 *
	 * @since 7.9.5
	 *
	 * @param array $imgs Array of image optimization data.
	 * @return array|false `saved` next-gen paths, `restore` [ src => formats without a file ], `count` images saved; false when a fetch or digest check failed.
	 */
	private function _save_imgs( $imgs ) {
		if ( ! is_array( $imgs ) ) {
			return false;
		}

		$hooks        = [
			'ori'  => 'litespeed_img_pull_ori',
			'webp' => 'litespeed_img_pull_webp',
			'avif' => 'litespeed_img_pull_avif',
		];
		$types        = [ 'webp', 'avif' ];
		$optm_ori     = (bool) $this->conf( self::O_IMG_OPTM_ORI );
		$preserve_ori = $optm_ori && ! $this->conf( self::O_IMG_OPTM_RM_BKUP );
		if ( $optm_ori ) {
			$types[] = 'ori';
		}

		$out = [ 'saved' => [], 'restore' => [], 'count' => 0 ];
		foreach ( $imgs as $img ) {
			if ( ! is_array( $img ) ) {
				return false;
			}
			$src = ! empty( $img['src'] ) && is_string( $img['src'] ) && 2048 >= strlen( $img['src'] ) ? $img['src'] : '';

			$artifacts = [];
			foreach ( $types as $type ) {
				$url_key    = $type . '_url';
				$digest_key = $type . '_sha256';
				if ( empty( $img[ $url_key ] ) ) {
					continue;
				}
				$url = Img::normalize_cloud_url( $img[ $url_key ] );
				if (
					! $url || empty( $img[ $digest_key ] ) || ! is_string( $img[ $digest_key ] ) || ! preg_match( '/^[a-f0-9]{64}$/iD', $img[ $digest_key ] )
				) {
					return false;
				}
				$artifacts[ $type ] = [
					'url'    => $url,
					'digest' => strtolower( $img[ $digest_key ] ),
				];
			}

			// An entry skipped for want of an artifact URL or a WordPress target has its links put back on the original.
			if ( empty( $artifacts ) ) {
				if ( $src ) {
					self::debug2( 'Skip FPO image entry without an artifact URL; linked back to the original.' );
					$out['restore'][ $src ] = [ 'webp', 'avif' ];
				}
				continue;
			}
			if ( ! $src ) {
				self::debug2( 'Skip FPO image entry without a usable local source.' );
				continue;
			}
			$local = $this->_image_target( $img );
			if ( ! $local ) {
				self::debug2( 'Skip FPO image entry without a WordPress image target; linked back to the original.' );
				$out['restore'][ $src ] = [ 'webp', 'avif' ];
				continue;
			}
			list( $local_path, $local_root, $row ) = $local;

			$published = [];
			foreach ( $artifacts as $type => $artifact ) {
				$target = 'ori' === $type ? $local_path : $local_path . '.' . $type;
				$res    = Img::save( $artifact['url'], $target, $artifact['digest'], 'sha256', $type, $local_root, 'ori' === $type && $preserve_ori );
				if ( is_wp_error( $res ) ) {
					// Log the URL without its query string: it may carry a token.
					$parts  = wp_parse_url( $artifact['url'] );
					$label  = $parts['host'] . ( ! empty( $parts['path'] ) ? $parts['path'] : '/' );
					$detail = $res->get_error_data();
					self::debug( '❌ Failed to save img [url] ' . $label . ' [error] ' . $res->get_error_code() . ( '' !== (string) $detail ? ':' . $detail : '' ) );
					return false;
				}
				$published[ $type ] = $target;
			}
			++$out['count'];
			$out['saved'] = array_merge( $out['saved'], array_values( array_diff_key( $published, [ 'ori' => 1 ] ) ) );
			// A format the service sent no URL for has no file beside the original.
			$unsaved = array_values( array_diff( [ 'webp', 'avif' ], array_keys( $published ) ) );
			if ( $unsaved ) {
				$out['restore'][ $src ] = $unsaved;
			}
			if ( $row ) {
				foreach ( $hooks as $type => $hook ) {
					if ( isset( $published[ $type ] ) ) {
						do_action( $hook, $row, $published[ $type ] );
					}
				}
			}
		}

		return $out;
	}

	/**
	 * The optimized image sizes for the payload; the crop flag decides the sub-size file name WordPress wrote. Short keys: the list goes with every request.
	 *
	 * @since 7.9.5
	 * @return array List of `[ 'n' => name, 'w' => width, 'h' => height, 'c' => crop ]`.
	 */
	public function _img_sizes() {
		static $sizes = null;
		if ( null !== $sizes ) {
			return $sizes;
		}

		// Image Optimization's skip list, through the same filter Img_Optm reads it with.
		$skipped = apply_filters( 'litespeed_imgoptm_sizes_skipped', $this->conf( self::O_IMG_OPTM_SIZES_SKIPPED ) );
		$skipped = is_array( $skipped ) ? $skipped : [];

		$sizes = [];
		foreach ( $this->cls( 'Media' )->get_image_sizes() as $name => $size ) {
			$width  = (int) ( $size['width'] ?? 0 );
			$height = (int) ( $size['height'] ?? 0 );
			// No box: no file (and hidden from the settings by Utility::prepare_image_sizes_array()).
			if ( in_array( $name, $skipped, true ) || ( ! $width && ! $height ) ) {
				continue;
			}

			// Crop as WordPress keeps it: false, true or an anchor pair (a JSON list: a sparse array would encode as an object); any other array reads as true.
			$crop    = $size['crop'] ?? false;
			$anchor  = is_array( $crop ) ? array_values( $crop ) : [];
			$sizes[] = [
				'n' => (string) $name,
				'w' => $width,
				'h' => $height,
				'c' => 2 === count( $anchor ) && is_string( $anchor[0] ) && is_string( $anchor[1] ) ? $anchor : ! empty( $crop ),
			];
		}

		self::debug2( 'img_sizes ' . count( $sizes ) . ' optimized size(s), ' . count( $skipped ) . ' skipped' );

		return $sizes;
	}

	/**
	 * Fetch the body of a JS or CSS sidecar the FPO service links, held to the rules the images are:
	 * an https QUIC.cloud URL (Img::normalize_cloud_url), no redirects, the same size bound, and the SHA-256 the service sent for it.
	 *
	 * @since 7.9.5
	 * @param string $url    Remote URL.
	 * @param mixed  $sha256 Hex SHA-256 of the body, or '' when the service sent none.
	 * @return string|false Body on success, false when refused or not verified.
	 */
	private function _fetch_con( $url, $sha256 ) {
		$url = Img::normalize_cloud_url( $url );
		if ( ! $url ) {
			return self::_bail( '❌ Refused sidecar URL: not an https QUIC.cloud artifact' );
		}
		// Logged without its query string: it may carry a token.
		$parts = wp_parse_url( $url );
		$label = $parts['host'] . ( ! empty( $parts['path'] ) ? $parts['path'] : '/' );

		$response = wp_safe_remote_get( $url, [ 'timeout' => 60, 'redirection' => 0, 'limit_response_size' => File::REMOTE_MAX_BYTES + 1 ] );
		if ( is_wp_error( $response ) ) {
			return self::_bail( 'Failed to fetch ' . $label . ': ' . $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		if ( 200 !== $code || ! $body || File::REMOTE_MAX_BYTES < strlen( $body ) ) {
			return self::_bail( 'Unusable response [code] ' . $code . ' [bytes] ' . strlen( (string) $body ) . ' [url] ' . $label );
		}

		// The JS bundle runs on every FPO page: refuse it, and the used CSS, without a digest.
		if ( '' === $sha256 ) {
			return self::_bail( '❌ Sidecar has no digest; refused [url] ' . $label );
		}
		if ( ! is_string( $sha256 ) || ! preg_match( '/^[a-f0-9]{64}$/iD', $sha256 ) || ! hash_equals( strtolower( $sha256 ), hash( 'sha256', $body ) ) ) {
			return self::_bail( '❌ Sidecar digest mismatch [url] ' . $label );
		}

		return $body;
	}

	/**
	 * Resolve an image to a local target and optional attachment hook context.
	 *
	 * @param array $img Cloud image entry.
	 * @return array|false `[ path, bound root, hook row ]`, or false.
	 */
	private function _image_target( $img ) {
		// `src` is relative to the site root; both resolvers below need an absolute URL.
		if ( '/' === substr( $img['src'], 0, 1 ) && '//' !== substr( $img['src'], 0, 2 ) ) {
			$img['src'] = home_url( $img['src'] );
		}

		$post_id = attachment_url_to_postid( $img['src'] );
		if ( 0 < $post_id ) {
			$uploads  = wp_upload_dir();
			$base     = ! empty( $uploads['basedir'] ) ? trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) : '';
			$attached = get_attached_file( $post_id, true );
			$attached = is_string( $attached ) ? wp_normalize_path( $attached ) : '';
			$url_path = wp_parse_url( $img['src'], PHP_URL_PATH );
			$filename = is_string( $url_path ) ? rawurldecode( basename( $url_path ) ) : '';
			if ( $base && 0 === strpos( $attached, $base ) && $filename ) {
				$dir   = dirname( substr( $attached, strlen( $base ) ) );
				$short = ( '.' === $dir ? '' : trailingslashit( $dir ) ) . $filename;
				$local = Img::normalize_cloud_path( $short ) === $short ? Img::local_file( apply_filters( 'litespeed_realpath', $base . $short ) ) : false;
				if ( $local && ( file_exists( $local[0] ) || $this->cls( 'Media' )->info( $short, $post_id ) ) ) {
					return [ $local[0], $local[1], (object) [ 'post_id' => $post_id, 'src' => $short ] ];
				}
			}
		}

		$local = Utility::is_internal_file( $img['src'] );
		$local = $local && ! empty( $local[0] ) ? Img::local_file( $local[0] ) : false;
		// Only into this site's uploads: never another subsite's files or a theme's.
		$uploads = wp_upload_dir();
		$root    = ! empty( $uploads['basedir'] ) ? File::bind_root( $uploads['basedir'] ) : false;
		// The main site's uploads hold every subsite's `sites/<id>/`.
		$subsite = is_multisite() && is_main_network() && is_main_site() && $local && $root && preg_match( '~^/sites/\d+/~', substr( $local[0], strlen( $root[0] ) ) );
		return $local && $root && $root[0] === $local[1][0] && ! $subsite ? [ $local[0], $local[1], false ] : false;
	}

	/**
	 * Save optimized HTML content.
	 *
	 * @param string $content    The optimized content.
	 * @param array  $assets     Files the HTML depends on, for its manifest (FPO_Pages::save_assets()).
	 * @param string $queue_k    The queue key.
	 * @param bool   $is_mobile  Whether is mobile.
	 * @param string $is_nextgen Next-gen image format ('webp', 'avif', or '').
	 * @param array  $v          Queue item.
	 * @param bool   $synced     Whether the result is a sync of the vary's build, not a build.
	 * @return bool
	 */
	private function _save_con( $content, $assets, $queue_k, $is_mobile, $is_nextgen, $v, $synced ) {
		$content = apply_filters( 'litespeed_fpo', $content, $queue_k );
		if ( ! is_string( $content ) ) {
			return false;
		}
		$content = File::remove_zero_space( $content );

		// The render the new build is compared with (below). A sync keeps the build's used CSS: builder stylesheets changed since get their new rules here (_queue_sync()).
		$pages                    = $this->cls( 'FPO_Pages' );
		list( $kept, $from_sync ) = $pages->kept_render( $v['url_tag'], $v['vary'], ! empty( $v['sync'] ) );
		if ( $synced && ! empty( $kept['fp']['skel'] ) ) {
			list( $content, $kept ) = $this->_patch_synced_sheets( $content, $kept, $v['url_tag'], $v['vary'] );
		}

		// Write to file
		$filecon_md5 = md5( $content );

		$filepath_prefix = $this->_build_filepath_prefix( 'fpo' );
		$static_file     = LITESPEED_STATIC_DIR . $filepath_prefix . $filecon_md5 . '.html';

		if ( ! File::save_atomic( $static_file, $content ) ) {
			return false;
		}

		// How and why it was made, for the list of optimized pages. A sync QUIC.cloud could not make comes back as a full build: rebuilt.
		$why              = isset( $v['why'] ) && in_array( $v['why'], FPO_Pages::CAUSES, true ) ? $v['why'] : 'visit';
		$assets['detail'] = (string) ( $v['why_detail'] ?? '' );
		$assets['action'] = $synced ? 'synced_qc' : ( in_array( $why, [ 'sync', 'design' ], true ) ? 'rebuilt' : 'generated' );
		$assets['cause']  = $synced ? 'sync' : ( 'sync' === $why ? 'sync_failed' : $why );
		// Built because the nonces could not be refreshed: serve() does not rebuild it for that again.
		if ( 'nonce' === $why ) {
			$assets['nonce_miss'] = 1;
		}
		// A sync holds its source build's nonces and the ones of the render it was queued with; a full build starts with none (its first serve finds them by tick).
		$map                 = $assets['nonce_map'] ?? [];
		$map                 = $synced ? array_replace( $map, $this->cls( 'FPO_Pages' )->sync_nonces( $v['url_tag'], $v['vary'] ) ) : $map;
		$assets['nonce_map'] = FPO_Pages::nonces_in( $map, $content );
		// Before the build goes live: _assets_intact() refuses a build without a manifest.
		if ( ! $this->cls( 'FPO_Pages' )->save_assets( $filecon_md5, $assets ) ) {
			return false;
		}

		$url_tag = $v['url_tag'];
		$vary    = $v['vary'];
		self::debug2( "Save URL to file [file] $static_file [vary] $vary" );

		$data = $this->cls( 'Data' );
		$data->save_url( $url_tag, $vary, 'fpo', $filecon_md5, dirname( $static_file ), $is_mobile, $is_nextgen );
		if ( $filecon_md5 !== $data->load_url_file( $url_tag, $vary, 'fpo' ) ) {
			return false;
		}

		// Record the render the new build is compared with, so a change made during the build shows on the next render.
		// QUIC.cloud's own read is not comparable with a visitor's render: use the one that showed the synced change, else the one the build was requested with.
		// A sync queued while this request was in flight is not in its result: that render is not used, and the change shows again on the next render.
		// The fingerprint taken with the render: one taken now would read today's stylesheets and miss a CSS change made during the build.
		$fp = $kept['fp'];
		if ( ! $fp ) {
			// Without either render, the build's first serve records its own.
			$pages->drop_fingerprint( $url_tag, $vary );
		} else {
			// A synced result keeps the build's stylesheet copies, so sheets whose change styled nothing read as those copies.
			if ( $synced && ! empty( $kept['same'] ) && isset( $fp['skel'] ) ) {
				$fp = FPO_Sync::with_sheets( $fp, $kept['same'] );
			} elseif ( ! empty( $kept['same'] ) && isset( $fp['skel'] ) ) {
				// A sync QUIC.cloud built in full takes new copies (below): the sheets the render read as their copies are read as their files again, else every render shows them changed.
				$fp = FPO_Sync::with_sheets( $fp, array_map( function ( $e ) {
					return [ 'from' => $e['to'], 'to' => $e['from'] ];
				}, $kept['same'] ) );
			}
			$fp['base'] = FPO_Pages::pack_base( $kept['render'] );
			$pages->save_fingerprint( $url_tag, $vary, $fp, 0 );
			// The builder stylesheets copied with that render become the build's copies when a real build is stored.
			if ( ! $synced ) {
				$pages->save_sheet_copies( $url_tag, $vary, $kept['css'] );
			}
			self::debug2( 'sync: fingerprint recorded from the render ' . ( $from_sync ? 'that showed the synced change' : 'the build was requested with' ) );
		}
		Purge::add( self::page_tag( $url_tag ), true );
		// Evict a copy cached before the FPO tag existed.
		$this->cls( 'Purge' )->purge_url( $v['url'], true, true );
		return true;
	}

	/**
	 * A synced result with the new rules of each builder stylesheet changed since its build was cut (FPO_Sync::sheet_patch()): QUIC.cloud's sync kept the build's used CSS.
	 * A sheet that cannot be patched now is read as its copy in the fingerprint, so the next render sees its change again and rebuilds.
	 *
	 * @since 7.9.6
	 * @param string $content Synced result.
	 * @param array  $kept    FPO_Pages::kept_render(): `fp` (with `skel`), `render`, `same`.
	 * @param string $url_tag Page identity.
	 * @param string $vary    Raw vary.
	 * @return array [ $content, $kept ]
	 */
	private function _patch_synced_sheets( $content, $kept, $url_tag, $vary ) {
		$copies = $this->cls( 'FPO_Pages' )->load_sheet_copies( $url_tag, $vary, '' );
		$set    = null;
		foreach ( $kept['fp']['skel'] as $line ) {
			if ( ! preg_match( FPO_Sync::RE_SHEET_LINE, $line, $m ) || ! isset( $copies['md5'][ $m[1] ] ) || $copies['md5'][ $m[1] ] === $m[2] || isset( $kept['same'][ $m[1] ] ) ) {
				continue;
			}
			$set   = $set ?? FPO_Sync::rule_context( $kept['render'], $kept['render'], $content );
			$copy  = FPO_Pages::unpack_sheet( $copies['packed'][ $m[1] ] );
			$rules = null === $set || null === $copy ? null : FPO_Sync::sheet_patch( $m[1], $copy, $m[2], $set );
			$html  = null === $rules ? null : FPO_Sync::put_sheet_patch( $content, $m[1], $rules );
			if ( null === $html ) {
				$kept['same'][ $m[1] ] = [ 'from' => $copies['md5'][ $m[1] ], 'to' => $m[2] ];
				self::debug( 'sync: a stylesheet change the synced result cannot get, left for a rebuild: ' . $m[1] );
				continue;
			}
			$content             = $html;
			$kept['fp']['css'][] = $m[1];
			self::debug( 'sync: builder stylesheet written into the synced result: ' . $m[1] );
		}
		return [ $content, $kept ];
	}

	/**
	 * Log why a request or result is refused, and return false.
	 *
	 * @since 7.9.5
	 * @param string $why Debug log line.
	 * @param bool   $log Whether to log it.
	 * @return false
	 */
	private static function _bail( $why, $log = true ) {
		$log && self::debug( $why );
		return false;
	}

	/**
	 * As _bail(), for the routine reasons a request gets no FPO: logged at the Advanced debug level only.
	 *
	 * @since 7.9.5
	 * @param string $why Debug log line.
	 * @param bool   $log Whether to log it.
	 * @return false
	 */
	private static function _skip( $why, $log = true ) {
		$log && self::debug2( $why );
		return false;
	}

	/**
	 * A detail of a debug line, written at the Advanced debug level only: at Basic the line says what happened and no more.
	 *
	 * @since 7.9.5
	 * @param string $detail The detail, with its separator.
	 * @return string
	 */
	private static function _more( $detail ) {
		return defined( 'LSCWP_LOG_MORE' ) ? $detail : '';
	}
}
