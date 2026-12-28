<?php
// phpcs:ignoreFile

/**
 * The core plugin router class.
 *
 * This generate the valid action.
 *
 * @since       1.1.0
 */

namespace LiteSpeed;

defined('WPINC') || exit();

class Router extends Base {

	const LOG_TAG = '[Router]';

	const NONCE  = 'LSCWP_NONCE';
	const ACTION = 'LSCWP_CTRL';

	const ACTION_SAVE_SETTINGS_NETWORK = 'save-settings-network';
	const ACTION_DB_OPTM               = 'db_optm';
	const ACTION_PLACEHOLDER           = 'placeholder';
	const ACTION_AVATAR                = 'avatar';
	const ACTION_SAVE_SETTINGS         = 'save-settings';
	const ACTION_CLOUD                 = 'cloud';
	const ACTION_IMG_OPTM              = 'img_optm';
	const ACTION_HEALTH                = 'health';
	const ACTION_CRAWLER               = 'crawler';
	const ACTION_PURGE                 = 'purge';
	const ACTION_CONF                  = 'conf';
	const ACTION_ACTIVATION            = 'activation';
	const ACTION_CSS                   = 'css';
	const ACTION_UCSS                  = 'ucss';
	const ACTION_VPI                   = 'vpi';
	const ACTION_FPO                   = 'fpo';
	const ACTION_PRESET                = 'preset';
	const ACTION_IMPORT                = 'import';
	const ACTION_REPORT                = 'report';
	const ACTION_DEBUG2                = 'debug2';
	const ACTION_CDN_CLOUDFLARE        = 'CDN\Cloudflare';
	const ACTION_ADMIN_DISPLAY         = 'admin_display';
	const ACTION_GUEST                 = 'guest';
	const ACTION_MEDIA                 = 'media';
	const ACTION_TMP_DISABLE          = 'tmp_disable';

	// List all handlers here
	private static $_HANDLERS = array(
		self::ACTION_ADMIN_DISPLAY,
		self::ACTION_ACTIVATION,
		self::ACTION_AVATAR,
		self::ACTION_CDN_CLOUDFLARE,
		self::ACTION_CLOUD,
		self::ACTION_CONF,
		self::ACTION_CRAWLER,
		self::ACTION_CSS,
		self::ACTION_UCSS,
		self::ACTION_VPI,
		self::ACTION_FPO,
		self::ACTION_DB_OPTM,
		self::ACTION_DEBUG2,
		self::ACTION_GUEST,
		self::ACTION_HEALTH,
		self::ACTION_IMG_OPTM,
		self::ACTION_MEDIA,
		self::ACTION_PRESET,
		self::ACTION_IMPORT,
		self::ACTION_PLACEHOLDER,
		self::ACTION_PURGE,
		self::ACTION_REPORT,
	);

	const TYPE = 'litespeed_type';

	const DROP_QS_MAX_ARGS = 100;

	const ITEM_HASH       = 'hash';

	private static $_esi_enabled;
	private static $_is_ajax;
	private static $_is_logged_in;
	private static $_ip;
	private static $_action;
	private static $_is_admin_ip;
	private static $_frontend_path;

	/**
	 * Drop Query String arguments removed from this request, as sent.
	 *
	 * @var string[]
	 * @since 7.9.5
	 */
	private $_dropped_qs = [];

	/**
	 * Redirect to self to continue operation
	 *
	 * Note: must return when use this func. CLI/Cron call won't die in this func.
	 *
	 * @since  3.0
	 * @access public
	 */
	public static function self_redirect( $action, $type ) {
		if (defined('LITESPEED_CLI') || wp_doing_cron()) {
			Admin_Display::success('To be continued'); // Show for CLI
			return;
		}

		// Add i to avoid browser too many redirected warning
		$i = isset($_GET['litespeed_i']) && is_numeric($_GET['litespeed_i']) ? (int) $_GET['litespeed_i'] : 0;
		++$i;

		$link = Utility::build_url($action, $type, false, null, array( 'litespeed_i' => $i ));

		$url = html_entity_decode($link);
		exit( "<meta http-equiv='refresh' content='0;url=" . esc_attr( $url ) . "'>" );
	}

