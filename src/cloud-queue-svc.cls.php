<?php
/**
 * Shared base for QC queue-driven svcs.
 *
 * Hosts the cron loop, per-row try_later waits, allowance check, and Cloud::post
 * orchestration that UCSS / CCSS / VPI / FPO all share. Each concrete
 * svc supplies only the bits that actually differ: svc id, payload
 * builder, response data key, and save action.
 *
 * @since   8.1
 * @package LiteSpeed
 */

namespace LiteSpeed;

defined( 'WPINC' ) || exit();

/**
 * Abstract base for queue-driven QUIC.cloud svcs.
 *
 * @since 8.1
 */
abstract class Cloud_Queue_Svc extends Base {

	const TYPE_GEN     = 'gen';
	const TYPE_CLEAR_Q = 'clear_q';

	/**
	 * In-memory working queue.
	 *
	 * @var array
	 */
	protected $_queue;

	/**
	 * Svc id slug.
	 *
	 * Used as queue type, Cloud::SVC_* suffix, and summary key prefix.
	 *
	 * @return string
	 */
	abstract protected function _svc_id();

	/**
	 * Response field name that carries the generated payload.
	 *
	 * @return string
	 */
	abstract protected function _data_key();

	/**
	 * Build the request body sent to Cloud::post.
	 *
	 * @param string $queue_k Queue key.
	 * @param array  $v       Queue item.
	 * @return array
	 */
	abstract protected function _build_payload( $queue_k, $v );

	/**
	 * Persist the generated data.
	 *
	 * Returning false signals the caller to treat the item as failed and drop
	 * it from the queue without claiming success.
	 *
	 * @param mixed  $data    Value at the response data key.
	 * @param string $queue_k Queue key.
	 * @param array  $v       Queue item.
	 * @return bool|void True / void on success, false to abort.
	 */
	abstract protected function _save_result( $data, $queue_k, $v );

	/**
	 * Cloud::post HTTP timeout in seconds.
	 *
	 * @return int
	 */
	protected function _post_timeout() {
		return 30;
	}

	/**
	 * PHP max_execution_time set before issuing the request.
	 *
	 * @return int
	 */
	protected function _php_time_limit() {
		return 120;
	}

	/**
	 * Maximum queue length before refusing new ordinary entries.
	 *
	 * @return int
	 */
	protected function _max_queue_size() {
		return 500;
	}

	/**
	 * Add or refresh a page in the loaded queue. The caller saves the queue.
	 *
	 * Priority pages go first and may displace the tail when full. Existing
	 * ordinary entries keep their position, even in a legacy oversized queue.
	 *
	 * @param string $queue_k     Queue key.
	 * @param array  $item        Queue payload.
	 * @param string $request_url Original page URL, before service URL filters.
	 * @return bool Whether the item was accepted.
	 */
	protected function _enqueue( $queue_k, $item, $request_url ) {
		// Match the front page by URL so this works in cron and admin too, where is_front_page() is unreliable.
		$is_front_page = untrailingslashit( $request_url ) === untrailingslashit( home_url( '/' ) );
		// Service filters: litespeed_ccss_priority, litespeed_ucss_priority, litespeed_vpi_priority and litespeed_fpo_priority.
		$priority = (bool) apply_filters( 'litespeed_' . $this->_svc_id() . '_priority', $is_front_page, $request_url );
		if ( ! isset( $this->_queue[ $queue_k ] ) && count( $this->_queue ) >= $this->_max_queue_size() ) {
			if ( ! $priority ) {
				self::debug( 'Queue is full - ' . $this->_max_queue_size() );
				return false;
			}
			// Replace one pending item; do not bulk-trim legacy oversized queues.
			array_pop( $this->_queue );
		}

		// A row waiting for its QUIC.cloud result keeps the request it sent (a CCSS key may be shared by several URLs of one post type).
		if ( ! empty( $this->_queue[ $queue_k ]['try_later'] ) ) {
			$item = $this->_queue[ $queue_k ];
		}

		if ( $priority ) {
			unset( $this->_queue[ $queue_k ] );
			$this->_queue = [ $queue_k => $item ] + $this->_queue;
		} else {
			$this->_queue[ $queue_k ] = $item;
		}
		return true;
	}

