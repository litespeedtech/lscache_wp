<?php
/**
 * Site settings and requests for delegated toolbar purges.
 *
 * @package LiteSpeed
 */

namespace LiteSpeed;

use LiteSpeed\Thirdparty\WooCommerce;

defined( 'WPINC' ) || exit;

/**
 * Manages the policy, toolbar, and form requests for delegated purges.
 */
class Delegated_Purge extends Root {
	const OPTION        = 'settings';
	const FORM_MARKER   = 'delegated_purge_form';
	const FORM_NONCE    = 'delegated_purge_nonce';
	const FORM_COMPLETE = 'delegated_purge_complete';
	const POST_ACTION   = 'litespeed_delegated_purge';
	const MENU_ID       = 'litespeed-delegated-purge';

	private const RESULT_ARG = 'litespeed_delegated_purge_result';

	/**
	 * Whether this response needs private HTTP cache headers.
	 *
	 * @var bool
	 */
	private static $_protect_toolbar_http = false;

	/**
	 * The exact operations available for delegation.
	 *
	 * @return array<string,string>
	 */
	public static function operations() {
		return [
			'current'    => __( 'Purge Current URL', 'litespeed-cache' ),
			'all'        => __( 'Purge All Site Cache', 'litespeed-cache' ),
			'pages'      => __( 'Purge All Pages', 'litespeed-cache' ),
			'posts'      => __( 'Purge All Posts', 'litespeed-cache' ),
			'categories' => __( 'Purge All Categories', 'litespeed-cache' ),
			'products'   => __( 'Purge All Products', 'litespeed-cache' ),
		];
	}

	/**
	 * Get registered roles that can use the delegated menu.
	 *
	 * @return array<string,string>
	 */
	public static function roles() {
		$wp_roles = wp_roles();
		$roles    = $wp_roles->get_names();
		foreach ( array_keys( $roles ) as $role_id ) {
			if ( $wp_roles->get_role( $role_id )->has_cap( 'manage_options' ) ) {
				unset( $roles[ $role_id ] );
			}
		}
		return $roles;
	}

	/**
	 * Read the current site's policy, failing closed on an invalid record.
	 *
	 * @return array
	 */
	public static function settings() {
		$default = [
			'enabled' => false,
			'roles'   => array_fill_keys( array_keys( self::operations() ), [] ),
		];
		// Read the JSON option as a scalar before decoding to reject unexpected WP option types.
		$stored = self::get_option( self::OPTION );
		$stored = is_string( $stored ) ? json_decode( $stored, true ) : null;
		if ( ! is_array( $stored ) || 2 !== count( $stored ) || ! is_bool( $stored['enabled'] ?? null ) || ! is_array( $stored['roles'] ?? null )
			|| count( $stored['roles'] ) !== count( $default['roles'] ) ) {
			return $default;
		}

		foreach ( $default['roles'] as $operation => $unused ) {
			$roles = $stored['roles'][ $operation ] ?? null;
			if ( ! is_array( $roles ) || array_values( $roles ) !== $roles ) {
				return $default;
			}
			foreach ( $roles as $role ) {
				if ( ! is_string( $role ) || '' === $role ) {
					return $default;
				}
			}
		}

		return $stored;
	}

	/**
	 * Create a session nonce even if an ESI wildcard rule matches the action.
	 *
	 * @param string $action The nonce action.
	 * @return string
	 */
	private static function _create_nonce( $action ) {
		return function_exists( 'wp_create_nonce_litespeed_esi' ) ? wp_create_nonce_litespeed_esi( $action ) : wp_create_nonce( $action );
	}

	/**
	 * Create the nonce for the permissions shown in the site's Cache form.
	 *
	 * @param array $settings Stored policy displayed in the form.
	 * @param array $roles    Roles available in the form.
	 * @return string
	 */
	public static function save_nonce( $settings, $roles ) {
		return self::_create_nonce( self::_save_nonce_action( self::_editable_settings( $settings, $roles ) ) );
	}

