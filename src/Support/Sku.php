<?php
/**
 * SKU lookup.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Turning a part number a human typed into a product id.
 *
 * One implementation, because two would drift. The price importer and the bulk
 * order pad both take SKUs off a spreadsheet, and a SKU that resolves in one
 * place and not the other is the kind of bug nobody reports clearly — the
 * customer just says "your site says we don't stock it".
 */
final class Sku {

	/**
	 * Find a product by its SKU.
	 *
	 * WooCommerce answers this from `wc_product_meta_lookup`, which is a derived
	 * table. On a store whose lookup table was left stale by an import or a
	 * migration it returns nothing for SKUs that plainly exist, so this falls
	 * back to the post meta the lookup table is built from — otherwise a
	 * perfectly good file is rejected row by row with "no product matches" and
	 * the real cause is nowhere in sight.
	 *
	 * @param string $sku The SKU as it was typed.
	 * @return int Product or variation id, or 0.
	 */
	public static function id( string $sku ): int {
		global $wpdb;

		$sku = trim( $sku );

		if ( '' === $sku || ! function_exists( 'wc_get_product' ) ) {
			return 0;
		}

		$product_id = (int) wc_get_product_id_by_sku( $sku );

		if ( $product_id <= 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fallback for a stale lookup table; runs once per row of a manual entry or import.
			$product_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value = %s LIMIT 1",
					$sku
				)
			);

			if ( $product_id > 0 && ! wc_get_product( $product_id ) ) {
				$product_id = 0;
			}
		}

		/**
		 * Filters the product a SKU resolves to.
		 *
		 * A store with its own part-number scheme — customer-specific codes,
		 * legacy numbers carried over from an old system — maps them here.
		 * Returning an id for a SKU that matched nothing is the point.
		 *
		 * @since 0.6.0
		 *
		 * @param int    $product_id The product id, or 0 if nothing matched.
		 * @param string $sku        The SKU as it was typed.
		 */
		return max( 0, (int) apply_filters( 'ofbcore_product_id_by_sku', $product_id, $sku ) );
	}
}
