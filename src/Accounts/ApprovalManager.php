<?php
/**
 * Registration approval.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyRoles;
use OFB\Core\Companies\CompanyUser;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Approving and rejecting a company registration.
 *
 * Approval is the moment an account becomes able to spend money, so it is one
 * operation in one place: the company's status, the roles of everyone attached
 * to it, and the email all move together, or none of them do.
 */
final class ApprovalManager {

	/**
	 * Constructor.
	 *
	 * @param AccountsModule  $module    Accounts module.
	 * @param CompaniesModule $companies Companies module.
	 */
	public function __construct(
		private readonly AccountsModule $module,
		private readonly CompaniesModule $companies
	) {
	}

	/**
	 * Approve a company.
	 *
	 * @param int $company_id Company id.
	 * @return true|WP_Error
	 */
	public function approve( int $company_id ): bool|WP_Error {
		$company = $this->companies->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $company->is_active() ) {
			return new WP_Error( 'ofbcore_already_approved', __( 'That company is already active.', 'wpfy-b2b-wholesale' ) );
		}

		/**
		 * Fires before a company registration is approved.
		 *
		 * @since 0.3.0
		 *
		 * @param Company $company The company.
		 */
		do_action( 'ofbcore_before_registration_approved', $company );

		$company->status = Company::STATUS_ACTIVE;

		$result = $this->companies->manager()->update_company( $company );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		$released = $this->release_members( $company_id );

		$this->module->logger()->info(
			'Company registration approved.',
			array(
				'company'  => $company_id,
				'released' => $released,
			)
		);

		foreach ( $this->recipients( $company_id ) as $user ) {
			$this->module->mailer()->send_approved( $company, $user );
		}

		/**
		 * Fires after a company registration is approved.
		 *
		 * @since 0.3.0
		 *
		 * @param Company $company The company, now active.
		 */
		do_action( 'ofbcore_after_registration_approved', $company );

		return true;
	}

	/**
	 * Reject a company, recording why.
	 *
	 * The people stay attached and the record stays intact: a rejection is
	 * frequently reversed once a tax number or a trading reference turns up,
	 * and throwing the application away would mean asking for all of it again.
	 *
	 * @param int    $company_id Company id.
	 * @param string $reason     Reason to record and send. May be empty.
	 * @return true|WP_Error
	 */
	public function reject( int $company_id, string $reason ): bool|WP_Error {
		$company = $this->companies->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		$reason = trim( wp_kses_post( $reason ) );

		/**
		 * Fires before a company registration is rejected.
		 *
		 * @since 0.3.0
		 *
		 * @param Company $company The company.
		 * @param string  $reason  Reason given.
		 */
		do_action( 'ofbcore_before_registration_rejected', $company, $reason );

		$company->status      = Company::STATUS_REJECTED;
		$company->admin_notes = $this->append_note(
			$company->admin_notes,
			sprintf(
				/* translators: 1: date and time, 2: who rejected it, 3: the reason. */
				__( '[%1$s] Rejected by %2$s. Reason: %3$s', 'wpfy-b2b-wholesale' ),
				current_time( 'mysql' ),
				$this->current_user_name(),
				'' === $reason ? __( '(none given)', 'wpfy-b2b-wholesale' ) : $reason
			)
		);

		$result = $this->companies->manager()->update_company( $company );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		$this->module->logger()->info( 'Company registration rejected.', array( 'company' => $company_id ) );

		foreach ( $this->recipients( $company_id ) as $user ) {
			$this->module->mailer()->send_rejected( $company, $user, $reason );
		}

		/**
		 * Fires after a company registration is rejected.
		 *
		 * @since 0.3.0
		 *
		 * @param Company $company The company, now rejected.
		 * @param string  $reason  Reason given.
		 */
		do_action( 'ofbcore_after_registration_rejected', $company, $reason );

		return true;
	}

	/**
	 * Move every held member of a company back to a normal customer role.
	 *
	 * Only the pending role is touched. Someone the shop has deliberately made
	 * an editor, or who holds a role from another plugin, keeps it.
	 *
	 * @param int $company_id Company id.
	 * @return int Number of accounts released.
	 */
	private function release_members( int $company_id ): int {
		$released = 0;

		foreach ( $this->companies->memberships()->for_company( $company_id ) as $link ) {
			$user = $link->user();

			if ( ! $user instanceof WP_User || ! in_array( AccountsModule::PENDING_ROLE, (array) $user->roles, true ) ) {
				continue;
			}

			$this->module->release_account( $user );

			++$released;
		}

		return $released;
	}

	/**
	 * Who should hear about a decision.
	 *
	 * The owners, since they are the people who applied. Falls back to every
	 * active member if a company somehow has no owner.
	 *
	 * @param int $company_id Company id.
	 * @return WP_User[]
	 */
	private function recipients( int $company_id ): array {
		$owners  = array();
		$members = array();

		foreach ( $this->companies->memberships()->for_company( $company_id, array( 'status' => CompanyUser::STATUS_ACTIVE ) ) as $link ) {
			$user = $link->user();

			if ( ! $user instanceof WP_User ) {
				continue;
			}

			$members[] = $user;

			if ( CompanyRoles::OWNER === $link->role ) {
				$owners[] = $user;
			}
		}

		$recipients = array() !== $owners ? $owners : $members;

		/**
		 * Filters who is emailed about an approval or rejection.
		 *
		 * @since 0.3.0
		 *
		 * @param WP_User[] $recipients Recipients.
		 * @param int       $company_id Company id.
		 */
		return (array) apply_filters( 'ofbcore_registration_decision_recipients', $recipients, $company_id );
	}

	/**
	 * Append a line to a company's internal notes.
	 *
	 * @param string $existing Existing notes.
	 * @param string $line     Line to add.
	 * @return string
	 */
	private function append_note( string $existing, string $line ): string {
		$existing = trim( $existing );

		return '' === $existing ? $line : $existing . "\n" . $line;
	}

	/**
	 * A name for whoever is making the decision.
	 *
	 * @return string
	 */
	private function current_user_name(): string {
		$user = wp_get_current_user();

		return $user->exists() ? $user->display_name : __( 'the system', 'wpfy-b2b-wholesale' );
	}
}
