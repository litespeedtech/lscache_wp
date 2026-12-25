<?php
/**
 * LiteSpeed Cache FPO
 *
 * Manages the FPO interface for LiteSpeed Cache.
 *
 * @package LiteSpeed
 * @since 7.9.5
 */

namespace LiteSpeed;

defined( 'WPINC' ) || exit;

$menu_list = [
	'summary'  => esc_html__( 'FPO Summary', 'litespeed-cache' ),
	'settings' => esc_html__( 'FPO Settings', 'litespeed-cache' ),
];

if ( is_network_admin() ) {
	$menu_list = [
		'network_settings' => esc_html__( 'FPO Settings', 'litespeed-cache' ),
	];
}

?>

<div class="wrap">
	<h1 class="litespeed-h1">
		<?php esc_html_e( 'LiteSpeed Cache FPO (Full Page Optimization)', 'litespeed-cache' ); ?>
		<span class="litespeed-label-warning litespeed-label-beta"><?php esc_html_e( 'Beta', 'litespeed-cache' ); ?></span>
	</h1>
	<span class="litespeed-desc">
		v<?php echo esc_html( Core::VER ); ?>
	</span>
	<hr class="wp-header-end">
</div>

<div class="litespeed-wrap">
	<div class="litespeed-callout notice notice-warning inline">
		<p>
			<?php esc_html_e( 'FPO is in its early access phase: turn it on to try it as an early bird and share your feedback with us. It becomes an official feature in LiteSpeed Cache v8, and its behavior and settings may change before then.', 'litespeed-cache' ); ?>
		</p>
	</div>

	<h2 class="litespeed-header nav-tab-wrapper">
		<?php GUI::display_tab_list( $menu_list ); ?>
	</h2>

	<div class="litespeed-body">
		<?php
		foreach ( $menu_list as $menu_key => $val ) {
			GUI::display_tab_layout( $menu_list, $menu_key );
			require LSCWP_DIR . 'tpl/fpo/' . $menu_key . '.tpl.php';
			echo '</div>';
		}
		?>
	</div>

</div>
