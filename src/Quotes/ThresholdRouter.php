<?php
/**
 * Quantity thresholds that route to a quote.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Decides when "Add to cart" should be "Add to quote" instead.
 *
 * Some things are never sold off the shelf — a threshold of 1 means the product
 * is always quoted, which is the "price on application" case. Others are, up to
 * a point: a threshold of 50 means the cart handles ten and a quote handles a
 * hundred, because at a hundred the shop wants to talk about freight.
 *
 * Set per product, per category, or store-wide, most specific winning. The
 * decision itself is filterable, so a client project can route on anything it
 * likes — stock level, customer, day of the week — without touching this.
 */
final class ThresholdRouter {

	/**
	 * Product meta holding a per-product threshold.
	 */
	public const PRODUCT_META = '_ofbcore_quote_threshold';

	/**
	 * Term meta holding a per-category threshold.
	 */
	public const TERM_META = 'ofbcore_quote_threshold';

	/**
	 * Memoised thresholds, keyed by product id.
	 *
	 * @var array<int, int>
	 */
	private array $memo = array();

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
	}

	/**
	 * The quantity at which a product routes to a quote.
	 *
	 * @param int $product_id Product or variation id.
	 * @return int Zero when the product never routes to a quote.
	 */
	public function threshold( int $product_id ): int {
		if ( isset( $this->memo[ $product_id ] ) ) {
			return $this->memo[ $product_id ];
		}

		$threshold = $this->resolve( $product_id );

		/**
		 * Filters the quantity at which a product routes to a quote.
		 *
		 * @since 0.5.0
		 *
		 * @param int $threshold  The threshold; 0 means never.
		 * @param int $product_id Product id.
		 */
		$threshold = max( 0, (int) apply_filters( 'ofbcore_quote_threshold', $threshold, $product_id ) );

		$this->memo[ $product_id ] = $threshold;

		return $threshold;
	}

	/**
	 * Work out the threshold, most specific setting winning.
	 *
	 * @param int $product_id Product id.
	 * @return int
	 */
	private function resolve( int $product_id ): int {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof WC_Product ) {
			return 0;
		}

		$own = (int) get_post_meta( $product_id, self::PRODUCT_META, true );

		// A variation inherits from its parent unless it says otherwise.
		if ( $own <= 0 && $product->get_parent_id() > 0 ) {
			$own = (int) get_post_meta( $product->get_parent_id(), self::PRODUCT_META, true );
		}

		if ( $own > 0 ) {
			return $own;
		}

		$parent_id = $product->get_parent_id() > 0 ? $product->get_parent_id() : $product_id;
		$terms     = get_the_terms( $parent_id, 'product_cat' );
		$lowest    = 0;

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$value = (int) get_term_meta( $term->term_id, self::TERM_META, true );

			// The lowest wins: a product in two categories, one of which
			// quotes at 20, should start quoting at 20.
			if ( $value > 0 && ( 0 === $lowest || $value < $lowest ) ) {
				$lowest = $value;
			}
		}

		return $lowest > 0 ? $lowest : $this->module->default_threshold();
	}

	/**
	 * Whether a product is only ever quoted, never added to the cart.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public function is_quote_only( int $product_id ): bool {
		return 1 === $this->threshold( $product_id );
	}

	/**
	 * Whether this quantity of this product has to go through a quote.
	 *
	 * @param int $product_id Product id.
	 * @param int $qty        Quantity being asked for.
	 * @return bool
	 */
	public function requires_quote( int $product_id, int $qty = 1 ): bool {
		$threshold = $this->threshold( $product_id );

		$required = $threshold > 0 && $qty >= $threshold;

		/**
		 * Filters whether a quantity of a product must be quoted.
		 *
		 * @since 0.5.0
		 *
		 * @param bool $required   Whether it must go through a quote.
		 * @param int  $product_id Product id.
		 * @param int  $qty        Quantity.
		 */
		return (bool) apply_filters( 'ofbcore_requires_quote', $required, $product_id, $qty );
	}

	/**
	 * Drop the memo.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->memo = array();
	}
}
