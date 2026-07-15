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
	let sourcesChart = null;
	let devicesChart = null;
	let osChart = null;

	// Chart type preferences.
	let chartTypes = {
		sources: 'doughnut',
		devices: 'doughnut',
		os: 'doughnut'
	};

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
			loadAnalyticsData(dateRange);
		});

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
		if (data.trend && data.trend.labels && data.trend.labels.length > 0) {
			renderTrafficChart(data.trend);
		}

		if (data.sources && data.sources.labels && data.sources.labels.length > 0) {
			renderSourcesChart(data.sources, chartTypes.sources);
		}

		if (data.devices && data.devices.labels && data.devices.labels.length > 0) {
			renderDevicesChart(data.devices, chartTypes.devices);
		}

		if (data.os && data.os.labels && data.os.labels.length > 0) {
			renderOsChart(data.os, chartTypes.os);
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
				switch (chartName) {
					case 'sources':
						renderSourcesChart(data, chartType);
						break;
					case 'devices':
						renderDevicesChart(data, chartType);
						break;
					case 'os':
						renderOsChart(data, chartType);
						break;
				}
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

		// Create gradient.
		const gradient = ctx.getContext('2d').createLinearGradient(0, 0, 0, 300);
		gradient.addColorStop(0, 'rgba(0, 115, 170, 0.3)');
		gradient.addColorStop(1, 'rgba(0, 115, 170, 0.0)');

		trafficChart = new Chart(ctx, {
			type: 'line',
			data: {
				labels: trendData.labels || [],
				datasets: [{
					label: beardoGa4Widget.strings.sessions,
					data: trendData.values || [],
					borderColor: '#0073aa',
					backgroundColor: gradient,
					borderWidth: 2,
					fill: true,
					tension: 0.4,
					pointRadius: 3,
					pointBackgroundColor: '#0073aa',
					pointBorderColor: '#fff',
					pointBorderWidth: 2,
					pointHoverRadius: 5
				}]
			},
			options: {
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
						backgroundColor: 'rgba(0, 0, 0, 0.8)',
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
							font: {
								size: 11
							}
						},
						grid: {
							color: 'rgba(0, 0, 0, 0.05)'
						}
					},
					x: {
						ticks: {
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
			}
		});
	}

	/**
	 * Get chart options based on chart type.
	 *
	 * @param {string} chartType The chart type.
	 * @return {Object} Chart options.
	 */
	function getChartOptions(chartType) {
		const baseOptions = {
			responsive: true,
			maintainAspectRatio: false,
			plugins: {
				legend: {
					position: 'bottom',
					labels: {
						padding: 15,
						font: {
							size: 12
						},
						usePointStyle: true,
						pointStyle: 'circle'
					}
				},
				tooltip: {
					backgroundColor: 'rgba(0, 0, 0, 0.8)',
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
							}
						}
					}
				}
			};
		}

		return baseOptions;
	}

	/**
	 * Render traffic sources chart.
	 *
	 * @param {Object} sourcesData Sources data with labels and values.
	 * @param {string} chartType The chart type to render.
	 */
	function renderSourcesChart(sourcesData, chartType = 'doughnut') {
		const ctx = document.getElementById('ga4-sources-chart');
		if (!ctx) return;

		// Destroy existing chart.
		if (sourcesChart) {
			sourcesChart.destroy();
		}

		// Color palette.
		const colors = [
			'#0073aa',
			'#00a0d2',
			'#f0f0f1',
			'#72aee6',
			'#2271b1',
			'#135e96'
		];

		// Prepare datasets based on chart type.
		let datasets = [];
		const baseDataset = {
			data: sourcesData.values || [],
			backgroundColor: colors,
			borderWidth: 2,
			borderColor: '#fff'
		};

		if (chartType === 'bar') {
			datasets = [{
				...baseDataset,
				backgroundColor: colors.map(color => color + '80'), // Add transparency
				borderColor: colors,
				borderWidth: 1
			}];
		} else {
			datasets = [baseDataset];
		}

		// Get tooltip callbacks based on chart type
		const tooltipCallbacks = chartType === 'bar' ? {
			label: function(context) {
				const label = context.dataset.label || context.label || '';
				const value = formatNumber(context.parsed.y);
				return label + ': ' + value;
			}
		} : {
			label: function(context) {
				const label = context.label || '';
				const value = formatNumber(context.parsed);
				const total = context.dataset.data.reduce((a, b) => a + b, 0);
				const percentage = ((context.parsed / total) * 100).toFixed(1);
				return label + ': ' + value + ' (' + percentage + '%)';
			}
		};

		sourcesChart = new Chart(ctx, {
			type: chartType,
			data: {
				labels: sourcesData.labels || [],
				datasets: datasets
			},
			options: {
				...getChartOptions(chartType),
				plugins: {
					...getChartOptions(chartType).plugins,
					tooltip: {
						...getChartOptions(chartType).plugins.tooltip,
						callbacks: tooltipCallbacks
					}
				}
			}
		});
	}

	/**
	 * Render device categories pie chart.
	 *
	 * @param {Object} devicesData Device data with labels and values.
	 */
	/**
	 * Render device categories chart.
	 *
	 * @param {Object} devicesData Device data with labels and values.
	 * @param {string} chartType The chart type to render.
	 */
	function renderDevicesChart(devicesData, chartType = 'doughnut') {
		const ctx = document.getElementById('ga4-devices-chart');
		if (!ctx) return;

		// Destroy existing chart.
		if (devicesChart) {
			devicesChart.destroy();
		}

		// Color palette for devices.
		const colors = [
			'#0073aa',
			'#00a0d2',
			'#72aee6',
			'#135e96',
			'#f0f0f1'
		];

		// Prepare datasets based on chart type.
		let datasets = [];
		const baseDataset = {
			data: devicesData.values || [],
			backgroundColor: colors,
			borderWidth: 2,
			borderColor: '#fff'
		};

		if (chartType === 'bar') {
			datasets = [{
				...baseDataset,
				backgroundColor: colors.map(color => color + '80'), // Add transparency
				borderColor: colors,
				borderWidth: 1
			}];
		} else {
			datasets = [baseDataset];
		}

		// Get tooltip callbacks based on chart type
		const tooltipCallbacks = chartType === 'bar' ? {
			label: function(context) {
				const label = context.dataset.label || context.label || '';
				const value = formatNumber(context.parsed.y);
				return label + ': ' + value;
			}
		} : {
			label: function(context) {
				const label = context.label || '';
				const value = formatNumber(context.parsed);
				const total = context.dataset.data.reduce((a, b) => a + b, 0);
				const percentage = ((context.parsed / total) * 100).toFixed(1);
				return label + ': ' + value + ' (' + percentage + '%)';
			}
		};

		devicesChart = new Chart(ctx, {
			type: chartType,
			data: {
				labels: devicesData.labels || [],
				datasets: datasets
			},
			options: {
				...getChartOptions(chartType),
				plugins: {
					...getChartOptions(chartType).plugins,
					tooltip: {
						...getChartOptions(chartType).plugins.tooltip,
						callbacks: tooltipCallbacks
					}
				}
			}
		});
	}

	/**
	 * Render operating systems pie chart.
	 *
	 * @param {Object} osData OS data with labels and values.
	 */
	/**
	 * Render operating systems chart.
	 *
	 * @param {Object} osData OS data with labels and values.
	 * @param {string} chartType The chart type to render.
	 */
	function renderOsChart(osData, chartType = 'doughnut') {
		const ctx = document.getElementById('ga4-os-chart');
		if (!ctx) return;

		// Destroy existing chart.
		if (osChart) {
			osChart.destroy();
		}

		// Color palette for OS.
		const colors = [
			'#0073aa',
			'#00a0d2',
			'#72aee6',
			'#135e96',
			'#f0f0f1',
			'#50575e',
			'#d63638'
		];

		// Prepare datasets based on chart type.
		let datasets = [];
		const baseDataset = {
			data: osData.values || [],
			backgroundColor: colors,
			borderWidth: 2,
			borderColor: '#fff'
		};

		if (chartType === 'bar') {
			datasets = [{
				...baseDataset,
				backgroundColor: colors.map(color => color + '80'), // Add transparency
				borderColor: colors,
				borderWidth: 1
			}];
		} else {
			datasets = [baseDataset];
		}

		// Get tooltip callbacks based on chart type
		const tooltipCallbacks = chartType === 'bar' ? {
			label: function(context) {
				const label = context.dataset.label || context.label || '';
				const value = formatNumber(context.parsed.y);
				return label + ': ' + value;
			}
		} : {
			label: function(context) {
				const label = context.label || '';
				const value = formatNumber(context.parsed);
				const total = context.dataset.data.reduce((a, b) => a + b, 0);
				const percentage = ((context.parsed / total) * 100).toFixed(1);
				return label + ': ' + value + ' (' + percentage + '%)';
			}
		};

		osChart = new Chart(ctx, {
			type: chartType,
			data: {
				labels: osData.labels || [],
				datasets: datasets
			},
			options: {
				...getChartOptions(chartType),
				plugins: {
					...getChartOptions(chartType).plugins,
					tooltip: {
						...getChartOptions(chartType).plugins.tooltip,
						callbacks: tooltipCallbacks
					}
				}
			}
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
	$(document).ready(function() {
		if ($('.ga4-widget-container').length) {
			initWidget();
		}
	});

})(jQuery);
