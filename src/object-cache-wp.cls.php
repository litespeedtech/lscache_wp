<?php
/**
 * WP Object Cache wrapper for LiteSpeed Cache.
 *
 * Provides a drop-in-compatible object cache implementation that proxies to
 * LiteSpeed's persistent cache while keeping a local runtime cache.
 *
 * @package LiteSpeed
 * @since   1.8
 */

/**
 * Class WP_Object_Cache
 *
 * Implements the WordPress object cache for LiteSpeed Cache.
 *
 * @since 1.8
 * @package LiteSpeed
 */
class WP_Object_Cache {

	/**
	 * Singleton instance
	 *
	 * @since 1.8
	 * @access protected
	 * @var WP_Object_Cache|null
	 */
	protected static $_instance;

	/**
	 * Object cache instance
	 *
	 * @since 1.8
	 * @access private
	 * @var \LiteSpeed\Object_Cache
	 */
	private $_object_cache;

	/**
	 * Cache storage
	 *
	 * @since 1.8
	 * @access private
	 * @var array
	 */
	private $_cache = [];

	/**
	 * Cache for 404 keys
	 *
	 * @since 1.8
	 * @access private
	 * @var array
	 */
	private $_cache_404 = [];

	/**
	 * Deadlines of the shared values this request read or stored, by key: a Unix time, or 0 for a value without one.
	 *
	 * Only filled for a backend that cannot report a key's remaining lifetime. No entry means the request copy did not come from the shared value.
	 *
	 * @since 7.9.5
	 * @access private
	 * @var array
	 */
	private $_cache_exp = [];

	/**
	 * Total cache operations
	 *
	 * @since 1.8
	 * @access private
	 * @var int
	 */
	private $cache_total = 0;

	/**
	 * Cache hits within call
	 *
	 * @since 1.8
	 * @access private
	 * @var int
	 */
	private $count_hit_incall = 0;

	/**
	 * Cache hits
	 *
	 * @since 1.8
	 * @access private
	 * @var int
	 */
	private $count_hit = 0;

	/**
	 * Cache misses within call
	 *
	 * @since 1.8
	 * @access private
	 * @var int
	 */
	private $count_miss_incall = 0;

	/**
	 * Cache misses
	 *
	 * @since 1.8
	 * @access private
	 * @var int
	 */
	private $count_miss = 0;

	/**
	 * Cache set operations
	 *
	 * @since 1.8
	 * @access private
	 * @var int
	 */
	private $count_set = 0;

	/**
	 * Global cache groups
	 *
	 * @since 1.8
	 * @access protected
	 * @var array
	 */
	protected $global_groups = [];

	/**
	 * Blog prefix for cache keys
	 *
	 * @since 1.8
	 * @access private
	 * @var string
	 */
	private $blog_prefix;

	/**
	 * Multisite flag
	 *
	 * @since 1.8
	 * @access private
	 * @var bool
	 */
	private $multisite;

	/**
	 * Whether shared values are serialized with igbinary.
	 *
	 * @var bool
	 */
	private $_igbinary;

	/**
	 * Init.
	 *
	 * Initializes the object cache with LiteSpeed settings.
	 *
	 * @since  1.8
	 * @access public
	 */
	public function __construct() {
		$this->_object_cache = \LiteSpeed\Object_Cache::cls();

		$this->multisite   = is_multisite();
		$this->blog_prefix = $this->multisite ? get_current_blog_id() . ':' : '';

		// igbinary before 3.1.6 can incorrectly merge distinct arrays or objects during serialization.
		$this->_igbinary = defined( 'LSOC_IGBINARY' ) && true === LSOC_IGBINARY
			&& function_exists( 'igbinary_serialize' ) && function_exists( 'igbinary_unserialize' )
			&& version_compare( phpversion( 'igbinary' ), '3.1.6', '>=' );

		/**
		 * Fix multiple instance using same oc issue
		 *
		 * @since  1.8.2
		 */
		if ( ! defined( 'LSOC_PREFIX' ) ) {
			global $table_prefix;
			$identity = ( defined( 'WP_CACHE_KEY_SALT' ) ? WP_CACHE_KEY_SALT : '' ) . "\0" . ( defined( 'DB_NAME' ) ? DB_NAME : ABSPATH ) . "\0" . (string) $table_prefix;
			define( 'LSOC_PREFIX', substr( hash( 'sha256', $identity ), 0, 16 ) );
		}
	}

