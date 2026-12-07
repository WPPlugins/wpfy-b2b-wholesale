<?php
/**
 * Price visibility.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing;

use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Hides prices from people who cannot buy, and says why.
 *
 * Common on trade stores: the catalogue is public, the prices are not. Off by
 * default, because switching the module on should never silently change what
 * the public sees on a live shop — a store that wants it turns it on.
 *
 * Three modes. `everyone` shows prices to all, `logged_out` hides them from
 * visitors who have not signed in, and `unapproved` also hides them from a
 * signed-in customer whose company has not been approved yet.
 */
final class PriceGate {

	public const MODE_EVERYONE   = 'everyone';
	public const MODE_LOGGED_OUT = 'logged_out';
	public const MODE_UNAPPROVED = 'unapproved';

	/**
	 * Memoised decisions, keyed by user id.
	 *
	 * @var array<int, bool>
	 */
	private array $hidden = array();

	/**
	 * Constructor.
	 *
	 * @param PricingModule  $module    Pricing module.
	 * @param TemplateLoader $templates Template loader.
	 */
	public function __construct(
		private readonly PricingModule $module,
		private readonly TemplateLoader $templates
	) {
	}

	/**
	 * Wire the hooks, but only when the gate is actually switched on.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( self::MODE_EVERYONE === $this->mode() ) {
			return;
		}

		add_filter( 'woocommerce_get_price_html', array( $this, 'filter_price_html' ), 100, 2 );
		add_filter( 'woocommerce_variable_price_html', array( $this, 'filter_price_html' ), 100, 2 );

		// A price nobody may see is not a price anybody may act on, so the buy
		// button goes with it.
		add_filter( 'woocommerce_is_purchasable', array( $this, 'filter_purchasable' ), 100 );
	}

	/**
	 * How much of the catalogue's pricing is public.
	 *
	 * @return string
	 */
	public function mode(): string {
		$mode = (string) $this->module->setting( 'gate_mode', self::MODE_EVERYONE );

		return in_array( $mode, self::mode_keys(), true ) ? $mode : self::MODE_EVERYONE;
	}

	/**
	 * The mode identifiers.
	 *
	 * Separate from {@see modes()} because this is read while hooks are being
	 * wired, on `plugins_loaded`. Asking for a translation that early earns a
	 * "loaded too early" notice on every page of the site, so nothing on the
	 * registration path is allowed to translate.
	 *
	 * @return string[]
	 */
	public static function mode_keys(): array {
		return array( self::MODE_EVERYONE, self::MODE_LOGGED_OUT, self::MODE_UNAPPROVED );
	}

	/**
	 * The available modes, labelled for the settings screen.
	 *
	 * @return array<string, string>
	 */
	public static function modes(): array {
		return array(
			self::MODE_EVERYONE   => __( 'Show prices to everyone', 'wpfy-b2b-wholesale' ),
			self::MODE_LOGGED_OUT => __( 'Hide prices from visitors who are not signed in', 'wpfy-b2b-wholesale' ),
			self::MODE_UNAPPROVED => __( 'Hide prices from visitors who are not signed in, and from accounts awaiting approval', 'wpfy-b2b-wholesale' ),
		);
	}

	/**
	 * Whether prices are hidden from the current visitor.
	 *
	 * @return bool
	 */
	public function is_hidden(): bool {
		$user_id = get_current_user_id();

		if ( array_key_exists( $user_id, $this->hidden ) ) {
			return $this->hidden[ $user_id ];
		}

		$mode   = $this->mode();
		$hidden = false;

		if ( self::MODE_EVERYONE !== $mode ) {
			$hidden = $user_id <= 0;

			if ( ! $hidden && self::MODE_UNAPPROVED === $mode ) {
				// "Cannot buy" and "may not see prices" are the same question
				// asked twice, so the answer comes from one place: Phase 2's
				// ordering gate, when that module is running.
				$hidden = $this->module->ordering_blocked( $user_id );
			}
		}

		/**
		 * Filters whether prices are hidden from the current visitor.
		 *
		 * @since 0.4.0
		 *
		 * @param bool $hidden  Whether prices are hidden.
		 * @param int  $user_id Current user id, or 0 for a guest.
		 * @param string $mode  The gate mode in force.
		 */
		$hidden = (bool) apply_filters( 'ofbcore_hide_prices', $hidden, $user_id, $mode );

		$this->hidden[ $user_id ] = $hidden;

		return $hidden;
	}

	/**
	 * Replace the rendered price with the prompt.
	 *
	 * @param string $html    Price HTML.
	 * @param mixed  $product The product.
	 * @return string
	 */
	public function filter_price_html( $html, $product = null ): string {
		if ( ! $this->is_hidden() ) {
			return (string) $html;
		}

		return $this->templates->get(
			'pricing/price-hidden.php',
			array(
				'product'   => $product,
				'login_url' => $this->login_url(),
				'message'   => $this->message(),
			)
		);
	}

	/**
	 * Stop a product being bought while its price is hidden.
	 *
	 * @param bool $purchasable Whether the product can be bought.
	 * @return bool
	 */
	public function filter_purchasable( $purchasable ): bool {
		return $this->is_hidden() ? false : (bool) $purchasable;
	}

	/**
	 * What the visitor is told instead of a price.
	 *
	 * @return string
	 */
	public function message(): string {
		$message = is_user_logged_in()
			? __( 'Pricing is available once your account has been approved.', 'wpfy-b2b-wholesale' )
			: __( 'Sign in for pricing', 'wpfy-b2b-wholesale' );

		/**
		 * Filters the prompt shown in place of a hidden price.
		 *
		 * Separate from the gating decision on purpose: a theme changing the
		 * wording should not have to go anywhere near the logic that decides
		 * who sees what.
		 *
		 * @since 0.4.0
		 *
		 * @param string $message The prompt.
		 */
		return (string) apply_filters( 'ofbcore_price_hidden_message', $message );
	}

	/**
	 * Where the prompt sends someone.
	 *
	 * @return string
	 */
	private function login_url(): string {
		$url = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : wp_login_url();

		/**
		 * Filters the URL the hidden-price prompt links to.
		 *
		 * @since 0.4.0
		 *
		 * @param string $url Sign-in URL.
		 */
		return (string) apply_filters( 'ofbcore_price_hidden_login_url', $url );
	}
}
