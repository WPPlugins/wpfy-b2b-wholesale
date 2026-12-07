<?php
/**
 * Company membership entity.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The link between a WordPress user and a company.
 *
 * A `WP_User` may belong to no company (an ordinary retail customer), to one
 * (the normal case), or in principle to more than one — an accountant buying
 * for two firms. The link table makes the third case possible without a schema
 * change if it ever comes up. There is no UI for it, and there should not be
 * one until a client actually asks; the point is only that the schema does not
 * stand in the way.
 */
final class CompanyUser {

	public const STATUS_ACTIVE   = 'active';
	public const STATUS_INVITED  = 'invited';
	public const STATUS_INACTIVE = 'inactive';

	/**
	 * Primary key. Zero for a link that has not been stored yet.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Company this link belongs to.
	 *
	 * @var int
	 */
	public int $company_id = 0;

	/**
	 * WordPress user id. Zero while an invitation is outstanding and the
	 * invited person has no account yet.
	 *
	 * @var int
	 */
	public int $user_id = 0;

	/**
	 * Role within the company. One of {@see CompanyRoles::all()}.
	 *
	 * Not a WordPress role. Nothing in the codebase compares this string to
	 * decide a permission; it is looked up in the permission matrix instead.
	 *
	 * @var string
	 */
	public string $role = CompanyRoles::BUYER;

	/**
	 * Per-order spending cap for this member, or null for no personal cap.
	 *
	 * Null does not mean unlimited: the company's own credit limit still
	 * applies. It means this member has no cap of their own.
	 *
	 * @var float|null
	 */
	public ?float $spending_limit = null;

	/**
	 * One of the STATUS_* constants.
	 *
	 * @var string
	 */
	public string $status = self::STATUS_ACTIVE;

	/**
	 * Email an outstanding invitation was sent to.
	 *
	 * @var string
	 */
	public string $invite_email = '';

	/**
	 * Hash of the invitation token. The token itself is never stored, only
	 * emailed, so a database read cannot be turned into an accepted invitation.
	 *
	 * @var string
	 */
	public string $invite_key = '';

	/**
	 * Creation timestamp, MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Build an entity from a database row.
	 *
	 * @param array<string, mixed> $row Row as returned by the repository.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$link = new self();

		$link->id             = (int) ( $row['id'] ?? 0 );
		$link->company_id     = (int) ( $row['company_id'] ?? 0 );
		$link->user_id        = (int) ( $row['user_id'] ?? 0 );
		$link->role           = (string) ( $row['role'] ?? CompanyRoles::BUYER );
		$link->status         = (string) ( $row['status'] ?? self::STATUS_ACTIVE );
		$link->invite_email   = (string) ( $row['invite_email'] ?? '' );
		$link->invite_key     = (string) ( $row['invite_key'] ?? '' );
		$link->created_at     = (string) ( $row['created_at'] ?? '' );
		$link->spending_limit = null === ( $row['spending_limit'] ?? null ) ? null : (float) $row['spending_limit'];

		return $link;
	}

	/**
	 * Convert to a database row.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'company_id'     => $this->company_id,
			'user_id'        => $this->user_id,
			'role'           => $this->role,
			'spending_limit' => $this->spending_limit,
			'status'         => $this->status,
			'invite_email'   => $this->invite_email,
			'invite_key'     => $this->invite_key,
			'created_at'     => $this->created_at,
		);
	}

	/**
	 * Whether this membership currently grants anything.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return self::STATUS_ACTIVE === $this->status && $this->user_id > 0;
	}

	/**
	 * Whether this row is an invitation that has not been taken up.
	 *
	 * @return bool
	 */
	public function is_pending_invite(): bool {
		return self::STATUS_INVITED === $this->status;
	}

	/**
	 * The WordPress user behind this membership, if there is one yet.
	 *
	 * @return WP_User|null
	 */
	public function user(): ?WP_User {
		if ( $this->user_id <= 0 ) {
			return null;
		}

		$user = get_user_by( 'id', $this->user_id );

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * A name to show for this member.
	 *
	 * Falls back to the invited email while an invitation is outstanding, since
	 * there is no account to take a name from yet.
	 *
	 * @return string
	 */
	public function display_name(): string {
		$user = $this->user();

		if ( $user instanceof WP_User ) {
			return '' !== $user->display_name ? $user->display_name : $user->user_login;
		}

		return $this->invite_email;
	}

	/**
	 * The email to reach this member at.
	 *
	 * @return string
	 */
	public function email(): string {
		$user = $this->user();

		return $user instanceof WP_User ? $user->user_email : $this->invite_email;
	}

	/**
	 * Translated label for this member's company role.
	 *
	 * @return string
	 */
	public function role_label(): string {
		return CompanyRoles::label( $this->role );
	}

	/**
	 * The statuses a membership may hold.
	 *
	 * @return array<string, string> Status slug => translated label.
	 */
	public static function statuses(): array {
		/**
		 * Filters the membership status list.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, string> $statuses Status slug => label.
		 */
		return (array) apply_filters(
			'ofbcore_company_user_statuses',
			array(
				self::STATUS_ACTIVE   => __( 'Active', 'wpfy-b2b-wholesale' ),
				self::STATUS_INVITED  => __( 'Invited', 'wpfy-b2b-wholesale' ),
				self::STATUS_INACTIVE => __( 'Deactivated', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * Translated label for this membership's status.
	 *
	 * @return string
	 */
	public function status_label(): string {
		return self::statuses()[ $this->status ] ?? $this->status;
	}
}