	/**
	 * Put the visible policy in a stable order and omit roles absent from the form.
	 *
	 * @param array $settings Stored policy.
	 * @param array $roles    Editable role names keyed by role ID.
	 * @return array
	 */
	private static function _editable_settings( $settings, $roles ) {
		$editable = [ 'enabled' => $settings['enabled'], 'roles' => [] ];
		$role_ids = array_keys( $roles );
		foreach ( array_keys( self::operations() ) as $operation ) {
			$selected = array_unique( array_intersect( $settings['roles'][ $operation ], $role_ids ) );
			sort( $selected, SORT_STRING );
			$editable['roles'][ $operation ] = $selected;
		}
		return $editable;
	}

	/**
	 * Bind the settings nonce to a site and a canonical policy.
	 *
	 * @param array $settings Canonical site policy.
	 * @return string
	 */
	private static function _save_nonce_action( $settings ) {
		return 'litespeed_save_delegated_purge:' . get_current_blog_id() . ':' . hash( 'sha256', wp_json_encode( $settings ) );
	}

	/**
	 * Validate the complete Cache form and recognize unchanged permissions.
	 *
	 * @param array $raw_data Already unslashed Cache POST fields.
	 * @return array|false|null The proposed edit, false on error, or null when no edit is needed.
	 */
	public static function prepare_save( $raw_data ) {
		$fields = [ self::FORM_MARKER, self::FORM_NONCE, self::FORM_COMPLETE, 'delegated_purge_enabled', 'delegated_purge_roles' ];
		if ( ! array_intersect_key( $raw_data, array_flip( $fields ) ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The request method is compared to one literal.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || is_network_admin() || ! current_user_can( 'manage_options' ) || ! wp_get_session_token() ) {
			Admin_Display::error( __( 'You cannot update delegated purge permissions.', 'litespeed-cache' ) );
			return false;
		}

		$nonce    = $raw_data[ self::FORM_NONCE ] ?? null;
		$enroll   = $raw_data[ Admin_Settings::ENROLL ] ?? null;
		$settings = self::_submitted_settings( $raw_data );
		if ( '1' !== ( $raw_data[ self::FORM_MARKER ] ?? null ) || '1' !== ( $raw_data[ self::FORM_COMPLETE ] ?? null )
			|| ! is_string( $nonce ) || '' === $nonce || ! is_array( $enroll ) || ! $enroll || array_values( $enroll ) !== $enroll || ! $settings ) {
			Admin_Display::error( __( 'Delegated purge permissions were not updated. Submit the complete form with valid roles.', 'litespeed-cache' ) );
			return false;
		}

		foreach ( $enroll as $id ) {
			if ( ! is_string( $id ) || '' === trim( $id ) ) {
				Admin_Display::error( __( 'Delegated purge permissions were not updated. Submit the complete form with valid roles.', 'litespeed-cache' ) );
				return false;
			}
		}

		// An untouched form must never rewrite permissions, even if its grants are now obsolete.
		if ( wp_verify_nonce( $nonce, self::_save_nonce_action( $settings ) ) ) {
			return null;
		}
		if ( ! self::_validate_edit( $settings, $nonce, self::settings() ) ) {
			return false;
		}

		return [ 'settings' => $settings, 'nonce' => $nonce ];
	}

	/**
	 * Parse the submitted role matrix in canonical order.
	 *
	 * @param array $data Already unslashed Cache form fields.
	 * @return array|false
	 */
	private static function _submitted_settings( $data ) {
		$enabled    = $data['delegated_purge_enabled'] ?? null;
		$roles      = $data['delegated_purge_roles'] ?? null;
		$operations = self::operations();
		if ( ! in_array( $enabled, [ '0', '1' ], true ) || ! is_array( $roles ) || count( $roles ) !== count( $operations ) ) {
			return false;
		}
		$settings = [ 'enabled' => '1' === $enabled, 'roles' => [] ];
		foreach ( array_keys( $operations ) as $operation ) {
			$selected = $roles[ $operation ] ?? null;
			if ( ! is_array( $selected ) || array_values( $selected ) !== $selected || '' !== ( $selected[0] ?? null ) ) {
				return false;
			}
			$selected = array_slice( $selected, 1 );
			foreach ( $selected as $role ) {
				if ( ! is_string( $role ) || '' === $role || 1 !== preg_match( '//u', $role ) ) {
					return false;
				}
			}
			if ( count( array_unique( $selected ) ) !== count( $selected ) ) {
				return false;
			}
			sort( $selected, SORT_STRING );
			$settings['roles'][ $operation ] = $selected;
		}
		return $settings;
	}

	/**
	 * Validate an actual edit against current permissions and registered roles.
	 *
	 * @param array  $settings Proposed policy.
	 * @param string $nonce    Snapshot nonce supplied by the form.
	 * @param array  $previous Current policy.
	 * @return bool
	 */
	private static function _validate_edit( $settings, $nonce, $previous ) {
		$roles    = self::roles();
		$editable = self::_editable_settings( $previous, $roles );
		if ( ! wp_verify_nonce( $nonce, self::_save_nonce_action( $editable ) ) ) {
			Admin_Display::error( __( 'Delegated purge permissions could not be verified. Refresh the settings page and try again.', 'litespeed-cache' ) );
			return false;
		}
		$role_ids = array_keys( $roles );
		foreach ( $settings['roles'] as $selected ) {
			if ( array_diff( $selected, $role_ids ) ) {
				Admin_Display::error( __( 'Delegated purge permissions were not updated. Submit the complete form with valid roles.', 'litespeed-cache' ) );
				return false;
			}
		}
		return true;
	}

	/**
	 * Recheck an edit immediately before saving it and updating the ordinary settings.
	 *
	 * @param array $edit The validated edit and snapshot nonce.
	 * @return bool
	 */
	public static function save( $edit ) {
		$previous = self::settings();
		$settings = $edit['settings'];
		if ( ! self::_validate_edit( $settings, $edit['nonce'], $previous ) ) {
			return false;
		}
		if ( ! self::update_option( self::OPTION, $settings ) ) {
			Admin_Display::error( __( 'Delegated purge permissions could not be saved.', 'litespeed-cache' ) );
			return false;
		}

		if ( $settings['enabled'] && ! $previous['enabled'] && self::_cache_available() ) {
			Purge::add( '' );
		}

		return true;
	}

	/**
	 * Check whether this site can issue a page cache purge.
	 *
	 * @return bool
	 */
	private static function _cache_available() {
		return defined( 'LITESPEED_ON' ) && LITESPEED_ON && ( ! defined( 'LITESPEED_DISABLE_ALL' ) || ! LITESPEED_DISABLE_ALL );
	}

	/**
	 * Check whether the active cache has delegated purges enabled.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::_cache_available() && self::settings()['enabled'];
	}

	/**
	 * Return the operations granted to this site's current user.
	 *
	 * @return array<string,string>
	 */
	private static function _allowed_operations() {
		$settings = self::settings();
		if ( ! $settings['enabled'] || ! self::_cache_available() || ! is_user_logged_in() || current_user_can( 'manage_options' )
			|| ( is_multisite() && ! is_user_member_of_blog() ) ) {
			return [];
		}

		$registered_roles = self::roles();
		$user_roles       = array_intersect( wp_get_current_user()->roles, array_keys( $registered_roles ) );
		$operations       = self::operations();
		foreach ( $operations as $operation => $unused ) {
			if ( ! array_intersect( $user_roles, $settings['roles'][ $operation ] ) ) {
				unset( $operations[ $operation ] );
			}
		}
		if ( ! defined( 'WOOCOMMERCE_VERSION' ) || ! post_type_exists( 'product' ) ) {
			unset( $operations['products'] );
		}

		return $operations;
	}

	/**
	 * Validate an origin-relative frontend URI and return its exact cache tag path.
	 *
	 * @param string $target The WordPress request URI, with optional query arguments.
	 * @return string|false
	 */
	private static function _target_path( $target ) {
		if ( '/' !== substr( $target, 0, 1 ) || preg_match( '~^/(?:/|%2f)~i', $target )
			|| false !== strpos( $target, '\\' ) || preg_match( '/[\x00-\x20\x7f]/', $target ) ) {
			return false;
		}

		$url = wp_parse_url( $target );
		if ( empty( $url['path'] ) || isset( $url['host'] ) || isset( $url['scheme'] ) || isset( $url['fragment'] )
			|| false !== stripos( $url['path'], '%5c' ) ) {
			return false;
		}

		$path = Tag::get_uri_tag( $url['path'], true );
		// Debug mode places the decoded path in the purge header verbatim.
		if ( ! $path || '//' === substr( $path, 0, 2 )
			|| 0 !== preg_match( '~[\p{C}\x20,;*=?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~u', $path ) ) {
			return false;
		}

		$home_path = trailingslashit( rawurldecode( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ) );
		if ( 0 !== strpos( $path, $home_path ) || ! self::_path_on_site( $path ) ) {
			return false;
		}

		$rest_prefix   = rest_get_url_prefix();
		$excluded_urls = [ admin_url(), site_url( 'wp-admin/' ), site_url( 'wp-login.php' ), home_url( $rest_prefix ), home_url( 'index.php/' . $rest_prefix ) ];
		foreach ( $excluded_urls as $excluded_url ) {
			$excluded_path = trailingslashit( rawurldecode( (string) wp_parse_url( $excluded_url, PHP_URL_PATH ) ) );
			if ( 0 === stripos( $path, $excluded_path ) ) {
				return false;
			}
		}

		foreach ( preg_split( '/[&;]/', $url['query'] ?? '' ) as $field ) {
			// Compare only query keys, using PHP's normalization for spaces, dots, and array suffixes.
			$key = urldecode( explode( '=', $field, 2 )[0] );
			$key = str_replace( [ ' ', '.' ], '_', ltrim( substr( $key, 0, strcspn( $key, "[\0" ) ), ' ' ) );
			if ( in_array( $key, [ 'rest_route', ESI::QS_ACTION ], true ) ) {
				return false;
			}
		}

		return $path;
	}

	/**
	 * Check the site selected by the path on a multisite network.
	 *
	 * @param string $path Decoded URL path.
	 * @return bool
	 */
	private static function _path_on_site( $path ) {
		if ( ! is_multisite() ) {
			return true;
		}

		$site = get_site_by_path( get_site()->domain, $path );
		return ! $site || get_current_blog_id() === (int) $site->blog_id;
	}

	/**
	 * Choose a read-only return URL from the request that rendered the toolbar.
	 *
	 * @param string          $source  Origin-relative toolbar request URI.
	 * @param bool            $backend Whether the toolbar is in the site or user admin.
	 * @param \WP_Screen|null $screen  The current screen, when available.
	 * @return string
	 */
	private static function _return_url( $source, $backend, $screen ) {
		$fallback = home_url( '/' );
		if ( $backend ) {
			$fallback  = is_user_admin() ? admin_url( 'user/index.php' ) : admin_url();
			$post_type = empty( $screen->post_type ) ? null : get_post_type_object( $screen->post_type );
			if ( $post_type && current_user_can( $post_type->cap->edit_posts ) ) {
				$fallback = 'post' === $post_type->name ? admin_url( 'edit.php' ) : admin_url( 'edit.php?post_type=' . $post_type->name );
			}
		}

		if ( ( $screen && $screen->is_block_editor() ) || ! preg_match( '~^/(?!/)[^\\\\#\x00-\x20\x7f]*$~D', $source )
			|| preg_match( '/%(?![0-9a-f]{2})/i', $source ) ) {
			return $fallback;
		}

		$parts = wp_parse_url( $source );
		$path  = rawurldecode( $parts['path'] );
		if ( 0 !== preg_match( '~[\\\\%;?#\x20\p{C}]|//|(?:^|/)\.{1,2}(?:/|$)~u', $path )
			|| false !== stripos( $parts['path'], '%2f' ) ) {
			return $fallback;
		}

		if ( $backend ) {
			$base = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
			$page = substr( $path, strlen( $base ) );
			if ( 0 !== strpos( $path, $base ) || $parts['path'] !== $path
				|| ! in_array( $page, [ '', 'index.php', 'profile.php', 'user/', 'user/index.php', 'user/profile.php', 'edit.php', 'edit-tags.php', 'term.php', 'post.php', 'upload.php', 'edit-comments.php', 'users.php' ], true ) ) {
				return $fallback;
			}

			$url  = admin_url( $page );
			$keys = [ 's', 'paged', 'post_type', 'post_status', 'orderby', 'order', 'm', 'cat', 'author', 'tag', 'taxonomy', 'tag_ID', 'mode', 'comment_status', 'attachment-filter', 'role', 'all_posts' ];
			if ( 'post.php' === $page ) {
				$keys = [ 'post', 'action', 'classic-editor' ];
			} elseif ( 'edit.php' === $page ) {
				$keys[] = 'post_format';
			} elseif ( 'edit-comments.php' === $page ) {
				$keys[] = 'p';
			}
		} else {
			$base = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
			if ( 0 !== strpos( $path, $base . '/' ) || ! self::_path_on_site( $path ) ) {
				return $fallback;
			}

			$endpoints = [ 'wp-admin', rest_get_url_prefix(), 'wc-api', 'login', 'logout', 'order-pay', 'order-received', 'order-cancel', 'cancel-order', 'customer-logout', 'lost-password', 'add-payment-method', 'delete-payment-method', 'set-default-payment-method' ];
			if ( function_exists( 'WC' ) && WC()->query ) {
				$endpoints = array_merge( $endpoints, array_values( WC()->query->get_query_vars() ) );
			}
			$relative = strtolower( substr( $path, strlen( $base ) + 1 ) );
			foreach ( array_filter( $endpoints ) as $endpoint ) {
				if ( false !== strpos( '/' . $relative . '/', '/' . strtolower( trim( $endpoint, '/' ) ) . '/' ) ) {
					return $fallback;
				}
			}
			if ( preg_match( '~(?:^|/)[^/]*\.(?:php[0-9]*|phtml|phar)(?:/|$)~i', preg_replace( '~^index\.php(?:/|$)~', '', $relative ) ) ) {
				return $fallback;
			}

			$url  = home_url( substr( $parts['path'], strlen( $base ) ) );
			$keys = [ 's', 'q', 'sentence', 'exact', 'p', 'page', 'paged', 'page_id', 'pagename', 'post_type', 'name', 'attachment_id', 'attachment', 'cat', 'category_name', 'tag', 'tag_id', 'taxonomy', 'term', 'author', 'author_name', 'year', 'monthnum', 'day', 'm', 'w', 'cpage', 'order', 'orderby', 'sort', 'lang', 'variant', 'product_cat', 'product_tag', 'product-page', 'min_price', 'max_price', 'rating_filter', 'gclid', 'dclid', 'fbclid', 'msclkid' ];
			if ( ! defined( 'LSCACHE_IS_ESI' ) ) {
				$parts['query'] = wp_parse_url( Router::cls()->keep_dropped_qs_on_redirect( $source ), PHP_URL_QUERY );
			}
		}

		$list_page = $backend && in_array( $page, [ 'edit.php', 'upload.php', 'edit-tags.php', 'edit-comments.php', 'users.php' ], true );
		$fields    = [];
		foreach ( explode( '&', $parts['query'] ?? '' ) as $field ) {
			if ( '' === $field ) {
				continue;
			}
			list( $key, $value ) = array_pad( explode( '=', $field, 2 ), 2, '' );
			if ( $backend && self::RESULT_ARG === $key ) {
				continue;
			}
			if ( $backend && 'updated' === $key && in_array( $page, [ 'profile.php', 'user/profile.php' ], true ) && in_array( $value, [ '1', 'true' ], true ) ) {
				continue;
			}
			if ( $list_page && ( 'filter_action' === $key || ( '-1' === $value && in_array( $key, [ 'action', 'action2' ], true ) ) ) ) {
				continue;
			}
			if ( false !== strpos( $field, ';' ) || isset( $fields[ $key ] )
				|| ( ! in_array( $key, $keys, true ) && ( $backend || ! preg_match( '/^(?:(?:filter|query_type|utm)_[\w-]+|query-(?:\d+-)?page)$/D', $key ) ) )
				|| ( $backend && 'post.php' === $page && ( ( 'action' === $key && 'edit' !== $value ) || ( 'post' === $key && ! ctype_digit( $value ) ) ) ) ) {
				return $fallback;
			}
			$fields[ $key ] = $field;
		}

		if ( $backend && 'post.php' === $page && ! isset( $fields['post'], $fields['action'] ) ) {
			return $fallback;
		}
		$url = $fields ? $url . '?' . implode( '&', $fields ) : $url;
		return wp_sanitize_redirect( $url ) === $url ? $url : $fallback;
	}

	/**
	 * Build a nonce action scoped to the blog, operation, target, and return URL.
	 *
	 * @param string $operation Delegated purge operation.
	 * @param string $path      Normalized path for the current URL operation.
	 * @param string $return_to Server-selected return address.
	 * @return string
	 */
	private static function _nonce_action( $operation, $path, $return_to ) {
		return self::POST_ACTION . ':' . get_current_blog_id() . ':' . $operation . ':' . $path . ':' . hash( 'sha256', $return_to );
	}

	/**
	 * Verify a dedicated result and register the two site/user admin notices.
	 *
	 * @return void
	 */
	public static function prepare_result() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The result nonce is verified below.
		if ( is_network_admin() || ! isset( $_GET[ self::RESULT_ARG ] ) ) {
			return;
		}

		Control::set_nocache_hard( 'delegated purge result' );
		self::protect_toolbar_http();
		add_filter( 'removable_query_args', static function ( $args ) {
			$args[] = self::RESULT_ARG;
			return $args;
		} );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The request method is compared to one literal.
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the scalar nonce as issued.
		$nonce = is_string( $_GET[ self::RESULT_ARG ] ) ? wp_unslash( $_GET[ self::RESULT_ARG ] ) : '';
		if ( ! self::_allowed_operations() || get_current_user_id() !== wp_validate_auth_cookie( '', 'logged_in' )
			|| ! wp_verify_nonce( $nonce, self::RESULT_ARG . ':' . get_current_blog_id() ) ) {
			return;
		}

		$notice = static function () {
			Admin_Display::success( __( 'Cache purge requested.', 'litespeed-cache' ), true );
		};
		add_action( 'admin_notices', $notice );
		add_action( 'user_admin_notices', $notice );
	}

