<?php
/**
 * The object cache class.
 *
 * @since       1.8
 * @package     LiteSpeed
 */

namespace LiteSpeed;

defined( 'WPINC' ) || exit();

require_once dirname( __DIR__ ) . '/autoload.php';

/**
 * Object cache handler using Redis or Memcached.
 *
 * NOTE: this class may be included without initialized core.
 *
 * @since 1.8
 */
class Object_Cache extends Root {
	const LOG_TAG       = '[Object_Cache]';
	const REDIS_TIMEOUT = 1.0;

	/**
	 * Local marker left by a request that could not update the backend; the next connection flushes.
	 *
	 * @since 7.9.4
	 */
	const STALE_MARKER_FILE = '.litespeed_oc_stale';

	/**
	 * Expiry sentinel for a counter rewrite that keeps the key's remaining lifetime. Never an int, so no caller expiry can match it.
	 *
	 * Only a backend that reads_ttl() can honour it; any other one stores no expiry for it and is given the seconds left instead.
	 *
	 * @since 7.9.5
	 */
	const KEEP_TTL = 'keep';

	/**
	 * Whether this request already left the stale marker.
	 *
	 * @since 7.9.4
	 * @var bool
	 */
	private $_stale_marked = false;

	/**
	 * Debug option key.
	 *
	 * @var string
	 */
	const O_DEBUG = 'debug';

	/**
	 * Object cache enable key.
	 *
	 * @var string
	 */
	const O_OBJECT = 'object';

	/**
	 * Object kind (Redis/Memcached).
	 *
	 * @var string
	 */
	const O_OBJECT_KIND = 'object-kind';

	/**
	 * Object host.
	 *
	 * @var string
	 */
	const O_OBJECT_HOST = 'object-host';

	/**
	 * Object port.
	 *
	 * @var string
	 */
	const O_OBJECT_PORT = 'object-port';

	/**
	 * Object life/TTL.
	 *
	 * @var string
	 */
	const O_OBJECT_LIFE = 'object-life';

	/**
	 * Persistent connection flag.
	 *
	 * @var string
	 */
	const O_OBJECT_PERSISTENT = 'object-persistent';

	/**
	 * Admin cache flag.
	 *
	 * @var string
	 */
	const O_OBJECT_ADMIN = 'object-admin';

	/**
	 * DB index for Redis.
	 *
	 * @var string
	 */
	const O_OBJECT_DB_ID = 'object-db_id';

	/**
	 * Username for auth.
	 *
	 * @var string
	 */
	const O_OBJECT_USER = 'object-user';

	/**
	 * Password for auth.
	 *
	 * @var string
	 */
	const O_OBJECT_PSWD = 'object-pswd';

	/**
	 * Global groups list.
	 *
	 * @var string
	 */
	const O_OBJECT_GLOBAL_GROUPS = 'object-global_groups';

	/**
	 * Non-persistent groups list.
	 *
	 * @var string
	 */
	const O_OBJECT_NON_PERSISTENT_GROUPS = 'object-non_persistent_groups';

	/**
	 * Connection instance.
	 *
	 * @var \Redis|\Relay\Relay|\Memcached|null
	 */
	private $_conn;

	/**
	 * Debug config.
	 *
	 * @var bool
	 */
	private $_cfg_debug;

	/**
	 * Whether OC is enabled.
	 *
	 * @var bool
	 */
	private $_cfg_enabled;

	/**
	 * Whether a backend is configured, kept even after a connection or command failure.
	 *
	 * @var bool
	 */
	private $_cfg_configured = false;

	/**
	 * Whether the most recent get() reached the backend and it confirmed the key is absent.
	 *
	 * @var bool
	 */
	private $_last_get_missed = false;

	/**
	 * Driver value: 0 = Memcached, 1 = Redis, 2 = Relay.
	 *
	 * @var int|bool
	 */
	private $_cfg_method;

	/**
	 * Host name.
	 *
	 * @var string
	 */
	private $_cfg_host;

	/**
	 * Port number.
	 *
	 * @var int|string
	 */
	private $_cfg_port;

	/**
	 * Use persistent connection.
	 *
	 * @var bool
	 */
	private $_cfg_persistent;

	/**
	 * Cache admin pages.
	 *
	 * @var bool
	 */
	private $_cfg_admin;

	/**
	 * Redis DB index.
	 *
	 * @var int
	 */
	private $_cfg_db;

	/**
	 * Auth username.
	 *
	 * @var string
	 */
	private $_cfg_user;

	/**
	 * Auth password.
	 *
	 * @var string
	 */
	private $_cfg_pswd;

	/**
	 * Active driver class name: 'Memcached', 'Redis', or 'Relay\\Relay'.
	 *
	 * @var string
	 */
	private $_oc_driver = 'Memcached'; // Memcached, Redis, or Relay\Relay.

	/**
	 * Global groups.
	 *
	 * @var array
	 */
	private $_global_groups = [];

	/**
	 * Non-persistent groups.
	 *
	 * @var array
	 */
	private $_non_persistent_groups = [];

