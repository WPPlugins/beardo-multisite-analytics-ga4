<?php
/**
 * GA4 Analytics View class.
 *
 * Renders the dedicated GA4 analytics page with charts and metrics.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/**
 * GA4 Analytics View class.
 *
 * @since 1.0.0
 */
class Beardo_GA4_Analytics_View {

	/**
	 * Date range shown when the analytics page first loads.
	 *
	 * @since 1.8.0
	 * @var string
	 */
	const DEFAULT_DATE_RANGE = '30days';

	/**
	 * API instance.
	 *
	 * @var Beardo_GA4_API
	 */
	private $api;

	/**
	 * Cache instance.
	 *
	 * @var Beardo_GA4_Cache
	 */
	private $cache;

	/**
	 * Error handler instance.
	 *
	 * @var Beardo_GA4_Error_Handler
	 */
	private $error_handler;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Beardo_GA4_API           $api           API instance.
	 * @param Beardo_GA4_Cache         $cache         Cache instance.
	 * @param Beardo_GA4_Error_Handler $error_handler Error handler instance.
	 */
	public function __construct( $api, $cache, $error_handler ) {
		$this->api           = $api;
		$this->cache         = $cache;
		$this->error_handler = $error_handler;

		// Register AJAX handlers for the analytics page.
		add_action( 'wp_ajax_beardo_ga4_get_analytics_data', array( $this, 'ajax_get_analytics_data' ) );
		add_action( 'wp_ajax_beardo_ga4_dismiss_error', array( $this, 'ajax_dismiss_error' ) );
	}

	/**
	 * Get required capability for viewing analytics.
	 *
	 * @since 1.1.0
	 * @return string Required capability.
	 */
	private function get_required_capability() {
		/**
		 * Filter the required capability for viewing GA4 analytics.
		 *
		 * @since 1.1.0
		 * @param string $capability Required capability (default: 'read').
		 */
		return apply_filters( 'beardo_ga4_analytics_required_capability', 'read' );
	}

	/**
	 * Check if current user can view analytics.
	 *
	 * @since 1.1.0
	 * @return bool Whether user can view analytics.
	 */
	private function user_can_view_analytics() {
		return current_user_can( $this->get_required_capability() );
	}

	/**
	 * Check if current user can view detailed GA4 errors.
	 *
	 * @since 1.5.2
	 * @return bool Whether user can view detailed GA4 errors.
	 */
	private function current_user_can_view_detailed_beardo_ga4_errors() {
		$can_view = current_user_can( 'manage_options' );

		if ( ! $can_view && current_user_can( 'manage_network' ) ) {
			$can_view = true;
		}

		return $can_view;
	}

	/**
	 * Get allowed HTML with SVG support.
	 *
	 * @since 1.1.0
	 * @return array Allowed HTML tags and attributes.
	 */
	private function get_allowed_html_with_svg() {
		return array_merge(
			wp_kses_allowed_html( 'post' ),
			array(
				'svg' => array(
					'class' => true,
					'aria-hidden' => true,
					'focusable' => true,
					'width' => true,
					'height' => true,
					'viewbox' => true,
				),
				'use' => array(
					'href' => true,
					'xlink:href' => true,
				),
				'symbol' => array(
					'id' => true,
					'viewbox' => true,
				),
				'path' => array(
					'd' => true,
					'fill' => true,
					'stroke' => true,
					'stroke-width' => true,
					'stroke-linecap' => true,
					'stroke-linejoin' => true,
				),
			)
		);
	}

	/**
	 * Render the dedicated GA4 analytics page.
	 *
	 * @since 1.5.2
	 * @return void
	 */
	public function render_full_page() {
		$blog_id     = get_current_blog_id();
		$property_id = $this->get_option_for_blog( $blog_id, 'beardo_ga4_property_id' );

		if ( ! $this->user_can_view_analytics() ) {
			echo '<p>' . esc_html__( 'You do not have permission to view GA4 analytics.', 'beardo-multisite-analytics-ga4' ) . '</p>';
			return;
		}

		// Check if property is configured.
		if ( empty( $property_id ) ) {
			echo '<p>' . esc_html__( 'GA4 property not configured for this site.', 'beardo-multisite-analytics-ga4' ) . '</p>';
			return;
		}

		// Get cached data for default 30-day range.
		$cached_data  = $this->get_widget_data( $blog_id, $property_id, '30days' );
		$initial_data = $this->build_initial_data_from_cache( $cached_data );

		// Enqueue assets with initial data.
		$this->enqueue_assets( $initial_data );

		if ( is_wp_error( $cached_data ) ) {
			$cached_data = array();
		}

		$errors = $this->get_dashboard_errors_for_current_user( $blog_id );

		$this->render_analytics_markup( $property_id, $cached_data, $errors );
	}

	/**
	 * Build initial client-side payload from cached widget data.
	 *
	 * @since 1.5.2
	 * @param array|WP_Error $cached_data Cached widget data.
	 * @return array|null
	 */
	private function build_initial_data_from_cache( $cached_data ) {
		if ( is_wp_error( $cached_data ) || empty( $cached_data ) ) {
			return null;
		}

		return array(
			'overview'  => isset( $cached_data['overview'] ) ? $this->parse_overview_metrics( $cached_data['overview'] ) : array(),
			'trend'     => isset( $cached_data['trend'] ) ? $this->parse_trend_data( $cached_data['trend'] ) : array(),
			'pages'     => isset( $cached_data['pages'] ) ? $this->parse_top_pages( $cached_data['pages'] ) : array(),
			'sources'   => isset( $cached_data['sources'] ) ? $this->parse_sources_data( $cached_data['sources'] ) : array(),
			'devices'   => isset( $cached_data['devices'] ) ? $this->parse_device_data( $cached_data['devices'] ) : array(),
			'os'        => isset( $cached_data['os'] ) ? $this->parse_os_data( $cached_data['os'] ) : array(),
			'cached_at' => $this->normalize_cached_at( isset( $cached_data['cached_at'] ) ? $cached_data['cached_at'] : null ),
		);
	}

