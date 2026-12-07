<?php
/**
 * Quote line entity.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * One line of a quote.
 *
 * A line either names a product or describes one. Both are the same kind of
 * row, because a request for "the M8 bolts you do, but in A4 stainless" is as
 * ordinary a trade enquiry as a request for a catalogue SKU, and making the
 * second a special case is how plugins end up with two of everything.
 */
final class QuoteItem {

	/**
	 * Primary key. Zero for a line that has not been stored yet.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Quote this line belongs to.
	 *
	 * @var int
	 */
	public int $quote_id = 0;

	/**
	 * Product or variation being quoted, or null for a free-text line.
	 *
	 * @var int|null
	 */
	public ?int $product_id = null;

	/**
	 * What the customer asked for. Used as the line's name when there is no
	 * product behind it, and as a note when there is.
	 *
	 * @var string
	 */
	public string $description = '';

	/**
	 * A part number the customer gave, which may not match anything in the
	 * catalogue. Kept as text on purpose.
	 *
	 * @var string
	 */
	public string $sku_text = '';

	/**
	 * How many.
	 *
	 * @var int
	 */
	public int $qty = 1;

	/**
	 * What the seller quoted per unit. Null until they have priced it.
	 *
	 * @var float|null
	 */
	public ?float $quoted_unit_price = null;

	/**
	 * The line's total. Null until priced.
	 *
	 * @var float|null
	 */
	public ?float $line_total = null;

	/**
	 * Creation timestamp, MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Build an entity from a database row.
	 *
	 * @param array<string, mixed> $row Row as returned by the repository.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$item = new self();

		$item->id                = (int) ( $row['id'] ?? 0 );
		$item->quote_id          = (int) ( $row['quote_id'] ?? 0 );
		$item->product_id        = isset( $row['product_id'] ) ? (int) $row['product_id'] : null;
		$item->description       = (string) ( $row['description'] ?? '' );
		$item->sku_text          = (string) ( $row['sku_text'] ?? '' );
		$item->qty               = max( 1, (int) ( $row['qty'] ?? 1 ) );
		$item->quoted_unit_price = isset( $row['quoted_unit_price'] ) ? (float) $row['quoted_unit_price'] : null;
		$item->line_total        = isset( $row['line_total'] ) ? (float) $row['line_total'] : null;
		$item->created_at        = (string) ( $row['created_at'] ?? '' );

		return $item;
	}

	/**
	 * Convert to a database row.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'quote_id'          => $this->quote_id,
			'product_id'        => $this->product_id,
			'description'       => $this->description,
			'sku_text'          => $this->sku_text,
			'qty'               => $this->qty,
			'quoted_unit_price' => $this->quoted_unit_price,
			'line_total'        => $this->line_total,
			'created_at'        => $this->created_at,
		);
	}

	/**
	 * The product behind this line, if there is one and it still exists.
	 *
	 * @return WC_Product|null
	 */
	public function product(): ?WC_Product {
		if ( null === $this->product_id || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = wc_get_product( $this->product_id );

		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * What to call this line.
	 *
	 * @return string
	 */
	public function name(): string {
		$product = $this->product();

		if ( $product instanceof WC_Product ) {
			return $product->get_name();
		}

		return '' !== $this->description
			? $this->description
			: ( '' !== $this->sku_text ? $this->sku_text : __( 'Unnamed item', 'wpfy-b2b-wholesale' ) );
	}

	/**
	 * The part number to show, preferring the catalogue's.
	 *
	 * @return string
	 */
	public function sku(): string {
		$product = $this->product();

		if ( $product instanceof WC_Product && '' !== $product->get_sku() ) {
			return $product->get_sku();
		}

		return $this->sku_text;
	}

	/**
	 * Whether the seller has put a price on this line.
	 *
	 * @return bool
	 */
	public function is_priced(): bool {
		return null !== $this->quoted_unit_price;
	}

	/**
	 * Whether this line is for something not in the catalogue.
	 *
	 * @return bool
	 */
	public function is_non_catalogue(): bool {
		return null === $this->product_id;
	}

	/**
	 * Recalculate the line total from the unit price and quantity.
	 *
	 * @return void
	 */
	public function recalculate(): void {
		$this->line_total = null === $this->quoted_unit_price
			? null
			: round( $this->quoted_unit_price * $this->qty, function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2 );
	}
}
