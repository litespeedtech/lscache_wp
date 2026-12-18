<?php
/**
 * FPO slots: a part of a cached page shown fresh on each view (an ad, a stock level, a random tip).
 *
 * @since   7.9.6
 * @package LiteSpeed
 */

namespace LiteSpeed;

defined( 'WPINC' ) || exit();

/**
 * A `[litespeed_fpo slot="name"]` slot: a fixed shell holding one pick of its HTML, refreshed on each view.
 *
 * The page holds one pick, so QUIC.cloud's build keeps the styles slot content needs; FPO compares pages without what a
 * shell holds, so a new pick is no page change. With ESI on, visitors get an ESI include the server fills on each view
 * (load_esi()), scripts included. Otherwise the visitor's browser asks `litespeed/v1/fpo-slots` once for all slots of
 * the page and sets their HTML (scripts in it do not run).
 *
 * A plugin or theme registers renderers on `litespeed_fpo_slots`:
 *     'ad' => [ 'render' => callable( $post_id ): string (HTML), 'fallback' => 'text when it returns nothing', 'anywhere' => true ]
 * Where a slot may be: `anywhere` => true, any public page; `post_types`, any public post of those types (a slot a theme prints);
 * otherwise only a page whose content or excerpt holds its shortcode.
 * A renderer must return public HTML only: the endpoint answers anyone, without cookies.
 *
 * @since 7.9.6
 */
class FPO_Blocks extends Root {

	const LOG_TAG = '🧩';

	/**
	 * Most slots one request may ask for.
	 */
	const MAX_SLOTS = 10;

	/**
	 * Largest HTML a slot returns; a larger one is dropped, as cutting it would break its markup.
	 */
	const MAX_HTML = 65536;

	/**
	 * The ESI block id of a slot.
	 */
	const ESI_ID = 'fpo_slot';

	/**
	 * A slot shell: its tag (1), its id (2), what it holds (3), its end tag and end marker (4).
	 * The marker ends it where its HTML holds `</span>` too; it names no `litespeed`, so QUIC.cloud keeps it.
	 */
	const SHELL_RE = '~(<span id="(lsfpo-[a-z0-9_-]+)" data-fpo-slot="[a-z0-9_-]+">)(.*?)(</span><!--/\2-->)~s';

	/**
	 * Occurrences of each slot in this render, for each shell's own id.
	 *
	 * @var array
	 */
	private static $_ids = [];

	/**
	 * Slots of this render the loader fills (not filled by ESI).
	 *
	 * @var array
	 */
	private static $_used = [];

	/**
	 * Register the shortcode, the loader, the endpoint and the ESI block.
	 *
	 * @since 7.9.6
	 */
	public static function hooks() {
		if ( ! is_admin() ) {
			add_shortcode( 'litespeed_fpo', [ __CLASS__, 'shortcode' ] );
		}
		add_action( 'wp_footer', [ __CLASS__, 'loader' ], 99 );
		add_action( 'rest_api_init', [ __CLASS__, 'rest_api_init' ] );
		add_action( 'litespeed_esi_load-' . self::ESI_ID, [ __CLASS__, 'load_esi' ] );
	}

	/**
	 * `[litespeed_fpo slot="name"]`: the slot's shell.
	 *
	 * @since 7.9.6
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		return self::slot( is_array( $atts ) ? (string) ( $atts['slot'] ?? '' ) : '' );
	}

	/**
	 * A slot's shell: an element with an id of its own on the page, holding one pick of the slot, or with ESI on an include the server fills on each view; '' for a slot no renderer has.
	 * QUIC.cloud's FPO fetch always gets a pick, never ESI: its build must hold the styles slot content needs.
	 *
	 * @since 7.9.6
	 * @param string $name Slot name.
	 * @return string
	 */
	public static function slot( $name ) {
		$name    = sanitize_key( $name );
		$renders = self::renderers();
		if ( ! isset( $renders[ $name ] ) ) {
			return '';
		}
		self::$_ids[ $name ] = ( self::$_ids[ $name ] ?? 0 ) + 1;
		$id                  = 'lsfpo-' . $name . '-' . self::$_ids[ $name ];

		$inner = null;
		if ( defined( 'LITESPEED_ESI_INITED' ) && ! defined( 'LITESPEED_ESI_OFF' ) && ! FPO::is_qc_fetch() ) {
			$inner = ESI::cls()->sub_esi_block( self::ESI_ID, 'fpo slot', [ 'slot' => $name, 'page' => (int) get_queried_object_id() ], 'public,no-vary', true );
		}
		if ( ! is_string( $inner ) ) {
			$fresh                = self::fresh( (int) get_queried_object_id(), [ $name ] );
			$inner                = (string) ( $fresh[ $name ] ?? '' );
			$inner                = '' !== $inner ? $inner : esc_html( $renders[ $name ]['fallback'] );
			self::$_used[ $name ] = true;
		}
		return '<span id="' . esc_attr( $id ) . '" data-fpo-slot="' . esc_attr( $name ) . '">' . $inner . '</span><!--/' . esc_attr( $id ) . '-->';
	}