	/**
	 * Summary key for the in-flight request timestamp (300s gate).
	 *
	 * @return string
	 */
	protected function _curr_request_key() {
		return 'curr_request_' . $this->_svc_id();
	}

	/**
	 * Summary key for the last successful request timestamp. Read by admin
	 * templates; concrete classes whose tpl reads a legacy key (e.g. UCSS/VPI
	 * read `last_request`) must override.
	 *
	 * @return string
	 */
	protected function _last_request_key() {
		return 'last_request_' . $this->_svc_id();
	}

	/**
	 * Summary key for the last successful request duration. Mirrors
	 * _last_request_key() naming so UCSS/VPI emit the unsuffixed `last_spent`
	 * the dashboard expects.
	 *
	 * @return string
	 */
	protected function _last_spent_key() {
		return str_replace( 'last_request', 'last_spent', $this->_last_request_key() );
	}

	/**
	 * Seconds until a queue row may be sent again to fetch its result: QUIC.cloud answered it with `try_later`.
	 *
	 * @param mixed $row Queue row.
	 * @return int 0 when the row may be sent now.
	 */
	public static function try_later_left( $row ) {
		return is_array( $row ) && ! empty( $row['try_later'] ) ? max( 0, (int) $row['try_later'] - time() ) : 0;
	}

	/**
	 * A queue row's waiting state for the queue lists, or '' when it is not waiting.
	 *
	 * @param mixed $row Queue row.
	 * @return string Plain text.
	 */
	public static function try_later_label( $row ) {
		$left = self::try_later_left( $row );
		if ( ! $left ) {
			return '';
		}
		/* translators: %s: a time span, e.g. "30 secs" */
		return sprintf( __( 'Waiting for result, check again in %s', 'litespeed-cache' ), human_time_diff( time(), time() + $left ) );
	}

	/**
	 * After a manual run: say how many rows wait for their QUIC.cloud result, and when the first is checked again.
	 *
	 * @return void
	 */
	protected function _try_later_notice() {
		$lefts = array_filter( array_map( [ __CLASS__, 'try_later_left' ], $this->load_queue( $this->_svc_id() ) ) );
		if ( ! $lefts ) {
			return;
		}
		$n = count( $lefts );
		/* translators: 1: number of queued items, 2: a time span, e.g. "30 secs" */
		Admin_Display::info( sprintf( _n( '%1$d item is waiting for its QUIC.cloud result; it will be checked again in about %2$s.', '%1$d items are waiting for their QUIC.cloud results; the first will be checked again in about %2$s.', $n, 'litespeed-cache' ), $n, human_time_diff( time(), time() + min( $lefts ) ) ) );
	}

	/**
	 * Service name in admin notices.
	 *
	 * @return string
	 */
	protected function _svc_label() {
		return strtoupper( $this->_svc_id() );
	}

	/**
	 * Resolve the Cloud::SVC_* constant for this svc.
	 *
	 * @return string
	 */
	protected function _svc_const() {
		return constant( Cloud::class . '::SVC_' . strtoupper( $this->_svc_id() ) );
	}

	/**
	 * Validate a queue item before dispatching to Cloud. Concrete classes
	 * override to guard against malformed legacy rows that would otherwise
	 * burn a QC request and persist a bogus mapping.
	 *
	 * @param string $queue_k Queue key.
	 * @param array  $v       Queue item.
	 * @return bool True to dispatch, false to silently drop.
	 */
	protected function _valid_queue_item( $queue_k, $v ) {
		return true;
	}

	/**
	 * Whether a queue item is sent without local credit: QUIC.cloud decides if it is free.
	 *
	 * @param array $v Queue item.
	 * @return bool
	 */
	protected function _free_item( $v ) {
		return false;
	}

