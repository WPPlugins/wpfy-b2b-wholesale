<?php
/**
 * Price rule entity.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * One priced rule.
 *
 * Holds state and knows how to convert itself to and from a row and how to
 * apply itself to a base price. It does not decide whether it wins — that is
 * the resolver's job, and keeping the two apart is what makes the resolution
 * order a single readable thing rather than logic smeared across the entity.
 */
final class PriceRule {

	public const SCOPE_EVERYONE = 'everyone';
	public const SCOPE_CUSTOMER = 'customer';
	public const SCOPE_COMPANY  = 'company';
	public const SCOPE_ROLE     = 'role';
	public const SCOPE_VOLUME   = 'volume';

	public const TYPE_FIXED      = 'fixed';
	public const TYPE_PERCENTAGE = 'percentage';

	/**
	 * Primary key. Zero for a rule that has not been stored yet.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Product this rule prices, or null.
	 *
	 * Null in both this and {@see $category_id} means "every product".
	 *
	 * @var int|null
	 */
	public ?int $product_id = null;

	/**
	 * Product category term this rule prices, or null.
	 *
	 * @var int|null
	 */
	public ?int $category_id = null;

	/**
	 * Who the rule prices for. One of the SCOPE_* constants.
	 *
	 * @var string
	 */
	public string $scope_type = self::SCOPE_EVERYONE;

	/**
	 * The thing the scope names: a user id, a company id, or a price-tier slug.
	 * Empty for `everyone` and `volume`, which name nobody in particular.
	 *
	 * @var string
	 */
	public string $scope_id = '';

	/**
	 * Quantity at which the rule starts applying.
	 *
	 * @var int
	 */
	public int $min_qty = 1;

	/**
	 * The value. A price when `price_type` is fixed, a percentage off when it
	 * is percentage.
	 *
	 * @var float
	 */
	public float $price = 0.0;

	/**
	 * One of the TYPE_* constants.
	 *
	 * @var string
	 */
	public string $price_type = self::TYPE_FIXED;

	/**
	 * Currency this rule applies in. Empty means any.
	 *
	 * @var string
	 */
	public string $currency = '';

	/**
	 * Tie-break among rules of equal specificity. Lower wins.
	 *
	 * @var int
	 */
	public int $priority = 10;

	/**
	 * Start of the rule's window, MySQL datetime in UTC. Empty for no start.
	 *
	 * @var string
	 */
	public string $starts_at = '';

	/**
	 * End of the rule's window, MySQL datetime in UTC. Empty for no end.
	 *
	 * @var string
	 */
	public string $ends_at = '';

	/**
	 * Creation timestamp, MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Last modification timestamp, MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $updated_at = '';

	/**
	 * Build an entity from a database row.
	 *
	 * @param array<string, mixed> $row Row as returned by the repository.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$rule = new self();

		$rule->id          = (int) ( $row['id'] ?? 0 );
		$rule->product_id  = isset( $row['product_id'] ) ? (int) $row['product_id'] : null;
		$rule->category_id = isset( $row['category_id'] ) ? (int) $row['category_id'] : null;
		$rule->scope_type  = (string) ( $row['scope_type'] ?? self::SCOPE_EVERYONE );
		$rule->scope_id    = (string) ( $row['scope_id'] ?? '' );
		$rule->min_qty     = max( 1, (int) ( $row['min_qty'] ?? 1 ) );
		$rule->price       = (float) ( $row['price'] ?? 0 );
		$rule->price_type  = (string) ( $row['price_type'] ?? self::TYPE_FIXED );
		$rule->currency    = (string) ( $row['currency'] ?? '' );
		$rule->priority    = (int) ( $row['priority'] ?? 10 );
		$rule->starts_at   = (string) ( $row['starts_at'] ?? '' );
		$rule->ends_at     = (string) ( $row['ends_at'] ?? '' );
		$rule->created_at  = (string) ( $row['created_at'] ?? '' );
		$rule->updated_at  = (string) ( $row['updated_at'] ?? '' );

		return $rule;
	}

	/**
	 * Convert to a database row.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'product_id'  => $this->product_id,
			'category_id' => $this->category_id,
			'scope_type'  => $this->scope_type,
			'scope_id'    => $this->scope_id,
			'min_qty'     => $this->min_qty,
			'price'       => $this->price,
			'price_type'  => $this->price_type,
			'currency'    => $this->currency,
			'priority'    => $this->priority,
			'starts_at'   => '' === $this->starts_at ? null : $this->starts_at,
			'ends_at'     => '' === $this->ends_at ? null : $this->ends_at,
			'created_at'  => $this->created_at,
			'updated_at'  => $this->updated_at,
		);
	}

	/**
	 * How specifically this rule targets a product.
	 *
	 * Higher is more specific. A rule naming one product beats one naming its
	 * category, which beats one that prices the whole catalogue.
	 *
	 * @return int
	 */
	public function target_specificity(): int {
		if ( null !== $this->product_id ) {
			return 3;
		}

		return null !== $this->category_id ? 2 : 1;
	}