	/**
	 * Makes private properties readable for backward compatibility.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param string $name Property to get.
	 * @return mixed Property.
	 */
	public function __get( $name ) {
		return $this->$name;
	}

	/**
	 * Makes private properties settable for backward compatibility.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param string $name  Property to set.
	 * @param mixed  $value Property value.
	 * @return mixed Newly-set property.
	 */
	public function __set( $name, $value ) {
		$this->$name = $value;

		return $this->$name;
	}

	/**
	 * Makes private properties checkable for backward compatibility.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param string $name Property to check if set.
	 * @return bool Whether the property is set.
	 */
	public function __isset( $name ) {
		return isset( $this->$name );
	}

	/**
	 * Makes private properties un-settable for backward compatibility.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param string $name Property to unset.
	 */
	public function __unset( $name ) {
		unset( $this->$name );
	}

	/**
	 * Serves as a utility function to determine whether a key is valid.
	 *
	 * @since 5.4
	 * @access protected
	 *
	 * @param int|string $key Cache key to check for validity.
	 * @return bool Whether the key is valid.
	 */
	protected function is_valid_key( $key ) {
		if ( is_int( $key ) ) {
			return true;
		}

		if ( is_string( $key ) && '' !== trim( $key ) ) {
			return true;
		}

		$type = gettype( $key );

		if ( ! function_exists( '__' ) ) {
			wp_load_translations_early();
		}

		$message = is_string( $key )
			? __( 'Cache key must not be an empty string.' )
			: sprintf(
				/* translators: %s: The type of the given cache key. */
				__( 'Cache key must be integer or non-empty string, %s given.' ),
				$type
			);

		_doing_it_wrong(
			esc_html( __METHOD__ ),
			esc_html( $message ),
			'6.1.0'
		);

		return false;
	}

	/**
	 * Get the final key.
	 *
	 * Generates a unique cache key based on group and prefix.
	 *
	 * @since 1.8
	 * @access private
	 * @param int|string $key   Cache key.
	 * @param string     $group Optional. Cache group. Default 'default'.
	 * @return string The final cache key.
	 */
	private function _key( $key, $group = 'default' ) {
		if ( empty( $group ) ) {
			$group = 'default';
		}

		$prefix = $this->_object_cache->is_global( $group ) ? '' : $this->blog_prefix;

		// Hash length-prefixed fields to avoid ambiguous names and Memcached's 250-byte key limit.
		return LSOC_PREFIX . ':' . substr( hash( 'sha256', strlen( $prefix ) . ':' . $prefix . strlen( $group ) . ':' . $group . ':' . $key ), 0, 32 );
	}

	/**
	 * Output debug info.
	 *
	 * Returns cache statistics for debugging purposes.
	 *
	 * @since  1.8
	 * @access public
	 * @return string Cache statistics.
	 */
	public function debug() {
		return ' [total] ' .
			$this->cache_total .
			' [hit_incall] ' .
			$this->count_hit_incall .
			' [hit] ' .
			$this->count_hit .
			' [miss_incall] ' .
			$this->count_miss_incall .
			' [miss] ' .
			$this->count_miss .
			' [set] ' .
			$this->count_set;
	}