	/**
	 * Static cron entry point invoked by WP cron and admin actions.
	 *
	 * Every run walks the whole queue, one run per service at a time; it pauses on 'out_of_quota' / 'svc_hot'.
	 *
	 * @param bool $manual Admin-started run: skips the 300s in-flight check at the start.
	 * @return mixed
	 */
	public static function cron( $manual = false ) {
		$_instance = static::cls();
		return $_instance->_cron_handler( $manual );
	}

	/**
	 * Runs the queue under the service's run lock: one run per service at a time, cron or manual.
	 *
	 * A second run would send the same rows again. A filesystem that cannot lock runs without one.
	 *
	 * @param bool $manual Admin-started run: skips the 300s in-flight check at the start.
	 * @return void
	 */
	protected function _cron_handler( $manual ) {
		$path = LITESPEED_STATIC_DIR . $this->_build_filepath_prefix( $this->_svc_id() ) . '.litespeed_run.lock';
		if ( ! file_exists( $path ) ) {
			// Creates the service folder too, as save_queue() does.
			File::save( $path, '', true );
		}
		$lock = file_exists( $path ) ? fopen( $path, 'c' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() needs the handle.
		if ( $lock && ! flock( $lock, LOCK_EX | LOCK_NB, $held ) ) {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$lock = false;
			// Refused without being held: a filesystem that cannot lock. Run without one.
			if ( $held ) {
				self::debug( 'Queue run bypassed: another run is in progress' );
				if ( ! wp_doing_cron() ) {
					/* translators: %s: queue service name, e.g. CCSS */
					Admin_Display::info( sprintf( __( 'The %s queue is already running.', 'litespeed-cache' ), $this->_svc_label() ) );
				}
				return;
			}
		}

		try {
			$this->_run_queue( $manual );
		} finally {
			if ( $lock ) {
				flock( $lock, LOCK_UN );
				fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/**
	 * Queue loop, run under the lock. Walks the whole queue, honors throttling, and dispatches each due item to _send_req().
	 *
	 * @param bool $manual Admin-started run: skips the 300s in-flight check at the start.
	 * @return void
	 */
	protected function _run_queue( $manual ) {
		$type         = $this->_svc_id();
		$this->_queue = $this->load_queue( $type );

		if ( empty( $this->_queue ) ) {
			return;
		}

		$curr_key = $this->_curr_request_key();
		if ( ! $manual ) {
			if ( ! empty( $this->_summary[ $curr_key ] )
				&& time() - (int) $this->_summary[ $curr_key ] < 300
				&& ! $this->conf( self::O_DEBUG ) ) {
				self::debug( 'Last request not done' );
				return;
			}
		}

		foreach ( $this->_queue as $k => $v ) {
			if ( ! $this->_valid_queue_item( $k, $v ) ) {
				self::debug( 'invalid queue item, dropping [tag] ' . $k );
				$this->_queue = $this->load_queue( $type );
				unset( $this->_queue[ $k ] );
				$this->save_queue( $type, $this->_queue );
				continue;
			}

			// QUIC.cloud asked to fetch this row's result later: the row waits, the next one goes.
			if ( self::try_later_left( $v ) ) {
				continue;
			}

			self::debug( 'cron job [request] ' . substr( hash( 'sha256', (string) $k ), 0, 12 ) . ( ! empty( $v['is_mobile'] ) ? ' 📱 ' : '' ) );

			$res = $this->_send_req( $k, $v );

			if ( ! $res ) {
				// Reload to avoid clobbering concurrent writes, then drop the item.
				// Settled decision: a failed result drops. See AGENTS.md "Settled decisions".
				$this->_queue = $this->load_queue( $type );
				unset( $this->_queue[ $k ] );
				$this->save_queue( $type, $this->_queue );
				continue;
			}

			if ( 'out_of_quota' === $res || 'svc_hot' === $res ) {
				return;
			}

			if ( is_array( $res ) && ! empty( $res['try_later'] ) ) {
				// The row stays queued and is sent again, to fetch its result, once the deadline passes.
				$this->_queue = $this->load_queue( $type );
				if ( isset( $this->_queue[ $k ] ) ) {
					$this->_queue[ $k ]['try_later'] = time() + (int) $res['try_later'];
					if ( ! $this->save_queue( $type, $this->_queue ) ) {
						// Unsaved, the row would be sent again at once: stop this run.
						self::debug( '❌ try_later not saved [request] ' . substr( hash( 'sha256', (string) $k ), 0, 12 ) );
						if ( ! wp_doing_cron() ) {
							Admin_Display::error( __( 'The queue could not be saved: a request waiting for its QUIC.cloud result may be sent again too early.', 'litespeed-cache' ) );
						}
						return;
					}
				}
				self::debug( 'try_later ' . (int) $res['try_later'] . 's [request] ' . substr( hash( 'sha256', (string) $k ), 0, 12 ) );
			}
		}
	}

	/**
	 * Dispatch one queue item to Cloud::post and persist the result.
	 *
	 * @param string $queue_k Queue key.
	 * @param array  $v       Queue item.
	 * @return bool|string|array True on success, 'out_of_quota'/'svc_hot' to abort (the item stays queued; 'svc_hot' also covers a rate_limit refusal), [try_later=>ttl] when the result is not ready yet, false on error.
	 */
	private function _send_req( $queue_k, $v ) {
		$svc = $this->_svc_const();

		$err       = false;
		$allowance = $this->cls( 'Cloud' )->allowance( $svc, $err );
		if ( ! $allowance && ! $this->_free_item( $v ) ) {
			self::debug( '❌ No credit: ' . $err );
			$err && Admin_Display::error( Error::msg( $err ) );
			return 'out_of_quota';
		}

		set_time_limit( $this->_php_time_limit() );

		$curr_key                    = $this->_curr_request_key();
		$this->_summary[ $curr_key ] = time();
		self::save_summary();

		$data = $this->_build_payload( $queue_k, $v );

		$json = Cloud::post( $svc, $data, $this->_post_timeout() );
		if ( ! is_array( $json ) ) {
			return $json;
		}

		if ( ! empty( $json['try_later'] ) ) {
			$ttl = (int) $json['try_later'];
			self::debug( 'Server requested try later: ' . $ttl . ' seconds' );
			self::save_summary( [ $curr_key => 0 ], true );
			return [ 'try_later' => $ttl ];
		}

		if ( empty( $json['status'] ) ) {
			self::debug( '❌ No status in response' );
			return false;
		}

		$data_key = $this->_data_key();
		$data_val = isset( $json[ $data_key ] ) ? $json[ $data_key ] : null;
		if ( empty( $data_val ) ) {
			self::debug( '❌ No ' . $data_key . ' data [status] ' . $json['status'] );
		}

		self::debug( '✅ Received ' . $data_key . ', saving...' );
		// Concrete _save_result decides whether empty data is a hard error
		// (returns false to drop without success accounting) or a sentinel to
		// persist as-is (returns true to mark the URL as processed).
		if ( false === $this->_save_result( $data_val, $queue_k, $v ) ) {
			self::debug( '❌ _save_result returned false [k] ' . $queue_k );
			return false;
		}

		// Reload to avoid clobbering concurrent writes, then drop the item.
		$type         = $this->_svc_id();
		$this->_queue = $this->load_queue( $type );
		unset( $this->_queue[ $queue_k ] );
		$this->save_queue( $type, $this->_queue );
		self::debug( 'Removed from queue [q_k] ' . $queue_k );

		$curr_time                                    = (int) $this->_summary[ $curr_key ];
		$this->_summary[ $this->_last_spent_key() ]   = time() - $curr_time;
		$this->_summary[ $this->_last_request_key() ] = $curr_time;
		$this->_summary[ $curr_key ]                  = 0;
		self::save_summary();

		return true;
	}

	/**
	 * Admin action handler dispatched by Router.
	 *
	 * @return void
	 */
	public function handler() {
		$type = Router::verify_type();

		switch ( $type ) {
			case static::TYPE_GEN:
				static::cron( true );
				$this->_try_later_notice();
				break;

			case static::TYPE_CLEAR_Q:
				$this->clear_q( $this->_svc_id() );
				break;

			default:
				break;
		}

		Admin::redirect();
	}
}
