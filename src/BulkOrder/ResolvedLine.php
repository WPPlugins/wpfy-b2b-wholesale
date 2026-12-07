<?php
/**
 * One line of a bulk order, resolved.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\BulkOrder;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * What a typed SKU and quantity turned out to be.
 *
 * Carries where the line is going as well as what it is, because in a B2B store
 * "add this to the cart" is not the only possible answer — a quantity over the
 * quote threshold goes somewhere else entirely, and the customer has to be told
 * that rather than left wondering why their cart is short.
 */
final class ResolvedLine {

	/**
	 * Straight into the cart.
	 */
	public const CART = 'cart';

	/**
	 * Into the quote basket, because the quantity crossed a threshold or the
	 * product is never sold off the shelf.
	 */
	public const QUOTE = 'quote';

	/**
	 * Nowhere. Something is wrong with the line and {@see $reason} says what.
	 */
	public const REJECTED = 'rejected';

	/**
	 * The SKU exactly as it was typed, so a rejection can quote it back.
	 *
	 * @var string
	 */
	public string $input = '';

	/**
	 * Quantity asked for.
	 *
	 * @var int
	 */
	public int $qty = 0;

	/**
	 * The product, once it is found.
	 *
	 * @var WC_Product|null
	 */
	public ?WC_Product $product = null;

	/**
	 * Where this line is going.
	 *
	 * @var string
	 */
	public string $destination = self::REJECTED;

	/**
	 * Why it was rejected, or why it is being quoted rather than sold.
	 *
	 * @var string
	 */
	public string $reason = '';

	/**
	 * Resolved unit price for this customer at this quantity.
	 *
	 * @var float
	 */
	public float $unit_price = 0.0;

	/**
	 * Whether the price may be shown at all.
	 *
	 * @var bool
	 */
	public bool $price_visible = true;

	/**
	 * Line number in the uploaded file, when the line came from one.
	 *
	 * @var int
	 */
	public int $line = 0;

	/**
	 * The product id, or 0.
	 *
	 * @return int
	 */
	public function product_id(): int {
		return $this->product instanceof WC_Product ? (int) $this->product->get_id() : 0;
	}

	/**
	 * The product's name, falling back to whatever was typed.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->product instanceof WC_Product ? $this->product->get_name() : $this->input;
	}

	/**
	 * The product's real SKU, falling back to whatever was typed.
	 *
	 * @return string
	 */
	public function sku(): string {
		if ( ! $this->product instanceof WC_Product ) {
			return $this->input;
		}

		$sku = (string) $this->product->get_sku();

		return '' !== $sku ? $sku : $this->input;
	}

	/**
	 * What this line costs.
	 *
	 * @return float
	 */
	public function total(): float {
		return $this->unit_price * $this->qty;
	}

	/**
	 * Whether the line will actually go somewhere.
	 *
	 * @return bool
	 */
	public function is_accepted(): bool {
		return self::REJECTED !== $this->destination;
	}
}
