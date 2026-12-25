<?php
/**
 * LiteSpeed Cache FPO Summary
 *
 * Manages the FPO summary interface for LiteSpeed Cache.
 *
 * @package LiteSpeed
 * @since 7.9.5
 */

namespace LiteSpeed;

defined( 'WPINC' ) || exit;

$summary         = FPO::get_summary();
$closest_server  = Cloud::get_summary( 'server.' . Cloud::SVC_FPO );
$queue           = $this->load_queue( 'fpo' );
$fpo_service_hot = $this->cls( 'Cloud' )->service_hot( Cloud::SVC_FPO );
$fpo_on          = (bool) $this->conf( Base::O_FPO );
$fpo_cron        = (bool) $this->conf( Base::O_FPO_CRON );
$cron_stalled    = $fpo_cron && FPO::cron_stalled();
if ( $fpo_on ) {
	// One batch per view, so builds past their grace period still go with the cron off and the queue empty.
	$this->cls( 'FPO_Pages' )->sweep_expired();
}
$fpo_stats     = $this->cls( 'FPO_Pages' )->stats();
$nextgen_title = $this->cls( 'Media' )->next_gen_image_title();

// Recommended settings that are off, as links.
$fpo_tips = [];
if ( ! $this->conf( Base::O_CACHE_MOBILE ) ) {
	$fpo_tips[] = '<a href="' . esc_url( ( is_multisite() ? network_admin_url( 'admin.php?page=litespeed-cache' ) : admin_url( 'admin.php?page=litespeed-cache' ) ) . '#cache' ) . '">' . esc_html__( 'Mobile Cache', 'litespeed-cache' ) . '</a>';
}
if ( ! $this->conf( Base::O_IMG_OPTM_WEBP ) ) {
	$fpo_tips[] = '<a href="' . esc_url( admin_url( 'admin.php?page=litespeed-img_optm#settings' ) ) . '">' . esc_html__( 'Next-Gen Image Format', 'litespeed-cache' ) . '</a>';
}
?>
<div class="litespeed-flex-container litespeed-column-with-boxes">
	<div class="litespeed-width-7-10 litespeed-column-left">
		<div class="litespeed-column-left-inside">
			<?php if ( $fpo_on && $fpo_tips ) : ?>
				<div class="litespeed-callout notice notice-warning inline">
					<p>
						<?php /* translators: %s: list of settings, each a link (Mobile Cache, Next-Gen Image Format) */ echo wp_kses_post( sprintf( __( 'For best performance we recommend enabling %s.', 'litespeed-cache' ), wp_sprintf( '%l', $fpo_tips ) ) ); ?>
					</p>
				</div>
			<?php endif; ?>
			<?php if ( $fpo_on && ! $this->conf( Base::_CACHE ) ) : ?>
				<div class="litespeed-callout notice notice-error inline">
					<h4><?php esc_html_e( 'FPO is not running', 'litespeed-cache' ); ?></h4>
					<p><?php echo is_multisite() ? esc_html__( 'The cache is off for this site in the network settings, and FPO needs it.', 'litespeed-cache' ) : esc_html__( 'The cache is off for this site, and FPO needs it.', 'litespeed-cache' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( ! $fpo_on ) : ?>
				<div class="litespeed-callout notice notice-error inline">
					<h4><?php esc_html_e( 'FPO is disabled', 'litespeed-cache' ); ?></h4>
					<p><?php /* translators: %s: link to the FPO Settings tab */ printf( esc_html__( 'Turn on FPO in the %s.', 'litespeed-cache' ), '<a href="' . esc_url( admin_url( 'admin.php?page=litespeed-fpo#settings' ) ) . '">' . esc_html__( 'FPO Settings tab', 'litespeed-cache' ) . '</a>' ); ?></p>
					<?php if ( $this->has_cache_folder( 'fpo' ) ) : ?>
						<p><a href="<?php echo esc_url( Utility::build_url( Router::ACTION_PURGE, Purge::TYPE_PURGE_ALL_FPO ) ); ?>" class="button litespeed-btn-warning" data-litespeed-cfm="<?php esc_attr_e( 'Delete all FPO builds and the queue?', 'litespeed-cache' ); ?>"><?php esc_html_e( 'Clear FPO data', 'litespeed-cache' ); ?></a></p>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<p>
					<?php esc_html_e( 'Pages optimized', 'litespeed-cache' ); ?>: <code><?php echo esc_html( $fpo_stats['pages'] ); ?></code>
					<span class="litespeed-desc"><?php /* translators: %d: number of page versions (desktop, mobile, next-gen) */ echo esc_html( sprintf( _n( '(%d version)', '(%d versions)', $fpo_stats['varies'], 'litespeed-cache' ), $fpo_stats['varies'] ) ); ?></span>
				</p>
				<p>
					<?php esc_html_e( 'Page versions to rebuild after a design change', 'litespeed-cache' ); ?>: <code><?php echo esc_html( $fpo_stats['refresh'] ); ?></code>
					<?php if ( $fpo_stats['refresh'] ) : ?>
						<a href="<?php echo esc_url( Utility::build_url( Router::ACTION_FPO, FPO::TYPE_REBUILD ) ); ?>" class="button button-small litespeed-left10" data-litespeed-cfm="<?php esc_attr_e( 'Queue every page version whose design changed for a new FPO build now? Each build is a QUIC.cloud request.', 'litespeed-cache' ); ?>"><?php esc_html_e( 'Rebuild now', 'litespeed-cache' ); ?></a>
						<br /><span class="litespeed-desc"><?php esc_html_e( 'Each is also queued again on its next visit. Visitors get it without FPO until it is rebuilt.', 'litespeed-cache' ); ?></span>
					<?php endif; ?>
				</p>
				<?php
				// A request clears its start time when QUIC.cloud answers with a build or asks to wait: one still set after 5 minutes (the queue's own limit for a running request) ended in an error and was dropped.
				$fpo_failed_at = (int) ( $summary['curr_request_fpo'] ?? 0 );
				?>
				<?php if ( $fpo_failed_at && time() - $fpo_failed_at >= 300 ) : ?>
					<p class="litespeed-danger">
						<?php
						/* translators: %s: how long ago, e.g. "12m 5s ago" */
						printf( esc_html__( 'The last request to QUIC.cloud (%s) was refused or failed, and nothing was built. See the notice at the top of this screen or the debug log for the reason.', 'litespeed-cache' ), esc_html( Utility::readable_time( $fpo_failed_at ) ) );
						?>
					</p>
				<?php endif; ?>
				<?php
				$fpo_optimized = $fpo_stats['pages'] ? $this->cls( 'FPO_Pages' )->optimized( 50 ) : [];
				// A change under way shows instead of the last action; a vary whose build it dropped is still listed, with it.
				$fpo_listed = array_column( array_merge( [], ...array_values( $fpo_optimized ) ), 'key', 'key' );
				$fpo_open   = [];
				$fpo_paused = $this->cls( 'FPO_Pages' )->paused_all();
				foreach ( $this->cls( 'FPO_Pages' )->checks() as $fpo_key => $fpo_check ) {
					if ( empty( $fpo_check['done'] ) ) {
						$fpo_open[ $fpo_key ] = $fpo_check;
						if ( ! isset( $fpo_listed[ $fpo_key ] ) ) {
							$fpo_optimized[ $fpo_check['url'] ][] = [ 'mobile' => $fpo_check['mobile'], 'nextgen' => $fpo_check['nextgen'], 'key' => $fpo_key ];
						}
					}
				}
				$fpo_action_labels = [
					'generated'     => __( 'Generated', 'litespeed-cache' ),
					'rebuilt'       => __( 'Rebuilt', 'litespeed-cache' ),
					'synced_plugin' => __( 'Synced (plugin)', 'litespeed-cache' ),
					'synced_qc'     => __( 'Synced (QC)', 'litespeed-cache' ),
				];
				$fpo_cause_labels  = [
					'visit'       => __( 'first visit to this version of the page', 'litespeed-cache' ),
					'missing'     => __( 'the previous build had missing files', 'litespeed-cache' ),
					'nonce'       => __( 'Nonces could not be refreshed', 'litespeed-cache' ),
					'bulk'        => __( 'requested with Rebuild now', 'litespeed-cache' ),
					'design'      => __( 'the page changed and the change could not be synced', 'litespeed-cache' ),
					'sync'        => __( 'a small change carried into the build by QUIC.cloud', 'litespeed-cache' ),
					'sync_failed' => __( 'QUIC.cloud could not sync the change', 'litespeed-cache' ),
					'patch'       => __( 'the text changed and the plugin updated the build', 'litespeed-cache' ),
				];
				$fpo_stage_labels  = [
					'sync'    => __( 'Queued: QUIC.cloud decides between a small change and a full build', 'litespeed-cache' ),
					'rebuild' => __( 'Design changed: full build queued', 'litespeed-cache' ),
				];
				?>
				<?php if ( $fpo_optimized ) : ?>
					<div class="litespeed-callout notice notice-success inline">
						<h4><?php esc_html_e( 'Optimized pages', 'litespeed-cache' ); ?> ( <?php echo esc_html( $fpo_stats['pages'] ); ?> )</h4>
						<p>
							<?php foreach ( $fpo_optimized as $fpo_url => $fpo_varies ) : ?>
								<a href="<?php echo esc_url( $fpo_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $fpo_url ); ?></a><br />
								<?php foreach ( $fpo_varies as $fpo_vary ) : ?>
									<span class="litespeed-left10"><?php echo esc_html( ( $fpo_vary['mobile'] ? '📱' : '🖥️' ) . ( $fpo_vary['nextgen'] ? ' ' . $nextgen_title : '' ) ); ?></span>
									<?php if ( isset( $fpo_open[ $fpo_vary['key'] ] ) ) : ?>
										<?php $fpo_check = $fpo_open[ $fpo_vary['key'] ]; ?>
										— <span class="litespeed-warning"><?php echo esc_html( isset( $fpo_stage_labels[ $fpo_check['stage'] ] ) ? $fpo_stage_labels[ $fpo_check['stage'] ] : $fpo_check['stage'] ); ?></span>
										<span class="litespeed-desc"><?php /* translators: %s: time since, e.g. "5 mins" */ echo esc_html( sprintf( __( '%s ago', 'litespeed-cache' ), human_time_diff( (int) $fpo_check['since'] ) ) ); ?></span>
										<?php if ( '' !== $fpo_check['what'] ) : ?>
											· <span class="litespeed-desc"><?php echo esc_html( $fpo_check['what'] ); ?></span>
										<?php endif; ?>
									<?php elseif ( isset( $fpo_paused[ $fpo_vary['key'] ] ) ) : ?>
										— <span class="litespeed-warning"><?php /* translators: %s: a time span, e.g. "5 hours" */ echo esc_html( sprintf( __( 'Paused: the page keeps changing. Next check in %s.', 'litespeed-cache' ), human_time_diff( time(), (int) $fpo_paused[ $fpo_vary['key'] ] ) ) ); ?></span>
									<?php elseif ( isset( $fpo_action_labels[ $fpo_vary['action'] ] ) ) : ?>
										— <span class="litespeed-success"><?php echo esc_html( $fpo_action_labels[ $fpo_vary['action'] ] ); ?></span>
										<?php if ( $fpo_vary['at'] ) : ?>
											<span class="litespeed-desc"><?php echo esc_html( trim( Utility::readable_time( $fpo_vary['at'] ) ) ); ?></span>
										<?php endif; ?>
										<?php if ( isset( $fpo_cause_labels[ $fpo_vary['cause'] ] ) ) : ?>
											· <span class="litespeed-desc"><?php /* translators: %s: why the build was made */ echo esc_html( sprintf( __( 'Reason: %s', 'litespeed-cache' ), $fpo_cause_labels[ $fpo_vary['cause'] ] ) . ( '' !== $fpo_vary['detail'] ? ' (' . $fpo_vary['detail'] . ')' : '' ) ); ?></span>
										<?php endif; ?>
									<?php endif; ?>
									<br />
								<?php endforeach; ?>
							<?php endforeach; ?>
							<?php echo $fpo_stats['pages'] > count( $fpo_optimized ) ? '...' : ''; ?>
						</p>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $queue ) ) : ?>
					<div class="litespeed-callout notice notice-warning inline">
						<h4>
							<?php printf( esc_html__( 'URL list in %s queue waiting for cron', 'litespeed-cache' ), 'FPO' ); ?> ( <?php echo esc_html( count( $queue ) ); ?> )
							<a href="<?php echo esc_url( Utility::build_url( Router::ACTION_FPO, FPO::TYPE_CLEAR_Q ) ); ?>" class="button litespeed-btn-warning litespeed-right" data-litespeed-cfm="<?php esc_attr_e( 'Remove all pages from the FPO queue?', 'litespeed-cache' ); ?>"><?php esc_html_e( 'Clear', 'litespeed-cache' ); ?></a>
						</h4>
						<p>
							<?php
							foreach ( array_slice( $queue, 0, 21 ) as $queue_val ) :
								if ( ! is_array( $queue_val ) || empty( $queue_val['url'] ) ) {
									continue;
								}
								// Green: already sent to QUIC.cloud, waiting for its result.
								echo empty( $queue_val['try_later'] ) ? esc_html( $queue_val['url'] ) : '<span class="litespeed-success">' . esc_html( $queue_val['url'] ) . '</span>';
								FPO::vary_group( ! empty( $queue_val['is_mobile'] ), ! empty( $queue_val['is_nextgen'] ) ? '<code>' . esc_html( $nextgen_title ) . '</code>' : '' );
								$queue_wait = Cloud_Queue_Svc::try_later_label( $queue_val );
								if ( $queue_wait ) {
									echo ' — <span class="litespeed-desc">' . esc_html( $queue_wait ) . '</span>';
								}
								echo '<br />';
							endforeach;
							echo count( $queue ) > 21 ? '...' : '';
							?>
						</p>
					</div>
					<p>
						<?php if ( $fpo_service_hot ) : ?>
							<button class="button button-secondary" disabled><?php printf( esc_html__( 'Run %s Queue Manually', 'litespeed-cache' ), 'FPO' ); ?> - <?php printf( esc_html__( 'Available after %d second(s)', 'litespeed-cache' ), esc_html( $fpo_service_hot ) ); ?></button>
						<?php else : ?>
							<a href="<?php echo esc_url( Utility::build_url( Router::ACTION_FPO, FPO::TYPE_GEN ) ); ?>" class="button litespeed-btn-success"><?php printf( esc_html__( 'Run %s Queue Manually', 'litespeed-cache' ), 'FPO' ); ?></a>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
	</div>

	<div class="litespeed-width-3-10 litespeed-column-right">
		<div class="postbox litespeed-postbox">
			<div class="inside">
				<h3 class="litespeed-title">
					<?php esc_html_e( 'FPO Status', 'litespeed-cache' ); ?>
				</h3>

				<p>
					<span class="<?php echo $fpo_on ? 'litespeed-label-success' : 'litespeed-label-danger'; ?> litespeed-label-dashboard"><?php echo $fpo_on ? esc_html__( 'ON', 'litespeed-cache' ) : esc_html__( 'OFF', 'litespeed-cache' ); ?></span>
					FPO
				</p>
				<p>
					<span class="<?php echo $fpo_cron ? esc_attr( $cron_stalled ? 'litespeed-label-warning' : 'litespeed-label-success' ) : 'litespeed-label-danger'; ?> litespeed-label-dashboard"><?php echo $fpo_cron ? esc_html__( 'ON', 'litespeed-cache' ) : esc_html__( 'OFF', 'litespeed-cache' ); ?></span>
					<?php esc_html_e( 'FPO Cron', 'litespeed-cache' ); ?>
					<?php if ( $cron_stalled ) : ?>
						<span class="litespeed-warning"> - <?php esc_html_e( 'WP Cron is not running', 'litespeed-cache' ); ?></span>
						<?php if ( $fpo_on ) : ?>
							<br /><br /><a href="<?php echo esc_url( Utility::build_url( Router::ACTION_FPO, FPO::TYPE_RUN_CRON ) ); ?>" class="button button-secondary"><?php esc_html_e( 'Run Cron now', 'litespeed-cache' ); ?></a>
						<?php endif; ?>
					<?php endif; ?>
				</p>
				<p><?php esc_html_e( 'Queued URLs', 'litespeed-cache' ); ?>: <code><?php echo esc_html( count( $queue ) ); ?></code></p>
				<p><?php esc_html_e( 'Images optimized by FPO', 'litespeed-cache' ); ?>: <code><?php echo esc_html( (int) Img_Optm::get_summary( FPO::SUMMARY_FPO_IMGS ) ); ?></code></p>
				<?php if ( ! empty( $summary['last_request_fpo'] ) ) : ?>
					<p><?php esc_html_e( 'Last Request', 'litespeed-cache' ); ?>: <code><?php echo esc_html( Utility::readable_time( $summary['last_request_fpo'] ) ); ?></code></p>
				<?php endif; ?>
				<?php if ( ! empty( $summary['last_took_ms_fpo'] ) || ! empty( $summary['last_spent_fpo'] ) ) : ?>
					<p><?php esc_html_e( 'Last Request Cost', 'litespeed-cache' ); ?>: <code><?php echo esc_html( ! empty( $summary['last_took_ms_fpo'] ) ? number_format( $summary['last_took_ms_fpo'] / 1000, 2 ) : $summary['last_spent_fpo'] ); ?>s</code></p>
				<?php endif; ?>
				<?php if ( $closest_server ) : ?>
					<p><?php esc_html_e( 'Cloud Server', 'litespeed-cache' ); ?>: <a class='litespeed-redetect' href="<?php echo esc_url( Utility::build_url( Router::ACTION_CLOUD, Cloud::TYPE_REDETECT_CLOUD, false, null, [ 'svc' => Cloud::SVC_FPO ] ) ); ?>" data-balloon-pos="up" data-balloon-break aria-label="<?php printf( esc_attr__( 'Current closest Cloud server is %s. Click to redetect.', 'litespeed-cache' ), esc_attr( $closest_server ) ); ?>" data-litespeed-cfm="<?php esc_attr_e( 'Are you sure you want to redetect the closest cloud server for this service?', 'litespeed-cache' ); ?>"><i class='litespeed-quic-icon'></i> <?php esc_html_e( 'Redetect', 'litespeed-cache' ); ?></a></p>
				<?php endif; ?>
			</div>
		</div>
		<?php if ( $fpo_on ) : ?>
			<div class="litespeed-note-warning">
				<h4><?php esc_html_e( 'FPO can make mistakes', 'litespeed-cache' ); ?></h4>
				<p><?php /* translators: 1: link to the support forum, 2: link to submit a ticket */ printf( esc_html__( 'Please test each page after FPO runs on it. If you find errors, contact us on the %1$s or %2$s.', 'litespeed-cache' ), '<a href="https://wordpress.org/support/plugin/litespeed-cache/" rel="noopener noreferrer" target="_blank">' . esc_html__( 'support forum', 'litespeed-cache' ) . '</a>', '<a href="https://store.litespeedtech.com/store/submitticket.php" rel="noopener noreferrer" target="_blank">' . esc_html__( 'submit a ticket', 'litespeed-cache' ) . '</a>' ); ?></p>
			</div>
		<?php endif; ?>
	</div>
</div>