	/**
	 * `litespeed_esi_load-fpo_slot`: a slot's fresh HTML for the server to put in its shell. Not cached unless `litespeed_fpo_slot_ttl` gives seconds.
	 *
	 * @since 7.9.6
	 * @param array $params Signed slot and page.
	 */
	public static function load_esi( $params ) {
		$ttl = (int) apply_filters( 'litespeed_fpo_slot_ttl', 0 );
		if ( $ttl > 0 ) {
			Control::set_custom_ttl( $ttl, 'fpo slot' );
		} else {
			Control::set_nocache( 'fpo slot' );
		}
		$name  = sanitize_key( (string) ( $params['slot'] ?? '' ) );
		$fresh = self::fresh( (int) ( $params['page'] ?? 0 ), [ $name ] );
		$html  = (string) ( $fresh[ $name ] ?? '' );
		echo '' !== $html ? $html : esc_html( self::renderers()[ $name ]['fallback'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a registered renderer's HTML.
	}

	/**
	 * The registered renderers, each with a callable `render`.
	 *
	 * @since 7.9.6
	 * @return array
	 */
	private static function renderers() {
		$out = [];
		foreach ( (array) apply_filters( 'litespeed_fpo_slots', [] ) as $name => $r ) {
			if ( is_array( $r ) && isset( $r['render'] ) && is_callable( $r['render'] ) && sanitize_key( $name ) === $name ) {
				$out[ $name ] = $r + [
					'fallback'   => '',
					'anywhere'   => false,
					'post_types' => [],
				];
			}
		}
		return $out;
	}

	/**
	 * `wp_footer`: one request for all slots of the page, sets their HTML (scripts in it do not run). Not in QUIC.cloud's FPO fetch.
	 *
	 * @since 7.9.6
	 */
	public static function loader() {
		if ( ! self::$_used || FPO::is_qc_fetch() ) {
			return;
		}
		$url = add_query_arg(
			[
				'page'  => (int) get_queried_object_id(),
				'slots' => implode( ',', array_keys( self::$_used ) ),
			],
			rest_url( 'litespeed/v1/fpo-slots' )
		);
		echo '<script id="lsfpo-loader" data-no-optimize="1">fetch(' . wp_json_encode( $url ) . ',{credentials:"omit"}).then(function(r){return r.ok?r.json():{}}).then(function(j){document.querySelectorAll("[data-fpo-slot]").forEach(function(e){var v=j[e.getAttribute("data-fpo-slot")];"string"==typeof v&&v&&(e.innerHTML=v)})}).catch(function(){});</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed script; the URL is JSON-encoded.
	}

	/**
	 * Register `litespeed/v1/fpo-slots`.
	 *
	 * @since 7.9.6
	 */
	public static function rest_api_init() {
		register_rest_route(
			'litespeed/v1',
			'/fpo-slots',
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'rest_slots' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * The fresh HTML of each slot asked for, after the page and every slot are checked; a refused request renders nothing.
	 *
	 * @since 7.9.6
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_slots( $req ) {
		// Never stored: a cached answer would be one visitor's pick for all.
		Control::set_nocache_hard( 'fpo slots' );

		$out = self::fresh( (int) $req->get_param( 'page' ), explode( ',', (string) $req->get_param( 'slots' ) ) );
		if ( ! $out ) {
			return new \WP_Error( 'lsfpo_refused', 'Refused', [ 'status' => 400 ] );
		}
		$res = new \WP_REST_Response( $out );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * The fresh HTML of each slot allowed on a public page; slots not allowed there are dropped before anything renders. Null when the page or the request is refused.
	 *
	 * @since 7.9.6
	 * @param int   $page  Page (post) id; 0 for a page that is no post.
	 * @param array $names Slot names.
	 * @return array|null HTML by slot.
	 */
	private static function fresh( $page, $names ) {
		$names = array_unique( array_filter( array_map( 'sanitize_key', $names ) ) );
		$post  = $page ? get_post( $page ) : null;
		if ( ! $names || count( $names ) > self::MAX_SLOTS || ( $page && ( ! $post || 'publish' !== $post->post_status || post_password_required( $post ) || ! is_post_publicly_viewable( $post ) ) ) ) {
			return null;
		}

		$renders = self::renderers();
		$names   = array_filter(
			$names,
			function ( $name ) use ( $renders, $post ) {
				return isset( $renders[ $name ] ) && ( $renders[ $name ]['anywhere'] || self::slot_on_post( $name, $renders[ $name ], $post ) );
			}
		);
		$out     = [];
		foreach ( $names as $name ) {
			$html         = (string) call_user_func( $renders[ $name ]['render'], $page );
			$out[ $name ] = strlen( $html ) <= self::MAX_HTML ? $html : '';
		}
		return $out ? $out : null;
	}

	/**
	 * Whether a slot may be on a post: one of its renderer's `post_types`, or a post whose content or excerpt holds its shortcode.
	 *
	 * @since 7.9.6
	 * @param string        $name Slot name.
	 * @param array         $r    Its renderer.
	 * @param \WP_Post|null $post The page asked for.
	 * @return bool
	 */
	private static function slot_on_post( $name, $r, $post ) {
		if ( ! $post ) {
			return false;
		}
		if ( in_array( $post->post_type, (array) $r['post_types'], true ) ) {
			return true;
		}
		return (bool) preg_match( '/\[litespeed_fpo\s[^\]]*slot=["\']?' . preg_quote( $name, '/' ) . '\b/', $post->post_content . $post->post_excerpt );
	}

	/**
	 * The HTML with every slot shell emptied: FPO compares pages without what slots hold, so ESI on or off, or a new fallback, is no page change.
	 *
	 * @since 7.9.6
	 * @param string $html HTML.
	 * @return string
	 */
	public static function empty_shells( $html ) {
		if ( false === strpos( (string) $html, 'data-fpo-slot=' ) ) {
			return $html;
		}
		// The loader too: it is there only while ESI is off.
		$out = preg_replace( [ self::SHELL_RE, '~<script id="lsfpo-loader"[^>]*>.*?</script>~s' ], [ '$1$4', '' ], $html );
		return null === $out ? $html : $out;
	}

	/**
	 * An FPO build as this render fills it: the build's slot shells take this render's contents (its ESI includes), and its loader goes in.
	 * The build holds only fallbacks and no loader: QUIC.cloud's fetch gets neither (slot(), loader()).
	 *
	 * @since 7.9.6
	 * @param string $html   FPO build.
	 * @param string $buffer This render.
	 * @return string
	 */
	public static function serve( $html, $buffer ) {
		if ( false === strpos( $buffer, 'data-fpo-slot=' ) ) {
			return $html;
		}
		preg_match_all( self::SHELL_RE, $buffer, $m, PREG_SET_ORDER );
		$now = [];
		foreach ( $m as $slot ) {
			$now[ $slot[2] ] = $slot[3];
		}
		$out  = preg_replace_callback(
			self::SHELL_RE,
			function ( $slot ) use ( $now ) {
				return isset( $now[ $slot[2] ] ) ? $slot[1] . $now[ $slot[2] ] . $slot[4] : $slot[0];
			},
			$html
		);
		$html = null === $out ? $html : $out;
		if ( preg_match( '~<script id="lsfpo-loader"[^>]*>.*?</script>~s', $buffer, $loader ) ) {
			$html = Utility::insert_before_last_tag( $html, '</body>', $loader[0] );
		}
		return $html;
	}
}
