<?php
/**
 * Cached price rule index.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing;

use OFB\Core\Pricing\Contracts\PriceRuleRepository;
use OFB\Core\Pricing\Repositories\WpdbPriceRuleRepository;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the rules table into something a listing page can hit 24 times without
 * touching the database 24 times.
 *
 * The whole rule set is read in one query and bucketed by what it targets. A
 * category listing then resolves 24 products from memory. Without this, a
 * logged-in B2B customer browsing a category runs a rule scan per product on
 * every page load — which is the failure this module exists to avoid.
 *
 * Everything is keyed by the repository's `last_changed` marker, so a single
 * rule edit retires the index and every price derived from it at once, without
 * anyone having to work out which products were affected.
 */
final class RuleIndex {

	/**
	 * Rules that name one product, keyed by product id.
	 *
	 * @var array<int, PriceRule[]>|null
	 */
	private ?array $by_product = null;

	/**
	 * Rules that name one category, keyed by term id.
	 *
	 * @var array<int, PriceRule[]>
	 */
	private array $by_category = array();

	/**
	 * Rules that price the whole catalogue.
	 *
	 * @var PriceRule[]
	 */
	private array $global = array();

	/**
	 * Candidate lists already assembled this request, keyed by product id.
	 *
	 * @var array<int, PriceRule[]>
	 */
	private array $candidates = array();

	/**
	 * Constructor.
	 *
	 * @param PriceRuleRepository $rules  Rule repository.
	 * @param Logger              $logger Logger.
	 */
	public function __construct(
		private readonly PriceRuleRepository $rules,
		private readonly Logger $logger
	) {
	}

	/**
	 * Every rule that could possibly price a product.
	 *
	 * Whether any of them actually does is the resolver's decision; this only
	 * narrows the field by what the rule targets.
	 *
	 * @param int $product_id Product or variation id.
	 * @return PriceRule[]
	 */
	public function for_product( int $product_id ): array {
		if ( isset( $this->candidates[ $product_id ] ) ) {
			return $this->candidates[ $product_id ];
		}

		$this->build();

		$candidates = $this->by_product[ $product_id ] ?? array();

		// A variation is priced by rules naming it, and failing that by rules
		// naming its parent — that is where the categories live too.
		$parent_id = $this->parent_of( $product_id );

		if ( $parent_id > 0 ) {
			$candidates = array_merge( $candidates, $this->by_product[ $parent_id ] ?? array() );
		}

		foreach ( $this->categories_of( $parent_id > 0 ? $parent_id : $product_id ) as $term_id ) {
			if ( isset( $this->by_category[ $term_id ] ) ) {
				$candidates = array_merge( $candidates, $this->by_category[ $term_id ] );
			}
		}

		$candidates = array_merge( $candidates, $this->global );

		/**
		 * Filters the rules considered for a product, before any of them are
		 * matched against the customer.
		 *
		 * @since 0.4.0
		 *
		 * @param PriceRule[] $candidates Candidate rules.
		 * @param int         $product_id Product id.
		 */
		$candidates = (array) apply_filters( 'ofbcore_price_rule_candidates', $candidates, $product_id );

		$this->candidates[ $product_id ] = $candidates;

		return $candidates;
	}

	/**
	 * Whether there are any rules at all.
	 *
	 * Lets the price filters bail immediately on a store that has not set any
	 * up, which is every store on the day the module is switched on.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		$this->build();

		return array() === $this->global && array() === $this->by_category && array() === $this->by_product;
	}

	/**
	 * Drop the in-memory copy.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->by_product  = null;
		$this->by_category = array();
		$this->global      = array();
		$this->candidates  = array();
	}

	/**
	 * Load and bucket the rule set, once per request.
	 *
	 * @return void
	 */
	private function build(): void {
		if ( null !== $this->by_product ) {
			return;
		}

		$this->by_product = array();

		$key    = 'index:' . $this->rules->last_changed();
		$cached = wp_cache_get( $key, WpdbPriceRuleRepository::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			$this->by_product  = array_map( array( $this, 'hydrate' ), $cached['product'] ?? array() );
			$this->by_category = array_map( array( $this, 'hydrate' ), $cached['category'] ?? array() );
			$this->global      = $this->hydrate( $cached['global'] ?? array() );

			return;
		}

		$all = $this->rules->all();

		$this->warn_if_large( count( $all ) );

		$buckets = array(
			'product'  => array(),
			'category' => array(),
			'global'   => array(),
		);

		foreach ( $all as $rule ) {
			$row = $rule->to_row();

			$row['id'] = $rule->id;

			if ( null !== $rule->product_id ) {
				$buckets['product'][ $rule->product_id ][] = $row;
				continue;
			}

			if ( null !== $rule->category_id ) {
				$buckets['category'][ $rule->category_id ][] = $row;
				continue;
			}

			$buckets['global'][] = $row;
		}

		wp_cache_set( $key, $buckets, WpdbPriceRuleRepository::CACHE_GROUP, HOUR_IN_SECONDS );

		$this->by_product  = array_map( array( $this, 'hydrate' ), $buckets['product'] );
		$this->by_category = array_map( array( $this, 'hydrate' ), $buckets['category'] );
		$this->global      = $this->hydrate( $buckets['global'] );
	}

	/**
	 * Turn cached rows back into entities.
	 *
	 * @param array<int, array<string, mixed>> $rows Cached rows.
	 * @return PriceRule[]
	 */
	private function hydrate( array $rows ): array {
		return array_map( array( PriceRule::class, 'from_row' ), $rows );
	}

	/**
	 * Say something before a growing rule set becomes a problem.
	 *
	 * The index trades one query for holding every rule in memory. That is the
	 * right trade at the scale this is built for — a few thousand negotiated
	 * prices — and the wrong one at fifty thousand. A site heading that way
	 * gets told, rather than finding out from its response times.
	 *
	 * @param int $count Number of rules loaded.
	 * @return void
	 */
	private function warn_if_large( int $count ): void {
		/**
		 * Filters the rule count above which the index logs a warning.
		 *
		 * @since 0.4.0
		 *
		 * @param int $limit Rule count.
		 */
		$limit = (int) apply_filters( 'ofbcore_price_rule_index_limit', 5000 );

		if ( $count > $limit ) {
			$this->logger->warning(
				'Price rule set is large enough that holding it in memory is no longer the right trade. Consider narrowing rules with ofbcore_price_rule_candidates.',
				array(
					'rules' => $count,
					'limit' => $limit,
				)
			);
		}
	}

	/**
	 * The parent of a variation, or 0 for anything else.
	 *
	 * @param int $product_id Product id.
	 * @return int
	 */
	private function parent_of( int $product_id ): int {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		return $product ? (int) $product->get_parent_id() : 0;
	}

	/**
	 * The product category term ids of a product.
	 *
	 * @param int $product_id Product id.
	 * @return int[]
	 */
	private function categories_of( int $product_id ): array {
		if ( array() === $this->by_category ) {
			return array();
		}

		$terms = get_the_terms( $product_id, 'product_cat' );

		if ( ! is_array( $terms ) ) {
			return array();
		}

		$ids = array();

		foreach ( $terms as $term ) {
			$ids[] = (int) $term->term_id;

			// A rule on a parent category prices everything beneath it, which
			// is what anyone setting one on "Fasteners" expects.
			foreach ( get_ancestors( (int) $term->term_id, 'product_cat', 'taxonomy' ) as $ancestor ) {
				$ids[] = (int) $ancestor;
			}
		}

		return array_values( array_unique( $ids ) );
	}
}
