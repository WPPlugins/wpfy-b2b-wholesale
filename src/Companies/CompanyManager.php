<?php
/**
 * Company write operations.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

use OFB\Core\Companies\Contracts\CompanyRepository;
use OFB\Core\Companies\Contracts\CompanyUserRepository;
use OFB\Core\Companies\Repositories\WpdbCompanyUserRepository;
use OFB\Core\Support\Logger;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Every change to a company or its membership goes through here.
 *
 * Repositories store rows; this decides what a valid change is, fires the
 * before/after hooks a client project extends from, and keeps the two tables
 * consistent with one another. Admin screens and the account page are thin
 * callers of these methods — neither writes to a repository directly.
 *
 * Methods return `WP_Error` rather than throwing, because every caller is a
 * form handler that needs to put the reason back on screen.
 */
final class CompanyManager {

	/**
	 * Constructor.
	 *
	 * @param CompanyRepository     $companies   Company repository.
	 * @param CompanyUserRepository $memberships Membership repository.
	 * @param Logger                $logger      Logger.
	 */
	public function __construct(
		private readonly CompanyRepository $companies,
		private readonly CompanyUserRepository $memberships,
		private readonly Logger $logger
	) {
	}

	/**
	 * Create a company.
	 *
	 * @param Company $company Company to create.
	 * @return int|WP_Error New company id, or an error.
	 */
	public function create_company( Company $company ): int|WP_Error {
		$invalid = $this->validate_company( $company );

		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}

		/**
		 * Fires before a company is created.
		 *
		 * @since 0.2.0
		 *
		 * @param Company $company The company about to be stored.
		 */
		do_action( 'ofbcore_before_company_create', $company );

		$id = $this->companies->insert( $company );

