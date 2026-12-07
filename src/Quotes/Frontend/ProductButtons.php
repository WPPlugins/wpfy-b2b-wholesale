<?php
/**
 * Add to Quote, and routing away from the cart.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Frontend;

use OFB\Core\Quotes\QuotesModule;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Puts "Add to quote" next to "Add to cart", and takes over when a quantity
 * crosses the threshold.
 *
 * Two behaviours, and the difference matters. A product quoted at any quantity
 * loses its buy button entirely — it was never for sale off the shelf. A
 * product quoted above a quantity keeps its buy button, and the routing only
 * happens when someone actually asks for enough to trip it, with a message
 * saying so rather than a silent failure.
 */
final class ProductButtons {

	/**
	 * Form field naming the product being added.
	 */
	public const FIELD = 'ofbcore_add_to_quote';

	/**
	 * Nonce action for adding to the basket.
	 */
	public const NONCE = 'ofbcore_add_to_quote';

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'handle_add' ) );

		add_action( 'woocommerce_after_shop_loop_item', array( $this, 'render_loop_button' ), 20 );
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_single_button' ), 31 );

		// A product that is only ever quoted has no business showing a price
		// or a buy button.
		add_filter( 'woocommerce_is_purchasable', array( $this, 'filter_purchasable' ), 30, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'route_over_threshold' ), 30, 3 );

		add_shortcode( 'ofbcore_quote_basket_link', array( $this, 'render_basket_link' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
	}

	/**
	 * Take an add-to-quote submission.
	 *
	 * @return void
	 */
	public function handle_add(): void {
		if ( ! isset( $_POST[ self::FIELD ] ) ) {
			return;
		}

		// Entitlement first: a store with guest quoting off should not take a
		// line from somebody who could never send it.
		if ( ! $this->module->can_gather() ) {
			$this->notice( __( 'Please sign in to request a quote.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		check_admin_referer( self::NONCE );

		$product_id = absint( wp_unslash( $_POST[ self::FIELD ] ) );
		$qty        = isset( $_POST['quantity'] ) ? max( 1, absint( wp_unslash( $_POST['quantity'] ) ) ) : 1;
		$product    = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		$visible_id = $product instanceof WC_Product && $product->get_parent_id() > 0 ? $product->get_parent_id() : $product_id;
		if ( ! $product instanceof WC_Product
			|| ( ! current_user_can( 'edit_post', $visible_id )
				&& ( 'publish' !== $product->get_status() || ! is_post_publicly_viewable( $visible_id ) || post_password_required( $visible_id ) ) ) ) {
			$this->notice( __( 'That product could not be found.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		$this->module->basket()->add_product( $product_id, $qty );

		$this->notice(
			sprintf(
				/* translators: 1: quantity, 2: product name, 3: opening link tag, 4: closing link tag. */
				__( '%1$d × %2$s added to your quote. %3$sView your quote basket%4$s', 'wpfy-b2b-wholesale' ),
				$qty,
				$product->get_name(),
				'<a href="' . esc_url( $this->module->basket_url() ) . '">',
				'</a>'
			)
		);

		$this->bounce();
	}

	/**
	 * The button under a product in a listing.
	 *
	 * @return void
	 */
	public function render_loop_button(): void {
		global $product;

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$this->render_button( $product, false );
	}

	/**
	 * The button on a product page.
	 *
	 * @return void
	 */
	public function render_single_button(): void {
		global $product;

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$this->render_button( $product, true );
	}

	/**
	 * Render an add-to-quote form.
	 *
	 * @param WC_Product $product      The product.
	 * @param bool       $with_quantity Whether to offer a quantity field.
	 * @return void
	 */
	private function render_button( WC_Product $product, bool $with_quantity ): void {
		$product_id = (int) $product->get_id();
		$threshold  = $this->module->router()->threshold( $product_id );

		if ( ! $this->module->can_gather() ) {
			return;
		}

		/**
		 * Filters whether the Add to Quote button is offered for a product.
		 *
		 * Shown for anything with a threshold. A store that wants it on
		 * everything returns true here.
		 *
		 * @since 0.5.0
		 *
		 * @param bool $show       Whether to show the button.
		 * @param int  $product_id Product id.
		 */
		if ( ! apply_filters( 'ofbcore_show_add_to_quote', $threshold > 0, $product_id ) ) {
			return;
		}

		$this->module->templates()->render(
			'quotes/add-to-quote.php',
			array(
				'product'       => $product,
				'threshold'     => $threshold,
				'quote_only'    => $this->module->router()->is_quote_only( $product_id ),
				'with_quantity' => $with_quantity,
				'field'         => self::FIELD,
				'nonce_action'  => self::NONCE,
			)
		);
	}

	/**
	 * Stop a quote-only product being bought outright.
	 *
	 * @param bool  $purchasable Whether it can be bought.
	 * @param mixed $product     The product.
	 * @return bool
	 */
	public function filter_purchasable( $purchasable, $product = null ): bool {
		if ( ! $product instanceof WC_Product ) {
			return (bool) $purchasable;
		}

		return $this->module->router()->is_quote_only( (int) $product->get_id() ) ? false : (bool) $purchasable;
	}

	/**
	 * Send an over-threshold add-to-cart to the quote basket instead.
	 *
	 * @param bool $passed     Whether validation passed so far.
	 * @param int  $product_id Product id.
	 * @param int  $qty        Quantity.
	 * @return bool
	 */
	public function route_over_threshold( $passed, $product_id = 0, $qty = 1 ): bool {
		$product_id = (int) $product_id;
		$qty        = max( 1, (int) $qty );

		if ( ! $passed || ! $this->module->router()->requires_quote( $product_id, $qty ) ) {
			return (bool) $passed;
		}

		if ( ! $this->module->can_gather() ) {
			$this->notice( __( 'Please sign in to request a quote.', 'wpfy-b2b-wholesale' ), 'error' );
			return false;
		}

		$this->module->basket()->add_product( $product_id, $qty );

		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		$this->notice(
			sprintf(
				/* translators: 1: quantity, 2: product name, 3: opening link tag, 4: closing link tag. */
				__( 'At %1$d, %2$s is quoted rather than sold from the shelf — we have put it in your quote basket instead. %3$sReview and send your request%4$s', 'wpfy-b2b-wholesale' ),
				$qty,
				$product instanceof WC_Product ? $product->get_name() : __( 'that item', 'wpfy-b2b-wholesale' ),
				'<a href="' . esc_url( $this->module->basket_url() ) . '">',
				'</a>'
			),
			'notice'
		);

		return false;
	}

	/**
	 * A link to the basket, with its count.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_basket_link( $atts = array() ): string {
		$atts = shortcode_atts(
			array( 'label' => __( 'Quote basket', 'wpfy-b2b-wholesale' ) ),
			is_array( $atts ) ? $atts : array(),
			'ofbcore_quote_basket_link'
		);

		return $this->module->templates()->get(
			'quotes/basket-link.php',
			array(
				'label' => (string) $atts['label'],
				'count' => $this->module->basket()->quantity(),
				'url'   => $this->module->basket_url(),
			)
		);
	}

	/**
	 * Add "Quotes" to the account menu.
	 *
	 * @param array<string, string> $items Menu items.
	 * @return array<string, string>
	 */
	public function add_menu_item( array $items ): array {
		$new = array();

		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$new[ MyQuotesPage::endpoint() ] = __( 'Quotes', 'wpfy-b2b-wholesale' );
			}

			$new[ $key ] = $label;
		}

		if ( ! isset( $new[ MyQuotesPage::endpoint() ] ) ) {
			$new[ MyQuotesPage::endpoint() ] = __( 'Quotes', 'wpfy-b2b-wholesale' );
		}

		return $new;
	}

	/**
	 * Show a message on the next page.
	 *
	 * @param string $message Message.
	 * @param string $type    WooCommerce notice type.
	 * @return void
	 */
	private function notice( string $message, string $type = 'success' ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, $type );
		}
	}

	/**
	 * Send the browser back where it came from.
	 *
	 * @return never
	 */
	private function bounce(): void {
		$referer = wp_get_referer();

		wp_safe_redirect( is_string( $referer ) && '' !== $referer ? $referer : $this->module->basket_url() );

		exit;
	}
}
