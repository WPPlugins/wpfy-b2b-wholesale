<?php
/**
 * Price rules list table.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Admin;

use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Pricing\PriceRule;
use OFB\Core\Pricing\PricingModule;
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The price rules admin list.
 *
 * Deliberately shows the resolved meaning of each rule — "Northwind Trading",
 * not "company 3" — because a list of forty rules that reads as ids is a list
 * nobody audits.
 */
final class PriceRuleListTable extends WP_List_Table {

	/**
	 * Rows per page.
	 */
	private const PER_PAGE = 30;

	/**
	 * Nonce action for the scope filter links.
	 */
	private const SCOPE_NONCE = 'ofbcore_price_rule_scope';

	/**
	 * Constructor.
	 *
	 * @param PricingModule $module Pricing module.
	 */
	public function __construct( private readonly PricingModule $module ) {
		parent::__construct(
			array(
				'singular' => 'price_rule',
				'plural'   => 'price_rules',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'applies_to' => __( 'Applies to', 'wpfy-b2b-wholesale' ),
			'scope'      => __( 'For', 'wpfy-b2b-wholesale' ),
			'min_qty'    => __( 'From qty', 'wpfy-b2b-wholesale' ),
			'price'      => __( 'Price', 'wpfy-b2b-wholesale' ),
			'window'     => __( 'Active', 'wpfy-b2b-wholesale' ),
			'priority'   => __( 'Priority', 'wpfy-b2b-wholesale' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function get_sortable_columns(): array {
		return array(
			'min_qty'  => array( 'min_qty', false ),
			'price'    => array( 'price', false ),
			'priority' => array( 'priority', true ),
		);
	}

	/**
	 * Scope filter links.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$base    = admin_url( 'admin.php?page=' . PriceRuleAdmin::PAGE_SLUG );
		$current = $this->current_scope();

		$views = array(
			'all' => sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( $base ),
				'' === $current ? 'current' : '',
				esc_html__( 'All', 'wpfy-b2b-wholesale' ),
				$this->module->rules()->count()
			),
		);

		foreach ( PriceRule::scopes() as $scope => $label ) {
			$views[ $scope ] = sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( wp_nonce_url( add_query_arg( 'scope', $scope, $base ), self::SCOPE_NONCE ) ),
				$scope === $current ? 'current' : '',
				esc_html( $label ),
				$this->module->rules()->count( array( 'scope_type' => $scope ) )
			);
		}

		return $views;
	}

	/**
	 * Load the rows.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'applies_to' );

		// Read-only list state; each value is validated against an allowlist
		// before it reaches SQL.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ) : '';
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'priority';
		$order   = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'asc';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$scope = $this->current_scope();

		$args = array(
			'search'     => $search,
			'scope_type' => '' === $scope ? array() : array( $scope ),
			'orderby'    => $orderby,
			'order'      => $order,
			'per_page'   => self::PER_PAGE,
			'page'       => $this->get_pagenum(),
		);

		$this->items = $this->module->rules()->query( $args );

		$this->set_pagination_args(
			array(
				'total_items' => $this->module->rules()->count( $args ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * The scope currently being filtered on.
	 *
	 * @return string
	 */
	private function current_scope(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified on the next lines; an unverified value is discarded.
		$scope = isset( $_GET['scope'] ) ? sanitize_key( wp_unslash( (string) $_GET['scope'] ) ) : '';
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';

		// A stale or hand-typed link shows the unfiltered list, not an error.
		if ( '' === $scope || '' === $nonce || ! wp_verify_nonce( $nonce, self::SCOPE_NONCE ) ) {
			return '';
		}

		return array_key_exists( $scope, PriceRule::scopes() ) ? $scope : '';
	}

	/**
	 * What the rule prices, with row actions.
	 *
	 * @param PriceRule $item The rule.
	 * @return string
	 */
	public function column_applies_to( $item ): string {
		$label = __( 'Every product', 'wpfy-b2b-wholesale' );

		if ( null !== $item->product_id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $item->product_id ) : null;
			$label   = $product
				? $product->get_name() . ( '' !== $product->get_sku() ? ' (' . $product->get_sku() . ')' : '' )
				: sprintf( /* translators: %d: a product id that no longer resolves. */ __( 'Missing product #%d', 'wpfy-b2b-wholesale' ), $item->product_id );
		} elseif ( null !== $item->category_id ) {
			$term  = get_term( $item->category_id, 'product_cat' );
			$label = ( $term && ! is_wp_error( $term ) )
				? sprintf( /* translators: %s: a product category name. */ __( 'Category: %s', 'wpfy-b2b-wholesale' ), $term->name )
				: sprintf( /* translators: %d: a term id that no longer resolves. */ __( 'Missing category #%d', 'wpfy-b2b-wholesale' ), $item->category_id );
		}

		$actions = array(
			'edit' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( PriceRuleAdmin::url( 'edit', $item->id ) ),
				esc_html__( 'Edit', 'wpfy-b2b-wholesale' )
			),
		);

		if ( current_user_can( PricingModule::CAP_MANAGE ) ) {
			$actions['delete'] = sprintf(
				'<a href="%s" class="submitdelete">%s</a>',
				esc_url( PriceRuleAdmin::url( 'delete', $item->id ) ),
				esc_html__( 'Delete', 'wpfy-b2b-wholesale' )
			);
		}

		return sprintf(
			'<strong><a class="row-title" href="%1$s">%2$s</a></strong>%3$s',
			esc_url( PriceRuleAdmin::url( 'edit', $item->id ) ),
			esc_html( $label ),
			$this->row_actions( $actions )
		);
	}

	/**
	 * Every other column.
	 *
	 * @param PriceRule $item        The rule.
	 * @param string    $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'scope':
				return esc_html( $this->module->describe_scope( $item ) );

			case 'min_qty':
				return $item->min_qty > 1 ? esc_html( (string) $item->min_qty ) : '<span aria-hidden="true">—</span>';

			case 'price':
				return PriceRule::TYPE_PERCENTAGE === $item->price_type
					? esc_html(
						sprintf(
							/* translators: %s: a discount percentage. */
							__( '%s%% off', 'wpfy-b2b-wholesale' ),
							rtrim( rtrim( number_format( $item->price, 2 ), '0' ), '.' )
						)
					)
					: esc_html( CompanyAdmin::money( $item->price ) );

			case 'window':
				if ( '' === $item->starts_at && '' === $item->ends_at ) {
					return esc_html__( 'Always', 'wpfy-b2b-wholesale' );
				}

				return esc_html(
					sprintf(
						'%s – %s',
						'' === $item->starts_at ? __( 'now', 'wpfy-b2b-wholesale' ) : CompanyAdmin::local_date( $item->starts_at ),
						'' === $item->ends_at ? __( 'no end', 'wpfy-b2b-wholesale' ) : CompanyAdmin::local_date( $item->ends_at )
					)
				);

			case 'priority':
				return esc_html( (string) $item->priority );

			default:
				return '';
		}
	}

	/**
	 * Message shown when there is nothing to list.
	 *
	 * @return void
	 */
	public function no_items(): void {
		esc_html_e( 'No price rules yet. Every customer pays the catalogue price.', 'wpfy-b2b-wholesale' );
	}
}
