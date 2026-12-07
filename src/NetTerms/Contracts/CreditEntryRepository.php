<?php
/**
 * Credit ledger storage contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms\Contracts;

use OFB\Core\NetTerms\CreditEntry;

defined( 'ABSPATH' ) || exit;

/**
 * How the plugin reads and writes the credit ledger.
 *
 * Deliberately append-only in shape: there is `insert()` and there is
 * `delete()`, and no `update()`. A ledger line that can be edited is not a
 * ledger — correcting a mistake means writing an adjustment that says so, which
 * is what an auditor expects to see and what a customer can be shown.
 */
interface CreditEntryRepository {

	/**
	 * Fetch one entry.
	 *
	 * @param int $id Entry id.
	 * @return CreditEntry|null
	 */
	public function find( int $id ): ?CreditEntry;

	/**
	 * Query entries.
	 *
	 * Recognised arguments: `company_id`, `order_id`, `type`, `orderby`,
	 * `order`, `limit`, `offset`.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return CreditEntry[]
	 */
	public function query( array $args = array() ): array;

	/**
	 * Count entries matching a query.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return int
	 */
	public function count( array $args = array() ): int;

	/**
	 * The signed sum of every entry for a company.
	 *
	 * This is what `credit_used` should be. Reconciling is comparing the two.
	 *
	 * @param int $company_id Company id.
	 * @return float
	 */
	public function balance( int $company_id ): float;

	/**
	 * The signed sum of every entry against one order.
	 *
	 * @param int $order_id Order id.
	 * @return float
	 */
	public function order_balance( int $order_id ): float;

	/**
	 * Write an entry.
	 *
	 * @param CreditEntry $entry The entry.
	 * @return int The new id, or 0 on failure.
	 */
	public function insert( CreditEntry $entry ): int;

	/**
	 * Remove an entry.
	 *
	 * Only for undoing something recorded in error, and only from an admin
	 * screen that says so plainly.
	 *
	 * @param int $id Entry id.
	 * @return bool
	 */
	public function delete( int $id ): bool;

	/**
	 * Remove every entry for a company.
	 *
	 * Called when the company itself is deleted, so a new company created with
	 * the same id cannot inherit somebody else's ledger.
	 *
	 * @param int $company_id Company id.
	 * @return int Rows removed.
	 */
	public function delete_for_company( int $company_id ): int;
}
