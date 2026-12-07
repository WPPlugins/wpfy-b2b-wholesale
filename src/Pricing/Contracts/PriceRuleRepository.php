<?php
/**
 * Price rule repository contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Contracts;

use OFB\Core\Contracts\Repository;
use OFB\Core\Pricing\PriceRule;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for price rules.
 */
interface PriceRuleRepository extends Repository {

	/**
	 * Fetch one rule.
	 *
	 * @param int $id Rule id.
	 * @return PriceRule|null
	 */
	public function find( int $id ): ?PriceRule;

	/**
	 * Query rules.
	 *
	 * Accepted arguments:
	 *   - `scope_type` string|string[]
	 *   - `scope_id`   string
	 *   - `product_id` int
	 *   - `search`     string  Matches scope_id.
	 *   - `orderby`    string  `id`, `priority`, `min_qty`, `price`, `created_at`.
	 *   - `order`      string  `ASC` or `DESC`.
	 *   - `per_page`   int     Zero or less for no limit.
	 *   - `page`       int     One-based.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return PriceRule[]
	 */
	public function query( array $args = array() ): array;

	/**
	 * Count rules matching a query.
	 *
	 * @param array<string, mixed> $args Query arguments, as {@see query()}.
	 * @return int
	 */
	public function count( array $args = array() ): int;

	/**
	 * Every rule, ordered for the resolver.
	 *
	 * Used to build the in-memory index, so it is deliberately unfiltered and
	 * unpaged; the caller caches the result.
	 *
	 * @return PriceRule[]
	 */
	public function all(): array;

	/**
	 * Store a new rule.
	 *
	 * @param PriceRule $rule Rule to store.
	 * @return int New rule id, or 0 on failure.
	 */
	public function insert( PriceRule $rule ): int;

	/**
	 * Update an existing rule.
	 *
	 * @param PriceRule $rule Rule to update.
	 * @return bool
	 */
	public function update( PriceRule $rule ): bool;

	/**
	 * Delete a rule.
	 *
	 * @param int $id Rule id.
	 * @return bool
	 */
	public function delete( int $id ): bool;

	/**
	 * Delete every rule matching a scope.
	 *
	 * Used when a company is deleted, so its negotiated prices do not outlive
	 * it and silently attach to a company created later with the same id.
	 *
	 * @param string $scope_type Scope type.
	 * @param string $scope_id   Scope identifier.
	 * @return int Rows removed.
	 */
	public function delete_by_scope( string $scope_type, string $scope_id ): int;

	/**
	 * The marker that changes whenever any rule does.
	 *
	 * @return string
	 */
	public function last_changed(): string;

	/**
	 * Retire every cached read.
	 *
	 * Part of the contract rather than an implementation detail: the resolver
	 * and the importer both need to be able to say "the rules moved" without
	 * knowing how a given implementation caches.
	 *
	 * @return void
	 */
	public function invalidate(): void;
}