	/**
	 * Handle a logged-in user's toolbar purge request.
	 *
	 * @return void
	 */
	public static function purge() {
		Control::set_nocache_hard( 'delegated purge response' );
		self::protect_toolbar_http();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The request method is compared to one literal.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			header( 'Allow: POST' );
			wp_die( esc_html__( 'This action requires a POST request.', 'litespeed-cache' ), '', [ 'response' => 405 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Validate exact field types, operation, target, and nonce before any purge.
		if ( ! empty( $_GET ) || '' !== ( $_SERVER['QUERY_STRING'] ?? '' ) || count( $_POST ) !== 5
			|| self::POST_ACTION !== ( $_POST['action'] ?? null ) || self::POST_ACTION !== ( $_REQUEST['action'] ?? null )
			|| ! is_string( $_POST[ Router::TYPE ] ?? null ) || ! is_string( $_POST['target'] ?? null )
			|| ! is_string( $_POST[ Router::NONCE ] ?? null ) || ! is_string( $_POST['return_to'] ?? null )
			|| ( $_REQUEST[ Router::TYPE ] ?? null ) !== $_POST[ Router::TYPE ]
			|| ( $_REQUEST[ Router::NONCE ] ?? null ) !== $_POST[ Router::NONCE ] ) {
			wp_die( esc_html__( 'Invalid purge request.', 'litespeed-cache' ), '', [ 'response' => 400 ] );
		}

		$request = wp_unslash( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$operation = Router::verify_type();
		if ( ! is_user_logged_in() || get_current_user_id() !== wp_validate_auth_cookie( '', 'logged_in' )
			|| ! $operation || ! isset( self::_allowed_operations()[ $operation ] ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this purge.', 'litespeed-cache' ), '', [ 'response' => 403 ] );
		}

		$path      = 'current' === $operation ? self::_target_path( $request['target'] ) : '';
		$return_to = $request['return_to'];
		if ( false === $path || ( 'current' !== $operation && '' !== $request['target'] ) ) {
			wp_die( esc_html__( 'Invalid purge target.', 'litespeed-cache' ), '', [ 'response' => 400 ] );
		}
		if ( ! Router::cls()->verify_nonce( self::_nonce_action( $operation, $path, $return_to ) ) ) {
			wp_die( esc_html__( 'The security token is invalid or has expired. Refresh the page and try again.', 'litespeed-cache' ), '', [ 'response' => 403 ] );
		}

		$admin_return = 0 === strpos( $return_to, admin_url() );
		if ( $admin_return ) {
			// The admin endpoint may be on a different host than the frontend.
			$return_to = wp_make_link_relative( $return_to );
			if ( ! preg_match( '~^/(?!/)~', $return_to ) ) {
				wp_die( esc_html__( 'Invalid purge request.', 'litespeed-cache' ), '', [ 'response' => 400 ] );
			}
		}

		switch ( $operation ) {
			case 'current':
				Purge::add( [ Tag::TYPE_URL . $path, Tag::TYPE_URL . md5( $path ) ] );
				break;
			case 'all':
				Purge::add( '' );
				break;
			case 'pages':
				Purge::add( Tag::TYPE_PAGES );
				break;
			case 'posts':
				Purge::purge_posttype( 'post' );
				break;
			case 'categories':
				Purge::add( 'category' );
				break;
			case 'products':
				Purge::purge_posttype( 'product' );
				Purge::add( WooCommerce::CACHETAG_SHOP );
				break;
		}

		if ( $admin_return ) {
			$return_to = add_query_arg( self::RESULT_ARG, self::_create_nonce( self::RESULT_ARG . ':' . get_current_blog_id() ), $return_to );
		}
		Admin::redirect( $return_to );
	}

	/**
	 * Add toolbar links and load their resources only when needed.
	 *
	 * @param \WP_Admin_Bar $bar The toolbar being rendered.
	 * @return void
	 */
	public static function toolbar( $bar ) {
		$is_esi  = defined( 'LSCACHE_IS_ESI' );
		$esi_ref = $is_esi && 'admin-bar' === LSCACHE_IS_ESI ? ESI::cls()->admin_bar_ref() : null;
		// Themes can render the toolbar before ESI dispatch, even for an invalid ESI request.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the presence of the ESI query key is checked.
		if ( null === $esi_ref && ( $is_esi || array_key_exists( ESI::QS_ACTION, $_GET ) ) ) {
			return;
		}

		if ( ! self::enabled() || is_network_admin() || ! is_user_logged_in() || current_user_can( 'manage_options' ) || ! is_admin_bar_showing() ) {
			return;
		}

		// This callback runs only for a toolbar rendered in this response, including ESI.
		Control::set_nocache_hard( 'delegated purge toolbar' );
		if ( defined( 'LITESPEED_DID_send_headers' ) || ! self::protect_toolbar_http() || ! wp_get_session_token() ) {
			return;
		}

		$source = $esi_ref ?? '';
		if ( ! $is_esi && isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the toolbar URI below.
			$source = wp_unslash( $_SERVER['REQUEST_URI'] );
		}

		$operations = self::_allowed_operations();
		$path       = false;
		if ( isset( $operations['current'] ) && ! is_admin() ) {
			$path = self::_target_path( $source );
		}
		if ( false === $path ) {
			unset( $operations['current'] );
		}
		if ( ! $operations ) {
			return;
		}

		$backend   = is_admin();
		$screen    = $backend ? get_current_screen() : null;
		$editor    = $screen && $screen->is_block_editor();
		$return_to = self::_return_url( $source, $backend, $screen );

		$bar->add_node( [
			'id'    => self::MENU_ID,
			'title' => '<span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'LiteSpeed Cache Purge', 'litespeed-cache' ) . '</span>',
			'meta'  => [ 'tabindex' => 0, 'class' => 'litespeed-top-toolbar' ],
		] );

		foreach ( $operations as $operation => $label ) {
			$is_current = 'current' === $operation;
			$nonce      = self::_create_nonce( self::_nonce_action( $operation, $is_current ? $path : '', $return_to ) );
			$bar->add_node( [
				'id'     => self::MENU_ID . '-' . $operation,
				'parent' => self::MENU_ID,
				'href'   => '#wpadminbar',
				'title'  => '<span data-litespeed-delegated-purge data-operation="' . esc_attr( $operation ) . '" data-target="' . esc_attr( $is_current ? $source : '' ) . '" data-nonce="' . esc_attr( $nonce ) . '">' . esc_html( $label ) . '</span>',
			] );
		}

		$assets = static function () use ( &$assets, $return_to, $editor ) {
			remove_action( 'wp_after_admin_bar_render', $assets );
			self::toolbar_assets( $return_to, $editor );
		};
		add_action( 'wp_after_admin_bar_render', $assets );
	}

	/**
	 * Prevent browser and proxy caching of the toolbar or its assembled ESI page.
	 *
	 * @return bool Whether the response headers could still be sent.
	 */
	public static function protect_toolbar_http() {
		if ( headers_sent() ) {
			return false;
		}

		self::$_protect_toolbar_http = true;
		self::finalize_toolbar_http();
		return true;
	}

	/**
	 * Reapply the standard cache headers after the theme finishes rendering.
	 *
	 * @return void
	 */
	public static function finalize_toolbar_http() {
		if ( self::$_protect_toolbar_http && ! headers_sent() ) {
			nocache_headers();
			// Older WordPress versions omit private and no-store from their default no-cache headers.
			header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
		}
	}

	/**
	 * Print local resources alongside the toolbar, including in an ESI response.
	 *
	 * @param string $return_to Server-selected return address.
	 * @param bool   $editor    Whether a separate tab will show the result.
	 *
	 * @return void
	 */
	private static function toolbar_assets( $return_to, $editor ) {
		$toolbar_style = add_query_arg( 'ver', Core::VER, LSWCP_PLUGIN_URL . 'assets/css/litespeed.css' );
		$script        = add_query_arg( 'ver', Core::VER . '-delegated-post-3', LSWCP_PLUGIN_URL . 'assets/js/delegated-purge.js' );
		// phpcs:disable WordPress.WP.EnqueuedResources -- An independently rendered ESI toolbar does not run wp_head or wp_footer.
		?>
		<script src="<?php echo esc_url( $script ); ?>" data-no-optimize="1"
			data-endpoint="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			data-action="<?php echo esc_attr( self::POST_ACTION ); ?>"
			data-type-field="<?php echo esc_attr( Router::TYPE ); ?>"
			data-nonce-field="<?php echo esc_attr( Router::NONCE ); ?>"
			data-return-to="<?php echo esc_attr( $return_to ); ?>"
			data-confirm="<?php esc_attr_e( 'Reloading this page could discard your unsaved changes. Continue?', 'litespeed-cache' ); ?>"
			data-editor-confirm="<?php echo $editor ? esc_attr__( 'The purge result will open in a new tab. Your editor will stay open. Continue?', 'litespeed-cache' ) : ''; ?>"></script>
		<?php if ( ! wp_style_is( Core::PLUGIN_NAME, 'done' ) ) : ?>
			<link rel="stylesheet" href="<?php echo esc_url( $toolbar_style ); ?>">
		<?php endif; ?>
		<?php
		// phpcs:enable WordPress.WP.EnqueuedResources
	}
}