		if ( $id <= 0 ) {
			return new WP_Error( 'ofbcore_company_not_created', __( 'The company could not be saved.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Company created.',
			array(
				'company' => $id,
				'name'    => $company->name,
			)
		);

		/**
		 * Fires after a company is created.
		 *
		 * @since 0.2.0
		 *
		 * @param Company $company The stored company.
		 */
		do_action( 'ofbcore_after_company_create', $company );

		return $id;
	}

	/**
	 * Update a company.
	 *
	 * @param Company $company Company to update.
	 * @return true|WP_Error
	 */
	public function update_company( Company $company ): bool|WP_Error {
		$invalid = $this->validate_company( $company );

		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}

		$before = $this->companies->find( $company->id );

		if ( ! $before instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		/**
		 * Fires before a company is updated.
		 *
		 * @since 0.2.0
		 *
		 * @param Company $company The company as it will be stored.
		 * @param Company $before  The company as it is now.
		 */
		do_action( 'ofbcore_before_company_update', $company, $before );

		if ( ! $this->companies->update( $company ) ) {
			return new WP_Error( 'ofbcore_company_not_updated', __( 'The company could not be saved.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $before->status !== $company->status ) {
			$this->logger->info(
				'Company status changed.',
				array(
					'company' => $company->id,
					'from'    => $before->status,
					'to'      => $company->status,
				)
			);

			/**
			 * Fires when a company's status changes.
			 *
			 * Phase 2's approval flow hooks this rather than adding a second
			 * path that also flips the column.
			 *
			 * @since 0.2.0
			 *
			 * @param Company $company The company.
			 * @param string  $from    Previous status.
			 * @param string  $to      New status.
			 */
			do_action( 'ofbcore_company_status_changed', $company, $before->status, $company->status );
		}

		/**
		 * Fires after a company is updated.
		 *
		 * @since 0.2.0
		 *
		 * @param Company $company The stored company.
		 * @param Company $before  The company as it was.
		 */
		do_action( 'ofbcore_after_company_update', $company, $before );

		return true;
	}

	/**
	 * Delete a company and every membership of it.
	 *
	 * @param int $company_id Company id.
	 * @return true|WP_Error
	 */
	public function delete_company( int $company_id ): bool|WP_Error {
		$company = $this->companies->find( $company_id );

		if ( ! $company instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		/**
		 * Fires before a company is deleted.
		 *
		 * @since 0.2.0
		 *
		 * @param Company $company The company about to be removed.
		 */
		do_action( 'ofbcore_before_company_delete', $company );

		$removed = $this->memberships->delete_for_company( $company_id );

		if ( ! $this->companies->delete( $company_id ) ) {
			return new WP_Error( 'ofbcore_company_not_deleted', __( 'The company could not be deleted.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->warning(
			'Company deleted.',
			array(
				'company'             => $company_id,
				'name'                => $company->name,
				'memberships_removed' => $removed,
			)
		);

		/**
		 * Fires after a company is deleted.
		 *
		 * @since 0.2.0
		 *
		 * @param Company $company The company that was removed.
		 */
		do_action( 'ofbcore_after_company_delete', $company );

		return true;
	}

	/**
	 * Attach an existing WordPress user to a company.
	 *
	 * @param int        $company_id     Company id.
	 * @param int        $user_id        User id.
	 * @param string     $role           Company role slug.
	 * @param float|null $spending_limit Personal spending cap, or null for none.
	 * @return CompanyUser|WP_Error
	 */
	public function add_member( int $company_id, int $user_id, string $role = '', ?float $spending_limit = null ): CompanyUser|WP_Error {
		if ( ! $this->companies->find( $company_id ) instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		if ( ! get_user_by( 'id', $user_id ) instanceof WP_User ) {
			return new WP_Error( 'ofbcore_user_not_found', __( 'That user account could not be found.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $this->memberships->find_link( $company_id, $user_id ) instanceof CompanyUser ) {
			return new WP_Error( 'ofbcore_already_member', __( 'That user already belongs to this company.', 'wpfy-b2b-wholesale' ) );
		}

		$link                 = new CompanyUser();
		$link->company_id     = $company_id;
		$link->user_id        = $user_id;
		$link->role           = CompanyRoles::sanitize( '' !== $role ? $role : CompanyRoles::default_role() );
		$link->spending_limit = $spending_limit;
		$link->status         = CompanyUser::STATUS_ACTIVE;

		/**
		 * Fires before a member is added to a company.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link The membership about to be stored.
		 */
		do_action( 'ofbcore_before_company_member_add', $link );

		if ( $this->memberships->insert( $link ) <= 0 ) {
			return new WP_Error( 'ofbcore_member_not_added', __( 'That user could not be added to the company.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Company member added.',
			array(
				'company' => $company_id,
				'user'    => $user_id,
				'role'    => $link->role,
			)
		);

		/**
		 * Fires after a member is added to a company.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link The stored membership.
		 */
		do_action( 'ofbcore_after_company_member_add', $link );

		return $link;
	}

	/**
	 * Change a member's role, spending limit or status.
	 *
	 * @param CompanyUser $link Membership carrying the new values.
	 * @return true|WP_Error
	 */
	public function update_member( CompanyUser $link ): bool|WP_Error {
		$before = $this->memberships->find( $link->id );

		if ( ! $before instanceof CompanyUser ) {
			return new WP_Error( 'ofbcore_member_not_found', __( 'That membership no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		$link->role = CompanyRoles::sanitize( $link->role );

		$orphaned = $this->would_orphan_company( $before, $link );

		if ( $orphaned instanceof WP_Error ) {
			return $orphaned;
		}

		/**
		 * Fires before a membership is updated.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link   The membership as it will be stored.
		 * @param CompanyUser $before The membership as it is now.
		 */
		do_action( 'ofbcore_before_company_member_update', $link, $before );

		if ( ! $this->memberships->update( $link ) ) {
			return new WP_Error( 'ofbcore_member_not_updated', __( 'That membership could not be saved.', 'wpfy-b2b-wholesale' ) );
		}

		/**
		 * Fires after a membership is updated.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link   The stored membership.
		 * @param CompanyUser $before The membership as it was.
		 */
		do_action( 'ofbcore_after_company_member_update', $link, $before );

		return true;
	}

	/**
	 * Remove a member from a company.
	 *
	 * @param int $membership_id Membership id.
	 * @return true|WP_Error
	 */
	public function remove_member( int $membership_id ): bool|WP_Error {
		$link = $this->memberships->find( $membership_id );

		if ( ! $link instanceof CompanyUser ) {
			return new WP_Error( 'ofbcore_member_not_found', __( 'That membership no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		$removal         = clone $link;
		$removal->status = CompanyUser::STATUS_INACTIVE;
		$orphaned        = $this->would_orphan_company( $link, $removal );

		if ( $orphaned instanceof WP_Error ) {
			return $orphaned;
		}

		/**
		 * Fires before a member is removed from a company.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link The membership about to be removed.
		 */
		do_action( 'ofbcore_before_company_member_remove', $link );

		if ( ! $this->memberships->delete( $membership_id ) ) {
			return new WP_Error( 'ofbcore_member_not_removed', __( 'That member could not be removed.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Company member removed.',
			array(
				'company' => $link->company_id,
				'user'    => $link->user_id,
			)
		);

		/**
		 * Fires after a member is removed from a company.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link The membership that was removed.
		 */
		do_action( 'ofbcore_after_company_member_remove', $link );

		return true;
	}

	/**
	 * Invite someone to join a company by email.
	 *
	 * Creates the membership row in an `invited` state and returns the raw
	 * token, which is emailed and then discarded — only its hash is stored.
	 *
	 * @param int        $company_id     Company id.
	 * @param string     $email          Email to invite.
	 * @param string     $role           Company role slug.
	 * @param float|null $spending_limit Personal spending cap, or null for none.
	 * @return array{link: CompanyUser, token: string}|WP_Error
	 */
	public function invite( int $company_id, string $email, string $role = '', ?float $spending_limit = null ): array|WP_Error {
		$company = $this->companies->find( $company_id );

		if ( ! $company instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		$email = sanitize_email( $email );

		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error( 'ofbcore_invalid_email', __( 'Please enter a valid email address.', 'wpfy-b2b-wholesale' ) );
		}

		$existing_user = get_user_by( 'email', $email );

		if ( $existing_user instanceof WP_User && $this->memberships->find_link( $company_id, $existing_user->ID ) instanceof CompanyUser ) {
			return new WP_Error( 'ofbcore_already_member', __( 'That person already belongs to this company.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $this->find_open_invite( $company_id, $email ) instanceof CompanyUser ) {
			return new WP_Error( 'ofbcore_already_invited', __( 'That address has already been invited. Resend the existing invitation instead.', 'wpfy-b2b-wholesale' ) );
		}

		$token = wp_generate_password( 32, false, false );

		$link                 = new CompanyUser();
		$link->company_id     = $company_id;
		$link->user_id        = 0;
		$link->role           = CompanyRoles::sanitize( '' !== $role ? $role : CompanyRoles::default_role() );
		$link->spending_limit = $spending_limit;
		$link->status         = CompanyUser::STATUS_INVITED;
		$link->invite_email   = $email;
		$link->invite_key     = WpdbCompanyUserRepository::hash_token( $token );

		/**
		 * Fires before an invitation is created.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link    The invitation about to be stored.
		 * @param Company     $company The company.
		 */
		do_action( 'ofbcore_before_company_invite', $link, $company );

		if ( $this->memberships->insert( $link ) <= 0 ) {
			return new WP_Error( 'ofbcore_invite_not_created', __( 'The invitation could not be created.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Company invitation created.',
			array(
				'company' => $company_id,
				'role'    => $link->role,
			)
		);

		/**
		 * Fires after an invitation is created.
		 *
		 * The token is passed so a client project can deliver the invitation
		 * some other way — SMS, a portal message — instead of by email.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link    The stored invitation.
		 * @param Company     $company The company.
		 * @param string      $token   Raw invitation token. Never stored.
		 */
		do_action( 'ofbcore_after_company_invite', $link, $company, $token );

		return array(
			'link'  => $link,
			'token' => $token,
		);
	}

	/**
	 * Issue a fresh token for an outstanding invitation.
	 *
	 * The old token stops working, which is the point: a resend is usually a
	 * response to the first one having gone somewhere it should not have.
	 *
	 * @param int $membership_id Membership id.
	 * @return array{link: CompanyUser, company: Company, token: string}|WP_Error
	 */
	public function resend_invite( int $membership_id ): array|WP_Error {
		$link = $this->memberships->find( $membership_id );

		if ( ! $link instanceof CompanyUser || ! $link->is_pending_invite() ) {
			return new WP_Error( 'ofbcore_invite_not_found', __( 'That invitation is no longer outstanding.', 'wpfy-b2b-wholesale' ) );
		}

		$company = $this->companies->find( $link->company_id );

		if ( ! $company instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		$token            = wp_generate_password( 32, false, false );
		$link->invite_key = WpdbCompanyUserRepository::hash_token( $token );
		$link->created_at = current_time( 'mysql', true );

		if ( ! $this->memberships->update( $link ) ) {
			return new WP_Error( 'ofbcore_invite_not_updated', __( 'The invitation could not be reissued.', 'wpfy-b2b-wholesale' ) );
		}

		return array(
			'link'    => $link,
			'company' => $company,
			'token'   => $token,
		);
	}

	/**
	 * Accept an invitation on behalf of a logged-in user.
	 *
	 * @param string $token   Raw invitation token.
	 * @param int    $user_id User accepting.
	 * @return CompanyUser|WP_Error
	 */
	public function accept_invite( string $token, int $user_id ): CompanyUser|WP_Error {
		$user = get_user_by( 'id', $user_id );

		if ( ! $user instanceof WP_User ) {
			return new WP_Error( 'ofbcore_user_not_found', __( 'You need to be signed in to accept an invitation.', 'wpfy-b2b-wholesale' ) );
		}

		$link = $this->memberships->find_by_invite_token( $token );

		if ( ! $link instanceof CompanyUser ) {
			return new WP_Error( 'ofbcore_invite_invalid', __( 'That invitation link is not valid. It may have already been used.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $this->invite_has_expired( $link ) ) {
			return new WP_Error( 'ofbcore_invite_expired', __( 'That invitation has expired. Ask the company owner to send a new one.', 'wpfy-b2b-wholesale' ) );
		}

		// With email matching on — the default — the addressee's own account is
		// the only one that can consume the link, so following it from an email
		// is safe. Filtered off, the link becomes "whoever clicks this joins",
		// and a link is something a third party can make someone's browser
		// follow. That configuration therefore needs an explicit, nonced
		// confirmation rather than acting on a bare GET.
		if ( ! self::invite_requires_email_match() && ! $this->invite_confirmed() ) {
			return new WP_Error(
				'ofbcore_invite_needs_confirmation',
				__( 'Please confirm that you want to join this company.', 'wpfy-b2b-wholesale' )
			);
		}

		if ( self::invite_requires_email_match() && ! hash_equals( strtolower( $link->invite_email ), strtolower( $user->user_email ) ) ) {
			return new WP_Error(
				'ofbcore_invite_wrong_account',
				sprintf(
					/* translators: %s: the email address the invitation was sent to. */
					__( 'This invitation was sent to %s. Sign in with that account to accept it.', 'wpfy-b2b-wholesale' ),
					$link->invite_email
				)
			);
		}

		if ( $this->memberships->find_link( $link->company_id, $user_id ) instanceof CompanyUser ) {
			return new WP_Error( 'ofbcore_already_member', __( 'You already belong to this company.', 'wpfy-b2b-wholesale' ) );
		}

		$link->user_id    = $user_id;
		$link->status     = CompanyUser::STATUS_ACTIVE;
		$link->invite_key = '';

		if ( ! $this->memberships->update( $link ) ) {
			return new WP_Error( 'ofbcore_invite_not_accepted', __( 'The invitation could not be accepted.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Company invitation accepted.',
			array(
				'company' => $link->company_id,
				'user'    => $user_id,
			)
		);

		/**
		 * Fires after an invitation is accepted.
		 *
		 * @since 0.2.0
		 *
		 * @param CompanyUser $link    The now-active membership.
		 * @param int         $user_id User who accepted.
		 */
		do_action( 'ofbcore_after_company_invite_accepted', $link, $user_id );

		return $link;
	}

	/**
	 * An outstanding invitation to an address, if there is one.
	 *
	 * @param int    $company_id Company id.
	 * @param string $email      Email address.
	 * @return CompanyUser|null
	 */
	public function find_open_invite( int $company_id, string $email ): ?CompanyUser {
		$email = strtolower( sanitize_email( $email ) );

		foreach ( $this->memberships->for_company( $company_id, array( 'status' => CompanyUser::STATUS_INVITED ) ) as $link ) {
			if ( strtolower( $link->invite_email ) === $email ) {
				return $link;
			}
		}

		return null;
	}

	/**
	 * Whether an invitation is past its lifetime.
	 *
	 * Expiry is derived from `created_at` rather than stored, so the window can
	 * be changed on a live site without a migration.
	 *
	 * @param CompanyUser $link The invitation.
	 * @return bool
	 */
	public function invite_has_expired( CompanyUser $link ): bool {
		$days = max( 1, (int) apply_filters( 'ofbcore_company_invite_lifetime_days', 14 ) );

		if ( '' === $link->created_at ) {
			return false;
		}

		$created = strtotime( $link->created_at . ' UTC' );

		return false !== $created && ( time() - $created ) > ( $days * DAY_IN_SECONDS );
	}

	/**
	 * Whether this request carries an explicit confirmation of an invitation.
	 *
	 * Only consulted when email matching is off; see {@see accept_invite()}.
	 *
	 * @return bool
	 */
	private function invite_confirmed(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is the thing being read.
		$nonce = isset( $_REQUEST['ofbcore_invite_nonce'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['ofbcore_invite_nonce'] ) ) : '';

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, 'ofbcore_accept_invite' );
	}

	/**
	 * Whether accepting an invitation requires the signed-in account to match
	 * the address it was sent to.
	 *
	 * On by default. Without it, an invitation link forwarded to the wrong
	 * person lets that person into the company, and the link travels by email
	 * precisely through the systems least likely to keep it private.
	 *
	 * @return bool
	 */
	public static function invite_requires_email_match(): bool {
		/**
		 * Filters whether an invitation may only be accepted by its addressee.
		 *
		 * @since 0.2.0
		 *
		 * @param bool $required Whether the account email must match.
		 */
		return (bool) apply_filters( 'ofbcore_invite_requires_email_match', true );
	}

	/**
	 * Reject a change that would leave a company with nobody able to run it.
	 *
	 * @param CompanyUser $before The membership as it is now.
	 * @param CompanyUser $after  The membership as it would become.
	 * @return WP_Error|null
	 */
	private function would_orphan_company( CompanyUser $before, CompanyUser $after ): ?WP_Error {
		$was_active_owner = CompanyRoles::OWNER === $before->role && $before->is_active();
		$stays_owner      = CompanyRoles::OWNER === $after->role && CompanyUser::STATUS_ACTIVE === $after->status;

		if ( ! $was_active_owner || $stays_owner ) {
			return null;
		}

		$owners = $this->memberships->count_by_role( $before->company_id, CompanyUser::STATUS_ACTIVE );

		if ( ( $owners[ CompanyRoles::OWNER ] ?? 0 ) > 1 ) {
			return null;
		}

		return new WP_Error(
			'ofbcore_last_owner',
			__( 'This is the company’s only owner. Give someone else the Owner role first.', 'wpfy-b2b-wholesale' )
		);
	}

	/**
	 * Reject a company that is not fit to store.
	 *
	 * @param Company $company Company to check.
	 * @return WP_Error|null
	 */
	private function validate_company( Company $company ): ?WP_Error {
		$company->name = trim( $company->name );

		if ( '' === $company->name ) {
			return new WP_Error( 'ofbcore_company_name_required', __( 'A company needs a name.', 'wpfy-b2b-wholesale' ) );
		}

		if ( ! array_key_exists( $company->status, Company::statuses() ) ) {
			return new WP_Error( 'ofbcore_company_status_invalid', __( 'That is not a status a company can have.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $company->credit_limit < 0 || $company->credit_used < 0 ) {
			return new WP_Error( 'ofbcore_company_credit_invalid', __( 'Credit figures cannot be negative.', 'wpfy-b2b-wholesale' ) );
		}

		return null;
	}
}
