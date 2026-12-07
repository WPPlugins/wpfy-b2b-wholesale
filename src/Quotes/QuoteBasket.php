<?php
/**
 * The quote basket.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

defined( 'ABSPATH' ) || exit;

/**
 * What someone has gathered up to ask a price for.
 *
 * Mirrors WooCommerce's cart: held in the session for a guest, persisted
 * against the account for someone signed in, and merged from one into the other
 * when they sign in — so a basket built before signing in is not silently lost,
 * which is the single most annoying thing a shop can do to a buyer.
 *
 * Not a quote row. A basket becomes a quote only on submission; until then
 * there is nothing for a seller to look at and nothing to expire.
 */
final class QuoteBasket {

	/**
	 * Session key, and the user meta key, the basket lives under.
	 */
	private const KEY = 'ofbcore_quote_basket';

	/**
	 * Lines, as raw arrays.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $lines = null;

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// Signing in has to carry the basket across, or everything gathered
		// beforehand disappears at the worst possible moment.
		add_action( 'wp_login', array( $this, 'merge_on_login' ), 10, 2 );
	}

	/**
	 * Every line in the basket.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function lines(): array {
		if ( null !== $this->lines ) {
			return $this->lines;
		}

		$stored = get_current_user_id() > 0
			? get_user_meta( get_current_user_id(), self::KEY, true )
			: $this->session_get();

		$this->lines = is_array( $stored ) ? array_values( $stored ) : array();

		return $this->lines;
	}

	/**
	 * How many lines are in it.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->lines() );
	}

	/**
	 * Total quantity across every line, for a header badge.
	 *
	 * @return int
	 */
	public function quantity(): int {
		$total = 0;

		foreach ( $this->lines() as $line ) {
			$total += max( 1, (int) ( $line['qty'] ?? 1 ) );
		}

		return $total;
	}

	/**
	 * Whether there is nothing in it.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->lines();
	}

	/**
	 * Add a catalogue product.
	 *
	 * Adding something already in the basket increases its quantity rather than
	 * creating a second line, which is what the cart does and therefore what a
	 * buyer expects.
	 *
	 * @param int    $product_id  Product or variation id.
	 * @param int    $qty         Quantity.
	 * @param string $description Anything the buyer wants to say about the line.
	 * @return void
	 */
	public function add_product( int $product_id, int $qty = 1, string $description = '' ): void {
		$lines = $this->lines();
		$qty   = max( 1, $qty );

		foreach ( $lines as $index => $line ) {
			if ( (int) ( $line['product_id'] ?? 0 ) === $product_id ) {
				$lines[ $index ]['qty'] = max( 1, (int) ( $line['qty'] ?? 1 ) ) + $qty;

				$this->store( $lines );

				return;
			}
		}

		$lines[] = array(
			'product_id'  => $product_id,
			'description' => sanitize_textarea_field( $description ),
			'sku_text'    => '',
			'qty'         => $qty,
		);

		$this->store( $lines );
	}

	/**
	 * Add a line for something not in the catalogue.
	 *
	 * @param string $description What they are asking for.
	 * @param int    $qty         Quantity.
	 * @param string $sku_text    A part number they gave, which need not resolve.
	 * @return void
	 */
	public function add_custom( string $description, int $qty = 1, string $sku_text = '' ): void {
		$lines = $this->lines();

		$lines[] = array(
			'product_id'  => 0,
			'description' => sanitize_textarea_field( $description ),
			'sku_text'    => sanitize_text_field( $sku_text ),
			'qty'         => max( 1, $qty ),
		);

		$this->store( $lines );
	}

	/**
	 * Change a line's quantity.
	 *
	 * @param int $index Line position.
	 * @param int $qty   New quantity. Zero or less removes the line.
	 * @return void
	 */
	public function set_quantity( int $index, int $qty ): void {
		$lines = $this->lines();

		if ( ! isset( $lines[ $index ] ) ) {
			return;
		}

		if ( $qty <= 0 ) {
			$this->remove( $index );

			return;
		}

		$lines[ $index ]['qty'] = $qty;

		$this->store( $lines );
	}

