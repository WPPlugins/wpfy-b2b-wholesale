<?php
/**
 * Company-wide order visibility.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Frontend;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyContext;
use OFB\Core\Companies\CompanyPermissions;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a company's people see the company's orders, not only their own.
 *
 * `view_orders` has been a company permission since Phase 1, and quotes and
 * invoices have honoured it since. Orders did not: **My Account → Orders** was
 * still WooCommerce's own list, filtered by `customer_id` alone. So a buyer
 * could see their colleague's quote and download the invoice for an order, but
 * could not see the order itself.
 *
 * That was survivable while every order was placed by the person who owned it.
 * Rep ordering ends that: an order a rep types in belongs to the company but
 * carries the rep as its customer, so without this it is visible to nobody at
 * the company at all — the customer rings up, places an order, and finds no
 * trace of it in their account.
 *
 * ## Two ways an order belongs to a company
 *
 * Both are needed, and neither covers the other:
 *
 *   - Its customer is one of the company's people. Covers everything placed
 *     before this class existed, where no company was ever stamped on the order.
 *   - It carries the company on `_ofbcore_company_id`. Covers an order placed
 *     by a rep, whose customer is the rep rather than anyone at the company.
 *
 * They are gathered separately and merged, because WooCommerce's order query
 * has no way to ask for one condition **or** the other.
 */
final class CompanyOrders {

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule $module Companies module.
	 */
	public function __construct( private readonly CompaniesModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_my_account_my_orders_query', array( $this, 'widen_query' ) );
		add_filter( 'woocommerce_account_orders_columns', array( $this, 'add_column' ) );
		add_action( 'woocommerce_my_account_my_orders_column_ofbcore_placed_by', array( $this, 'render_column' ) );

		// One writer, both checkouts. Without this the company is only recorded
		// by the net terms gateway, so a company order paid by card would be
		// invisible to everyone but the person who placed it.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'stamp_company' ), 10 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'stamp_company' ), 10 );
	}

	/**
	 * Widen the account order list to the whole company.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public function widen_query( $args ): array {
		$args    = (array) $args;
		$user_id = get_current_user_id();
		$company = $this->viewable_company( $user_id );

		if ( ! $company instanceof Company ) {
			return $args;
		}

		$ids = $this->order_ids_for( $company, $user_id );

		/**
		 * Filters the orders a company member sees in their account.
		 *
		 * @since 0.8.1
		 *
		 * @param int[]   $ids     Order ids.
		 * @param Company $company The company.
		 * @param int     $user_id The viewer.
		 */
		$ids = array_map( 'intval', (array) apply_filters( 'ofbcore_company_visible_orders', $ids, $company, $user_id ) );

		// An empty `post__in` is read as "no constraint" and would show every
		// order on the site. Zero can never match, which is what empty means.
		$args['post__in'] = array() !== $ids ? $ids : array( 0 );

		// Both spellings. WooCommerce's account screen passes `customer`;
		// `customer_id` is what most code that touches this filter writes, and
		// leaving either in place ANDs it with the list above — which quietly
		// narrows the result back to the viewer's own orders instead of
		// widening it, the exact opposite of the point.
		unset( $args['customer'], $args['customer_id'] );

		return $args;
	}

	/**
	 * Add the column that says who placed each order.
	 *
	 * Without it the widened list is confusing rather than useful: a buyer
	 * suddenly sees orders they did not place and cannot tell which are theirs.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_column( $columns ): array {
		$columns = (array) $columns;

		if ( ! $this->viewable_company( get_current_user_id() ) instanceof Company ) {
			return $columns;
		}

		$out = array();

		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;

			if ( 'order-number' === $key ) {
				$out['ofbcore_placed_by'] = __( 'Placed by', 'wpfy-b2b-wholesale' );
			}
		}

		return isset( $out['ofbcore_placed_by'] )
			? $out
			: $out + array( 'ofbcore_placed_by' => __( 'Placed by', 'wpfy-b2b-wholesale' ) );
	}

	/**
	 * Render that column.
	 *
	 * @param mixed $order The order.
	 * @return void
	 */
	public function render_column( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		echo esc_html( $this->placed_by( $order ) );
	}

	/**
	 * Who placed an order, in words.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public function placed_by( WC_Order $order ): string {
		$customer_id = (int) $order->get_customer_id();

		/**
		 * Filters the name shown against an order in a company's order list.
		 *
		 * Rep ordering answers this to say an order was typed in on the
		 * customer's behalf. Kept as a filter so Companies need not know that
		 * module exists.
		 *
		 * @since 0.8.1
		 *
		 * @param string   $name  The name, or an empty string to fall back.
		 * @param WC_Order $order The order.
		 */
		$supplied = (string) apply_filters( 'ofbcore_order_placed_by_label', '', $order );

		if ( '' !== $supplied ) {
			return $supplied;
		}

		if ( $customer_id > 0 && get_current_user_id() === $customer_id ) {
			return __( 'You', 'wpfy-b2b-wholesale' );
		}

		$user = $customer_id > 0 ? get_userdata( $customer_id ) : null;

		return $user ? $user->display_name : __( 'Guest', 'wpfy-b2b-wholesale' );
	}

	/**
	 * Record the company an order was placed for.
	 *
	 * @param mixed $order The order.
	 * @return void
	 */
	public function stamp_company( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$company = $this->module->context()->acting_company_for( get_current_user_id() );

		if ( ! $company instanceof Company ) {
			return;
		}

		$order->update_meta_data( CompanyContext::ORDER_COMPANY_META, (string) $company->id );
	}

	/**
	 * The company whose orders this user may see, if any.
	 *
	 * @param int $user_id User id.
	 * @return Company|null
	 */
	private function viewable_company( int $user_id ): ?Company {
		if ( $user_id <= 0 ) {
			return null;
		}

		$company = $this->module->context()->acting_company_for( $user_id );

		if ( ! $company instanceof Company ) {
			return null;
		}

		// The permission grid decides, as everywhere else. A store that has
		// taken `view_orders` off its Buyers gets that here without a code
		// change, and the member simply keeps seeing their own orders.
		return $this->module->context()->user_can( $user_id, CompanyPermissions::VIEW_ORDERS, $company->id )
			? $company
			: null;
	}

	/**
	 * Every order id belonging to a company.
	 *
	 * @param Company $company The company.
	 * @param int     $user_id The viewer, always included so they never lose
	 *                         sight of their own orders.
	 * @return int[]
	 */
	private function order_ids_for( Company $company, int $user_id ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$member_ids = array( $user_id );

		foreach ( $this->module->memberships()->for_company( $company->id ) as $link ) {
			if ( $link->is_active() && $link->user_id > 0 ) {
				$member_ids[] = $link->user_id;
			}
		}

		$by_customer = wc_get_orders(
			array(
				'customer_id' => array_values( array_unique( $member_ids ) ),
				'limit'       => -1,
				'return'      => 'ids',
			)
		);

		$by_company = wc_get_orders(
			array(
				'meta_key'   => CompanyContext::ORDER_COMPANY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed order meta; the alternative is loading every order on the site.
				'meta_value' => (string) $company->id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
				'limit'      => -1,
				'return'     => 'ids',
			)
		);

		$ids = array();

		// `return => 'ids'` hands back integers, but a filter on the order query
		// can hand back objects instead, and the two shapes are indistinguishable
		// until something tries to use one as the other.
		foreach ( array_merge( (array) $by_customer, (array) $by_company ) as $entry ) {
			$ids[] = $entry instanceof WC_Order ? (int) $entry->get_id() : (int) $entry;
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}
}
