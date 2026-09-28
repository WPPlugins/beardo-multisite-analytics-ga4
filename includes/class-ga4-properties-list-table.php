<?php
/**
 * Properties list table (Network Admin).
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.3.2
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
 * List table for GA4 properties.
 */
class Beardo_GA4_Properties_List_Table extends WP_List_Table {
	/**
	 * Raw property rows.
	 *
	 * @var array<int,array{id:string,name:string,account_name:string}>
	 */
	private $properties;

	/**
	 * Domain map: property id => string[].
	 *
	 * @var array<string,string[]>
	 */
	private $domains_by_property;

	/**
	 * Constructor.
	 *
	 * @param array $properties Cached properties.
	 * @param array $domains_by_property Cached domains.
	 */
	public function __construct( $properties, $domains_by_property ) {
		parent::__construct(
			array(
				'singular' => 'beardo_ga4_property',
				'plural'   => 'beardo_ga4_properties',
				'ajax'     => false,
			)
		);

		$this->properties         = is_array( $properties ) ? $properties : array();
		$this->domains_by_property = is_array( $domains_by_property ) ? $domains_by_property : array();
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'name'         => __( 'Property Name', 'beardo-multisite-analytics-ga4' ),
			'domain'       => __( 'Domain', 'beardo-multisite-analytics-ga4' ),
			'property_id'  => __( 'Property ID', 'beardo-multisite-analytics-ga4' ),
			'account_name' => __( 'Account', 'beardo-multisite-analytics-ga4' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'name'         => array( 'name', false ),
			'domain'       => array( 'domain', false ),
			'property_id'  => array( 'property_id', false ),
			'account_name' => array( 'account_name', false ),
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
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'name';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters.
		$order = isset( $_GET['order'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['order'] ) ) ) : 'ASC';
		if ( 'DESC' !== $order ) {
			$order = 'ASC';
		}

		$items = array();
		foreach ( $this->properties as $property ) {
			if ( ! is_array( $property ) ) {
				continue;
			}

			$id = isset( $property['id'] ) ? (string) $property['id'] : '';
			$name = isset( $property['name'] ) ? (string) $property['name'] : '';
			$account_name = isset( $property['account_name'] ) ? (string) $property['account_name'] : '';
			$domains = ( '' !== $id && isset( $this->domains_by_property[ $id ] ) && is_array( $this->domains_by_property[ $id ] ) )
				? $this->domains_by_property[ $id ]
				: array();
			$domain_text = ! empty( $domains ) ? implode( ', ', array_map( 'strval', $domains ) ) : '';
			if ( '' === $id && '' === $name && '' === $account_name ) {
				continue;
			}

			$items[] = array(
				'id'           => $id,
				'name'         => $name,
				'domain'       => $domain_text,
				'account_name' => $account_name,
			);
		}

		if ( '' !== $search ) {
			$needle = strtolower( $search );
			$items = array_values(
				array_filter(
					$items,
					static function ( $row ) use ( $needle ) {
						$name = isset( $row['name'] ) ? strtolower( (string) $row['name'] ) : '';
						$id = isset( $row['id'] ) ? strtolower( (string) $row['id'] ) : '';
						$account = isset( $row['account_name'] ) ? strtolower( (string) $row['account_name'] ) : '';
						return false !== strpos( $name, $needle )
							|| false !== strpos( $id, $needle )
							|| false !== strpos( $account, $needle );
					}
				)
			);
		}

		$valid_orderby = array( 'name', 'domain', 'property_id', 'account_name' );
		if ( ! in_array( $orderby, $valid_orderby, true ) ) {
			$orderby = 'name';
		}

		usort(
			$items,
			static function ( $a, $b ) use ( $orderby, $order ) {
				$va = '';
				$vb = '';
				if ( 'property_id' === $orderby ) {
					$va = isset( $a['id'] ) ? (string) $a['id'] : '';
					$vb = isset( $b['id'] ) ? (string) $b['id'] : '';
				} else {
					$va = isset( $a[ $orderby ] ) ? (string) $a[ $orderby ] : '';
					$vb = isset( $b[ $orderby ] ) ? (string) $b[ $orderby ] : '';
				}

				$cmp = strnatcasecmp( $va, $vb );
				return ( 'DESC' === $order ) ? ( 0 - $cmp ) : $cmp;
			}
		);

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
	 * Column: Property Name.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_name( $item ) {
		return esc_html( isset( $item['name'] ) ? (string) $item['name'] : '' );
	}

	/**
	 * Column: Domain.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_domain( $item ) {
		$property_id = isset( $item['id'] ) ? (string) $item['id'] : '';
		$domains = ( '' !== $property_id && isset( $this->domains_by_property[ $property_id ] ) && is_array( $this->domains_by_property[ $property_id ] ) )
			? $this->domains_by_property[ $property_id ]
			: array();

		$text = ! empty( $domains ) ? implode( ', ', array_map( 'strval', $domains ) ) : '—';

		// Only properties never looked up are fetched by admin-settings.js.
		$pending = ( '' !== $property_id && ! array_key_exists( $property_id, $this->domains_by_property ) ) ? ' data-pending="1"' : '';

		return sprintf(
			'<span class="ga4-property-domain" data-property-id="%s"%s>%s</span>',
			esc_attr( $property_id ),
			$pending,
			esc_html( $text )
		);
	}

	/**
	 * Column: Property ID.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_property_id( $item ) {
		$property_id = isset( $item['id'] ) ? (string) $item['id'] : '';
		return '<code>' . esc_html( $property_id ) . '</code>';
	}

	/**
	 * Column: Account.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_account_name( $item ) {
		return esc_html( isset( $item['account_name'] ) ? (string) $item['account_name'] : '' );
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
		echo esc_html__( 'No properties found.', 'beardo-multisite-analytics-ga4' );
	}
}