	/**
	 * Retrieve dashboard errors only for privileged users.
	 *
	 * @since 1.5.2
	 * @param int $blog_id Blog ID.
	 * @return array
	 */
	private function get_dashboard_errors_for_current_user( $blog_id ) {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_network' ) ) {
			return array();
		}

		return $this->error_handler->get_dashboard_errors( $blog_id );
	}

	/**
	 * Render the analytics page markup.
	 *
	 * @since 1.5.2
	 * @param string $property_id Property ID.
	 * @param array  $cached_data Cached analytics data.
	 * @param array  $errors      Dashboard errors.
	 * @return void
	 */
	private function render_analytics_markup( $property_id, $cached_data, $errors ) {
		?>
		<div class="wrap ga4-analytics-page-wrap">
			<h1><?php echo esc_html__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ); ?></h1>
		</div>

		<div class="ga4-widget-container ga4-view-context-full-page" data-property-id="<?php echo esc_attr( $property_id ); ?>">
			<?php $this->render_print_header( self::DEFAULT_DATE_RANGE ); ?>

			<!-- Date Range Selector -->
			<div class="ga4-widget-controls">
				<div class="ga4-date-range">
					<label for="ga4-date-range">
						<?php echo esc_html__( 'Date Range:', 'beardo-multisite-analytics-ga4' ); ?>
					</label>
					<select id="ga4-date-range" class="ga4-date-select">
						<?php foreach ( $this->get_date_range_labels() as $range_key => $range_label ) : ?>
							<option value="<?php echo esc_attr( $range_key ); ?>"<?php selected( $range_key, self::DEFAULT_DATE_RANGE ); ?>><?php echo esc_html( $range_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button ga4-print-report">
						<?php echo esc_html__( 'Print Report', 'beardo-multisite-analytics-ga4' ); ?>
					</button>
				</div>
				<div class="ga4-last-updated">
					<span id="ga4-last-updated-text">
						<?php
						$cached_at = isset( $cached_data['cached_at'] ) ? $this->normalize_cached_at( $cached_data['cached_at'] ) : 0;
						if ( $cached_at > 0 ) {
							printf(
								/* translators: %s: Time difference */
								esc_html__( 'Updated %s ago', 'beardo-multisite-analytics-ga4' ),
								esc_html( human_time_diff( $cached_at, time() ) )
							);
						}
						?>
					</span>
				</div>
			</div>

			<!-- Loading Indicator -->
			<div id="ga4-loading" class="ga4-loading" style="display: none;">
				<span class="spinner is-active"></span>
				<p><?php echo esc_html__( 'Loading analytics data...', 'beardo-multisite-analytics-ga4' ); ?></p>
			</div>

			<!-- Overview Cards -->
			<div id="ga4-overview" class="ga4-overview">
				<?php if ( isset( $cached_data['overview'] ) ) : ?>
					<?php echo wp_kses( $this->render_overview_cards( $cached_data['overview'] ), $this->get_allowed_html_with_svg() ); ?>
				<?php else : ?>
					<!-- Fallback for testing -->
					<div class="ga4-card">
						<div class="ga4-card-icon">
							<svg class="ga4-icon" aria-hidden="true" focusable="false"><use href="#ga4-icon-users"></use></svg>
						</div>
						<div class="ga4-card-content">
							<div class="ga4-card-value">0</div>
							<div class="ga4-card-label"><?php echo esc_html__( 'Users', 'beardo-multisite-analytics-ga4' ); ?></div>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<!-- Charts Container -->
			<div class="ga4-charts-container">
				<!-- Traffic Trend Chart -->
				<div class="ga4-chart-box ga4-chart-wide">
					<h3><?php echo esc_html__( 'Traffic Trend', 'beardo-multisite-analytics-ga4' ); ?></h3>
					<canvas id="ga4-traffic-chart"></canvas>
				</div>

				<!-- Top Pages Table -->
				<div class="ga4-chart-box ga4-pages-box">
					<h3><?php echo esc_html__( 'Top 5 Pages', 'beardo-multisite-analytics-ga4' ); ?></h3>
					<div id="ga4-top-pages">
						<?php if ( isset( $cached_data['pages'] ) ) : ?>
							<?php echo wp_kses_post( $this->render_top_pages( $cached_data['pages'] ) ); ?>
						<?php endif; ?>
					</div>
				</div>

				<!-- Traffic Sources Chart -->
				<div class="ga4-chart-box">
					<div class="ga4-chart-header">
						<h3><?php echo esc_html__( 'Traffic Sources', 'beardo-multisite-analytics-ga4' ); ?></h3>
						<div class="ga4-chart-controls">
							<label for="ga4-sources-chart-type"><?php echo esc_html__( 'Type:', 'beardo-multisite-analytics-ga4' ); ?></label>
							<select id="ga4-sources-chart-type" class="ga4-chart-type-select" data-chart="sources">
								<option value="doughnut"><?php echo esc_html__( 'Ring', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="pie"><?php echo esc_html__( 'Pie', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="bar"><?php echo esc_html__( 'Bar', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="polarArea"><?php echo esc_html__( 'Polar', 'beardo-multisite-analytics-ga4' ); ?></option>
							</select>
						</div>
					</div>
					<canvas id="ga4-sources-chart"></canvas>
				</div>

				<!-- Device Categories Chart -->
				<div class="ga4-chart-box">
					<div class="ga4-chart-header">
						<h3><?php echo esc_html__( 'Active Users by Device', 'beardo-multisite-analytics-ga4' ); ?></h3>
						<div class="ga4-chart-controls">
							<label for="ga4-devices-chart-type"><?php echo esc_html__( 'Type:', 'beardo-multisite-analytics-ga4' ); ?></label>
							<select id="ga4-devices-chart-type" class="ga4-chart-type-select" data-chart="devices">
								<option value="doughnut"><?php echo esc_html__( 'Ring', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="pie"><?php echo esc_html__( 'Pie', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="bar"><?php echo esc_html__( 'Bar', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="polarArea"><?php echo esc_html__( 'Polar', 'beardo-multisite-analytics-ga4' ); ?></option>
							</select>
						</div>
					</div>
					<canvas id="ga4-devices-chart"></canvas>
				</div>

				<!-- Operating Systems Chart -->
				<div class="ga4-chart-box">
					<div class="ga4-chart-header">
						<h3><?php echo esc_html__( 'Active Users by OS', 'beardo-multisite-analytics-ga4' ); ?></h3>
						<div class="ga4-chart-controls">
							<label for="ga4-os-chart-type"><?php echo esc_html__( 'Type:', 'beardo-multisite-analytics-ga4' ); ?></label>
							<select id="ga4-os-chart-type" class="ga4-chart-type-select" data-chart="os">
								<option value="doughnut"><?php echo esc_html__( 'Ring', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="pie"><?php echo esc_html__( 'Pie', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="bar"><?php echo esc_html__( 'Bar', 'beardo-multisite-analytics-ga4' ); ?></option>
								<option value="polarArea"><?php echo esc_html__( 'Polar', 'beardo-multisite-analytics-ga4' ); ?></option>
							</select>
						</div>
					</div>
					<canvas id="ga4-os-chart"></canvas>
				</div>
			</div>

			<!-- Error Display (Admin Only) -->
			<?php if ( ! empty( $errors ) ) : ?>
				<div class="ga4-errors">
					<?php foreach ( $errors as $index => $error ) : ?>
						<div class="notice notice-warning is-dismissible ga4-error-notice" data-error-index="<?php echo esc_attr( $index ); ?>">
							<p>
								<strong><?php echo esc_html__( 'GA4 Error:', 'beardo-multisite-analytics-ga4' ); ?></strong>
								<?php echo esc_html( $error['message'] ); ?>
								<br>
								<small>
									<?php
									printf(
										/* translators: %s: Time difference */
										esc_html__( 'Occurred %s ago', 'beardo-multisite-analytics-ga4' ),
										esc_html( human_time_diff( $error['timestamp'], time() ) )
									);
									?>
								</small>
							</p>
							<button type="button" class="notice-dismiss ga4-dismiss-error">
								<span class="screen-reader-text"><?php echo esc_html__( 'Dismiss this notice.', 'beardo-multisite-analytics-ga4' ); ?></span>
							</button>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php $this->render_print_footer(); ?>
		</div>
		<?php
	}

	/**
	 * Get the selectable date ranges and their display labels.
	 *
	 * Single source for the range <select> and the printed report header.
	 *
	 * @since 1.8.0
	 * @return array<string,string> Range identifier => translated label.
	 */
	private function get_date_range_labels() {
		return array(
			'7days'  => __( 'Last 7 days', 'beardo-multisite-analytics-ga4' ),
			'30days' => __( 'Last 30 days', 'beardo-multisite-analytics-ga4' ),
			'90days' => __( 'Last 90 days', 'beardo-multisite-analytics-ga4' ),
		);
	}

	/**
	 * Render the print-only branded report header.
	 *
	 * Hidden on screen by analytics-view.css; shown by analytics-print.css.
	 * The range label is kept in sync by analytics-view.js when the range
	 * <select> changes.
	 *
	 * @since 1.8.0
	 * @param string $date_range Active date range identifier.
	 * @return void
	 */
	private function render_print_header( $date_range ) {
		$labels      = $this->get_date_range_labels();
		$range_label = isset( $labels[ $date_range ] ) ? $labels[ $date_range ] : '';
		$site_name   = (string) get_bloginfo( 'name' );
		$tagline     = (string) get_bloginfo( 'description' );
		$logo_url    = Beardo_GA4_Error_Handler_Utils::get_site_logo_url();
		$generated   = wp_date( get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ) );
		?>
		<div class="ga4-print-header">
			<div class="ga4-print-brand">
				<?php if ( '' !== $logo_url ) : ?>
					<img class="ga4-print-logo" src="<?php echo esc_url( $logo_url ); ?>" alt="">
				<?php endif; ?>
				<div class="ga4-print-site">
					<div class="ga4-print-site-name"><?php echo esc_html( $site_name ); ?></div>
					<?php if ( '' !== $tagline ) : ?>
						<div class="ga4-print-tagline"><?php echo esc_html( $tagline ); ?></div>
					<?php endif; ?>
				</div>
			</div>
			<div class="ga4-print-meta">
				<div class="ga4-print-title"><?php echo esc_html__( 'Analytics Report', 'beardo-multisite-analytics-ga4' ); ?></div>
				<div id="ga4-print-range" class="ga4-print-range"><?php echo esc_html( $range_label ); ?></div>
				<div class="ga4-print-generated">
					<?php
					printf(
						/* translators: %s: Date and time the report was generated. */
						esc_html__( 'Generated %s', 'beardo-multisite-analytics-ga4' ),
						esc_html( (string) $generated )
					);
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the print-only report footer.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	private function render_print_footer() {
		$default_footer = esc_html__( 'Generated by Beardo.Tools Analytics Dashboard', 'beardo-multisite-analytics-ga4' );

		/**
		 * Filter the footer HTML printed at the bottom of the analytics report.
		 *
		 * Output is passed through wp_kses_post(). Return an empty string to
		 * remove the footer line (page numbers are unaffected).
		 *
		 * @since 1.8.0
		 * @param string $default_footer Default footer HTML (attribution line).
		 */
		$footer = (string) apply_filters( 'beardo_ga4_report_footer', $default_footer );
		?>
		<div class="ga4-print-footer"><?php echo wp_kses_post( $footer ); ?></div>
		<?php
	}

	/**
	 * Render overview cards HTML.
	 *
	 * @since 1.0.0
	 * @param array $data Overview data from API.
	 * @return string HTML output.
	 */
	private function render_overview_cards( $data ) {
		$metrics = $this->parse_overview_metrics( $data );

		ob_start();
		?>
		<div class="ga4-card">
			<div class="ga4-card-icon">
				<svg class="ga4-icon" aria-hidden="true" focusable="false"><use href="#ga4-icon-users"></use></svg>
			</div>
			<div class="ga4-card-content">
				<div class="ga4-card-value"><?php echo esc_html( number_format_i18n( $metrics['users'] ) ); ?></div>
				<div class="ga4-card-label"><?php echo esc_html__( 'Users', 'beardo-multisite-analytics-ga4' ); ?></div>
			</div>
		</div>

		<div class="ga4-card">
			<div class="ga4-card-icon">
				<svg class="ga4-icon" aria-hidden="true" focusable="false"><use href="#ga4-icon-activity"></use></svg>
			</div>
			<div class="ga4-card-content">
				<div class="ga4-card-value"><?php echo esc_html( number_format_i18n( $metrics['sessions'] ) ); ?></div>
				<div class="ga4-card-label"><?php echo esc_html__( 'Sessions', 'beardo-multisite-analytics-ga4' ); ?></div>
			</div>
		</div>

		<div class="ga4-card">
			<div class="ga4-card-icon">
				<svg class="ga4-icon" aria-hidden="true" focusable="false"><use href="#ga4-icon-eye"></use></svg>
			</div>
			<div class="ga4-card-content">
				<div class="ga4-card-value"><?php echo esc_html( number_format_i18n( $metrics['pageviews'] ) ); ?></div>
				<div class="ga4-card-label"><?php echo esc_html__( 'Pageviews', 'beardo-multisite-analytics-ga4' ); ?></div>
			</div>
		</div>

		<div class="ga4-card">
			<div class="ga4-card-icon">
				<svg class="ga4-icon" aria-hidden="true" focusable="false"><use href="#ga4-icon-clock"></use></svg>
			</div>
			<div class="ga4-card-content">
				<div class="ga4-card-value"><?php echo esc_html( $metrics['avg_duration'] ); ?></div>
				<div class="ga4-card-label"><?php echo esc_html__( 'Avg. Duration', 'beardo-multisite-analytics-ga4' ); ?></div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render top pages table HTML.
	 *
	 * @since 1.0.0
	 * @param array $data Top pages data from API.
	 * @return string HTML output.
	 */
	private function render_top_pages( $data ) {
		$pages = $this->parse_top_pages( $data );

		if ( empty( $pages ) ) {
			return '<p class="ga4-no-data">' . esc_html__( 'No page data available.', 'beardo-multisite-analytics-ga4' ) . '</p>';
		}

		ob_start();
		?>
		<table class="ga4-pages-table">
			<thead>
				<tr>
					<th><?php echo esc_html__( 'Page', 'beardo-multisite-analytics-ga4' ); ?></th>
					<th><?php echo esc_html__( 'Views', 'beardo-multisite-analytics-ga4' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $pages as $page ) : ?>
					<tr>
						<td class="ga4-page-title" title="<?php echo esc_attr( $page['path'] ); ?>">
							<strong><?php echo esc_html( wp_trim_words( $page['title'], 6 ) ); ?></strong>
							<br>
							<small class="ga4-page-path"><?php echo esc_html( $page['path'] ); ?></small>
						</td>
						<td class="ga4-page-views"><?php echo esc_html( number_format_i18n( $page['views'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		return ob_get_clean();
	}

	/**
	 * Parse overview metrics from API response.
	 *
	 * @since 1.0.0
	 * @param array $data API response data.
	 * @return array Parsed metrics.
	 */
	private function parse_overview_metrics( $data ) {
		$metrics = array(
			'users'        => 0,
			'sessions'     => 0,
			'pageviews'    => 0,
			'avg_duration' => '0:00',
		);
		$rows    = $this->get_ga_rows( $data );

		if ( isset( $rows[0] ) && is_array( $rows[0] ) ) {
			$row                     = $rows[0];
			$metrics['users']        = $this->get_ga_int_metric_value( $row, 0 );
			$metrics['sessions']     = $this->get_ga_int_metric_value( $row, 1 );
			$metrics['pageviews']    = $this->get_ga_int_metric_value( $row, 2 );
			$duration_seconds        = $this->get_ga_float_metric_value( $row, 3 );
			$metrics['avg_duration'] = $this->format_duration( $duration_seconds );
		}

		return $metrics;
	}

	/**
	 * Parse top pages from API response.
	 *
	 * @since 1.0.0
	 * @param array $data API response data.
	 * @return array Parsed pages.
	 */
	private function parse_top_pages( $data ) {
		$pages = array();
		$rows  = $this->get_ga_rows( $data );

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$pages[] = array(
					'path'  => $this->get_ga_scalar_value( $row, 'dimensionValues', 0, '/' ),
					'title' => $this->get_ga_scalar_value( $row, 'dimensionValues', 1, __( 'Untitled', 'beardo-multisite-analytics-ga4' ) ),
					'views' => $this->get_ga_int_metric_value( $row, 0 ),
				);
			}
		}

		return $pages;
	}

	/**
	 * Get GA API response rows when the response shape is usable.
	 *
	 * @since 1.5.2
	 * @param mixed $data API response data.
	 * @return array
	 */
	private function get_ga_rows( $data ) {
		$rows = array();

		if ( is_array( $data ) && isset( $data['rows'] ) && is_array( $data['rows'] ) ) {
			$rows = $data['rows'];
		}

		return $rows;
	}

	/**
	 * Read a scalar GA row value from dimensionValues or metricValues.
	 *
	 * @since 1.5.2
	 * @param mixed      $row     GA response row.
	 * @param string     $group   Value group key.
	 * @param int        $index   Value index.
	 * @param mixed|null $default Default value.
	 * @return mixed
	 */
	private function get_ga_scalar_value( $row, $group, $index, $default = null ) {
		$value = $default;

		if (
			is_array( $row )
			&& isset( $row[ $group ] )
			&& is_array( $row[ $group ] )
			&& isset( $row[ $group ][ $index ] )
			&& is_array( $row[ $group ][ $index ] )
			&& array_key_exists( 'value', $row[ $group ][ $index ] )
			&& is_scalar( $row[ $group ][ $index ]['value'] )
		) {
			$value = (string) $row[ $group ][ $index ]['value'];
		}

		return $value;
	}

	/**
	 * Read an integer metric value from a GA row.
	 *
	 * @since 1.5.2
	 * @param mixed $row   GA response row.
	 * @param int   $index Metric index.
	 * @return int
	 */
	private function get_ga_int_metric_value( $row, $index ) {
		return (int) $this->get_ga_scalar_value( $row, 'metricValues', $index, 0 );
	}

	/**
	 * Read a float metric value from a GA row.
	 *
	 * @since 1.5.2
	 * @param mixed $row   GA response row.
	 * @param int   $index Metric index.
	 * @return float
	 */
	private function get_ga_float_metric_value( $row, $index ) {
		return (float) $this->get_ga_scalar_value( $row, 'metricValues', $index, 0 );
	}

	/**
	 * Normalize a cached timestamp for JavaScript payloads.
	 *
	 * @since 1.5.2
	 * @param mixed $value Cached timestamp value.
	 * @return int
	 */
	private function normalize_cached_at( $value ) {
		$timestamp = time();

		if ( is_int( $value ) && $value > 0 ) {
			$timestamp = $value;
		} elseif ( is_float( $value ) && $value > 0 ) {
			$timestamp = (int) $value;
		} elseif ( is_string( $value ) ) {
			$candidate = trim( $value );
			if ( preg_match( '/^\d+$/', $candidate ) && (int) $candidate > 0 ) {
				$timestamp = (int) $candidate;
			}
		}

		return $timestamp;
	}

	/**
	 * Format duration in seconds to MM:SS.
	 *
	 * @since 1.0.0
	 * @param float $seconds Duration in seconds.
	 * @return string Formatted duration.
	 */
	private function format_duration( $seconds ) {
		$seconds = (float) $seconds;
		if ( $seconds < 0 ) {
			$seconds = 0;
		}

		$minutes     = (int) floor( $seconds / 60 );
		$seconds_int = (int) floor( $seconds ) % 60;

		return sprintf( '%d:%02d', $minutes, $seconds_int );
	}

	/**
	 * Get widget data (from cache or API).
	 *
	 * @since 1.0.0
	 * @param int    $blog_id     Blog ID.
	 * @param string $property_id GA4 property ID.
	 * @param string $date_range  Date range identifier.
	 * @return array Widget data.
	 */
	private function get_widget_data( $blog_id, $property_id, $date_range ) {
		// Ensure the property's real hostnames are cached so reports can be
		// filtered against them (excludes GA4 ghost/referral spam). Cheap after
		// the first populate; rate-limited internally on failure.
		$this->api->ensure_property_domains_cached( $property_id );

		// Convert range to date parameters.
		$date_params = $this->get_date_params( $date_range );

		// Try to get from cache.
		$cached_data = $this->get_cached_widget_data( $blog_id, $date_range );

		// If core data is cached and valid, return it.
		// If supplemental data (devices/os) is missing, fetch just those pieces and cache them.
		if ( $this->has_cached_core_widget_data( $cached_data ) ) {
			$data = $this->build_cached_widget_response( $cached_data );
			$this->hydrate_missing_supplemental_widget_data( $data, $blog_id, $property_id, $date_range, $date_params );

			return $data;
		}

		// Otherwise, fetch from API.
		return $this->fetch_and_cache_data( $blog_id, $property_id, $date_range, $date_params );
	}

	/**
	 * Load cached widget datasets with metadata.
	 *
	 * @since 1.5.2
	 * @param int    $blog_id    Blog ID.
	 * @param string $date_range Date range identifier.
	 * @return array
	 */
	private function get_cached_widget_data( $blog_id, $date_range ) {
		return array(
			'overview' => $this->cache->get_with_metadata( $blog_id, $date_range, 'overview' ),
			'trend'    => $this->cache->get_with_metadata( $blog_id, $date_range, 'trend' ),
			'pages'    => $this->cache->get_with_metadata( $blog_id, $date_range, 'pages' ),
			'sources'  => $this->cache->get_with_metadata( $blog_id, $date_range, 'sources' ),
			'devices'  => $this->cache->get_with_metadata( $blog_id, $date_range, 'devices' ),
			'os'       => $this->cache->get_with_metadata( $blog_id, $date_range, 'os' ),
		);
	}

	/**
	 * Check whether all core cached datasets are available.
	 *
	 * @since 1.5.2
	 * @param array $cached_data Cached datasets keyed by widget section.
	 * @return bool
	 */
	private function has_cached_core_widget_data( $cached_data ) {
		return ! empty( $cached_data['overview'] )
			&& ! empty( $cached_data['trend'] )
			&& ! empty( $cached_data['pages'] )
			&& ! empty( $cached_data['sources'] );
	}

	/**
	 * Build response data from cached widget datasets.
	 *
	 * @since 1.5.2
	 * @param array $cached_data Cached datasets keyed by widget section.
	 * @return array
	 */
	private function build_cached_widget_response( $cached_data ) {
		return array(
			'overview'  => $cached_data['overview']['data'],
			'trend'     => $cached_data['trend']['data'],
			'pages'     => $cached_data['pages']['data'],
			'sources'   => $cached_data['sources']['data'],
			'devices'   => ! empty( $cached_data['devices'] ) ? $cached_data['devices']['data'] : null,
			'os'        => ! empty( $cached_data['os'] ) ? $cached_data['os']['data'] : null,
			'cached_at' => $cached_data['overview']['cached_at'],
		);
	}

	/**
	 * Fetch and cache missing supplemental datasets on a cache hit.
	 *
	 * @since 1.5.2
	 * @param array  $data        Aggregated widget data.
	 * @param int    $blog_id     Blog ID.
	 * @param string $property_id Property ID.
	 * @param string $date_range  Date range identifier.
	 * @param array  $date_params Start and end dates.
	 * @return void
	 */
	private function hydrate_missing_supplemental_widget_data( array &$data, $blog_id, $property_id, $date_range, $date_params ) {
		$supplemental_requests = array(
			'devices' => array( $this->api, 'get_device_data' ),
			'os'      => array( $this->api, 'get_os_data' ),
		);

		foreach ( $supplemental_requests as $cache_key => $callback ) {
			if ( null !== $data[ $cache_key ] ) {
				continue;
			}

			$this->fetch_and_store_dataset( $data, $blog_id, $property_id, $date_range, $date_params, $cache_key, $callback );
		}
	}

	/**
	 * Fetch data from API and cache it.
	 *
	 * @since 1.0.0
	 * @param int    $blog_id     Blog ID.
	 * @param string $property_id GA4 property ID.
	 * @param string $date_range  Date range identifier.
	 * @param array  $date_params Date parameters.
	 * @return array Fetched data.
	 */
	private function fetch_and_cache_data( $blog_id, $property_id, $date_range, $date_params ) {
		$data = array();

		// Fetch overview data.
		$overview = $this->api->get_overview_data( $property_id, $date_params['start'], $date_params['end'] );
		if ( ! is_wp_error( $overview ) ) {
			$this->cache->set( $blog_id, $date_range, 'overview', $overview );
			$data['overview'] = $overview;
		} else {
			$this->error_handler->store_dashboard_error( $overview->get_error_message(), $blog_id );
			return $overview;
		}

		$api_requests = array(
			'trend'   => array( $this->api, 'get_traffic_trend' ),
			'pages'   => array( $this->api, 'get_top_pages' ),
			'sources' => array( $this->api, 'get_traffic_sources' ),
			'devices' => array( $this->api, 'get_device_data' ),
			'os'      => array( $this->api, 'get_os_data' ),
		);

		foreach ( $api_requests as $cache_key => $callback ) {
			$this->fetch_and_store_dataset( $data, $blog_id, $property_id, $date_range, $date_params, $cache_key, $callback );
		}

		// Update last sync time.
		$this->cache->update_last_sync( $blog_id );

		$data['cached_at'] = time();

		return $data;
	}

	/**
	 * Fetch a dataset from the API and cache it when successful.
	 *
	 * @since 1.5.2
	 * @param array    $data        Aggregated dashboard data.
	 * @param int      $blog_id     Blog ID.
	 * @param string   $property_id Property ID.
	 * @param string   $date_range  Date range identifier.
	 * @param array    $date_params Start and end dates.
	 * @param string   $cache_key   Cache/data key.
	 * @param callable $callback    API callback.
	 * @return void
	 */
	private function fetch_and_store_dataset( array &$data, $blog_id, $property_id, $date_range, $date_params, $cache_key, $callback ) {
		$dataset = call_user_func( $callback, $property_id, $date_params['start'], $date_params['end'] );
		if ( is_wp_error( $dataset ) ) {
			return;
		}

		$this->cache->set( $blog_id, $date_range, $cache_key, $dataset );
		$data[ $cache_key ] = $dataset;
	}

	/**
	 * Get date parameters for a date range.
	 *
	 * @since 1.0.0
	 * @param string $date_range Date range identifier.
	 * @return array Start and end dates.
	 */
	private function get_date_params( $date_range ) {
		$ranges = array(
			'7days'  => '7daysAgo',
			'30days' => '30daysAgo',
			'90days' => '90daysAgo',
		);
		$start = isset( $ranges[ $date_range ] ) ? $ranges[ $date_range ] : '30daysAgo';
		return array( 'start' => $start, 'end' => 'today' );
	}

	/**
	 * Enqueue analytics page assets.
	 *
	 * @since 1.0.0
	 * @param array|null $initial_data Initial client-side payload.
	 * @return void
	 */
	private function enqueue_assets( $initial_data = null ) {
		// Enqueue Chart.js from local vendor directory.
		wp_enqueue_script(
			'chartjs',
			BEARDO_GA4_ASSETS_URL . 'js/vendor/chart.min.js',
			array(),
			'4.5.1',
			true
		);

		// Enqueue analytics view JavaScript.
		wp_enqueue_script(
			'beardo-ga4-analytics-view',
			BEARDO_GA4_ASSETS_URL . 'js/analytics-view.js',
			array( 'jquery', 'chartjs' ),
			BEARDO_GA4_VERSION,
			true
		);

		// Prepare localization data.
		$localize_data = array(
			'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
			'nonce'             => wp_create_nonce( 'beardo_ga4_widget_nonce' ),
			'strings'           => array(
				'error'         => __( 'Error loading data', 'beardo-multisite-analytics-ga4' ),
				'noData'        => __( 'No data available', 'beardo-multisite-analytics-ga4' ),
				'loading'       => __( 'Loading...', 'beardo-multisite-analytics-ga4' ),
				'sessions'      => __( 'Sessions', 'beardo-multisite-analytics-ga4' ),
				/* translators: %s: Time difference (e.g. "2 hours", "30 minutes") */
				'updatedAgo'    => __( 'Updated %s ago', 'beardo-multisite-analytics-ga4' ),
			),
		);

		// Add initial data if provided.
		if ( $initial_data ) {
			$localize_data['initialData'] = $initial_data;
		}

		// Localize script with data.
		wp_localize_script(
			'beardo-ga4-analytics-view',
			'beardoGa4Widget',
			$localize_data
		);

		// Enqueue analytics view CSS.
		wp_enqueue_style(
			'beardo-ga4-analytics-view',
			BEARDO_GA4_ASSETS_URL . 'css/analytics-view.css',
			array(),
			BEARDO_GA4_VERSION
		);

		// Print stylesheet: media="print" so it never affects screen rendering.
		wp_enqueue_style(
			'beardo-ga4-analytics-print',
			BEARDO_GA4_ASSETS_URL . 'css/analytics-print.css',
			array( 'beardo-ga4-analytics-view' ),
			BEARDO_GA4_VERSION,
			'print'
		);
	}

	/**
	 * AJAX: Get analytics data.
	 *
	 * @since 1.0.0
	 */
	public function ajax_get_analytics_data() {
		check_ajax_referer( 'beardo_ga4_widget_nonce', 'nonce' );

		if ( ! $this->user_can_view_analytics() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		$blog_id = get_current_blog_id();
		$this->enforce_ajax_rate_limit( $blog_id );

		$property_id = $this->get_option_for_blog( $blog_id, 'beardo_ga4_property_id' );
		$date_range  = isset( $_POST['date_range'] ) ? sanitize_text_field( wp_unslash( $_POST['date_range'] ) ) : '30days';
		$date_range  = $this->get_validated_ajax_date_range( $blog_id, $date_range );

		if ( empty( $property_id ) ) {
			wp_send_json_error( array( 'message' => __( 'No property configured.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		$data = $this->get_widget_data( $blog_id, $property_id, $date_range );
		if ( is_wp_error( $data ) ) {
			$message = __( 'Analytics data is temporarily unavailable.', 'beardo-multisite-analytics-ga4' );

			if ( $this->current_user_can_view_detailed_beardo_ga4_errors() ) {
				$message = $data->get_error_message();
			}

			wp_send_json_error( array( 'message' => $message ) );
		}

		wp_send_json_success( $this->build_ajax_response_data( $data ) );
	}

	/**
	 * Enforce AJAX request rate limiting for analytics requests.
	 *
	 * @since 1.5.2
	 * @param int $blog_id Blog ID.
	 * @return void
	 */
	private function enforce_ajax_rate_limit( $blog_id ) {
		$user_id        = get_current_user_id();
		$rate_limit_key = 'beardo_ga4_ajax_rate_' . $user_id;
		$requests       = get_transient( $rate_limit_key );

		if ( false === $requests ) {
			$requests = 0;
		}

		if ( $requests >= 10 ) {
			$this->error_handler->log_security_event(
				'Rate limit exceeded for analytics data request',
				array( 'requests' => $requests ),
				$blog_id
			);
			wp_send_json_error( array( 'message' => __( 'Rate limit exceeded. Please try again later.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		set_transient( $rate_limit_key, $requests + 1, 60 );
	}

	/**
	 * Read and validate the requested AJAX date range.
	 *
	 * @since 1.5.2
	 * @param int    $blog_id    Blog ID.
	 * @param string $date_range Requested date range.
	 * @return string
	 */
	private function get_validated_ajax_date_range( $blog_id, $date_range ) {
		$allowed_ranges = array( '7days', '30days', '90days' );

		if ( ! in_array( $date_range, $allowed_ranges, true ) || ! preg_match( '/^(7|30|90)days$/', $date_range ) ) {
			$this->error_handler->log_security_event(
				'Invalid date range parameter in analytics request',
				array( 'provided_range' => $date_range, 'allowed_ranges' => $allowed_ranges ),
				$blog_id
			);
			wp_send_json_error( array( 'message' => __( 'Invalid date range specified.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		return $date_range;
	}

	/**
	 * Build the normalized AJAX analytics response payload.
	 *
	 * @since 1.5.2
	 * @param array $data Widget data.
	 * @return array
	 */
	private function build_ajax_response_data( $data ) {
		return array(
			'overview'  => isset( $data['overview'] ) ? $this->parse_overview_metrics( $data['overview'] ) : array(),
			'trend'     => isset( $data['trend'] ) ? $this->parse_trend_data( $data['trend'] ) : array(),
			'pages'     => isset( $data['pages'] ) ? $this->parse_top_pages( $data['pages'] ) : array(),
			'sources'   => isset( $data['sources'] ) ? $this->parse_sources_data( $data['sources'] ) : array(),
			'devices'   => isset( $data['devices'] ) ? $this->parse_device_data( $data['devices'] ) : array(),
			'os'        => isset( $data['os'] ) ? $this->parse_os_data( $data['os'] ) : array(),
			'cached_at' => $this->normalize_cached_at( isset( $data['cached_at'] ) ? $data['cached_at'] : null ),
		);
	}

	/**
	 * Parse trend data for charts.
	 *
	 * @since 1.0.0
	 * @param array $data API response data.
	 * @return array Parsed trend data.
	 */
	private function parse_trend_data( $data ) {
		$trend = array(
			'labels' => array(),
			'values' => array(),
		);
		$rows  = $this->get_ga_rows( $data );

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$formatted_date = $this->format_ga_date_label( $this->get_ga_scalar_value( $row, 'dimensionValues', 0, '' ) );

				if ( '' !== $formatted_date ) {
					$trend['labels'][] = $formatted_date;
					$trend['values'][] = $this->get_ga_int_metric_value( $row, 0 );
				}
			}
		}

		return $trend;
	}

	/**
	 * Format a GA Data API date dimension value for chart labels.
	 *
	 * @since 1.5.2
	 * @param mixed $date Date dimension value.
	 * @return string
	 */
	private function format_ga_date_label( $date ) {
		$formatted = '';

		// The GA Data API date dimension is documented as YYYYMMDD.
		if ( is_scalar( $date ) ) {
			$date = (string) $date;
			if ( preg_match( '/^\d{8}$/', $date ) ) {
				$year  = (int) substr( $date, 0, 4 );
				$month = (int) substr( $date, 4, 2 );
				$day   = (int) substr( $date, 6, 2 );

				if ( checkdate( $month, $day, $year ) ) {
					$formatted = gmdate( 'M j', gmmktime( 0, 0, 0, $month, $day, $year ) );
				}
			}
		}

		return $formatted;
	}

	/**
	 * Parse sources data for pie chart.
	 *
	 * @since 1.0.0
	 * @param array $data API response data.
	 * @return array Parsed sources data.
	 */
	private function parse_sources_data( $data ) {
		$sources = array(
			'labels' => array(),
			'values' => array(),
		);
		$rows    = $this->get_ga_rows( $data );

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$label = $this->get_ga_scalar_value( $row, 'dimensionValues', 0 );

				if ( null !== $label ) {
					$sources['labels'][] = $label;
					$sources['values'][] = $this->get_ga_int_metric_value( $row, 0 );
				}
			}
		}

		return $sources;
	}

	/**
	 * Parse device data for pie chart.
	 *
	 * @since 1.1.1
	 * @param array $data API response data.
	 * @return array Parsed device data.
	 */
	private function parse_device_data( $data ) {
		$devices = array(
			'labels' => array(),
			'values' => array(),
		);
		$rows    = $this->get_ga_rows( $data );

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$label = $this->get_ga_scalar_value( $row, 'dimensionValues', 0 );

				if ( null !== $label ) {
					$devices['labels'][] = $label;
					$devices['values'][] = $this->get_ga_int_metric_value( $row, 0 );
				}
			}
		}

		return $devices;
	}

	/**
	 * Parse OS data for pie chart.
	 *
	 * @since 1.1.1
	 * @param array $data API response data.
	 * @return array Parsed OS data.
	 */
	private function parse_os_data( $data ) {
		$os   = array(
			'labels' => array(),
			'values' => array(),
		);
		$rows  = $this->get_ga_rows( $data );

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$label = $this->get_ga_scalar_value( $row, 'dimensionValues', 0 );

				if ( null !== $label ) {
					$os['labels'][] = $label;
					$os['values'][] = $this->get_ga_int_metric_value( $row, 0 );
				}
			}
		}

		return $os;
	}

	/**
	 * AJAX: Dismiss error.
	 *
	 * @since 1.0.0
	 */
	public function ajax_dismiss_error() {
		check_ajax_referer( 'beardo_ga4_widget_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_network' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		$error_index = isset( $_POST['error_index'] ) ? intval( wp_unslash( $_POST['error_index'] ) ) : -1;
		$blog_id     = get_current_blog_id();

		if ( $error_index >= 0 ) {
			$this->error_handler->dismiss_error( $blog_id, $error_index );
			wp_send_json_success();
		}

		wp_send_json_error();
	}

	/**
	 * Get an option for a given blog ID (handles multisite).
	 *
	 * @since 1.0.0
	 * @param int    $blog_id Blog ID.
	 * @param string $key     Option key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	private function get_option_for_blog( $blog_id, $key, $default = false ) {
		if ( is_multisite() ) {
			return get_blog_option( (int) $blog_id, (string) $key, $default );
		}
		return get_option( (string) $key, $default );
	}
}