	/**
	 * Remove a line.
	 *
	 * @param int $index Line position.
	 * @return void
	 */
	public function remove( int $index ): void {
		$lines = $this->lines();

		if ( ! isset( $lines[ $index ] ) ) {
			return;
		}

		unset( $lines[ $index ] );

		$this->store( array_values( $lines ) );
	}

	/**
	 * Empty it.
	 *
	 * @return void
	 */
	public function clear(): void {
		$this->store( array() );
	}

	/**
	 * The basket as quote lines, ready to store.
	 *
	 * @return QuoteItem[]
	 */
	public function to_items(): array {
		$items = array();

		foreach ( $this->lines() as $line ) {
			$item = new QuoteItem();

			$product_id = (int) ( $line['product_id'] ?? 0 );

			$item->product_id  = $product_id > 0 ? $product_id : null;
			$item->description = (string) ( $line['description'] ?? '' );
			$item->sku_text    = (string) ( $line['sku_text'] ?? '' );
			$item->qty         = max( 1, (int) ( $line['qty'] ?? 1 ) );

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Carry a guest's basket into their account on sign-in.
	 *
	 * Merged, not replaced: someone may have lines saved from last week and
	 * lines gathered five minutes ago, and both are theirs.
	 *
	 * @param string        $login The username.
	 * @param \WP_User|null $user  The user.
	 * @return void
	 */
	public function merge_on_login( $login, $user = null ): void {
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		$guest_lines = $this->session_get();

		if ( array() === $guest_lines ) {
			return;
		}

		$stored = get_user_meta( $user->ID, self::KEY, true );
		$stored = is_array( $stored ) ? $stored : array();

		foreach ( $guest_lines as $line ) {
			$product_id = (int) ( $line['product_id'] ?? 0 );
			$merged     = false;

			if ( $product_id > 0 ) {
				foreach ( $stored as $index => $existing ) {
					if ( (int) ( $existing['product_id'] ?? 0 ) === $product_id ) {
						$stored[ $index ]['qty'] = max( 1, (int) ( $existing['qty'] ?? 1 ) ) + max( 1, (int) ( $line['qty'] ?? 1 ) );
						$merged                  = true;

						break;
					}
				}
			}

			if ( ! $merged ) {
				$stored[] = $line;
			}
		}

		update_user_meta( $user->ID, self::KEY, array_values( $stored ) );

		$this->session_set( array() );

		$this->lines = null;
	}

	/**
	 * Write the basket back to wherever it lives.
	 *
	 * @param array<int, array<string, mixed>> $lines Lines.
	 * @return void
	 */
	private function store( array $lines ): void {
		$lines = array_values( $lines );

		if ( get_current_user_id() > 0 ) {
			update_user_meta( get_current_user_id(), self::KEY, $lines );
		} else {
			$this->session_set( $lines );
		}

		$this->lines = $lines;

		/**
		 * Fires whenever the quote basket changes.
		 *
		 * @since 0.5.0
		 *
		 * @param array<int, array<string, mixed>> $lines The basket.
		 */
		do_action( 'ofbcore_quote_basket_updated', $lines );
	}

	/**
	 * Read the guest basket out of WooCommerce's session.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function session_get(): array {
		if ( ! function_exists( 'WC' ) || null === WC()->session ) {
			return array();
		}

		$stored = WC()->session->get( self::KEY );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Write the guest basket into WooCommerce's session.
	 *
	 * @param array<int, array<string, mixed>> $lines Lines.
	 * @return void
	 */
	private function session_set( array $lines ): void {
		if ( ! function_exists( 'WC' ) || null === WC()->session ) {
			return;
		}

		$session = WC()->session;

		// A guest with no session yet has nothing to write into; starting one
		// is what makes the basket survive the next page load. Both methods are
		// on WooCommerce's own handler rather than the abstract class, and a
		// site is free to swap that handler for one without them.
		if ( method_exists( $session, 'has_session' ) && method_exists( $session, 'set_customer_session_cookie' ) && ! $session->has_session() ) {
			$session->set_customer_session_cookie( true );
		}

		$session->set( self::KEY, $lines );
	}
}