	/**
	 * Check if can run optimize
	 *
	 * @since  1.3
	 * @since  2.3.1 Relocated from cdn.cls
	 * @access public
	 */
	public function can_optm() {
		$can = true;

		if (is_user_logged_in() && $this->conf(self::O_OPTM_GUEST_ONLY)) {
			$can = false;
		} elseif (is_admin()) {
			$can = false;
		} elseif (is_feed()) {
			$can = false;
		} elseif (is_preview()) {
			$can = false;
		} elseif (self::is_ajax()) {
			$can = false;
		}

		if (self::_is_login_page()) {
			Debug2::debug('[Router] Optm bypassed: login/reg page');
			$can = false;
		}

		$can_final = apply_filters('litespeed_can_optm', $can);

		if ($can_final != $can) {
			Debug2::debug('[Router] Optm bypassed: filter');
		}

		return $can_final;
	}

	/**
	 * Check referer page to see if its from admin
	 *
	 * @since 2.4.2.1
	 * @access public
	 */
	public static function from_admin() {
		return !empty($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], get_admin_url()) === 0;
	}

	/**
	 * Check if it can use CDN replacement
	 *
	 * @since  1.2.3
	 * @since  2.3.1 Relocated from cdn.cls
	 * @access public
	 */
	public static function can_cdn() {
		$can = true;

		if (is_admin()) {
			if (!self::is_ajax()) {
				Debug2::debug2('[Router] CDN bypassed: is not ajax call');
				$can = false;
			}

			if (self::from_admin()) {
				Debug2::debug2('[Router] CDN bypassed: ajax call from admin');
				$can = false;
			}
		} elseif (is_feed()) {
			$can = false;
		} elseif (is_preview()) {
			$can = false;
		}

		/**
		 * Bypass cron to avoid deregister jq notice `Do not deregister the <code>jquery-core</code> script in the administration area.`
		 *
		 * @since  2.7.2
		 */
		if (wp_doing_cron()) {
			$can = false;
		}

		/**
		 * Bypass login/reg page
		 *
		 * @since  1.6
		 */
		if (self::_is_login_page()) {
			Debug2::debug('[Router] CDN bypassed: login/reg page');
			$can = false;
		}

		/**
		 * Bypass post/page link setting
		 *
		 * @since 2.9.8.5
		 */
		$rest_prefix = function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : apply_filters('rest_url_prefix', 'wp-json');
		if (
			!empty($_SERVER['REQUEST_URI']) &&
			REST::str_hit_uri($_SERVER['REQUEST_URI'], [$rest_prefix . '/wp/v2/media']) &&
			isset($_SERVER['HTTP_REFERER']) &&
			strpos($_SERVER['HTTP_REFERER'], 'wp-admin') !== false
		) {
			Debug2::debug('[Router] CDN bypassed: wp-json on admin page');
			$can = false;
		}

		$can_final = apply_filters('litespeed_can_cdn', $can);

		if ($can_final != $can) {
			Debug2::debug('[Router] CDN bypassed: filter');
		}

		return $can_final;
	}

	/**
	 * Check if is login page or not
	 *
	 * @since  2.3.1
	 * @access protected
	 */
	protected static function _is_login_page() {
		if (in_array($GLOBALS['pagenow'], array( 'wp-login.php', 'wp-register.php' ), true)) {
			return true;
		}

		return false;
	}

	/**
	 * UCSS/Crawler role simulator
	 *
	 * @since  1.9.1
	 * @since  3.3 Renamed from `is_crawler_role_simulation`
	 */
	public function is_role_simulation() {
		if (is_admin()) {
			return;
		}

		// The crawler only sends GET.
		if (empty($_COOKIE['litespeed_hash']) || empty($_SERVER['REQUEST_METHOD']) || 'GET' !== $_SERVER['REQUEST_METHOD']) {
			return;
		}

		self::debug('🪪 starting role validation');

		// Check if is from crawler
		// if ( empty( $_SERVER[ 'HTTP_USER_AGENT' ] ) || strpos( $_SERVER[ 'HTTP_USER_AGENT' ], Crawler::FAST_USER_AGENT ) !== 0 ) {
		// Debug2::debug( '[Router] user agent not match' );
		// return;
		// }
		$server_ip = $this->conf(self::O_SERVER_IP);
		if (!$server_ip || self::get_ip() !== $server_ip) {
			self::debug('❌❌ Role simulate uid denied! Not localhost visit!');
			Control::set_nocache('Role simulate uid denied');
			return;
		}

		// Hash validation
		if (!empty($_COOKIE['litespeed_hash'])) {
			$hash_data = self::get_option(self::ITEM_HASH, array());
			if ($hash_data && is_array($hash_data) && !empty($hash_data['hash']) && !empty($hash_data['ts']) && !empty($hash_data['uid'])) {
				$RUN_DURATION = $this->cls('Crawler')->get_crawler_duration();
				if (time() - $hash_data['ts'] < $RUN_DURATION && is_string($_COOKIE['litespeed_hash']) && is_string($hash_data['hash']) && hash_equals($hash_data['hash'], $_COOKIE['litespeed_hash']) && $this->_can_simulate($hash_data['uid'])) {
					self::debug('🪪 Role simulator hash matched, escalating user to be uid=' . $hash_data['uid']);
					wp_set_current_user($hash_data['uid']);
					// A simulated user only views pages.
					add_filter('rest_authentication_errors', function () {
						return new \WP_Error('rest_forbidden', 'Role simulation cannot use the REST API.', [ 'status' => 403 ]);
					}, PHP_INT_MAX);
					return;
				}
			}
		}

		self::debug('❌ WARNING: role simulator hash not match');
	}

	/**
	 * Whether the role simulator may act as this user: never one who can edit posts on any site.
	 *
	 * @since 7.9.5
	 * @param int $uid User ID.
	 * @return bool
	 */
	private function _can_simulate( $uid ) {
		if (user_can($uid, 'edit_posts')) {
			return false;
		}
		if (is_multisite()) {
			foreach (get_blogs_of_user($uid, true) as $blog) {
				switch_to_blog($blog->userblog_id);
				$can_edit = user_can($uid, 'edit_posts');
				restore_current_blog();
				if ($can_edit) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Get a security hash
	 *
	 * @since  3.3
	 */
	public function get_hash( $uid ) {
		// Check if this user has editor access or not
		if (!$this->_can_simulate($uid)) {
			self::debug('🛑 The user with id ' . $uid . ' has editor access, which is not allowed for the role simulator.');
			return '';
		}

		// As this is called only when starting crawling, not per page, no need to reuse
		$hash = Str::rrand(32);
		self::update_option(self::ITEM_HASH, array(
			'hash' => $hash,
			'ts' => time(),
			'uid' => $uid,
		));
		return $hash;
	}

	/**
	 * Get user role
	 *
	 * @since  1.6.2
	 */
	public static function get_role( $uid = null ) {
		if (defined('LITESPEED_WP_ROLE')) {
			return LITESPEED_WP_ROLE;
		}

		if ($uid === null) {
			$uid = get_current_user_id();
		}

		$role = false;
		if ($uid) {
			$user = get_userdata($uid);
			if (isset($user->roles) && is_array($user->roles)) {
				$tmp  = array_values($user->roles);
				$role = implode(',', $tmp); // Combine for PHP5.3 const compatibility
			}
		}
		Debug2::debug('[Router] get_role: ' . $role);

		if (!$role) {
			return $role;
			// Guest user
			Debug2::debug('[Router] role: guest');

			/**
			 * Fix double login issue
			 * The previous user init refactoring didn't fix this bcos this is in login process and the user role could change
			 *
			 * @see  https://github.com/litespeedtech/lscache_wp/commit/69e7bc71d0de5cd58961bae953380b581abdc088
			 * @since  2.9.8 Won't assign const if in login process
			 */
			if (substr_compare(wp_login_url(), $GLOBALS['pagenow'], -strlen($GLOBALS['pagenow'])) === 0) {
				return $role;
			}
		}

		define('LITESPEED_WP_ROLE', $role);

		return LITESPEED_WP_ROLE;
	}

	/**
	 * Get frontend path
	 *
	 * @since 1.2.2
	 * @access public
	 * @return boolean
	 */
	public static function frontend_path() {
		if (!isset(self::$_frontend_path)) {
			$frontend = rtrim( wp_normalize_path( ABSPATH ), '/' );
			$home     = wp_parse_url( get_option( 'home' ) );
			$site     = wp_parse_url( get_option( 'siteurl' ) );
			// Resolve own-directory installs without get_home_path()'s request-only SCRIPT_FILENAME assumption.
			if ( is_array( $home ) && is_array( $site ) && ! empty( $home['host'] ) && ! empty( $site['host'] ) && 0 === strcasecmp( $home['host'], $site['host'] ) ) {
				$home_path = isset( $home['path'] ) ? rtrim( rawurldecode( $home['path'] ), '/' ) : '';
				$site_path = isset( $site['path'] ) ? rtrim( rawurldecode( $site['path'] ), '/' ) : '';
				if ( $site_path !== $home_path && 0 === strpos( $site_path, $home_path . '/' ) ) {
					$suffix = substr( $site_path, strlen( $home_path ) );
					if ( ! preg_match( '#(^|/)\.{1,2}(/|$)#', $suffix ) && substr( $frontend, -strlen( $suffix ) ) === $suffix ) {
						$frontend = substr( $frontend, 0, -strlen( $suffix ) );
					}
				}
			}
			$frontend = realpath($frontend);

			self::$_frontend_path = $frontend;
		}
		return self::$_frontend_path;
	}

	/**
	 * Check if ESI is enabled or not
	 *
	 * @since 1.2.0
	 * @access public
	 * @return boolean
	 */
	public function esi_enabled() {
		if (!isset(self::$_esi_enabled)) {
			self::$_esi_enabled = defined('LITESPEED_ON') && $this->conf(self::O_ESI);
			if (!empty($_REQUEST[self::ACTION])) {
				self::$_esi_enabled = false;
			}
		}
		return self::$_esi_enabled;
	}

	/**
	 * Check if crawler is enabled on server level
	 *
	 * @since 1.1.1
	 * @access public
	 */
	public static function can_crawl() {
		if (isset($_SERVER['X-LSCACHE']) && strpos($_SERVER['X-LSCACHE'], 'crawler') === false) {
			return false;
		}

		// CLI will bypass this check as crawler library can always do the 428 check
		if (defined('LITESPEED_CLI')) {
			return true;
		}

		return true;
	}

	/**
	 * Check action
	 *
	 * @since 1.1.0
	 * @access public
	 * @return string
	 */
	public static function get_action() {
		if (!isset(self::$_action)) {
			self::$_action = false;
			self::cls()->verify_action();
			if (self::$_action) {
				defined('LSCWP_LOG') && Debug2::debug('[Router] LSCWP_CTRL verified: ' . var_export(self::$_action, true));
			}
		}
		return self::$_action;
	}

	/**
	 * Check if is logged in
	 *
	 * @since 1.1.3
	 * @access public
	 * @return boolean
	 */
	public static function is_logged_in() {
		if (!isset(self::$_is_logged_in)) {
			self::$_is_logged_in = is_user_logged_in();
		}
		return self::$_is_logged_in;
	}

	/**
	 * Check if is ajax call
	 *
	 * @since 1.1.0
	 * @access public
	 * @return boolean
	 */
	public static function is_ajax() {
		if (!isset(self::$_is_ajax)) {
			self::$_is_ajax = wp_doing_ajax();
		}
		return self::$_is_ajax;
	}

	/**
	 * Check if is admin ip
	 *
	 * @since 1.1.0
	 * @access public
	 * @return boolean
	 */
	public function is_admin_ip() {
		if (!isset(self::$_is_admin_ip)) {
			$ips = $this->conf(self::O_DEBUG_IPS);

			self::$_is_admin_ip = $this->ip_access($ips);
		}
		return self::$_is_admin_ip;
	}

	/**
	 * Get type value
	 *
	 * @since 1.6
	 * @access public
	 */
	public static function verify_type() {
		if (empty($_REQUEST[self::TYPE]) || !is_string($_REQUEST[self::TYPE])) {
			Debug2::debug('[Router] no type', 2);
			return false;
		}

		Debug2::debug('[Router] parsed type: ' . $_REQUEST[self::TYPE], 2);

		return $_REQUEST[self::TYPE];
	}

	/**
	 * Check privilege and nonce for the action
	 *
	 * @since 1.1.0
	 * @access private
	 */
	private function verify_action() {
		if (empty($_REQUEST[self::ACTION]) || !is_string($_REQUEST[self::ACTION])) {
			Debug2::debug2('[Router] LSCWP_CTRL bypassed empty');
			return;
		}

		$action = stripslashes($_REQUEST[self::ACTION]);

		if (!$action) {
			return;
		}

		$_is_public_action = false;

		// Each action must have a valid nonce unless its from admin ip and is public action
		// Validate requests nonce (from admin logged in page or cli)
		if (!$this->verify_nonce($action)) {
			// check if it is from admin ip
			if (!$this->is_admin_ip()) {
				Debug2::debug('[Router] LSCWP_CTRL query string - did not match admin IP: ' . $action);
				return;
			}

			// check if it is public action
			if (
				!in_array($action, array(
					Core::ACTION_QS_NOCACHE,
					Core::ACTION_QS_PURGE,
					Core::ACTION_QS_PURGE_SINGLE,
					Core::ACTION_QS_SHOW_HEADERS,
					Core::ACTION_QS_PURGE_ALL,
					Core::ACTION_QS_PURGE_EMPTYCACHE,
				))
			) {
				Debug2::debug('[Router] LSCWP_CTRL query string - did not match admin IP Actions: ' . $action);
				return;
			}

			if (apply_filters('litespeed_qs_forbidden', false)) {
				Debug2::debug('[Router] LSCWP_CTRL forbidden by hook litespeed_qs_forbidden');
				return;
			}

			$_is_public_action = true;
		}

		/* Now it is a valid action, lets log and check the permission */
		Debug2::debug('[Router] LSCWP_CTRL: ' . $action);

		// OK, as we want to do something magic, lets check if its allowed
		$_is_multisite       = is_multisite();
		$_is_network_admin   = $_is_multisite && is_network_admin();
		$_can_network_option = $_is_multisite && current_user_can('manage_network_options');
		$_can_option         = current_user_can('manage_options');

		switch ($action) {
			case self::ACTION_TMP_DISABLE: // Disable LSC for 24H
				if ( $_can_network_option || ( ! $_is_multisite && $_can_option ) ) {
					Debug2::tmp_disable();
					Admin::redirect("?page=litespeed-toolbox#settings-debug");
				} elseif ( $_is_multisite && $_can_option ) {
					self::_network_permission_error();
				}
				return;

			case self::ACTION_SAVE_SETTINGS_NETWORK: // Save network settings
            if ($_can_network_option) {
					self::$_action = $action;
				}
				return;

			case Core::ACTION_PURGE_BY:
				if ( defined( 'LITESPEED_ON' ) && ( $_can_network_option || $_can_option ) ) {
					self::$_action = $action;
				}
				return;

			case self::ACTION_DB_OPTM:
			if ($_can_network_option || ( ! $_is_multisite && $_can_option )) {
					self::$_action = $action;
				} elseif ( $_is_multisite && $_can_option ) {
					self::_network_permission_error();
				}
				return;

			case Core::ACTION_PURGE_EMPTYCACHE: // todo: moved to purge.cls type action
            if ((defined('LITESPEED_ON') || $_is_network_admin) && ($_can_network_option || (!$_is_multisite && $_can_option))) {
					self::$_action = $action;
				}
				return;

			case Core::ACTION_QS_NOCACHE:
			case Core::ACTION_QS_PURGE:
			case Core::ACTION_QS_PURGE_SINGLE:
			case Core::ACTION_QS_SHOW_HEADERS:
			case Core::ACTION_QS_PURGE_ALL:
			case Core::ACTION_QS_PURGE_EMPTYCACHE:
				// Purging every site needs a nonce and network permission; the admin IP alone is not enough.
				$allowed = Core::ACTION_QS_PURGE_EMPTYCACHE === $action && $_is_multisite ? ( ! $_is_public_action && $_can_network_option ) : ( $_is_public_action || $_can_option );
				if ( defined('LITESPEED_ON') && $allowed ) {
					self::$_action = $action;
				}
				return;

			case self::ACTION_ADMIN_DISPLAY:
			case self::ACTION_PLACEHOLDER:
			case self::ACTION_AVATAR:
			case self::ACTION_IMG_OPTM:
			case self::ACTION_MEDIA:
			case self::ACTION_CLOUD:
			case self::ACTION_CDN_CLOUDFLARE:
			case self::ACTION_CRAWLER:
			case self::ACTION_GUEST:
			case self::ACTION_PRESET:
			case self::ACTION_IMPORT:
			case self::ACTION_CSS:
			case self::ACTION_UCSS:
			case self::ACTION_VPI:
			case self::ACTION_FPO:
			case self::ACTION_CONF:
			case self::ACTION_ACTIVATION:
			case self::ACTION_HEALTH:
			case self::ACTION_SAVE_SETTINGS: // Save settings
            if ($_can_option && !$_is_network_admin) {
					self::$_action = $action;
				}
				return;

			case self::ACTION_DEBUG2:
			case self::ACTION_REPORT:
				if ( $_can_network_option || ( ! $_is_multisite && $_can_option ) ) {
					self::$_action = $action;
				} elseif ( $_is_multisite && $_can_option ) {
					self::_network_permission_error();
				}
				return;

			case self::ACTION_PURGE:
				$type = isset( $_REQUEST[ self::TYPE ] ) && is_string( $_REQUEST[ self::TYPE ] ) ? sanitize_key( wp_unslash( $_REQUEST[ self::TYPE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$network_only = in_array( $type, [ Purge::TYPE_PURGE_ALL_OBJECT, Purge::TYPE_PURGE_ALL_OPCACHE ], true );
				if ( $_can_network_option || ( $_can_option && ( ! $_is_multisite || ! $network_only ) ) ) {
					self::$_action = $action;
				}
				return;

			case Core::ACTION_DISMISS:
            /**
             * Non ajax call can dismiss too
             *
             * @since  2.9
             */
            // if ( self::is_ajax() ) {
            if ( $_can_option || $_can_network_option ) {
                self::$_action = $action;
            }
            // }
				return;

			default:
            Debug2::debug('[Router] LSCWP_CTRL match failed: ' . $action);
				return;
		}
	}

	/**
	 * Tell a subsite administrator why a network-only action was refused instead of ignoring it silently.
	 *
	 * @since 7.9.2
	 * @return void
	 */
	private static function _network_permission_error() {
		Debug2::debug( '[Router] Network-only action refused for a site administrator' );
		Admin_Display::error( __( 'This action requires network administrator permission.', 'litespeed-cache' ) );
	}

	/**
	 * Verify nonce
	 *
	 * @since 1.1.0
	 * @access public
	 * @param  string $action
	 * @return bool
	 */
	public function verify_nonce( $action ) {
		if (!isset($_REQUEST[self::NONCE]) || !wp_verify_nonce($_REQUEST[self::NONCE], $action)) {
			return false;
		} else {
			return true;
		}
	}

	/**
	 * Check if the ip is in the range
	 *
	 * @since 1.1.0
	 * @access public
	 */
	public function ip_access( $ip_list ) {
		if (!$ip_list) {
			return false;
		}
		if (!isset(self::$_ip)) {
			self::$_ip = self::get_ip();
		}

		if (!self::$_ip) {
			return false;
		}
		// $uip = explode('.', $_ip);
		// if(empty($uip) || count($uip) != 4) Return false;
		// foreach($ip_list as $key => $ip) $ip_list[$key] = explode('.', trim($ip));
		// foreach($ip_list as $key => $ip) {
		// if(count($ip) != 4) continue;
		// for($i = 0; $i <= 3; $i++) if($ip[$i] == '*') $ip_list[$key][$i] = $uip[$i];
		// }
		return in_array(self::$_ip, $ip_list);
	}

	/**
	 * Get client ip
	 *
	 * @since 1.1.0
	 * @since  1.6.5 changed to public
	 * @access public
	 * @return string
	 */
	public static function get_ip() {
		$_ip = '';
		// if ( function_exists( 'apache_request_headers' ) ) {
		// $apache_headers = apache_request_headers();
		// $_ip = ! empty( $apache_headers['True-Client-IP'] ) ? $apache_headers['True-Client-IP'] : false;
		// if ( ! $_ip ) {
		// $_ip = ! empty( $apache_headers['X-Forwarded-For'] ) ? $apache_headers['X-Forwarded-For'] : false;
		// $_ip = explode( ',', $_ip );
		// $_ip = $_ip[ 0 ];
		// }

		// }

		if (!$_ip) {
			$_ip = !empty($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : false;
		}
		return $_ip;
	}

	/**
	 * Check if opcode cache is enabled
	 *
	 * @since  1.8.2
	 * @access public
	 */
	public static function opcache_enabled() {
		return function_exists('opcache_reset') && ini_get('opcache.enable');
	}

	/**
	 * Check whether the main request script is outside the OPcache API prefix.
	 * https://www.php.net/manual/en/opcache.configuration.php#ini.opcache.restrict-api
	 *
	 * @since  7.3
	 * @access public
	 */
	public static function opcache_restricted($file)
	{
		$restrict_value = (string) ini_get('opcache.restrict_api');
		if ('' !== $restrict_value) {
			if ( !$file || 0 !== strpos($file, $restrict_value) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove Drop Query String arguments from the request before WordPress reads it.
	 *
	 * The server drops them from the cache key, so the page must not be generated from them either, whatever form a component reflects the URL in.
	 *
	 * @since 7.9.4
	 * @return void
	 */
	public function drop_qs() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( is_admin() || ! in_array( $method, [ 'GET', 'HEAD' ], true ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		// Use the same option values as the cache-key rules.
		$options  = $this->get_options();
		$patterns = [];
		foreach ( (array) $options[ Base::O_CACHE_DROP_QS ] as $rule ) {
			if ( ! is_string( $rule ) ) {
				continue;
			}
			$rule = trim( $rule );
			if ( '' === $rule ) {
				continue;
			}
			// CacheKeyModify uses case-sensitive names and a trailing '*' prefix.
			$prefix     = '*' === substr( $rule, -1 );
			$patterns[] = preg_quote( $prefix ? substr( $rule, 0, -1 ) : $rule, '/' ) . ( $prefix ? '' : '(?:=|&|\z)' );
		}
		if ( ! $patterns ) {
			return;
		}
		// Also for a request without arguments: its cached redirect would answer the visitors that have them.
		add_filter( 'wp_redirect', [ $this, 'keep_dropped_qs_on_redirect' ], 99 );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Raw URL kept as is; only arguments are removed.
		$uri = explode( '?', $_SERVER['REQUEST_URI'], 2 );
		if ( ! isset( $uri[1] ) || '' === $uri[1] ) {
			return;
		}
		if ( substr_count( $uri[1], '&' ) > self::DROP_QS_MAX_ARGS ) {
			Control::set_nocache_hard( 'too many query string arguments' );
		}
		$pattern = '/\A(?:' . implode( '|', $patterns ) . ')/';
		$parts   = preg_split( '/(?<=&)/', $uri[1], -1, PREG_SPLIT_NO_EMPTY );
		$kept    = [];
		foreach ( $parts as $part ) {
			if ( ! preg_match( $pattern, $part ) ) {
				$kept[] = $part;
				continue;
			}
			// PHP keys `utm[x]=1` as `utm` and `utm.x` as `utm_x`, so unset the name the way PHP parsed it.
			$name = strtr( explode( '[', urldecode( explode( '=', rtrim( $part, '&' ), 2 )[0] ), 2 )[0], ' .', '__' );
			unset( $_GET[ $name ], $_REQUEST[ $name ] );
			$this->_dropped_qs[] = rtrim( $part, '&' );
		}
		$query = implode( '', $kept );
		if ( $query === $uri[1] ) {
			return;
		}
		$query                   = rtrim( $query, '&' );
		$_SERVER['QUERY_STRING'] = $query;
		$_SERVER['REQUEST_URI']  = $uri[0] . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Put the dropped arguments back on a same-site redirect, and never cache it.
	 *
	 * The dropped arguments are not in the cache key, so a cached redirect would give every visitor the first visitor's arguments, or none. Credit: tomwattsca (PR#1111).
	 *
	 * @since 7.9.5
	 * @param string $location Redirect target.
	 * @return string
	 */
	public function keep_dropped_qs_on_redirect( $location ) {
		if ( ! $location || ! is_string( $location ) ) {
			return $location;
		}
		// Judge the target as WordPress will send it.
		$location = wp_sanitize_redirect( $location );
		$parts    = wp_parse_url( $location );
		// Same site: a relative target, or the site's own host.
		if ( ! $location || ! $parts || ( isset( $parts['host'] ) ? ! Utility::internal( $parts['host'] ) : isset( $parts['scheme'] ) ) ) {
			return $location;
		}
		Control::set_nocache_hard( 'same-site redirect with Drop Query String' );
		// A fragment-only target inherits the whole query from the browser.
		if ( ! $this->_dropped_qs || '#' === $location[0] ) {
			return $location;
		}
		// An argument the target already sets keeps the target's value.
		$own = [];
		if ( isset( $parts['query'] ) ) {
			foreach ( explode( '&', $parts['query'] ) as $part ) {
				$own[ urldecode( explode( '=', $part, 2 )[0] ) ] = true;
			}
		}
		$add = [];
		foreach ( $this->_dropped_qs as $part ) {
			if ( ! isset( $own[ urldecode( explode( '=', $part, 2 )[0] ) ] ) ) {
				$add[] = $part;
			}
		}
		if ( $add ) {
			$url      = explode( '#', $location, 2 );
			$url[0]  .= ( false === strpos( $url[0], '?' ) ? '?' : '&' ) . implode( '&', $add );
			$location = implode( '#', $url );
		}
		return $location;
	}

	/**
	 * Handle static files
	 *
	 * @since  3.0
	 */
	public function serve_static() {
		if (!empty($_SERVER['SCRIPT_URI'])) {
			if (strpos($_SERVER['SCRIPT_URI'], LITESPEED_STATIC_URL . '/') !== 0) {
				return;
			}
			$path = substr($_SERVER['SCRIPT_URI'], strlen(LITESPEED_STATIC_URL . '/'));
		} elseif (!empty($_SERVER['REQUEST_URI'])) {
			$static_path = parse_url(LITESPEED_STATIC_URL, PHP_URL_PATH) . '/';
			if (strpos($_SERVER['REQUEST_URI'], $static_path) !== 0) {
				return;
			}
			$path = substr(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen($static_path));
		} else {
			return;
		}

		$path = explode('/', $path, 2);

		if (empty($path[0]) || empty($path[1])) {
			return;
		}

		switch ($path[0]) {
			case 'avatar':
            $this->cls('Avatar')->serve_static($path[1]);
				break;

			case 'localres':
            $this->cls('Localization')->serve_static($path[1]);
				break;

			default:
				break;
		}
	}

	/**
	 * Handle all request actions from main cls
	 *
	 * This is different than other handlers
	 *
	 * @since  3.0
	 * @access public
	 */
	public function handler( $cls ) {
		if (!in_array($cls, self::$_HANDLERS)) {
			return;
		}

		return $this->cls($cls)->handler();
	}
}