	/**
	 * Init.
	 *
	 * NOTE: this class may be included without initialized core.
	 *
	 * @since  1.8
	 *
	 * @param array|false $cfg Optional configuration to bootstrap without core.
	 */
	public function __construct( $cfg = false ) {
		if ( $cfg ) {
			if ( ! is_array( $cfg[ Base::O_OBJECT_GLOBAL_GROUPS ] ) ) {
				$cfg[ Base::O_OBJECT_GLOBAL_GROUPS ] = explode( "\n", $cfg[ Base::O_OBJECT_GLOBAL_GROUPS ] );
			}
			if ( ! is_array( $cfg[ Base::O_OBJECT_NON_PERSISTENT_GROUPS ] ) ) {
				$cfg[ Base::O_OBJECT_NON_PERSISTENT_GROUPS ] = explode( "\n", $cfg[ Base::O_OBJECT_NON_PERSISTENT_GROUPS ] );
			}
			$this->_cfg_debug             = $cfg[ Base::O_DEBUG ] ? $cfg[ Base::O_DEBUG ] : false;
			$this->_cfg_method            = (int) $cfg[ Base::O_OBJECT_KIND ];
			$this->_cfg_host              = $cfg[ Base::O_OBJECT_HOST ];
			$this->_cfg_port              = $cfg[ Base::O_OBJECT_PORT ];
			$this->_cfg_persistent        = $cfg[ Base::O_OBJECT_PERSISTENT ];
			$this->_cfg_admin             = $cfg[ Base::O_OBJECT_ADMIN ];
			$this->_cfg_db                = $cfg[ Base::O_OBJECT_DB_ID ];
			$this->_cfg_user              = $cfg[ Base::O_OBJECT_USER ];
			$this->_cfg_pswd              = $cfg[ Base::O_OBJECT_PSWD ];
			$this->_global_groups         = $cfg[ Base::O_OBJECT_GLOBAL_GROUPS ];
			$this->_non_persistent_groups = $cfg[ Base::O_OBJECT_NON_PERSISTENT_GROUPS ];

			$this->_oc_driver      = $this->_resolve_driver( $this->_cfg_method );
			$this->_cfg_configured = $cfg[ Base::O_OBJECT ] && $this->_cfg_host;
			$this->_cfg_enabled    = $this->_cfg_configured && $this->_driver_cls_exists();
		} elseif ( defined( 'LITESPEED_CONF_LOADED' ) ) { // If OC is OFF, will hit here to init OC after conf initialized
			$this->_cfg_debug             = $this->conf( Base::O_DEBUG ) ? $this->conf( Base::O_DEBUG ) : false;
			$this->_cfg_method            = (int) $this->conf( Base::O_OBJECT_KIND );
			$this->_cfg_host              = $this->conf( Base::O_OBJECT_HOST );
			$this->_cfg_port              = $this->conf( Base::O_OBJECT_PORT );
			$this->_cfg_persistent        = $this->conf( Base::O_OBJECT_PERSISTENT );
			$this->_cfg_admin             = $this->conf( Base::O_OBJECT_ADMIN );
			$this->_cfg_db                = $this->conf( Base::O_OBJECT_DB_ID );
			$this->_cfg_user              = $this->conf( Base::O_OBJECT_USER );
			$this->_cfg_pswd              = $this->conf( Base::O_OBJECT_PSWD );
			$this->_global_groups         = $this->conf( Base::O_OBJECT_GLOBAL_GROUPS );
			$this->_non_persistent_groups = $this->conf( Base::O_OBJECT_NON_PERSISTENT_GROUPS );

			$this->_oc_driver      = $this->_resolve_driver( $this->_cfg_method );
			$this->_cfg_configured = $this->conf( Base::O_OBJECT ) && $this->_cfg_host;
			$this->_cfg_enabled    = $this->_cfg_configured && $this->_driver_cls_exists();
		} else {
			// Loaded by the drop-in before the options exist: read the runtime configuration file.
			$cfg = self::read_conf_file( WP_CONTENT_DIR );
			if ( ! empty( $cfg[ self::O_OBJECT_HOST ] ) ) {
				$this->_cfg_debug             = ! empty( $cfg[ Base::O_DEBUG ] ) ? $cfg[ Base::O_DEBUG ] : false;
				$this->_cfg_method            = isset( $cfg[ self::O_OBJECT_KIND ] ) ? (int) $cfg[ self::O_OBJECT_KIND ] : 0;
				$this->_cfg_host              = $cfg[ self::O_OBJECT_HOST ];
				$this->_cfg_port              = $cfg[ self::O_OBJECT_PORT ];
				$this->_cfg_persistent        = ! empty( $cfg[ self::O_OBJECT_PERSISTENT ] ) ? $cfg[ self::O_OBJECT_PERSISTENT ] : false;
				$this->_cfg_admin             = ! empty( $cfg[ self::O_OBJECT_ADMIN ] ) ? $cfg[ self::O_OBJECT_ADMIN ] : false;
				$this->_cfg_db                = ! empty( $cfg[ self::O_OBJECT_DB_ID ] ) ? $cfg[ self::O_OBJECT_DB_ID ] : 0;
				$this->_cfg_user              = ! empty( $cfg[ self::O_OBJECT_USER ] ) ? $cfg[ self::O_OBJECT_USER ] : '';
				$this->_cfg_pswd              = ! empty( $cfg[ self::O_OBJECT_PSWD ] ) ? $cfg[ self::O_OBJECT_PSWD ] : '';
				$this->_global_groups         = ! empty( $cfg[ self::O_OBJECT_GLOBAL_GROUPS ] ) ? $cfg[ self::O_OBJECT_GLOBAL_GROUPS ] : [];
				$this->_non_persistent_groups = ! empty( $cfg[ self::O_OBJECT_NON_PERSISTENT_GROUPS ] ) ? $cfg[ self::O_OBJECT_NON_PERSISTENT_GROUPS ] : [];

				$this->_oc_driver      = $this->_resolve_driver( $this->_cfg_method );
				$this->_cfg_configured = (bool) $this->_cfg_host;
				$this->_cfg_enabled    = $this->_cfg_configured && $this->_driver_cls_exists();
			} else {
				$this->_cfg_enabled = false;
			}
		}

		// If OC not available, mark failure so OC methods return false early.
		// NOTE: Do NOT call wp_using_ext_object_cache(false) here — it causes
		// "Cannot redeclare wp_cache_init()" fatal on multisite (second call
		// to wp_start_object_cache() would load cache.php again).
		if ( ! $this->_cfg_enabled ) {
			! defined( 'LITESPEED_OC_FAILURE' ) && define( 'LITESPEED_OC_FAILURE', true );
		}
	}

