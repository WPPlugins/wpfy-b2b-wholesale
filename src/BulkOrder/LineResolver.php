<?php
/**
 * Turning typed SKUs into order lines.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\BulkOrder;

use OFB\Core\Quotes\QuotesModule;
use OFB\Core\Support\Sku;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * The one place a SKU and a quantity become a line.
 *
 * Both ways into the bulk order pad — typing a row and uploading a file — come
 * through here, so a SKU that behaves one way when typed cannot behave another
 * way when imported. That equivalence is the whole reason this is a class and
 * not two similar loops.
 *
 * The order the checks run in matters, and it is not the obvious one. Quote
 * routing is decided **before** purchasability, because the Quotes module makes
 * a quote-only product unpurchasable on purpose — asking WooCommerce first
 * would reject exactly the lines that are supposed to go to a quote, and the
 * customer would be told a product they can plainly see is unavailable.
 */
final class LineResolver {

	/**
	 * Constructor.
	 *
	 * @param BulkOrderModule $module Bulk order module.
	 */
	public function __construct( private readonly BulkOrderModule $module ) {
	}

	/**
	 * Resolve one line.
	 *
	 * @param string $input The SKU as typed.
	 * @param int    $qty   Quantity asked for.
	 * @param int    $line  Line number in a file, when there is one.
	 * @return ResolvedLine
	 */
	public function resolve( string $input, int $qty, int $line = 0 ): ResolvedLine {
		$resolved        = new ResolvedLine();
		$resolved->input = trim( $input );
		$resolved->qty   = $qty;
		$resolved->line  = $line;

		if ( '' === $resolved->input ) {
			return $this->reject( $resolved, __( 'No part number given.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $qty < 1 ) {
			return $this->reject(
				$resolved,
				__( 'The quantity has to be a whole number, one or more.', 'wpfy-b2b-wholesale' )
			);
		}

		$max = $this->module->max_line_quantity();

		if ( $max > 0 && $qty > $max ) {
			return $this->reject(
				$resolved,
				sprintf(
					/* translators: %s: the largest quantity accepted on one line. */
					__( 'That is more than we can take on one line. The most is %s — split it across rows, or ask us for a quote.', 'wpfy-b2b-wholesale' ),
					number_format_i18n( $max )
				)
			);
		}

		$product_id = Sku::id( $resolved->input );

		if ( $product_id <= 0 ) {
			return $this->reject(
				$resolved,
				sprintf(
					/* translators: %s: the part number the customer typed. */
					__( 'Nothing in the catalogue matches “%s”.', 'wpfy-b2b-wholesale' ),
					$resolved->input
				)
			);
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			return $this->reject(
				$resolved,
				sprintf(
					/* translators: %s: the part number the customer typed. */
					__( 'Nothing in the catalogue matches “%s”.', 'wpfy-b2b-wholesale' ),
					$resolved->input
				)
			);
		}

		$resolved->product = $product;

		if ( ! $this->is_orderable( $product ) ) {
			return $this->reject(
				$resolved,
				sprintf(
					/* translators: %s: a product name. */
					__( '%s is not available to order at the moment.', 'wpfy-b2b-wholesale' ),
					$product->get_name()
				)
			);
		}

		if ( $product->is_type( 'variable' ) ) {
			return $this->reject(
				$resolved,
				sprintf(
					/* translators: %s: a product name. */
					__( '%s comes in several versions — use the part number of the exact one you want.', 'wpfy-b2b-wholesale' ),
					$product->get_name()
				)
			);
		}

		$resolved->price_visible = ! $this->module->prices_hidden();
		$resolved->unit_price    = $resolved->price_visible ? $this->price( $product_id, $qty ) : 0.0;

		// Before purchasability, deliberately. See the class docblock.
		if ( $this->requires_quote( $product_id, $qty ) ) {
			return $this->route_to_quote( $resolved, $product_id );
		}

		if ( ! $product->is_purchasable() ) {
			return $this->reject(
				$resolved,
				sprintf(
					/* translators: %s: a product name. */
					__( '%s cannot be bought directly. Get in touch and we will price it for you.', 'wpfy-b2b-wholesale' ),
					$product->get_name()
				)
			);
		}

		$stock = $this->stock_problem( $product, $qty );

		if ( '' !== $stock ) {
			return $this->reject( $resolved, $stock );
		}

		$resolved->destination = ResolvedLine::CART;

		return $this->finish( $resolved );
	}

	/**
	 * Resolve a whole set of rows.
	 *
	 * @param array<int, array{sku: string, qty: int, line?: int}> $rows Rows.
	 * @return ResolvedLine[]
	 */
	public function resolve_all( array $rows ): array {
		$lines = array();

		foreach ( $rows as $row ) {
			$lines[] = $this->resolve(
				(string) ( $row['sku'] ?? '' ),
				(int) ( $row['qty'] ?? 0 ),
				(int) ( $row['line'] ?? 0 )
			);
		}

		return $lines;
	}

	/**
	 * Send a line to the quote basket instead of the cart.
	 *
	 * @param ResolvedLine $resolved   The line.
	 * @param int          $product_id Product id.
	 * @return ResolvedLine
	 */
	private function route_to_quote( ResolvedLine $resolved, int $product_id ): ResolvedLine {
		$quotes = $this->module->quotes();

		// The threshold said "quote this", but the module that owns quotes is
		// switched off. Saying "added to your quote" and then losing the line
		// would be far worse than saying plainly that we cannot take it here.
		if ( ! $quotes instanceof QuotesModule ) {
			return $this->reject(
				$resolved,
				sprintf(
					/* translators: %s: a product name. */
					__( '%s is not sold in that quantity through the website. Please get in touch.', 'wpfy-b2b-wholesale' ),
					$resolved->name()
				)
			);
		}

		$resolved->destination = ResolvedLine::QUOTE;

		$threshold = $quotes->router()->threshold( $product_id );

		$resolved->reason = $quotes->router()->is_quote_only( $product_id )
			? sprintf(
				/* translators: %s: a product name. */
				__( '%s is quoted rather than sold from the shelf.', 'wpfy-b2b-wholesale' ),
				$resolved->name()
			)
			: sprintf(
				/* translators: 1: a quantity, 2: a product name. */
				__( 'At %1$s or more, %2$s is quoted rather than sold from the shelf.', 'wpfy-b2b-wholesale' ),
				number_format_i18n( $threshold ),
				$resolved->name()
			);

		// A quoted line has no price yet — that is what the quote is for.
		$resolved->unit_price = 0.0;

		return $this->finish( $resolved );
	}

	/**
	 * Whether this quantity has to be quoted.
	 *
	 * Asks the Quotes module's own router rather than reimplementing it, so a
	 * threshold behaves identically here and on a product page.
	 *
	 * @param int $product_id Product id.
	 * @param int $qty        Quantity.
	 * @return bool
	 */
	private function requires_quote( int $product_id, int $qty ): bool {
		return (bool) $this->module->quotes()?->router()->requires_quote( $product_id, $qty );
	}

	/**
	 * The price this customer pays, through the Phase 3 resolver.
	 *
	 * @param int $product_id Product id.
	 * @param int $qty        Quantity, since volume breaks depend on it.
	 * @return float
	 */
	private function price( int $product_id, int $qty ): float {
		return function_exists( 'ofbcore_get_price' )
			? (float) ofbcore_get_price( $product_id, get_current_user_id(), $qty )
			: 0.0;
	}

	/**
	 * Whether a product is one this visitor could order at all.
	 *
	 * Catalogue visibility is checked as well as status, because a product
	 * hidden from the catalogue is usually hidden for a reason and letting a
	 * SKU typed into a box reach it would route around that.
	 *
	 * @param WC_Product $product The product.
	 * @return bool
	 */
	private function is_orderable( WC_Product $product ): bool {
		$orderable = 'publish' === $product->get_status()
			|| current_user_can( 'edit_post', (int) $product->get_id() );

		if ( $orderable && 'hidden' === $product->get_catalog_visibility() ) {
			$orderable = false;
		}

		/**
		 * Filters whether a product may be ordered through the bulk pad.
		 *
		 * A store that deliberately keeps certain lines out of the catalogue but
		 * still wants known customers to order them by part number opens that
		 * door here.
		 *
		 * @since 0.6.0
		 *
		 * @param bool       $orderable Whether it may be ordered.
		 * @param WC_Product $product   The product.
		 */
		return (bool) apply_filters( 'ofbcore_bulk_product_orderable', $orderable, $product );
	}

	/**
	 * Why this quantity cannot be met from stock, if it cannot.
	 *
	 * @param WC_Product $product The product.
	 * @param int        $qty     Quantity.
	 * @return string Empty when there is no problem.
	 */
	private function stock_problem( WC_Product $product, int $qty ): string {
		if ( ! $product->is_in_stock() ) {
			return sprintf(
				/* translators: %s: a product name. */
				__( '%s is out of stock.', 'wpfy-b2b-wholesale' ),
				$product->get_name()
			);
		}

		// Backorders are ordinary in trade supply, so a shortfall only matters
		// when the store has actually said it will not take one.
		if ( ! $product->managing_stock() || $product->backorders_allowed() ) {
			return '';
		}

		if ( $product->has_enough_stock( $qty ) ) {
			return '';
		}

		return sprintf(
			/* translators: 1: a product name, 2: the quantity actually available. */
			__( 'We only have %2$s of %1$s right now.', 'wpfy-b2b-wholesale' ),
			$product->get_name(),
			number_format_i18n( (float) $product->get_stock_quantity() )
		);
	}

	/**
	 * Mark a line rejected.
	 *
	 * @param ResolvedLine $resolved The line.
	 * @param string       $reason   Why.
	 * @return ResolvedLine
	 */
	private function reject( ResolvedLine $resolved, string $reason ): ResolvedLine {
		$resolved->destination = ResolvedLine::REJECTED;
		$resolved->reason      = $reason;

		return $this->finish( $resolved );
	}

	/**
	 * Last word on a resolved line.
	 *
	 * @param ResolvedLine $resolved The line.
	 * @return ResolvedLine
	 */
	private function finish( ResolvedLine $resolved ): ResolvedLine {
		/**
		 * Filters a resolved bulk order line.
		 *
		 * The last word on what a typed part number became — where it is going,
		 * what it costs, and what the customer is told about it.
		 *
		 * @since 0.6.0
		 *
		 * @param ResolvedLine $resolved The resolved line.
		 */
		return apply_filters( 'ofbcore_bulk_resolved_line', $resolved );
	}
}
