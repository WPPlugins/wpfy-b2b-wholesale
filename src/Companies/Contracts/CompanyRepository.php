<?php
/**
 * Company repository contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Contracts;

use OFB\Core\Companies\Company;
use OFB\Core\Contracts\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for company records.
 *
 * Every read and write of a company goes through here. No caller anywhere
 * builds a query of its own, which is what makes the storage decision — custom
 * table today, something else tomorrow — reversible without touching logic.
 */
interface CompanyRepository extends Repository {

	/**
	 * Fetch one company by id.
	 *
	 * @param int $id Company id.
	 * @return Company|null
	 */
	public function find( int $id ): ?Company;

	/**
	 * Fetch several companies by id, keyed by id.
	 *
	 * @param int[] $ids Company ids.
	 * @return array<int, Company>
	 */
	public function find_many( array $ids ): array;

	/**
	 * Query companies.
	 *
	 * Accepted arguments:
	 *   - `search`   string  Matches the name or tax id.
	 *   - `status`   string|string[] One or more status slugs.
	 *   - `include`  int[]   Restrict to these ids.
	 *   - `exclude`  int[]   Omit these ids.
	 *   - `orderby`  string  `id`, `name`, `status`, `created_at`, `updated_at`.
	 *   - `order`    string  `ASC` or `DESC`.
	 *   - `per_page` int     Zero or less for no limit.
	 *   - `page`     int     One-based.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return Company[]
	 */
	public function query( array $args = array() ): array;

	/**
	 * Count companies matching a query.
	 *
	 * @param array<string, mixed> $args Query arguments, as {@see query()}.
	 * @return int
	 */
	public function count( array $args = array() ): int;

	/**
	 * Store a new company.
	 *
	 * @param Company $company Company to store.
	 * @return int New company id, or 0 on failure.
	 */
	public function insert( Company $company ): int;

	/**
	 * Update an existing company.
	 *
	 * @param Company $company Company to update.
	 * @return bool
	 */
	public function update( Company $company ): bool;

	/**
	 * Delete a company.
	 *
	 * @param int $id Company id.
	 * @return bool
	 */
	public function delete( int $id ): bool;

	/**
	 * Move a company's consumed credit by a signed amount, in one statement.
	 *
	 * Read-then-write is wrong here and the failure is not theoretical: two
	 * colleagues checking out at the same moment both read the same balance,
	 * both decide there is room, and the company ends up over its limit with
	 * nothing in the logs to say how. This does the check and the write as a
	 * single conditional `UPDATE`, so the second one loses and is told so.
	 *
	 * @param int   $company_id    Company id.
	 * @param float $delta         Signed amount. Positive consumes credit, negative returns it.
	 * @param bool  $enforce_limit Refuse when the move would exceed the credit limit.
	 * @return bool True when the row moved; false when it did not, including
	 *              when the limit refused it.
	 */
	public function adjust_credit_used( int $company_id, float $delta, bool $enforce_limit = true ): bool;
}
