/**
 * GA4 Analytics View JavaScript
 *
 * Handles chart rendering and AJAX data fetching.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.0.0
 */

(function($) {
	'use strict';

	// Chart instances.
	let trafficChart = null;
	const categoryCharts = {
		sources: null,
		devices: null,
		os: null
	};

	// Canvas id and palette slice per category chart.
	const categoryChartConfigs = {
		sources: { canvasId: 'ga4-sources-chart', seriesCount: 7 },
		devices: { canvasId: 'ga4-devices-chart', seriesCount: 5 },
		os: { canvasId: 'ga4-os-chart', seriesCount: 7 }
	};

	// Chart type preferences.
	let chartTypes = {
		sources: 'doughnut',
		devices: 'doughnut',
		os: 'doughnut'
	};

	// Light-theme fallbacks, kept in sync with the --ga4-* token defaults in
	// analytics-view.css (see docs/admin-theme-compat.md).
	const chartThemeFallbacks = {
		accent: '#2271b1',
		surface: '#fff',
		grid: 'rgba(0, 0, 0, 0.05)',
		text: '#646970',
		tooltipBg: 'rgba(0, 0, 0, 0.8)',
		palette: ['#2271b1', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#4a3aa7']
	};

	// Last data passed to renderCharts(), kept so print can repaint the canvases.
	let lastChartData = null;

	// True while charts are painted with the forced light print theme.
	let printThemeActive = false;

	// Canvas sizes (CSS px at 96dpi) for the letter-portrait print grid in
	// analytics-print.css: the trend spans the 7.5in content width, category
	// charts take one of three columns. Painting at these exact sizes avoids
	// letterboxing a screen-shaped bitmap into the print box.
	const printChartSizes = {
		trend: { width: 700, height: 151 },
		category: { width: 213, height: 200 }
	};

	/**
	 * Read the chart theme off the container's --ga4-chart-* tokens.
	 *
	 * Called at every render so a re-render (date range or chart type
	 * change) picks up the theme active at that moment.
	 *
	 * @param {boolean} forceLight Return the light theme regardless of the
	 *                             live tokens (used when printing).
	 * @return {Object} Theme colors.
	 */
	function getChartTheme(forceLight) {
		if (forceLight || typeof getComputedStyle !== 'function' || typeof document.querySelector !== 'function') {
			return chartThemeFallbacks;
		}

		const container = document.querySelector('.ga4-widget-container');
		if (!container) {
			return chartThemeFallbacks;
		}

		const styles = getComputedStyle(container);
		const read = function(name, fallback) {
			return (styles.getPropertyValue(name) || '').trim() || fallback;
		};

		return {
			accent: read('--ga4-chart-accent', chartThemeFallbacks.accent),
			surface: read('--ga4-chart-border', chartThemeFallbacks.surface),
			grid: read('--ga4-chart-grid', chartThemeFallbacks.grid),
			text: read('--ga4-chart-text', chartThemeFallbacks.text),
			tooltipBg: read('--ga4-chart-tooltip-bg', chartThemeFallbacks.tooltipBg),
			palette: chartThemeFallbacks.palette.map(function(fallback, index) {
				return read('--ga4-chart-' + (index + 1), fallback);
			})
		};
	}

	/**
	 * Convert a hex color to an rgba() string.
	 *
	 * @param {string} color Hex color (#rgb or #rrggbb).
	 * @param {number} alpha Alpha channel (0-1).
	 * @return {string} rgba() color, or the input unchanged if not hex.
	 */
	function hexToRgba(color, alpha) {
		const hex = color.replace('#', '');
		if (!/^[0-9a-fA-F]{3}$|^[0-9a-fA-F]{6}$/.test(hex)) {
			return color;
		}

		const full = hex.length === 3 ? hex.replace(/./g, function(c) { return c + c; }) : hex;
		const num = parseInt(full, 16);
		return 'rgba(' + (num >> 16) + ', ' + ((num >> 8) & 255) + ', ' + (num & 255) + ', ' + alpha + ')';
	}

	/**
	 * Initialize the widget.
	 */
	function initWidget() {
		// Load saved chart type preferences.
		loadChartTypePreferences();

		// Set initial selector values.
		setChartTypeSelectors();

		// Render initial charts if data is available.
		if (typeof beardoGa4Widget !== 'undefined' && beardoGa4Widget.initialData) {
			renderCharts(beardoGa4Widget.initialData);
		} else {
			// If no initial data, load it via AJAX
			loadAnalyticsData('30days');
		}

		// Bind date range selector.
		$('#ga4-date-range').on('change', function() {
			const dateRange = $(this).val();
			$('#ga4-print-range').text($(this).find('option:selected').text());
			loadAnalyticsData(dateRange);
		});

		bindPrintHandlers();

		// Bind chart type selectors.
		$('.ga4-chart-type-select').on('change', function() {
			const chartType = $(this).val();
			const chartName = $(this).data('chart');
			updateChartType(chartName, chartType);
		});

		// Bind error dismiss buttons.
		$(document).on('click', '.ga4-dismiss-error', function(e) {
			e.preventDefault();
			const $notice = $(this).closest('.ga4-error-notice');
			const errorIndex = $notice.data('error-index');
			dismissError(errorIndex, $notice);
		});
	}

	/**
	 * Load analytics data via AJAX.
	 *
	 * @param {string} dateRange Date range identifier.
	 */
	function loadAnalyticsData(dateRange) {
		const $loading = $('#ga4-loading');
		const $overview = $('#ga4-overview');
		const $topPages = $('#ga4-top-pages');

		// Show loading.
		$loading.show();
		$overview.css('opacity', '0.5');

		$.ajax({
			url: beardoGa4Widget.ajaxUrl,
			type: 'POST',
			data: {
				action: 'beardo_ga4_get_analytics_data',
				nonce: beardoGa4Widget.nonce,
				date_range: dateRange
			},
			success: function(response) {
				if (response.success && response.data) {
					// Update overview cards.
					renderOverviewCards(response.data.overview);

					// Update charts.
					renderCharts(response.data);

					// Update top pages.
					renderTopPages(response.data.pages);

					// Update last updated text.
					updateLastUpdated(response.data.cached_at);
				} else {
					showError(response.data?.message || beardoGa4Widget.strings.error);
				}
			},
			error: function() {
				showError(beardoGa4Widget.strings.error);
			},
			complete: function() {
				$loading.hide();
				$overview.css('opacity', '1');
			}
		});
	}

	/**
	 * Render overview cards.
	 *
	 * @param {Object} metrics Overview metrics.
	 */
	function renderOverviewCards(metrics) {
		if (!metrics) return;

		const $overview = $('#ga4-overview');
		const cards = [
			{
				icon: 'ga4-icon-users',
				value: formatNumber(metrics.users || 0),
				label: 'Users'
			},
			{
				icon: 'ga4-icon-activity',
				value: formatNumber(metrics.sessions || 0),
				label: 'Sessions'
			},
			{
				icon: 'ga4-icon-eye',
				value: formatNumber(metrics.pageviews || 0),
				label: 'Pageviews'
			},
			{
				icon: 'ga4-icon-clock',
				value: metrics.avg_duration || '0:00',
				label: 'Avg. Duration'
			}
		];

		let html = '';
		cards.forEach(function(card) {
			html += '<div class="ga4-card">';
			html += '<div class="ga4-card-icon"><svg class="ga4-icon" aria-hidden="true" focusable="false"><use href="#' + card.icon + '"></use></svg></div>';
			html += '<div class="ga4-card-content">';
			html += '<div class="ga4-card-value">' + escapeHtml(card.value) + '</div>';
			html += '<div class="ga4-card-label">' + escapeHtml(card.label) + '</div>';
			html += '</div></div>';
		});

		$overview.html(html);
	}

	/**
	 * Render all charts.
	 *
	 * @param {Object} data Analytics data.
	 */
	function renderCharts(data) {
		lastChartData = data;

		if (data.trend && data.trend.labels && data.trend.labels.length > 0) {
			renderTrafficChart(data.trend);
		}

		Object.keys(categoryChartConfigs).forEach(function(chartName) {
			const chartData = data[chartName];
			if (chartData && chartData.labels && chartData.labels.length > 0) {
				renderCategoryChart(chartName, chartData, chartTypes[chartName]);
			}
		});
	}

	/**
	 * Repaint every chart for print (forced light theme) or back for screen.
	 *
	 * Chart.js bakes theme colors into the canvas bitmap at render time, so
	 * the print stylesheet alone cannot recolor them. Idempotent: browsers
	 * that fire both beforeprint and the print media query only repaint once.
	 *
	 * @param {boolean} isPrinting Whether the page is entering print.
	 */
	function setPrintMode(isPrinting) {
		if (printThemeActive === isPrinting) {
			return;
		}

		printThemeActive = isPrinting;

		// Print triggered during load: no charts yet, nothing to repaint.
		if (lastChartData) {
			renderCharts(lastChartData);
		}
	}

	/**
	 * Disable animation while printing so the print snapshot is not taken
	 * mid-animation.
	 *
	 * @param {Object} options Chart.js options.
	 * @return {Object} The same options object.
	 */
	function applyPrintOptions(options) {
		if (printThemeActive) {
			options.animation = false;
			options.responsive = false;
			options.devicePixelRatio = 2;
			compactLegendForPrint(options);
		}

		return options;
	}

	/**
	 * Shrink legend labels for the narrow print columns.
	 *
	 * Chart.js caps a bottom legend at half the chart height and silently
	 * drops rows past that, so screen-sized labels lose series on paper.
	 *
	 * @param {Object} options Chart.js options.
	 */
	function compactLegendForPrint(options) {
		const labels = options.plugins?.legend?.labels;
		if (!labels) {
			return;
		}

		labels.font = { size: 9 };
		labels.padding = 6;
		labels.boxWidth = 8;
		labels.boxHeight = 8;
	}

	/**
	 * Size a canvas for the next chart render.
	 *
	 * Non-responsive Chart.js charts take their size from the canvas width /
	 * height attributes, so print mode sets them to the print size. Screen
	 * mode clears them so the responsive chart sizes to its container again
	 * (destroying the print chart restores the print-time attributes).
	 *
	 * @param {HTMLCanvasElement} canvas Chart canvas.
	 * @param {Object}            size   Print size { width, height }.
	 */
	function sizeCanvasForMode(canvas, size) {
		if (printThemeActive) {
			canvas.setAttribute('width', size.width);
			canvas.setAttribute('height', size.height);
			return;
		}

		canvas.removeAttribute('width');
		canvas.removeAttribute('height');
	}

	/**
	 * Bind the Print Report button and the print lifecycle listeners.
	 */
	function bindPrintHandlers() {
		if (typeof window === 'undefined') {
			return;
		}

		$('.ga4-print-report').on('click', function() {
			window.print();
		});

		if (typeof window.addEventListener === 'function') {
			window.addEventListener('beforeprint', function() { setPrintMode(true); });
			window.addEventListener('afterprint', function() { setPrintMode(false); });
		}

		// Safari does not fire beforeprint reliably; the print media query does.
		if (typeof window.matchMedia === 'function') {
			const printQuery = window.matchMedia('print');
			if (printQuery && typeof printQuery.addEventListener === 'function') {
				printQuery.addEventListener('change', function(event) { setPrintMode(event.matches); });
			}
		}
	}

	/**
	 * Load chart type preferences from localStorage.
	 */
	function loadChartTypePreferences() {
		const saved = localStorage.getItem('beardo_ga4_chart_types');
		if (saved) {
			try {
				const parsed = JSON.parse(saved);
				chartTypes = { ...chartTypes, ...parsed };
			} catch (e) {
				console.warn('Failed to parse saved chart types:', e);
			}
		}
	}

	/**
	 * Save chart type preferences to localStorage.
	 */
	function saveChartTypePreferences() {
		try {
			localStorage.setItem('beardo_ga4_chart_types', JSON.stringify(chartTypes));
		} catch (e) {
			console.warn('Failed to save chart types:', e);
		}
	}

	/**
	 * Set chart type selector values based on saved preferences.
	 */
	function setChartTypeSelectors() {
		Object.keys(chartTypes).forEach(chartName => {
			const selector = $(`#ga4-${chartName}-chart-type`);
			if (selector.length) {
				selector.val(chartTypes[chartName]);
			}
		});
	}

	/**
	 * Update chart type for a specific chart and re-render.
	 *
	 * @param {string} chartName The chart name (sources, devices, os).
	 * @param {string} chartType The new chart type.
	 */
	function updateChartType(chartName, chartType) {
		chartTypes[chartName] = chartType;
		saveChartTypePreferences();

		// Re-render the specific chart if we have data.
		if (typeof beardoGa4Widget !== 'undefined' && beardoGa4Widget.initialData) {
			const data = beardoGa4Widget.initialData[chartName];
			if (data && data.labels && data.labels.length > 0) {
				renderCategoryChart(chartName, data, chartType);
			}
		}
	}

	/**
	 * Render traffic trend line chart.
	 *
	 * @param {Object} trendData Trend data with labels and values.
	 */
	function renderTrafficChart(trendData) {
		const ctx = document.getElementById('ga4-traffic-chart');
		if (!ctx) return;

		// Destroy existing chart.
		if (trafficChart) {
			trafficChart.destroy();
		}

		sizeCanvasForMode(ctx, printChartSizes.trend);

		const theme = getChartTheme(printThemeActive);

		// Create gradient.
		const gradient = ctx.getContext('2d').createLinearGradient(0, 0, 0, 300);
		gradient.addColorStop(0, hexToRgba(theme.accent, 0.3));
		gradient.addColorStop(1, hexToRgba(theme.accent, 0));

		trafficChart = new Chart(ctx, {
			type: 'line',
			data: {
				labels: trendData.labels || [],
				datasets: [{
					label: beardoGa4Widget.strings.sessions,
					data: trendData.values || [],
					borderColor: theme.accent,
					backgroundColor: gradient,
					borderWidth: 2,
					fill: true,
					tension: 0.4,
					pointRadius: 3,
					pointBackgroundColor: theme.accent,
					pointBorderColor: theme.surface,
					pointBorderWidth: 2,
					pointHoverRadius: 5
				}]
			},
			options: applyPrintOptions({
				responsive: true,
				maintainAspectRatio: false,
				interaction: {
					intersect: false,
					mode: 'index'
				},
				plugins: {
					legend: {
						display: false
					},
					tooltip: {
						backgroundColor: theme.tooltipBg,
						padding: 12,
						titleFont: {
							size: 13,
							weight: 'bold'
						},
						bodyFont: {
							size: 13
						},
						callbacks: {
							label: function(context) {
								return beardoGa4Widget.strings.sessions + ': ' + formatNumber(context.parsed.y);
							}
						}
					}
				},
				scales: {
					y: {
						beginAtZero: true,
						ticks: {
							callback: function(value) {
								return formatNumber(value);
							},
							color: theme.text,
							font: {
								size: 11
							}
						},
						grid: {
							color: theme.grid
						}
					},
					x: {
						ticks: {
							color: theme.text,
							font: {
								size: 11
							},
							maxRotation: 45,
							minRotation: 0
						},
						grid: {
							display: false
						}
					}
				}
			})
		});
	}

	/**
	 * Get chart options based on chart type.
	 *
	 * @param {string} chartType The chart type.
	 * @param {Object} theme     Theme colors from getChartTheme().
	 * @return {Object} Chart options.
	 */
	function getChartOptions(chartType, theme) {
		const baseOptions = {
			responsive: true,
			maintainAspectRatio: false,
			plugins: {
				legend: {
					position: 'bottom',
					labels: {
						color: theme.text,
						padding: 15,
						font: {
							size: 12
						},
						usePointStyle: true,
						pointStyle: 'circle'
					}
				},
				tooltip: {
					backgroundColor: theme.tooltipBg,
					padding: 12,
					titleFont: {
						size: 13,
						weight: 'bold'
					},
					bodyFont: {
						size: 13
					}
				}
			}
		};

		if (chartType === 'bar') {
			return {
				...baseOptions,
				scales: {
					y: {
						beginAtZero: true,
						ticks: {
							callback: function(value) {
								return formatNumber(value);
							},
							color: theme.text
						},
						grid: {
							color: theme.grid
						}
					},
					x: {
						ticks: {
							color: theme.text
						},
						grid: {
							display: false
						}
					}
				}
			};
		}

		return baseOptions;
	}

	/**
	 * Get tooltip label callbacks for a category chart.
	 *
	 * Bar charts show plain values; doughnut charts add the percentage of
	 * the total.
	 *
	 * @param {string} chartType The chart type.
	 * @return {Object} Tooltip callbacks.
	 */
	function getCategoryTooltipCallbacks(chartType) {
		if (chartType === 'bar') {
			return {
				label: function(context) {
					const label = context.dataset.label || context.label || '';
					const value = formatNumber(context.parsed.y);
					return label + ': ' + value;
				}
			};
		}

		return {
			label: function(context) {
				const label = context.label || '';
				const value = formatNumber(context.parsed);
				const total = context.dataset.data.reduce((a, b) => a + b, 0);
				const percentage = ((context.parsed / total) * 100).toFixed(1);
				return label + ': ' + value + ' (' + percentage + '%)';
			}
		};
	}

	/**
	 * Render a category chart (sources, devices, os).
	 *
	 * @param {string} chartName Chart key in categoryChartConfigs.
	 * @param {Object} data      Chart data with labels and values.
	 * @param {string} chartType The chart type to render.
	 */
	function renderCategoryChart(chartName, data, chartType = 'doughnut') {
		const config = categoryChartConfigs[chartName];
		const ctx = document.getElementById(config.canvasId);
		if (!ctx) {
			return;
		}

		// Destroy existing chart.
		if (categoryCharts[chartName]) {
			categoryCharts[chartName].destroy();
		}

		sizeCanvasForMode(ctx, printChartSizes.category);

		const theme = getChartTheme(printThemeActive);
		const colors = theme.palette.slice(0, config.seriesCount);

		// Prepare datasets based on chart type.
		let datasets = [];
		const baseDataset = {
			data: data.values || [],
			backgroundColor: colors,
			borderWidth: 2,
			borderColor: theme.surface
		};

		if (chartType === 'bar') {
			datasets = [{
				...baseDataset,
				backgroundColor: colors.map(color => hexToRgba(color, 0.5)),
				borderColor: colors,
				borderWidth: 1
			}];
		} else {
			datasets = [baseDataset];
		}

		const options = getChartOptions(chartType, theme);
		options.plugins.tooltip.callbacks = getCategoryTooltipCallbacks(chartType);

		categoryCharts[chartName] = new Chart(ctx, {
			type: chartType,
			data: {
				labels: data.labels || [],
				datasets: datasets
			},
			options: applyPrintOptions(options)
		});
	}

	/**
	 * Render top pages table.
	 *
	 * @param {Array} pages Array of page objects.
	 */
	function renderTopPages(pages) {
		const $container = $('#ga4-top-pages');

		if (!pages || pages.length === 0) {
			$container.html('<p class="ga4-no-data">' + escapeHtml(beardoGa4Widget.strings.noData) + '</p>');
			return;
		}

		let html = '<table class="ga4-pages-table"><thead><tr>';
		html += '<th>Page</th>';
		html += '<th>Views</th>';
		html += '</tr></thead><tbody>';

		pages.forEach(function(page) {
			html += '<tr>';
			html += '<td class="ga4-page-title" title="' + escapeHtml(page.path) + '">';
			html += '<strong>' + escapeHtml(truncateWords(page.title, 6)) + '</strong><br>';
			html += '<small class="ga4-page-path">' + escapeHtml(page.path) + '</small>';
			html += '</td>';
			html += '<td class="ga4-page-views">' + escapeHtml(formatNumber(page.views)) + '</td>';
			html += '</tr>';
		});

		html += '</tbody></table>';
		$container.html(html);
	}

	/**
	 * Update last updated timestamp.
	 *
	 * @param {number} timestamp Unix timestamp.
	 */
	function updateLastUpdated(timestamp) {
		if (!timestamp) return;

		const now = Math.floor(Date.now() / 1000);
		const diff = now - timestamp;
		const timeAgo = formatTimeAgo(diff);

		$('#ga4-last-updated-text').text(
			beardoGa4Widget.strings.updatedAgo.replace('%s', timeAgo)
		);
	}

	/**
	 * Dismiss an error notice.
	 *
	 * @param {number} errorIndex Error index.
	 * @param {jQuery} $notice Notice element.
	 */
	function dismissError(errorIndex, $notice) {
		$.ajax({
			url: beardoGa4Widget.ajaxUrl,
			type: 'POST',
			data: {
				action: 'beardo_ga4_dismiss_error',
				nonce: beardoGa4Widget.nonce,
				error_index: errorIndex
			},
			success: function(response) {
				if (response.success) {
					$notice.fadeOut(300, function() {
						$(this).remove();
					});
				}
			}
		});
	}

	/**
	 * Show error message.
	 *
	 * @param {string} message Error message.
	 */
	function showError(message) {
		const $overview = $('#ga4-overview');
		$overview.html(
			'<div class="notice notice-error" style="margin: 0; grid-column: 1 / -1;"><p>' +
			escapeHtml(message) +
			'</p></div>'
		);
	}

	/**
	 * Format number with thousands separator.
	 *
	 * @param {number} num Number to format.
	 * @return {string} Formatted number.
	 */
	function formatNumber(num) {
		return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
	}

	/**
	 * Format time difference to human-readable string.
	 *
	 * @param {number} seconds Time difference in seconds.
	 * @return {string} Formatted time string.
	 */
	function formatTimeAgo(seconds) {
		if (seconds < 60) {
			return seconds + ' seconds';
		} else if (seconds < 3600) {
			const minutes = Math.floor(seconds / 60);
			return minutes + ' minute' + (minutes !== 1 ? 's' : '');
		} else if (seconds < 86400) {
			const hours = Math.floor(seconds / 3600);
			return hours + ' hour' + (hours !== 1 ? 's' : '');
		} else {
			const days = Math.floor(seconds / 86400);
			return days + ' day' + (days !== 1 ? 's' : '');
		}
	}

	/**
	 * Truncate string to specified word count.
	 *
	 * @param {string} str String to truncate.
	 * @param {number} wordCount Word count limit.
	 * @return {string} Truncated string.
	 */
	function truncateWords(str, wordCount) {
		const words = str.split(' ');
		if (words.length > wordCount) {
			return words.slice(0, wordCount).join(' ') + '...';
		}
		return str;
	}

	/**
	 * Escape HTML entities.
	 *
	 * @param {*} text Text to escape.
	 * @return {string} Escaped text.
	 */
	function escapeHtml(text) {
		const map = {
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#039;'
		};
		const value = String(text ?? '');
		return value.replace(/[&<>"']/g, function(m) { return map[m]; });
	}

	// Initialize when DOM is ready.
	$(function() {
		if ($('.ga4-widget-container').length) {
			initWidget();
		}
	});

})(jQuery);
