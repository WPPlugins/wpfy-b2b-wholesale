<?php
/**
 * WooCommerce price integration.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing;

use OFB\Core\Template\TemplateLoader;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Where resolved prices meet WooCommerce.
 *
 * Two distinct jobs, and conflating them is the classic way B2B pricing plugins
 * charge the wrong amount:
 *
 *   - **Display** answers "what does this cost?" at a quantity of one, and
 *     drives everything the customer reads on a listing or product page.
 *   - **The cart** answers "what does this line cost?" at the quantity actually
 *     in it, which is the only place a volume break can be applied correctly.
 *
 * Only the second decides what anyone is charged.
 */
final class WooIntegration {

	/**
	 * Guard against re-entering resolution while reading a base price.
	 *
	 * @var bool
	 */
	private bool $resolving = false;

	/**
	 * Prices already settled for cart lines, keyed by object id.
	 *
	 * A cart line's price has to survive being read back. `set_price()` stores
	 * it, but `get_price()` runs the display filter on the way out, which would
	 * re-resolve at a quantity of one and quietly undo the volume break — and
	 * WooCommerce totals the cart through `get_price()`, so the customer would
	 * be charged the undone price, not the one shown.
	 *
	 * Keyed by object rather than product id because a variable product's lines
	 * are separate objects, and two lines of the same product can hold
	 * different quantities.
	 *
	 * @var array<int, float>
	 */
	private array $cart_prices = array();

	/**
	 * Constructor.
	 *
	 * @param PricingModule  $module    Pricing module.
	 * @param PriceResolver  $resolver  Price resolver.
	 * @param TemplateLoader $templates Template loader.
	 */
	public function __construct(
		private readonly PricingModule $module,
		private readonly PriceResolver $resolver,
		private readonly TemplateLoader $templates
	) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( array( 'woocommerce_product_get_price', 'woocommerce_product_variation_get_price' ) as $hook ) {
			add_filter( $hook, array( $this, 'filter_price' ), 20, 2 );
		}

		// A negotiated price is the price, not a sale on top of one, so the
		// sale price follows it. Leaving the sale price alone makes WooCommerce
		// render a struck-through "was" that was never true for this customer.
		foreach ( array( 'woocommerce_product_get_sale_price', 'woocommerce_product_variation_get_sale_price' ) as $hook ) {
			add_filter( $hook, array( $this, 'filter_sale_price' ), 20, 2 );
		}

		// Variable products cache their price range. Without the customer in
		// the hash, the first visitor's range is served to everyone.
		add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'filter_variation_hash' ), 20 );

		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_cart_prices' ), 20 );

		if ( $this->module->show_volume_tiers() ) {
			add_action( 'woocommerce_single_product_summary', array( $this, 'render_volume_tiers' ), 11 );
		}
	}

	/**
	 * Resolve a product's price for the current customer.
	 *
	 * @param mixed $price   Price WooCommerce would use.
	 * @param mixed $product The product.
	 * @return mixed
	 */
	public function filter_price( $price, $product = null ) {
		if ( ! $product instanceof WC_Product || $this->resolving || '' === (string) $price ) {
			return $price;
		}

		// A cart line has already been priced at its own quantity. Leave it be.
		$settled = $this->cart_prices[ spl_object_id( $product ) ] ?? null;

		if ( null !== $settled ) {
			return $settled;
		}

		$this->resolving = true;

		$resolved = $this->resolver->resolve(
			(int) $product->get_id(),
			get_current_user_id(),
			1,
			(float) $price
		);

		$this->resolving = false;

		return $resolved;
	}

	/**
	 * Keep the sale price in step with the resolved price.
	 *
	 * @param mixed $sale_price Sale price WooCommerce would use.
	 * @param mixed $product    The product.
	 * @return mixed
	 */
	public function filter_sale_price( $sale_price, $product = null ) {
		if ( ! $product instanceof WC_Product || $this->resolving ) {
			return $sale_price;
		}

		$regular = (float) $product->get_regular_price( 'edit' );

		if ( $regular <= 0 ) {
			return $sale_price;
		}

		// The base has to be the price WooCommerce would otherwise charge —
		// the same value `filter_price()` is handed — read in the `edit`
		// context so this is the stored price and not the one this filter is
		// in the middle of producing.
		//
		// Resolving against the regular price instead is a bug that only shows
		// on a product that is *also* on a WooCommerce sale: the shelf would
		// say 22% off 65.00 while the cart charged 22% off the 55.00 sale
		// price, and a displayed price that is not the charged price is the
		// one thing a shop cannot ship.
		$base = (float) $product->get_price( 'edit' );
		$base = $base > 0 ? $base : $regular;

		$this->resolving = true;

		$resolved = $this->resolver->resolve( (int) $product->get_id(), get_current_user_id(), 1, $base );

		$this->resolving = false;

		// Only claim a sale when the customer genuinely pays less than list.
		return $resolved < $regular ? $resolved : $sale_price;
	}

	/**
	 * Make the variation price cache customer-specific.
	 *
	 * @param array<int|string, mixed> $hash Hash parts.
	 * @return array<int|string, mixed>
	 */
	public function filter_variation_hash( $hash ): array {
		$hash            = is_array( $hash ) ? $hash : array();
		$hash['ofbcore'] = array(
			'user'  => get_current_user_id(),
			'rules' => wp_cache_get_last_changed( Repositories\WpdbPriceRuleRepository::CACHE_GROUP ),
		);

		return $hash;
	}

	/**
	 * Price every cart line at the quantity actually in it.
	 *
	 * This is the one that matters. Everything else on this class is display;
	 * this decides what the customer is charged, and it is the only place a
	 * volume break can be applied correctly, because it is the only place the
	 * real quantity is known.
	 *
	 * @param mixed $cart The cart.
	 * @return void
	 */
	public function apply_cart_prices( $cart ): void {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return;
		}

		// Rebuilt from scratch each time: WooCommerce recalculates whenever a
		// quantity changes, and resolving from the previously stored price
		// would compound the discount instead of replacing it.
		$this->cart_prices = array();

		$user_id = get_current_user_id();

		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}

			$product = $item['data'];
			$qty     = max( 1, (int) ( $item['quantity'] ?? 1 ) );

			$this->resolving = true;
			$base            = (float) $product->get_price( 'edit' );
			$this->resolving = false;

			$price = $this->resolver->resolve( (int) $product->get_id(), $user_id, $qty, $base );

			$this->cart_prices[ spl_object_id( $product ) ] = $price;

			$product->set_price( (string) $price );
		}
	}

	/**
	 * Show the volume breaks on the product page.
	 *
	 * A break nobody can see is a break nobody buys up to.
	 *
	 * @return void
	 */
	public function render_volume_tiers(): void {
		global $product;

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$tiers = $this->resolver->volume_tiers( (int) $product->get_id(), get_current_user_id() );

		if ( array() === $tiers ) {
			return;
		}

		$this->templates->render(
			'pricing/volume-tiers.php',
			array(
				'product' => $product,
				'tiers'   => $tiers,
			)
		);
	}
}
