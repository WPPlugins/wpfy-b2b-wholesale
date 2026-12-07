<?php
/**
 * Quote repository contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Contracts;

use OFB\Core\Contracts\Repository;
use OFB\Core\Quotes\Quote;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for quotes and their lines.
 *
 * Lines are always loaded and written with their quote: a quote without its
 * lines is not a thing any caller has a use for, and making it possible to save
 * one without the other is how totals drift away from the lines they came from.
 */
interface QuoteRepository extends Repository {

	/**
	 * Fetch one quote, with its lines.
	 *
	 * @param int $id Quote id.
	 * @return Quote|null
	 */
	public function find( int $id ): ?Quote;

	/**
	 * Fetch a quote by the raw guest key from an emailed link.
	 *
	 * The stored value is a hash, so the caller passes the raw key and the
	 * implementation does the comparison.
	 *
	 * @param string $key Raw access key.
	 * @return Quote|null
	 */
	public function find_by_access_key( string $key ): ?Quote;

	/**
	 * Query quotes.
	 *
	 * Accepted arguments:
	 *   - `status`     string|string[]
	 *   - `user_id`    int
	 *   - `company_id` int
	 *   - `search`     string  Matches the guest email.
	 *   - `expired_before` string MySQL datetime; quotes whose expiry has passed.
	 *   - `orderby`    string  `id`, `submitted_at`, `expires_at`, `status`.
	 *   - `order`      string  `ASC` or `DESC`.
	 *   - `per_page`   int     Zero or less for no limit.
	 *   - `page`       int     One-based.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return Quote[]
	 */
	public function query( array $args = array() ): array;

	/**
	 * Count quotes matching a query.
	 *
	 * @param array<string, mixed> $args Query arguments, as {@see query()}.
	 * @return int
	 */
	public function count( array $args = array() ): int;

	/**
	 * Store a new quote and its lines.
	 *
	 * @param Quote $quote Quote to store.
	 * @return int New quote id, or 0 on failure.
	 */
	public function insert( Quote $quote ): int;

	/**
	 * Update a quote and replace its lines.
	 *
	 * @param Quote $quote Quote to update.
	 * @return bool
	 */
	public function update( Quote $quote ): bool;

	/**
	 * Delete a quote and its lines.
	 *
	 * @param int $id Quote id.
	 * @return bool
	 */
	public function delete( int $id ): bool;
}