	/**
	 * Whether the rule's date window is open at a given moment.
	 *
	 * @param int $now Unix timestamp. Defaults to now.
	 * @return bool
	 */
	public function is_within_window( int $now = 0 ): bool {
		$now = $now > 0 ? $now : time();

		if ( '' !== $this->starts_at ) {
			$starts = strtotime( $this->starts_at . ' UTC' );

			if ( false !== $starts && $now < $starts ) {
				return false;
			}
		}

		if ( '' !== $this->ends_at ) {
			$ends = strtotime( $this->ends_at . ' UTC' );

			if ( false !== $ends && $now > $ends ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Apply this rule to the price that would otherwise apply.
	 *
	 * A fixed rule replaces the base outright. A percentage rule takes that
	 * percentage off it — which is what makes a volume break stack on top of a
	 * negotiated company price rather than throwing it away.
	 *
	 * @param float $base Price resolved so far.
	 * @return float
	 */
	public function apply_to( float $base ): float {
		$price = self::TYPE_PERCENTAGE === $this->price_type
			? $base * ( 1 - ( $this->price / 100 ) )
			: $this->price;

		return max( 0.0, round( $price, wc_get_price_decimals() ) );
	}

	/**
	 * The scopes a rule can have.
	 *
	 * Developer-level: a scope the resolver does not know how to match is a
	 * rule that silently never applies.
	 *
	 * @return array<string, string> Scope slug => translated label.
	 */
	public static function scopes(): array {
		/**
		 * Filters the price rule scopes.
		 *
		 * @since 0.4.0
		 *
		 * @param array<string, string> $scopes Scope slug => label.
		 */
		return (array) apply_filters(
			'ofbcore_price_rule_scopes',
			array(
				self::SCOPE_EVERYONE => __( 'Everyone', 'wpfy-b2b-wholesale' ),
				self::SCOPE_CUSTOMER => __( 'One customer', 'wpfy-b2b-wholesale' ),
				self::SCOPE_COMPANY  => __( 'One company', 'wpfy-b2b-wholesale' ),
				self::SCOPE_ROLE     => __( 'A price tier', 'wpfy-b2b-wholesale' ),
				self::SCOPE_VOLUME   => __( 'Volume break', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * The value types a rule can have.
	 *
	 * @return array<string, string>
	 */
	public static function price_types(): array {
		return array(
			self::TYPE_FIXED      => __( 'Fixed price', 'wpfy-b2b-wholesale' ),
			self::TYPE_PERCENTAGE => __( 'Percentage off', 'wpfy-b2b-wholesale' ),
		);
	}

	/**
	 * Translated label for this rule's scope.
	 *
	 * @return string
	 */
	public function scope_label(): string {
		return self::scopes()[ $this->scope_type ] ?? $this->scope_type;
	}
}
