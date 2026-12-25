<?php
/**
 * The Third Party integration with the WoodMart theme.
 *
 * Lets ESI work on pages built by WoodMart's layout builder.
 *
 * @since 7.9.6
 * @package LiteSpeed
 */

namespace LiteSpeed\Thirdparty;

defined( 'WPINC' ) || exit();

use LiteSpeed\ESI;

/**
 * WoodMart theme integration for LiteSpeed Cache.
 */
class Woodmart {

	/**
	 * Detects if the WoodMart theme is active and registers hooks.
	 *
	 * @since 7.9.6
	 * @return void
	 */
	public static function detect() {
		if ( defined( 'WOODMART_THEME_DIR' ) ) {
			// One step before the layout builder (`XTS\Modules\Layouts\Layout_Type::override_template()`, priority 20).
			add_filter( 'template_include', __CLASS__ . '::before_layout', 19 );
		}
	}

	/**
	 * Run the ESI template step before WoodMart's layout builder.
	 *
	 * The layout builder prints the whole page inside `template_include` and ignores the template it is given. The ESI step
	 * is hooked far later: by then an ESI request has that page in its block, and a normal page is already past the widgets
	 * its ESI hooks are for.
	 *
	 * @since 7.9.6
	 *
	 * @param string $template The template path filtered.
	 * @return string
	 */
	public static function before_layout( $template ) {
		$esi      = ESI::cls();
		$priority = has_filter( 'template_include', [ $esi, 'esi_template' ] );
		// ESI is off: nothing to move.
		if ( false === $priority ) {
			return $template;
		}

		remove_filter( 'template_include', [ $esi, 'esi_template' ], $priority );
		$esi_template = $esi->esi_template( $template );
		if ( $esi_template !== $template ) {
			// An ESI request: render its block and end here, as the template loader would after including it.
			include $esi_template;
			exit;
		}

		return $template;
	}
}
