<?php
/**
 * Price resolution.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Pricing\Repositories\WpdbPriceRuleRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The single entry point for "what does this person pay for this thing?"
 *
 * ## Resolution order
 *
 * Steps 1 to 3 choose a **base price**, most specific wins, first match ends
 * the search:
 *
 *   1. a rule naming this exact customer
 *   2. a rule naming their company
 *   3. a rule naming their company's price tier
 *
 * If none match, the base is WooCommerce's own price — the store's normal
 * regular or sale price, untouched.
 *
 * Step 4 then applies any volume break **to that base**, rather than instead of
 * it. That is deliberate and is what the plan's "volume break rule for the
 * resolved price so far" means: a company on 22% off that buys a thousand units
 * gets its negotiated price *and* the break, which is how trade pricing
 * actually works. A fixed-price volume rule still replaces the base outright,
 * for the cases where a shop wants exactly that.
 *
 * ## Why this order is not a setting
 *
 * The rule *values* are admin-UI data and belong in wp-admin. This *order* is
 * not, and never will be. A shop owner who drags "company" above "customer"
 * silently charges one negotiated customer the wrong price, on every order,
 * with no error anywhere. It is a developer-level default behind
 * `ofbcore_price_resolution_order` for the project that genuinely needs a
 * different one.
 */
final class PriceResolver {

	/**
	 * Per-request memo of resolved prices.
	 *
	 * @var array<string, float>
	 */
	private array $memo = array();

	/**
	 * Constructor.
	 *
	 * @param RuleIndex            $index     Cached rule index.
	 * @param PriceTiers           $tiers     Price tier registry.
	 * @param CompaniesModule|null $companies Companies module, if active.
	 */
	public function __construct(
		private readonly RuleIndex $index,
		private readonly PriceTiers $tiers,
		private readonly ?CompaniesModule $companies
	) {
	}

	/**
	 * The order the scopes are tried in, most specific first.
	 *
	 * @return string[]
	 */
	public static function resolution_order(): array {
		/**
		 * Filters the order price rule scopes are tried in.
		 *
		 * Developer-level on purpose. See the class docblock.
		 *
		 * @since 0.4.0
		 *
		 * @param string[] $order Scope slugs, most specific first.
		 */
		return (array) apply_filters(
			'ofbcore_price_resolution_order',
			array(
				PriceRule::SCOPE_CUSTOMER,
				PriceRule::SCOPE_COMPANY,
				PriceRule::SCOPE_ROLE,
				PriceRule::SCOPE_EVERYONE,
			)
		);
	}

	/**
	 * What a person pays for a product at a quantity.
	 *
	 * @param int   $product_id Product or variation id.
	 * @param int   $user_id    User id. Zero for a guest.
	 * @param int   $qty        Quantity being priced.
	 * @param float $base       Price that would otherwise apply. Negative to read it from the product.
	 * @return float
	 */
	public function resolve( int $product_id, int $user_id = 0, int $qty = 1, float $base = -1.0 ): float {
		$qty = max( 1, $qty );

		if ( $base < 0 ) {
			$base = $this->base_price( $product_id );
		}

		if ( $product_id <= 0 || $this->index->is_empty() ) {
			return $base;
		}

		$key = $this->memo_key( $product_id, $user_id, $qty );

		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}

		$cached = wp_cache_get( $key, WpdbPriceRuleRepository::CACHE_GROUP );

		if ( is_numeric( $cached ) ) {
			$this->memo[ $key ] = (float) $cached;

			return $this->memo[ $key ];
		}

		$price = $this->calculate( $product_id, $user_id, $qty, $base );

		wp_cache_set( $key, $price, WpdbPriceRuleRepository::CACHE_GROUP, HOUR_IN_SECONDS );

		$this->memo[ $key ] = $price;

