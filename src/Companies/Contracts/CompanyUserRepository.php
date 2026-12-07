<?php
/**
 * Company membership repository contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Contracts;

use OFB\Core\Companies\CompanyUser;
use OFB\Core\Contracts\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for the links between users and companies.
 */
interface CompanyUserRepository extends Repository {

	/**
	 * Fetch one membership by id.
	 *
	 * @param int $id Membership id.
	 * @return CompanyUser|null
	 */
	public function find( int $id ): ?CompanyUser;

	/**
	 * Fetch the membership linking one user to one company.
	 *
	 * @param int $company_id Company id.
	 * @param int $user_id    User id.
	 * @return CompanyUser|null
	 */
	public function find_link( int $company_id, int $user_id ): ?CompanyUser;

	/**
	 * Fetch an outstanding invitation by its token.
	 *
	 * The stored value is a hash, so the caller passes the raw token and the
	 * implementation does the comparison.
	 *
	 * @param string $token Raw invitation token.
	 * @return CompanyUser|null
	 */
	public function find_by_invite_token( string $token ): ?CompanyUser;

	/**
	 * Every membership a user holds.
	 *
	 * @param int  $user_id     User id.
	 * @param bool $active_only Restrict to active memberships.
	 * @return CompanyUser[]
	 */
	public function for_user( int $user_id, bool $active_only = true ): array;

	/**
	 * Every membership of a company.
	 *
	 * Accepted arguments:
	 *   - `status`   string|string[] One or more status slugs.
	 *   - `role`     string|string[] One or more role slugs.
	 *   - `per_page` int
	 *   - `page`     int
	 *
	 * @param int                  $company_id Company id.
	 * @param array<string, mixed> $args       Query arguments.
	 * @return CompanyUser[]
	 */
	public function for_company( int $company_id, array $args = array() ): array;

	/**
	 * Count memberships of a company.
	 *
	 * @param int                  $company_id Company id.
	 * @param array<string, mixed> $args       Query arguments, as {@see for_company()}.
	 * @return int
	 */
	public function count_for_company( int $company_id, array $args = array() ): int;

	/**
	 * Count memberships of a company grouped by role.
	 *
	 * @param int    $company_id Company id.
	 * @param string $status     Status to count, or an empty string for all.
	 * @return array<string, int> Role slug => count.
	 */
	public function count_by_role( int $company_id, string $status = CompanyUser::STATUS_ACTIVE ): array;

	/**
	 * Store a new membership.
	 *
	 * @param CompanyUser $link Membership to store.
	 * @return int New membership id, or 0 on failure.
	 */
	public function insert( CompanyUser $link ): int;

	/**
	 * Update an existing membership.
	 *
	 * @param CompanyUser $link Membership to update.
	 * @return bool
	 */
	public function update( CompanyUser $link ): bool;

	/**
	 * Delete a membership.
	 *
	 * @param int $id Membership id.
	 * @return bool
	 */
	public function delete( int $id ): bool;

	/**
	 * Delete every membership of a company.
	 *
	 * @param int $company_id Company id.
	 * @return int Number of rows removed.
	 */
	public function delete_for_company( int $company_id ): int;
}