	/**
	 * Add debug.
	 *
	 * @since  6.3
	 * @access private
	 *
	 * @param string $text Log text.
	 * @return void
	 */
	private function debug_oc( $text ) {
		if ( defined( 'LSCWP_LOG' ) ) {
			self::debug( $text );
			return;
		}

		if ( Base::VAL_ON2 !== $this->_cfg_debug ) {
			return;
		}

		// Without a real AUTH_KEY the log name falls back to the options API, which re-enters this drop-in before the connection exists.
		if ( '' === Debug2::auth_key_secret() ) {
			return;
		}

		$litespeed_data_folder = defined( 'LITESPEED_DATA_FOLDER' ) ? LITESPEED_DATA_FOLDER : 'litespeed';
		$lscwp_content_dir     = defined( 'LSCWP_CONTENT_DIR' ) ? LSCWP_CONTENT_DIR : WP_CONTENT_DIR;
		$litespeed_static_dir  = $lscwp_content_dir . '/' . $litespeed_data_folder;
		$log_path_prefix       = $litespeed_static_dir . '/debug/';
		$log_name              = Debug2::FilePath( 'debug' );
		if ( ! $log_name ) {
			return;
		}
		$log_file = $log_path_prefix . $log_name;

		if ( file_exists( $log_path_prefix . 'index.php' ) && file_exists( $log_file ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log(gmdate('m/d/y H:i:s') . ' - OC - ' . $text . PHP_EOL, 3, $log_file);
		}
	}

	/**
	 * Check if the group belongs to transients or not.
	 *
	 * @since  1.8.3
	 * @access private
	 *
	 * @param string $group Group name.
	 * @return bool
	 */
	private function _is_transients_group( $group ) {
		return in_array( $group, [ 'transient', 'site-transient' ], true );
	}

	/**
	 * Resolve a driver integer setting to the PHP class name.
	 *
	 * @since 7.9
	 * @access private
	 *
	 * @param int $method Driver value (0 = Memcached, 1 = Redis, 2 = Relay).
	 * @return string PHP class name.
	 */
	private function _resolve_driver( $method ) {
		$method = (int) $method;
		if ( 2 === $method ) {
			return 'Relay\Relay';
		}
		if ( 1 === $method ) {
			return 'Redis';
		}
		return 'Memcached';
	}

	/**
	 * Check if the active driver class is available.
	 *
	 * @since 7.9
	 * @access private
	 *
	 * @return bool
	 */
	private function _driver_cls_exists() {
		return class_exists( $this->_oc_driver );
	}


	/**
	 * Update WP object cache file config.
	 *
	 * @since  1.8
	 * @access public
	 *
	 * @param array $options Options to apply after update.
	 * @return void
	 */
	public function update_file( $options ) {
		$changed = false;

		// NOTE: When included in oc.php, `LSCWP_DIR` will show undefined, so this must be assigned/generated when used.
		$_oc_ori_file = LSCWP_DIR . 'lib/object-cache.php';
		$_oc_wp_file  = WP_CONTENT_DIR . '/object-cache.php';

		// Update cls file.
		if ( ! file_exists( $_oc_wp_file ) || md5_file( $_oc_wp_file ) !== md5_file( $_oc_ori_file ) ) {
			$this->debug_oc( 'copying object-cache.php file to ' . $_oc_wp_file );
			if ( ! copy( $_oc_ori_file, $_oc_wp_file ) ) {
				Admin_Display::error( __( 'Could not write the object cache drop-in.', 'litespeed-cache' ) );
				return;
			}
			$changed = true;
		}

		/**
		 * Clear object cache.
		 */
		if ( $changed ) {
			$this->_reconnect( $options );
		}
	}

	/**
	 * Classify wp-content/object-cache.php: `absent`, `current` (identical to lib/object-cache.php), `stale` (an older copy of this plugin's drop-in) or `foreign`.
	 *
	 * @since 7.9.2
	 */
	public function dropin_state() {
		$file = WP_CONTENT_DIR . '/object-cache.php';
		if ( ! file_exists( $file ) ) {
			return 'absent';
		}
		$digest = md5_file( $file );
		if ( false !== $digest && md5_file( LSCWP_DIR . 'lib/object-cache.php' ) === $digest ) {
			return 'current';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = (string) file_get_contents( $file, false, null, 0, 2048 );
		return false !== strpos( $head, 'LiteSpeed Object Cache' ) && false !== strpos( $head, "'LSCWP_OBJECT_CACHE'" ) ? 'stale' : 'foreign';
	}

	/**
	 * Remove object cache file.
	 *
	 * @since  1.8.2
	 * @access public
	 *
	 * @return void
	 */
	public function del_file() {
		// NOTE: When included in oc.php, `LSCWP_DIR` will show undefined, so this must be assigned/generated when used.
		$_oc_wp_file = WP_CONTENT_DIR . '/object-cache.php';

		$state = $this->dropin_state();
		if ( 'current' === $state || 'stale' === $state ) {
			$this->debug_oc( 'removing ' . $_oc_wp_file );
			wp_delete_file( $_oc_wp_file );
		}
	}

	/**
	 * Try to build connection.
	 *
	 * @since  1.8
	 * @access public
	 *
	 * @return bool|null False on failure, true on success, null if unsupported.
	 */
	public function test_connection() {
		return $this->_connect();
	}

	/**
	 * Whether conditional writes can reach the backend, independently of admin read bypass.
	 *
	 * @return bool
	 */
	public function usable() {
		return $this->_cfg_enabled && $this->_connect();
	}

	/**
	 * Whether a backend is configured for this request, even if it later failed to connect or respond.
	 *
	 * @return bool
	 */
	public function configured() {
		return $this->_cfg_configured;
	}

	/**
	 * Whether reads of a group may reach the backend (false when Cache WP-Admin bypasses it).
	 *
	 * @param string $group Cache group name.
	 * @return bool
	 */
	public function can_read( $group = '' ) {
		return $this->_can_cache( $group );
	}

	/**
	 * Whether the backend can report a key's remaining lifetime, so a KEEP_TTL rewrite needs no deadline stored with the value.
	 *
	 * @since 7.9.5
	 *
	 * @return bool
	 */
	public function reads_ttl() {
		return 'Redis' === $this->_oc_driver || 'Relay\Relay' === $this->_oc_driver;
	}

	/**
	 * Force to connect with this setting.
	 *
	 * @since  1.8
	 * @access private
	 *
	 * @param array $cfg Reconnect configuration.
	 * @return void
	 */
	private function _reconnect( $cfg ) {
		$this->debug_oc( 'Reconnecting' );
		if ( isset( $this->_conn ) ) {
			// error_log( 'Object: Quitting existing connection!' );
			$this->debug_oc( 'Quitting existing connection' );
			$this->flush();
			$this->_conn = null;
			$this->cls( false, true );
		}

		$cls = $this->cls( false, false, $cfg );
		$cls->_connect();
		if ( isset( $cls->_conn ) ) {
			$cls->flush();
		}
	}

	/**
	 * Connect to Memcached/Redis server.
	 *
	 * @since  1.8
	 * @access private
	 *
	 * @return bool|null False on failure, true on success, null if driver missing.
	 */
	private function _connect() {
		if ( isset( $this->_conn ) ) {
			// error_log( 'Object: _connected' );
			return true;
		}

		if ( ! class_exists( $this->_oc_driver ) || ! $this->_cfg_host ) {
			$this->debug_oc( '_oc_driver cls non existed or _cfg_host missed: ' . $this->_oc_driver . ' [_cfg_host] ' . $this->_cfg_host . ':' . $this->_cfg_port );
			return false;
		}

		if ( defined( 'LITESPEED_OC_FAILURE' ) ) {
			$this->debug_oc( 'LITESPEED_OC_FAILURE const defined' );
			return false;
		}

		$this->debug_oc( 'Init ' . $this->_oc_driver . ' connection to ' . $this->_cfg_host . ':' . $this->_cfg_port );

		$failed = false;

		/**
		 * Connect to Redis or Relay.
		 *
		 * @since  1.8.1
		 * @see https://github.com/phpredis/phpredis/#example-1
		 */
		if ( 'Redis' === $this->_oc_driver || 'Relay\Relay' === $this->_oc_driver ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			set_error_handler( 'litespeed_exception_handler' );
			try {
				if ( 'Relay\Relay' === $this->_oc_driver ) {
					$this->_conn = new \Relay\Relay();
				} else {
					$this->_conn = new \Redis();
				}

				$method = $this->_cfg_persistent ? 'pconnect' : 'connect';
				// Port 0 means the driver default: -1 matches v7.9.1 omitting the argument, so a `/path.sock` host stays a UNIX socket. Relay's default is 6379.
				$default_port = 'Relay\Relay' === $this->_oc_driver ? 6379 : -1;
				$port         = $this->_cfg_port ? (int) $this->_cfg_port : $default_port;
				// Bound both opening and reads, including reused persistent sockets; a failed connect is caught by the PING check below.
				$this->_conn->$method( $this->_cfg_host, $port, self::REDIS_TIMEOUT );
				$this->_conn->setOption( constant( $this->_oc_driver . '::OPT_READ_TIMEOUT' ), self::REDIS_TIMEOUT );

				if ( $this->_cfg_pswd ) {
					if ( $this->_cfg_user ) {
						$this->_conn->auth( [ $this->_cfg_user, $this->_cfg_pswd ] );
					} else {
						$this->_conn->auth( $this->_cfg_pswd );
					}
				}

				// phpredis-only: OPT_REPLY_LITERAL and zstd compression are not applicable to Relay.
				if ( 'Redis' === $this->_oc_driver ) {
					if ( defined( 'Redis::OPT_REPLY_LITERAL' ) ) {
						$this->debug_oc( 'Redis set OPT_REPLY_LITERAL' );
						$this->_conn->setOption( \Redis::OPT_REPLY_LITERAL, true );
					}

					// Enable phpredis-level zstd compression to cut Redis memory use. Payload-level only: do NOT set OPT_SERIALIZER, LSCWP already runs maybe_serialize upstream and a second serializer would corrupt reads.
					if ( defined( 'Redis::OPT_COMPRESSION' ) && defined( 'Redis::COMPRESSION_ZSTD' ) ) {
						$this->debug_oc( 'Redis set OPT_COMPRESSION to ZSTD' );
						$this->_conn->setOption( \Redis::OPT_COMPRESSION, \Redis::COMPRESSION_ZSTD );
					}
				}

				// A persistent socket may have been left on another database, including when our ID is zero.
				if ( ( $this->_cfg_db || $this->_cfg_persistent ) && ! $this->_conn->select( (int) $this->_cfg_db ) ) {
					$this->debug_oc( 'Database ID is invalid' );
					$failed = true;
				}

				$res = $this->_conn->rawCommand('PING');

				// Redis with OPT_REPLY_LITERAL returns 'PONG'. Without it (and Relay), the raw
				// response may be '+PONG' (inline RESP string) or boolean true.
				if ( 'PONG' !== $res && '+PONG' !== $res && true !== $res ) {
					$this->debug_oc( $this->_oc_driver . ' resp is wrong: ' . wp_json_encode( $res ) );
					$failed = true;
				}
			} catch ( \Throwable $e ) {
				// A driver TypeError/ValueError is a backend failure too; fall back instead of a fatal.
				$this->debug_oc( $this->_oc_driver . ' connect error: ' . $e->getMessage() );
				$failed = true;
			} finally {
				restore_error_handler();
			}
		} else {
			// Connect to Memcached.
			if ( $this->_cfg_persistent ) {
				$this->_conn = new \Memcached( $this->_get_mem_id() );
				$this->_set_mem_timeouts();
				$servers = $this->_conn->getServerList();
				$matches = 1 === count( $servers ) && $servers[0]['host'] === $this->_cfg_host && (int) $servers[0]['port'] === (int) $this->_cfg_port;
				if ( $servers && ! $matches ) {
					$this->_conn->resetServerList();
				}

				// Check memcached persistent connection.
				if ( $matches && $this->_validate_mem_server() ) {
					// error_log( 'Object: _validate_mem_server' );
					$this->debug_oc( 'Got persistent ' . $this->_oc_driver . ' connection' );
					return $this->_flush_if_stale();
				}

				$this->debug_oc( 'No persistent ' . $this->_oc_driver . ' server list!' );
			} else {
				// error_log( 'Object: new memcached!' );
				$this->_conn = new \Memcached();
				$this->_set_mem_timeouts();
			}

			if ( ! $this->_conn->getServerList() ) {
				$this->_conn->setOption( \Memcached::OPT_TCP_NODELAY, true );
				$this->_conn->addServer( $this->_cfg_host, (int) $this->_cfg_port );
			}

			/**
			 * Add SASL auth.
			 *
			 * @since  1.8.1
			 * @since  2.9.6 Fixed SASL connection @see https://www.litespeedtech.com/support/wiki/doku.php/litespeed_wiki:lsmcd:new_sasl
			 */
			if ( $this->_cfg_user && $this->_cfg_pswd && method_exists( $this->_conn, 'setSaslAuthData' ) ) {
				$this->_conn->setOption( \Memcached::OPT_BINARY_PROTOCOL, true );
				$this->_conn->setOption( \Memcached::OPT_COMPRESSION, false );
				$this->_conn->setSaslAuthData( $this->_cfg_user, $this->_cfg_pswd );
			}

			// Check connection.
			if ( ! $this->_validate_mem_server() ) {
				$failed = true;
			}
		}

		// If failed to connect.
		if ( $failed ) {
			$this->debug_oc( '❌ Failed to connect ' . $this->_oc_driver . ' server!' );
			$this->_conn        = null;
			$this->_cfg_enabled = false;
			! defined( 'LITESPEED_OC_FAILURE' ) && define( 'LITESPEED_OC_FAILURE', true );

			// Disable ext OC flag so WP transients fall back to wp_options table.
			// After muplugins_loaded, all wp_start_object_cache() calls are done — safe to call directly.
			// Before that (early bootstrap), defer via hook to avoid multisite "Cannot redeclare" fatal.
			if ( function_exists( 'did_action' ) && did_action( 'muplugins_loaded' ) ) {
				wp_using_ext_object_cache( false );
			} elseif ( function_exists( 'add_action' ) ) {
				add_action(
					'muplugins_loaded',
					function () {
						wp_using_ext_object_cache( false );
					},
					-999
				);
			}

			return false;
		}

		$this->debug_oc( '✅ Connected to ' . $this->_oc_driver . ' server.' );

		return $this->_flush_if_stale();
	}

	/**
	 * Check if the connected memcached host is the one in cfg.
	 *
	 * @since  1.8
	 * @access private
	 *
	 * @return bool
	 */
	private function _validate_mem_server() {
		$mem_list = $this->_conn->getStats();
		if ( empty( $mem_list ) ) {
			return false;
		}

		foreach ( $mem_list as $k => $v ) {
			if ( substr( $k, 0, strlen( $this->_cfg_host ) ) !== $this->_cfg_host ) {
				continue;
			}
			if ( ! empty( $v['pid'] ) || ! empty( $v['curr_connections'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get memcached unique id to be used for connecting.
	 *
	 * @since  1.8
	 * @access private
	 *
	 * @return string
	 */
	private function _get_mem_id() {
		$mem_id = 'litespeed';
		if ( is_multisite() ) {
			$mem_id .= '_' . get_current_blog_id();
		}

		return $mem_id;
	}

	/**
	 * Get cache.
	 *
	 * @since  1.8
	 * @access public
	 *
	 * @param string $key   Cache key.
	 * @param string $group Optional. Cache group name.
	 * @return mixed|false
	 */
	public function get( $key, $group = '' ) {
		$this->_last_get_missed = false;

		if ( ! $this->_cfg_enabled ) {
			return false;
		}

		if ( ! $this->_can_cache( $group ) ) {
			return false;
		}

		if ( ! $this->_connect() ) {
			return false;
		}

		// Relay and Redis share the same wire protocol API.
		if ( 'Redis' === $this->_oc_driver || 'Relay\Relay' === $this->_oc_driver ) {
			try {
				$res = $this->_conn->get( $key );
			} catch ( \Exception $ex ) {
				// Also covers \Relay\Exception, which does not extend \RedisException.
				$this->_redis_error( $ex );
				return false;
			}
			// phpredis returns false only for an absent key once no exception was raised.
			$this->_last_get_missed = false === $res;
		} else {
			$res = $this->_conn->get( $key );
			// Memcached returns false for both a miss and a failure; only RES_NOTFOUND confirms absence.
			$this->_last_get_missed = false === $res && \Memcached::RES_NOTFOUND === $this->_conn->getResultCode();
		}

		return $res;
	}

	/**
	 * Whether the most recent get() reached the backend and it confirmed the key is absent.
	 *
	 * False after a hit and after any non-confirmed outcome: disabled, read bypass, no connection, Redis exception or a Memcached failure code.
	 *
	 * @return bool
	 */
	public function last_get_missed() {
		return $this->_last_get_missed;
	}

	/**
	 * Get the payloads found for a list of keys in one backend read.
	 *
	 * @since 7.9.6
	 *
	 * @param string[] $keys  Cache keys.
	 * @param string   $group Optional. Cache group name.
	 * @return array Found payloads by key.
	 */
	public function get_multi( $keys, $group = '' ) {
		if ( ! $this->_cfg_enabled || ! $this->_can_cache( $group ) || ! $this->_connect() ) {
			return [];
		}

		if ( 'Redis' === $this->_oc_driver ) {
			try {
				$res = $this->_conn->mGet( $keys );
			} catch ( \RedisException $ex ) {
				$this->debug_oc( 'Redis mGet failed: ' . $ex->getMessage() );
				return [];
			}
			$res = is_array( $res ) && count( $res ) === count( $keys ) ? array_combine( $keys, $res ) : [];
		} else {
			$res = $this->_conn->getMulti( $keys );
		}

		return array_filter( (array) $res, 'is_string' );
	}

	/**
	 * Set cache.
	 *
	 * @since  1.8
	 * @access public
	 *
	 * @param string     $key    Cache key.
	 * @param mixed      $data   Data to store.
	 * @param int|string $expire TTL seconds, or KEEP_TTL.
	 * @return bool
	 */
	public function set( $key, $data, $expire ) {
		return $this->_store( $key, $data, $expire, 'set' );
	}

	/**
	 * Store only if the shared key does not exist, without a separate read.
	 *
	 * @param string $key    Cache key.
	 * @param mixed  $data   Serialized payload.
	 * @param int    $expire TTL seconds.
	 * @return bool
	 */
	public function add( $key, $data, $expire ) {
		return (bool) $this->_store( $key, $data, $expire, 'add' );
	}

	/**
	 * Replace only an existing shared key, without a separate read.
	 *
	 * @param string     $key    Cache key.
	 * @param mixed      $data   Serialized payload.
	 * @param int|string $expire TTL seconds, or KEEP_TTL.
	 * @return bool
	 */
	public function replace( $key, $data, $expire ) {
		return (bool) $this->_store( $key, $data, $expire, 'replace' );
	}

	/**
	 * Share serialization-independent backend storage and expiration handling.
	 *
	 * @param string     $key    Cache key.
	 * @param mixed      $data   Serialized payload.
	 * @param int|string $expire TTL seconds, or KEEP_TTL to keep what is left of the key's lifetime (Redis and Relay only; Memcached stores no expiry for it).
	 * @param string     $method Internal set, add or replace operation.
	 * @return bool|string Backend acknowledgement or false.
	 */
	private function _store( $key, $data, $expire, $method ) {
		if ( ! $this->_cfg_enabled || ! $this->_connect() ) {
			$this->_mark_stale();
			return false;
		}

		/**
		 * To fix the Cloud callback cached as its frontend call but the hash is generated in backend
		 * Bug found by Stan at Jan/10/2020
		 */
		// if ( ! $this->_can_cache() ) {
		// return false;
		// }

		// Per WP Object Cache API, expire=0 means "no expiration".
		// Key eviction is handled by the cache backend (Redis maxmemory / Memcached LRU).
		$keep = self::KEEP_TTL === $expire;
		$ttl  = $keep ? 0 : (int) $expire;

		// Relay and Redis share the same wire protocol API.
		if ( 'Redis' === $this->_oc_driver || 'Relay\Relay' === $this->_oc_driver ) {
			try {
				$options = ( $ttl > 0 ) ? [ 'ex' => $ttl ] : [];
				if ( $keep ) {
					// PTTL is -1 for a key without expiry and -2 once the key is gone; a gone key is never written back.
					$left = $this->_conn->pttl( $key );
					if ( ! is_int( $left ) || $left < -1 ) {
						return false;
					}
					if ( $left >= 0 ) {
						$options = [ 'px' => max( 1, $left ) ];
					}
				}
				if ( 'set' !== $method ) {
					$options[] = 'add' === $method ? 'nx' : 'xx';
				}
				$res = $this->_conn->set( $key, $data, $options );
			} catch ( \Exception $ex ) {
				// Also covers \Relay\Exception, which does not extend \RedisException.
				$res = false;
				$this->_redis_error( $ex );
				$this->_mark_stale();
			}
		} else {
			// Memcached treats expirations above 30 days as Unix timestamps.
			$res = $this->_conn->$method( $key, $data, $ttl > 30 * DAY_IN_SECONDS ? time() + $ttl : $ttl );
			// Only an unreachable server leaves skipped writes; a refused item (e.g. too large) must not flush the backend.
			if ( false === $res && $this->_mem_unreachable() ) {
				$this->_mark_stale();
			}
		}

		return $res;
	}

	/**
	 * Bound Memcached connection, polling and socket I/O without persistent backoff.
	 *
	 * @return void
	 */
	private function _set_mem_timeouts() {
		$this->_conn->setOption( \Memcached::OPT_CONNECT_TIMEOUT, (int) ( self::REDIS_TIMEOUT * 1000 ) );
		$this->_conn->setOption( \Memcached::OPT_POLL_TIMEOUT, (int) ( self::REDIS_TIMEOUT * 1000 ) );
		$this->_conn->setOption( \Memcached::OPT_SEND_TIMEOUT, (int) ( self::REDIS_TIMEOUT * 1000000 ) );
		$this->_conn->setOption( \Memcached::OPT_RECV_TIMEOUT, (int) ( self::REDIS_TIMEOUT * 1000000 ) );
	}

	/**
	 * Check if can cache or not.
	 *
	 * @since  1.8
	 * @access private
	 *
	 * @param string $group Optional. Cache group name.
	 * @return bool
	 */
	private function _can_cache( $group = '' ) {
		// Transients always use OC regardless of Cache WP-Admin setting
		if ( $this->_is_transients_group( $group ) ) {
			return true;
		}
		if ( ! $this->_cfg_admin && defined( 'WP_ADMIN' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Delete cache.
	 *
	 * @since  1.8
	 * @access public
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public function delete( $key ) {
		if ( ! $this->_cfg_enabled || ! $this->_connect() ) {
			$this->_mark_stale();
			return false;
		}

		// Relay and Redis share the same wire protocol API.
		if ( 'Redis' === $this->_oc_driver || 'Relay\Relay' === $this->_oc_driver ) {
			try {
				$res = $this->_conn->del( $key );
			} catch ( \Exception $ex ) {
				// Also covers \Relay\Exception, which does not extend \RedisException.
				$this->_redis_error( $ex );
				$this->_mark_stale();
				return false;
			}
		} else {
			$res = $this->_conn->delete( $key );
			if ( ! $res && $this->_mem_unreachable() ) {
				$this->_mark_stale();
			}
		}

		return (bool) $res;
	}

	/**
	 * Clear all cache.
	 *
	 * @since  1.8
	 * @access public
	 *
	 * @return bool
	 */
	public function flush() {
		if ( ! $this->_cfg_enabled || ! $this->_connect() ) {
			$this->debug_oc( 'bypass flushing' );
			$this->_mark_stale();
			return false;
		}

		$this->debug_oc( 'flush!' );

		// Relay and Redis share the same wire protocol API.
		if ( 'Redis' === $this->_oc_driver || 'Relay\Relay' === $this->_oc_driver ) {
			// A synchronous flush may take longer than an ordinary read; restore the request timeout afterwards.
			$timeout_option = constant( $this->_oc_driver . '::OPT_READ_TIMEOUT' );
			$read_timeout   = $this->_conn->getOption( $timeout_option );
			try {
				$this->_conn->setOption( $timeout_option, max( self::REDIS_TIMEOUT, (float) ini_get( 'default_socket_timeout' ) ) );
				$res = $this->_conn->flushDb();
			} catch ( \Exception $ex ) {
				// Also covers \Relay\Exception, which does not extend \RedisException.
				$this->_redis_error( $ex );
				$this->_mark_stale();
				return false;
			} finally {
				$this->_conn->setOption( $timeout_option, $read_timeout );
			}
		} else {
			$res = $this->_conn->flush();
			if ( ! $res && $this->_mem_unreachable() ) {
				$this->_mark_stale();
			}
			$this->_conn->resetServerList();
			// The cleared server list cannot serve another operation until _connect() runs again.
			$this->_conn = null;
		}

		return $res;
	}

	/**
	 * Log a Redis/Relay exception and surface it as an admin notice.
	 *
	 * @since 7.9
	 * @access private
	 *
	 * @param \Exception $ex Exception raised by the cache driver.
	 * @return void
	 */
	private function _redis_error( $ex ) {
		$driver_label = ( 'Relay\Relay' === $this->_oc_driver ) ? 'Relay' : 'Redis';
		$this->debug_oc( sprintf( '%s op failed: %s (code: %d)', $driver_label, $ex->getMessage(), $ex->getCode() ) );

		$this->_cfg_enabled = false;

		if ( did_action( 'plugins_loaded' ) ) {
			/* translators: %s: driver label ('Redis' or 'Relay') */
			Admin_Display::error( sprintf( 'LiteSpeed Object Cache: %s is unavailable. Check server status (memory, connectivity) and the plugin debug log for details.', esc_html( $driver_label ) ) );
		}
	}

	/**
	 * Note that this request changed data the backend did not get.
	 *
	 * After a failed connection or a Redis error, writes and deletes are skipped for the rest of the
	 * request while the database still changes, and most WordPress groups are cached with no expiry,
	 * so the backend would serve the old values for good (a stale `session_tokens` logs users out).
	 * A local file marks it; the marker cannot live in the backend that was unreachable.
	 *
	 * @since 7.9.4
	 * @access private
	 *
	 * @return void
	 */
	private function _mark_stale() {
		// Only a configured backend that could not be reached holds stale copies.
		if ( $this->_stale_marked || ! $this->_cfg_configured || ! class_exists( $this->_oc_driver ) ) {
			return;
		}
		$this->_stale_marked = true;

		$marker = $this->_stale_marker();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch
		if ( ! @touch( $marker ) ) {
			$this->debug_oc( 'Cannot write the stale marker ' . $marker );
		}
	}

	/**
	 * Whether the last Memcached call failed because the server could not be reached, not because it refused the item.
	 *
	 * RES_CONNECTION_SOCKET_CREATE_FAILURE is left out: libmemcached aliases it to MEMCACHED_ERROR, a server `ERROR` reply.
	 *
	 * @since 7.9.4
	 * @access private
	 *
	 * @return bool
	 */
	private function _mem_unreachable() {
		return in_array(
			$this->_conn->getResultCode(),
			[
				\Memcached::RES_HOST_LOOKUP_FAILURE,
				\Memcached::RES_CONNECTION_FAILURE,
				\Memcached::RES_CONNECTION_BIND_FAILURE,
				\Memcached::RES_WRITE_FAILURE,
				\Memcached::RES_READ_FAILURE,
				\Memcached::RES_UNKNOWN_READ_FAILURE,
				\Memcached::RES_NO_SERVERS,
				\Memcached::RES_ERRNO,
				\Memcached::RES_FAIL_UNIX_SOCKET,
				\Memcached::RES_TIMEOUT,
				\Memcached::RES_SERVER_MARKED_DEAD,
				\Memcached::RES_SERVER_TEMPORARILY_DISABLED,
			],
			true
		);
	}

	/**
	 * Stale marker path: the plugin's data folder, or wp-content before that folder exists.
	 *
	 * @since 7.9.4
	 * @access private
	 *
	 * @param bool $root Return the wp-content path even when the data folder exists.
	 * @return string
	 */
	private function _stale_marker( $root = false ) {
		$content_dir = defined( 'LSCWP_CONTENT_DIR' ) ? LSCWP_CONTENT_DIR : WP_CONTENT_DIR;
		$data_dir    = $content_dir . '/' . ( defined( 'LITESPEED_DATA_FOLDER' ) ? LITESPEED_DATA_FOLDER : 'litespeed' );
		return ( ! $root && is_dir( $data_dir ) ? $data_dir : $content_dir ) . '/' . self::STALE_MARKER_FILE;
	}

	/**
	 * After requests that could not update the backend, flush it once on a working connection.
	 *
	 * Keys stay as they are; the flush removes the values that missed their update, on Redis and Memcached alike.
	 * On multisite the marker is network-wide: a write skipped on any subsite can leave stale global groups
	 * (users, site options), so the whole network starts over, as with Purge All.
	 * Removing the marker first lets concurrent requests flush only once.
	 *
	 * @since 7.9.4
	 * @access private
	 *
	 * @return bool False when the flush failed; the connection is then dropped for this request.
	 */
	private function _flush_if_stale() {
		// The marker may sit in either folder: the data folder can appear after the marker was written.
		$markers = array_filter( array_unique( [ $this->_stale_marker(), $this->_stale_marker( true ) ] ), 'file_exists' );
		if ( ! $markers ) {
			return true;
		}
		foreach ( $markers as $marker ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			if ( ! @unlink( $marker ) ) {
				// The pending invalidation still applies when filesystem permissions prevent claiming it.
				$this->debug_oc( 'Cannot remove the stale marker ' . $marker );
				$this->_conn        = null;
				$this->_cfg_enabled = false;
				return false;
			}
		}

		$this->debug_oc( 'Flush after writes skipped while the backend was unreachable' );
		try {
			// Reuse the Redis flush timeout; Memcached must keep the server list this request still needs.
			$ok = 'Memcached' === $this->_oc_driver ? $this->_conn->flush() : $this->flush();
		} catch ( \Exception $ex ) {
			// Also covers \Relay\Exception, which does not extend \RedisException.
			$this->debug_oc( 'Stale flush failed: ' . $ex->getMessage() );
			$ok = false;
		}

		if ( $ok ) {
			return true;
		}

		// Keep the old values out of this request and retry on the next one.
		$this->_conn         = null;
		$this->_cfg_enabled  = false;
		$this->_stale_marked = false;
		$this->_mark_stale();
		return false;
	}

	/**
	 * Add global groups.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param string|string[] $groups Group(s) to add.
	 * @return void
	 */
	public function add_global_groups( $groups ) {
		if ( ! is_array( $groups ) ) {
			$groups = [ $groups ];
		}

		$this->_global_groups = array_merge( $this->_global_groups, $groups );
		$this->_global_groups = array_unique( $this->_global_groups );
	}

	/**
	 * Check if is in global groups or not.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param string $group Group name.
	 * @return bool
	 */
	public function is_global( $group ) {
		return in_array( $group, $this->_global_groups, true );
	}

	/**
	 * Add non persistent groups.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param string|string[] $groups Group(s) to add.
	 * @return void
	 */
	public function add_non_persistent_groups( $groups ) {
		if ( ! is_array( $groups ) ) {
			$groups = [ $groups ];
		}

		$this->_non_persistent_groups = array_merge( $this->_non_persistent_groups, $groups );
		$this->_non_persistent_groups = array_unique( $this->_non_persistent_groups );
	}

	/**
	 * Check if is in non persistent groups or not.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param string $group Group name.
	 * @return bool
	 */
	public function is_non_persistent( $group ) {
		return in_array( $group, $this->_non_persistent_groups, true );
	}
}
