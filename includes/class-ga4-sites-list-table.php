<?php
/**
 * Sites list table (Network Admin).
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.4.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// List tables are admin UI only.
if ( ! is_admin() ) {
	return;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table for network sites with GA4 property assignments.
 */
class Beardo_GA4_Sites_List_Table extends WP_List_Table {
	/**
	 * Raw site rows.
	 *
	 * @var array<int,array{blog_id:int,site_name:string,domain:string,property_id:string,property_label:string,property_status:string}>
	 */
	private $site_rows;

	/**
	 * Constructor.
	 *
	 * @param array $site_rows Site rows with property assignments.
	 */
	public function __construct( $site_rows ) {
		parent::__construct(
			array(
				'singular' => 'beardo_ga4_site',
				'plural'   => 'beardo_ga4_sites',
				'ajax'     => false,
			)
		);

		$this->site_rows = is_array( $site_rows ) ? $site_rows : array();
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'site_name'      => __( 'Site Name', 'beardo-multisite-analytics-ga4' ),
			'domain'         => __( 'Domain', 'beardo-multisite-analytics-ga4' ),
			'property_label' => __( 'GA4 Property', 'beardo-multisite-analytics-ga4' ),
			'login'          => __( 'Login', 'beardo-multisite-analytics-ga4' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'site_name'      => array( 'site_name', false ),
			'domain'         => array( 'domain', false ),
			'property_label' => array( 'property_label', false ),
		);
	}

	/**
	 * Prepare list items (search/sort/pagination).
	 */
	public function prepare_items() {
		$per_page = 50;
		$current_page = $this->get_pagenum();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'site_name';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters.
		$order = isset( $_GET['order'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['order'] ) ) ) : 'ASC';
		if ( 'DESC' !== $order ) {
			$order = 'ASC';
		}

		$items = array();
		foreach ( $this->site_rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$blog_id = isset( $row['blog_id'] ) ? (int) $row['blog_id'] : 0;
			$site_name = isset( $row['site_name'] ) ? (string) $row['site_name'] : '';
			$domain = isset( $row['domain'] ) ? (string) $row['domain'] : '';
			$property_id = isset( $row['property_id'] ) ? (string) $row['property_id'] : '';
			$property_label = isset( $row['property_label'] ) ? (string) $row['property_label'] : '';
			$property_status = isset( $row['property_status'] ) ? (string) $row['property_status'] : '';

			if ( 0 === $blog_id || '' === $site_name ) {
				continue;
			}

			$items[] = array(
				'blog_id'         => $blog_id,
				'site_name'       => $site_name,
				'domain'          => $domain,
				'property_id'     => $property_id,
				'property_label'  => $property_label,
				'property_status' => $property_status,
			);
		}

		// Search filter.
		if ( '' !== $search ) {
			$needle = strtolower( $search );
			$items = array_values(
				array_filter(
					$items,
					static function ( $row ) use ( $needle ) {
						$site_name = isset( $row['site_name'] ) ? strtolower( (string) $row['site_name'] ) : '';
						$domain = isset( $row['domain'] ) ? strtolower( (string) $row['domain'] ) : '';
						$property_label = isset( $row['property_label'] ) ? strtolower( (string) $row['property_label'] ) : '';
						return false !== strpos( $site_name, $needle )
							|| false !== strpos( $domain, $needle )
							|| false !== strpos( $property_label, $needle );
					}
				)
			);
		}

		// Sort.
		$valid_orderby = array( 'site_name', 'domain', 'property_label' );
		if ( ! in_array( $orderby, $valid_orderby, true ) ) {
			$orderby = 'site_name';
		}

		usort(
			$items,
			static function ( $a, $b ) use ( $orderby, $order ) {
				$va = isset( $a[ $orderby ] ) ? (string) $a[ $orderby ] : '';
				$vb = isset( $b[ $orderby ] ) ? (string) $b[ $orderby ] : '';

				$cmp = strnatcasecmp( $va, $vb );
				return ( 'DESC' === $order ) ? ( 0 - $cmp ) : $cmp;
			}
		);

		// Paginate.
		$total_items = count( $items );
		$items = array_slice( $items, ( $current_page - 1 ) * $per_page, $per_page );

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->items = $items;

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total_items / $per_page ),
			)
		);
	}

	/**
	 * Column: Site Name.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_site_name( $item ) {
		return esc_html( isset( $item['site_name'] ) ? (string) $item['site_name'] : '' );
	}

	/**
	 * Column: Domain.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_domain( $item ) {
		$domain = isset( $item['domain'] ) ? (string) $item['domain'] : '';
		return '<code>' . esc_html( $domain ) . '</code>';
	}

	/**
	 * Column: GA4 Property.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_property_label( $item ) {
		$label  = esc_html( isset( $item['property_label'] ) ? (string) $item['property_label'] : '' );
		$status = isset( $item['property_status'] ) ? (string) $item['property_status'] : '';

		// A property saved before 1.8.1 may belong to another site; reports are
		// refused, so never let it read as connected.
		$notes = array(
			'blocked'   => __( 'Not connected: this property has no web stream for this site\'s domain, so its analytics are blocked. The site needs a property for its own domain.', 'beardo-multisite-analytics-ga4' ),
			'unchecked' => __( 'Not checked yet: open the Properties tab to look up web stream domains.', 'beardo-multisite-analytics-ga4' ),
		);

		if ( isset( $notes[ $status ] ) ) {
			$label .= '<br><span class="ga4-site-status ga4-site-status--' . esc_attr( $status ) . '">' . esc_html( $notes[ $status ] ) . '</span>';
		}

		return $label;
	}

	/**
	 * Column: Login link.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_login( $item ) {
		$blog_id = isset( $item['blog_id'] ) ? (int) $item['blog_id'] : 0;
		if ( 0 === $blog_id ) {
			return '<div style="text-align: right;">—</div>';
		}

		$admin_url = get_admin_url( $blog_id );
		if ( ! $admin_url ) {
			return '<div style="text-align: right;">—</div>';
		}

		return sprintf(
			'<div style="text-align: right;"><a href="%s" target="_blank" rel="noopener noreferrer" aria-label="%s" title="%s" style="text-decoration: none; display: inline-flex; align-items: center;">
				<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: middle;">
					<use href="#ga4-icon-users"></use>
				</svg>
				<span class="screen-reader-text">%s</span>
			</a></div>',
			esc_url( $admin_url ),
			/* translators: %s: site name */
			esc_attr( sprintf( __( 'Login to %s', 'beardo-multisite-analytics-ga4' ), isset( $item['site_name'] ) ? (string) $item['site_name'] : '' ) ),
			esc_attr__( 'Login to site admin', 'beardo-multisite-analytics-ga4' ),
			esc_html__( 'Login', 'beardo-multisite-analytics-ga4' )
		);
	}

	/**
	 * Default column handler.
	 *
	 * @param array  $item Row.
	 * @param string $column_name Column name.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		return '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		echo esc_html__( 'No subsites have selected a GA4 property yet.', 'beardo-multisite-analytics-ga4' );
	}
}