	/**
	 * Adds data to the cache if it doesn't already exist.
	 *
	 * @since 1.8
	 * @access public
	 * @see WP_Object_Cache::set()
	 *
	 * @param int|string $key    What to call the contents in the cache.
	 * @param mixed      $data   The contents to store in the cache.
	 * @param string     $group  Optional. Where to group the cache contents. Default 'default'.
	 * @param int        $expire Optional. When to expire the cache contents, in seconds.
	 *                           Default 0 (no expiration).
	 * @return bool True on success, false if cache key and group already exist.
	 */
	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		if ( wp_suspend_cache_addition() ) {
			return false;
		}
		return $this->_store( $key, $data, $group, (int) $expire, 'add' );
	}

	/**
	 * Adds multiple values to the cache in one call.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param array  $data   Array of keys and values to be added.
	 * @param string $group  Optional. Where the cache contents are grouped. Default empty.
	 * @param int    $expire Optional. When to expire the cache contents, in seconds.
	 *                       Default 0 (no expiration).
	 * @return bool[] Array of return values, grouped by key. Each value is either
	 *                true on success, or false if cache key and group already exist.
	 */
	public function add_multiple( array $data, $group = '', $expire = 0 ) {
		$values = [];

		foreach ( $data as $key => $value ) {
			$values[ $key ] = $this->add( $key, $value, $group, $expire );
		}

		return $values;
	}

	/**
	 * Replaces the contents in the cache, if contents already exist.
	 *
	 * @since 1.8
	 * @access public
	 * @see WP_Object_Cache::set()
	 *
	 * @param int|string $key    What to call the contents in the cache.
	 * @param mixed      $data   The contents to store in the cache.
	 * @param string     $group  Optional. Where to group the cache contents. Default 'default'.
	 * @param int        $expire Optional. When to expire the cache contents, in seconds.
	 *                           Default 0 (no expiration).
	 * @return bool True if contents were replaced, false if original value does not exist.
	 */
	public function replace( $key, $data, $group = 'default', $expire = 0 ) {
		return $this->_store( $key, $data, $group, (int) $expire, 'replace' );
	}

	/**
	 * Sets the data contents into the cache.
	 *
	 * The cache contents are grouped by the $group parameter followed by the
	 * $key. This allows for duplicate IDs in unique groups. Therefore, naming of
	 * the group should be used with care and should follow normal function
	 * naming guidelines outside of core WordPress usage.
	 *
	 * The $expire parameter is not used, because the cache will automatically
	 * expire for each time a page is accessed and PHP finishes. The method is
	 * more for cache plugins which use files.
	 *
	 * @since 1.8
	 * @since 5.4 Returns false if cache key is invalid.
	 * @access public
	 *
	 * @param int|string $key    What to call the contents in the cache.
	 * @param mixed      $data   The contents to store in the cache.
	 * @param string     $group  Optional. Where to group the cache contents. Default 'default'.
	 * @param int        $expire Optional. When to expire the cache contents, in seconds.
	 *                           Default 0 (no expiration).
	 * @return bool True if contents were set, false if key is invalid.
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		return $this->_store( $key, $data, $group, (int) $expire, 'set' );
	}

	/**
	 * Store an unchanged wire envelope, retaining a refused cache-aside refill only when no shared value is readable.
	 *
	 * @param int|string $key    Cache key.
	 * @param mixed      $data   Value to store.
	 * @param string     $group  Cache group.
	 * @param int|string $expire TTL seconds, or Object_Cache::KEEP_TTL for a counter rewrite.
	 * @param string     $method Internal set, add or replace operation.
	 * @return bool
	 */
	private function _store( $key, $data, $group, $expire, $method ) {
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}

		if ( empty( $group ) ) {
			$group = 'default';
		}

		$id         = $this->_key( $key, $group );
		$persistent = ! $this->_object_cache->is_non_persistent( $group );
		// Conditional writes are atomic on a connected backend; otherwise they test the request cache.
		$backend = $persistent && 'set' !== $method && $this->_object_cache->usable();
		if ( ! $backend && ( ( 'add' === $method && array_key_exists( $id, $this->_cache ) ) || ( 'replace' === $method && ! array_key_exists( $id, $this->_cache ) ) ) ) {
			return false;
		}

		// A backend that cannot report a key's remaining lifetime gets the deadline stored next to the value, so a counter rewrite can keep it.
		$keep  = \LiteSpeed\Object_Cache::KEEP_TTL === $expire;
		$track = $persistent && ! $this->_object_cache->reads_ttl();
		$exp   = 0;
		// A copy that kept its 404 is a refused refill, not the shared value.
		if ( $backend && $keep && isset( $this->_cache_404[ $id ] ) ) {
			return false;
		}
		if ( $track && ! $keep ) {
			$exp = $expire > 0 ? time() + $expire : 0;
		} elseif ( $track ) {
			$exp = $this->_cache_exp[ $id ] ?? 0;
			// Without an entry the request copy never came from the shared value, which a rewrite must not replace.
			if ( $backend && ! isset( $this->_cache_exp[ $id ] ) ) {
				return false;
			}
			if ( $backend && $exp ) {
				$expire = $exp - time();
				if ( $expire <= 0 ) {
					return false;
				}
			}
		}

		if ( is_object( $data ) ) {
			$data = clone $data;
		}
		// Only a persistent group is serialized: a request-only value may hold what cannot be (a Closure).
		$payload = null;
		if ( $persistent ) {
			$envelope = $exp ? [ 'data' => $data, 'exp' => $exp ] : [ 'data' => $data ];
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Keep the PHP envelope readable by existing installations.
			$payload = $this->_igbinary ? igbinary_serialize( $envelope ) : serialize( $envelope );
		}
		if ( $backend && ! $this->_object_cache->$method( $id, $payload, $expire ) ) {
			// A refused refill may be an oversized value or a competing add. Never overwrite an existing runtime value.
			if ( 'add' === $method && array_key_exists( $id, $this->_cache_404 ) && ! array_key_exists( $id, $this->_cache ) ) {
				if ( ! $this->_object_cache->can_read( $group ) ) {
					$this->_cache[ $id ] = $data;
				} else {
					// Clear the previous miss so a read error cannot be mistaken for a new miss.
					unset( $this->_cache_404[ $id ] );
					$this->get( $key, $group, true, $found );
					if ( ! $found && isset( $this->_cache_404[ $id ] ) ) {
						$this->_cache[ $id ] = $data;
					}
				}
			} elseif ( ! array_key_exists( $id, $this->_cache ) ) {
				unset( $this->_cache_404[ $id ] );
			}
			return false;
		}

		$this->_cache[ $id ] = $data;

		if ( array_key_exists( $id, $this->_cache_404 ) ) {
			unset( $this->_cache_404[ $id ] );
		}

		if ( $persistent ) {
			$stored = $backend || $this->_object_cache->set( $id, $payload, $expire );
			// Only a write the backend acknowledged makes the deadline known; a counter rewrite leaves it as it was.
			if ( $track && ! $keep ) {
				if ( $stored ) {
					$this->_cache_exp[ $id ] = $exp;
				} else {
					unset( $this->_cache_exp[ $id ] );
				}
			}
			++$this->count_set;
		}

		return true;
	}

	/**
	 * Sets multiple values to the cache in one call.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param array  $data   Array of key and value to be set.
	 * @param string $group  Optional. Where the cache contents are grouped. Default empty.
	 * @param int    $expire Optional. When to expire the cache contents, in seconds.
	 *                       Default 0 (no expiration).
	 * @return bool[] Array of return values, grouped by key. Each value is always true.
	 */
	public function set_multiple( array $data, $group = '', $expire = 0 ) {
		$values = [];

		foreach ( $data as $key => $value ) {
			$values[ $key ] = $this->set( $key, $value, $group, $expire );
		}

		return $values;
	}

	/**
	 * Retrieves the cache contents, if it exists.
	 *
	 * The contents will be first attempted to be retrieved by searching by the
	 * key in the cache group. If the cache is hit (success) then the contents
	 * are returned.
	 *
	 * On failure, the number of cache misses will be incremented.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param int|string $key   The key under which the cache contents are stored.
	 * @param string     $group Optional. Where the cache contents are grouped. Default 'default'.
	 * @param bool       $force Optional. Force a backend lookup, including cached misses, for persistent groups.
	 * @param bool       $found Optional. Whether the key was found in the cache (passed by reference).
	 *                          Disambiguates a return of false, a storable value. Default null.
	 * @return mixed|false The cache contents on success, false on failure to retrieve contents.
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}

		if ( empty( $group ) ) {
			$group = 'default';
		}

		$id         = $this->_key( $key, $group );
		$persistent = ! $this->_object_cache->is_non_persistent( $group );

		$found       = false;
		$found_in_oc = false;
		$cache_val   = false;

		// Force bypasses the runtime copy only when the backend can actually answer for this group.
		$readable      = null;
		$force_backend = false;
		if ( $force && $persistent ) {
			$readable      = $this->_backend_readable( $group );
			$force_backend = $readable;
		}

		if ( array_key_exists( $id, $this->_cache ) && ! $force_backend ) {
			$found     = true;
			$cache_val = $this->_cache[ $id ];
			++$this->count_hit_incall;
		} elseif ( $persistent && ( $force_backend || ! array_key_exists( $id, $this->_cache_404 ) ) ) {
			if ( null === $readable ) {
				$readable = $this->_backend_readable( $group );
			}
			$v = $this->_object_cache->get( $id, $group );

			if ( is_string( $v ) ) {
				// igbinary starts with three NUL bytes. Serialized PHP arrays start with "a:".
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Match the warning suppression in maybe_unserialize().
				$v = $this->_igbinary && 0 === strncmp( $v, "\x00\x00\x00", 3 ) ? @igbinary_unserialize( $v ) : maybe_unserialize( $v );
			}

			// To be compatible with false val.
			if ( is_array( $v ) && array_key_exists( 'data', $v ) ) {
				++$this->count_hit;
				$found       = true;
				$found_in_oc = true;
				$cache_val   = $v['data'];
			} elseif ( ! $readable ) {
				// Local miss (read bypass or backend unavailable): the runtime is empty here; record 404 as the cache-aside refill marker.
				$this->_cache_404[ $id ] = 1;
				++$this->count_miss;
			} elseif ( false !== $v || $this->_object_cache->last_get_missed() ) {
				// Confirmed miss (or an unreadable payload): drop the stale runtime copy and cache the 404.
				unset( $this->_cache[ $id ], $this->_cache_exp[ $id ] );
				$this->_cache_404[ $id ] = 1;
				++$this->count_miss;
			} elseif ( array_key_exists( $id, $this->_cache ) ) {
				// Read error on a forced lookup: keep the runtime copy and never cache a 404 for a failed read.
				$found     = true;
				$cache_val = $this->_cache[ $id ];
				++$this->count_hit_incall;
			} else {
				// Read error without a runtime copy: report a miss without caching a 404.
				++$this->count_miss;
			}
		} else {
			++$this->count_miss_incall;
		}

		if ( is_object( $cache_val ) ) {
			$cache_val = clone $cache_val;
		}

		if ( $found_in_oc ) {
			$this->_cache[ $id ] = $cache_val;
			unset( $this->_cache_404[ $id ] );
			if ( ! $this->_object_cache->reads_ttl() ) {
				$this->_cache_exp[ $id ] = isset( $v['exp'] ) ? (int) $v['exp'] : 0;
			}
		}

		++$this->cache_total;

		return $cache_val;
	}

	/**
	 * Whether a backend read of this group may happen and the backend is currently usable.
	 *
	 * @param string $group Cache group name.
	 * @return bool
	 */
	private function _backend_readable( $group ) {
		return $this->_object_cache->can_read( $group ) && $this->_object_cache->usable();
	}

	/**
	 * Retrieves multiple values from the cache in one call.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param array  $keys  Array of keys under which the cache contents are stored.
	 * @param string $group Optional. Where the cache contents are grouped. Default 'default'.
	 * @param bool   $force Optional. Whether to force an update of the local cache
	 *                      from the persistent cache. Default false.
	 * @return array Array of return values, grouped by key. Each value is either
	 *               the cache contents on success, or false on failure.
	 */
	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$values = [];

		// Load the keys missing from the runtime cache with one backend read.
		if ( ! $force && is_array( $keys ) && ! $this->_object_cache->is_non_persistent( empty( $group ) ? 'default' : $group ) ) {
			$ids = [];
			foreach ( array_filter( $keys, 'is_scalar' ) as $key ) {
				$ids[ $this->_key( $key, $group ) ] = true;
			}
			$ids   = array_keys( array_diff_key( $ids, $this->_cache, $this->_cache_404 ) );
			$batch = count( $ids ) > 1 ? (array) $this->_object_cache->get( $ids, $group ) : [];
			foreach ( $ids as $id ) {
				$v = maybe_unserialize( $batch[ $id ] ?? null );
				unset( $batch[ $id ] );
				if ( is_array( $v ) && array_key_exists( 'data', $v ) ) {
					$this->_cache[ $id ]     = $v['data'];
					$this->_cache_exp[ $id ] = $v['exp'] ?? 0;
				} elseif ( false === $v ) {
					$this->_cache_404[ $id ] = 1;
				}
			}
		}

		foreach ( $keys as $key ) {
			$values[ $key ] = $this->get( $key, $group, $force );
		}

		return $values;
	}

	/**
	 * Removes the contents of the cache key in the group.
	 *
	 * If the cache key does not exist in the group, then nothing will happen.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param int|string $key   What the contents in the cache are called.
	 * @param string     $group Optional. Where the cache contents are grouped. Default 'default'.
	 * @return bool True on success, false if the contents were not deleted.
	 */
	public function delete( $key, $group = 'default' ) {
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}

		if ( empty( $group ) ) {
			$group = 'default';
		}

		$id = $this->_key( $key, $group );

		if ( array_key_exists( $id, $this->_cache ) ) {
			unset( $this->_cache[ $id ], $this->_cache_exp[ $id ], $this->_cache_404[ $id ] );
		}

		if ( $this->_object_cache->is_non_persistent( $group ) ) {
			return false;
		}

		return $this->_object_cache->delete( $id );
	}

	/**
	 * Deletes multiple values from the cache in one call.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param array  $keys  Array of keys to be deleted.
	 * @param string $group Optional. Where the cache contents are grouped. Default empty.
	 * @return bool[] Array of return values, grouped by key. Each value is either
	 *                true on success, or false if the contents were not deleted.
	 */
	public function delete_multiple( array $keys, $group = '' ) {
		$values = [];

		foreach ( $keys as $key ) {
			$values[ $key ] = $this->delete( $key, $group );
		}

		return $values;
	}

	/**
	 * Increments numeric cache item's value.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param int|string $key    The cache key to increment.
	 * @param int        $offset Optional. The amount by which to increment the item's value.
	 *                           Default 1.
	 * @param string     $group  Optional. The group the key is in. Default 'default'.
	 * @return int|false The item's new value on success, false on failure.
	 */
	public function incr( $key, $offset = 1, $group = 'default' ) {
		return $this->incr_desr( $key, $offset, $group, true );
	}

	/**
	 * Decrements numeric cache item's value.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @param int|string $key    The cache key to decrement.
	 * @param int        $offset Optional. The amount by which to decrement the item's value.
	 *                           Default 1.
	 * @param string     $group  Optional. The group the key is in. Default 'default'.
	 * @return int|false The item's new value on success, false on failure.
	 */
	public function decr( $key, $offset = 1, $group = 'default' ) {
		return $this->incr_desr( $key, $offset, $group, false );
	}

	/**
	 * Increments or decrements numeric cache item's value.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param int|string $key    The cache key to increment or decrement.
	 * @param int        $offset The amount by which to adjust the item's value.
	 * @param string     $group  Optional. The group the key is in. Default 'default'.
	 * @param bool       $incr   True to increment, false to decrement.
	 * @return int|false The item's new value on success, false on failure.
	 */
	public function incr_desr( $key, $offset = 1, $group = 'default', $incr = true ) {
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}

		if ( empty( $group ) ) {
			$group = 'default';
		}

		$cache_val = $this->get( $key, $group );

		if ( false === $cache_val ) {
			return false;
		}

		if ( ! is_numeric( $cache_val ) ) {
			$cache_val = 0;
		}

		$offset = (int) $offset;

		if ( $incr ) {
			$cache_val += $offset;
		} else {
			$cache_val -= $offset;
		}

		if ( $cache_val < 0 ) {
			$cache_val = 0;
		}

		// Rewrite only a key that still exists, keeping what is left of its lifetime.
		if ( ! $this->_store( $key, $cache_val, $group, \LiteSpeed\Object_Cache::KEEP_TTL, 'replace' ) ) {
			// A forced read settles the request copy: a confirmed miss drops it, a read error keeps it.
			$this->get( $key, $group, true );
			return false;
		}

		return $cache_val;
	}

	/**
	 * Clears the object cache of all data.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @return bool True when no backend is configured; otherwise whether the persistent cache was flushed.
	 */
	public function flush() {
		$this->flush_runtime();

		// Without a configured backend the runtime cache is the whole cache; a configured backend that fails still reports false.
		if ( ! $this->_object_cache->configured() ) {
			return true;
		}

		return $this->_object_cache->flush();
	}

	/**
	 * Removes all cache items from the in-memory runtime cache.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @return true Always returns true.
	 */
	public function flush_runtime() {
		$this->_cache     = [];
		$this->_cache_404 = [];
		$this->_cache_exp = [];

		return true;
	}

	/**
	 * Removes all cache items in a group.
	 *
	 * @since 5.4
	 * @access public
	 *
	 * @return true Always returns true.
	 */
	public function flush_group() {
		return true;
	}

	/**
	 * Sets the list of global cache groups.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param string|string[] $groups List of groups that are global.
	 */
	public function add_global_groups( $groups ) {
		$groups = (array) $groups;

		$this->_object_cache->add_global_groups( $groups );
	}

	/**
	 * Sets the list of non-persistent cache groups.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param string|string[] $groups A group or an array of groups to add.
	 */
	public function add_non_persistent_groups( $groups ) {
		$groups = (array) $groups;

		$this->_object_cache->add_non_persistent_groups( $groups );
	}

	/**
	 * Switches the internal blog ID.
	 *
	 * This changes the blog ID used to create keys in blog specific groups.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @param int $blog_id Blog ID.
	 */
	public function switch_to_blog( $blog_id ) {
		$blog_id           = (int) $blog_id;
		$this->blog_prefix = $this->multisite ? $blog_id . ':' : '';
	}

	/**
	 * Get the current instance object.
	 *
	 * @since 1.8
	 * @access public
	 *
	 * @return WP_Object_Cache The current instance.
	 */
	public static function get_instance() {
		if ( ! isset( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}
}