		return $price;
	}

	/**
	 * Run the resolution order.
	 *
	 * @param int   $product_id Product id.
	 * @param int   $user_id    User id.
	 * @param int   $qty        Quantity.
	 * @param float $base       Price that would otherwise apply.
	 * @return float
	 */
	private function calculate( int $product_id, int $user_id, int $qty, float $base ): float {
		$candidates = $this->applicable( $this->index->for_product( $product_id ), $qty );
		$company    = $this->company_for( $user_id );
		$matched    = null;

		foreach ( self::resolution_order() as $scope ) {
			$best = $this->best_in_scope( $candidates, $scope, $user_id, $company );

			if ( $best instanceof PriceRule ) {
				$matched = $best;
				$base    = $best->apply_to( $base );

				break;
			}
		}

		// The volume layer sits on top of whatever the base turned out to be,
		// including WooCommerce's own price when no rule matched.
		$volume = $this->best_in_scope( $candidates, PriceRule::SCOPE_VOLUME, $user_id, $company );

		if ( $volume instanceof PriceRule ) {
			$base = $volume->apply_to( $base );
		}

		/**
		 * Filters the rules that decided a price.
		 *
		 * @since 0.4.0
		 *
		 * @param PriceRule|null $matched    The scope rule that won, if any.
		 * @param PriceRule|null $volume     The volume rule that applied, if any.
		 * @param int            $product_id Product id.
		 * @param int            $user_id    User id.
		 * @param int            $qty        Quantity.
		 */
		do_action( 'ofbcore_price_rule_matched', $matched, $volume, $product_id, $user_id, $qty );

		/**
		 * Filters a fully resolved price.
		 *
		 * The last word on what someone pays. Anything hooking this is
		 * responsible for the consequences at checkout.
		 *
		 * @since 0.4.0
		 *
		 * @param float          $price      Resolved price.
		 * @param int            $product_id Product id.
		 * @param int            $user_id    User id.
		 * @param int            $qty        Quantity.
		 * @param PriceRule|null $matched    The scope rule that won, if any.
		 */
		return (float) apply_filters( 'ofbcore_resolved_price', $base, $product_id, $user_id, $qty, $matched );
	}

	/**
	 * Narrow candidates to those in play at all: right currency, open window,
	 * quantity reached.
	 *
	 * @param PriceRule[] $candidates Candidate rules.
	 * @param int         $qty        Quantity being priced.
	 * @return PriceRule[]
	 */
	private function applicable( array $candidates, int $qty ): array {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$now      = time();

		return array_values(
			array_filter(
				$candidates,
				static function ( PriceRule $rule ) use ( $qty, $currency, $now ): bool {
					if ( $rule->min_qty > $qty ) {
						return false;
					}

					if ( '' !== $rule->currency && '' !== $currency && $rule->currency !== $currency ) {
						return false;
					}

					return $rule->is_within_window( $now );
				}
			)
		);
	}

	/**
	 * The winning rule within one scope, or null.
	 *
	 * @param PriceRule[]  $candidates Applicable rules.
	 * @param string       $scope      Scope slug.
	 * @param int          $user_id    User id.
	 * @param Company|null $company    The user's company, if any.
	 * @return PriceRule|null
	 */
	private function best_in_scope( array $candidates, string $scope, int $user_id, ?Company $company ): ?PriceRule {
		$matches = array();

		foreach ( $candidates as $rule ) {
			if ( $rule->scope_type !== $scope ) {
				continue;
			}

			if ( $this->scope_matches( $rule, $user_id, $company ) ) {
				$matches[] = $rule;
			}
		}

		if ( array() === $matches ) {
			return null;
		}

		usort( $matches, array( self::class, 'compare' ) );

		return $matches[0];
	}

	/**
	 * Whether a rule's scope names this customer.
	 *
	 * @param PriceRule    $rule    The rule.
	 * @param int          $user_id User id.
	 * @param Company|null $company The user's company, if any.
	 * @return bool
	 */
	private function scope_matches( PriceRule $rule, int $user_id, ?Company $company ): bool {
		return match ( $rule->scope_type ) {
			PriceRule::SCOPE_EVERYONE, PriceRule::SCOPE_VOLUME => true,
			PriceRule::SCOPE_CUSTOMER => $user_id > 0 && (int) $rule->scope_id === $user_id,
			PriceRule::SCOPE_COMPANY  => $company instanceof Company && (int) $rule->scope_id === $company->id,
			PriceRule::SCOPE_ROLE     => $company instanceof Company
				&& '' !== $company->default_price_tier_id
				&& $rule->scope_id === $company->default_price_tier_id
				&& $this->tiers->exists( $rule->scope_id ),
			default                   => false,
		};
	}

	/**
	 * Order two rules of the same scope, most specific first.
	 *
	 * Product beats category beats whole-catalogue; then a higher quantity
	 * threshold, because reaching it is more specific than not; then the
	 * explicit priority; then the newest rule, so an edit made today wins over
	 * one made last year.
	 *
	 * @param PriceRule $a First rule.
	 * @param PriceRule $b Second rule.
	 * @return int
	 */
	public static function compare( PriceRule $a, PriceRule $b ): int {
		$by_target = $b->target_specificity() <=> $a->target_specificity();

		if ( 0 !== $by_target ) {
			return $by_target;
		}

		$by_quantity = $b->min_qty <=> $a->min_qty;

		if ( 0 !== $by_quantity ) {
			return $by_quantity;
		}

		$by_priority = $a->priority <=> $b->priority;

		if ( 0 !== $by_priority ) {
			return $by_priority;
		}

		return $b->id <=> $a->id;
	}

	/**
	 * The company a user acts for, if the Companies module is running.
	 *
	 * @param int $user_id User id.
	 * @return Company|null
	 */
	private function company_for( int $user_id ): ?Company {
		if ( null === $this->companies || $user_id <= 0 ) {
			return null;
		}

		return $this->companies->context()->acting_company_for( $user_id );
	}

	/**
	 * WooCommerce's own price for a product, with our filters stood down so
	 * reading it cannot recurse back into resolution.
	 *
	 * @param int $product_id Product id.
	 * @return float
	 */
	private function base_price( int $product_id ): float {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return 0.0;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			return 0.0;
		}

		return (float) $product->get_price( 'edit' );
	}

	/**
	 * Cache key for a resolved price.
	 *
	 * Quantity is bracketed to the thresholds that actually exist for the
	 * product, so quantities 1 to 49 share one entry when the only break is at
	 * 50 — rather than minting a cache entry per quantity anyone ever types.
	 *
	 * @param int $product_id Product id.
	 * @param int $user_id    User id.
	 * @param int $qty        Quantity.
	 * @return string
	 */
	private function memo_key( int $product_id, int $user_id, int $qty ): string {
		return sprintf(
			'price:%d:%d:%d:%s',
			$product_id,
			$user_id,
			$this->qty_bracket( $product_id, $qty ),
			$this->index_version()
		);
	}

	/**
	 * The quantity threshold a quantity falls into for a product.
	 *
	 * @param int $product_id Product id.
	 * @param int $qty        Quantity.
	 * @return int
	 */
	private function qty_bracket( int $product_id, int $qty ): int {
		$bracket = 1;

		foreach ( $this->index->for_product( $product_id ) as $rule ) {
			if ( $rule->min_qty <= $qty && $rule->min_qty > $bracket ) {
				$bracket = $rule->min_qty;
			}
		}

		return $bracket;
	}

	/**
	 * The marker that changes whenever a rule does.
	 *
	 * @return string
	 */
	private function index_version(): string {
		return (string) wp_cache_get_last_changed( WpdbPriceRuleRepository::CACHE_GROUP );
	}

	/**
	 * Every volume break defined for a product, for display.
	 *
	 * @param int $product_id Product id.
	 * @param int $user_id    User id.
	 * @return array<int, array{min_qty: int, price: float}> Ordered by quantity.
	 */
	public function volume_tiers( int $product_id, int $user_id = 0 ): array {
		$tiers = array();

		foreach ( $this->index->for_product( $product_id ) as $rule ) {
			if ( PriceRule::SCOPE_VOLUME !== $rule->scope_type || $rule->min_qty <= 1 || ! $rule->is_within_window() ) {
				continue;
			}

			$tiers[ $rule->min_qty ] = array(
				'min_qty' => $rule->min_qty,
				'price'   => $this->resolve( $product_id, $user_id, $rule->min_qty ),
			);
		}

		ksort( $tiers );

		return array_values( $tiers );
	}

	/**
	 * Drop the per-request memo.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->memo = array();

		$this->index->flush();
	}
}
