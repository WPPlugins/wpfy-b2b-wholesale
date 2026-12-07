<?php
/**
 * Registration emails.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts;

use OFB\Core\Companies\Company;
use OFB\Core\Support\Mailer;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The three messages a company registration produces, plus the one that tells
 * the shop there is something waiting.
 *
 * Every body resolves through the template loader, so a client site rewrites
 * any of them from its theme.
 */
final class AccountMailer {

	/**
	 * Constructor.
	 *
	 * @param Mailer $mailer Outgoing mail.
	 */
	public function __construct( private readonly Mailer $mailer ) {
	}

	/**
	 * Tell the applicant their registration has been received.
	 *
	 * @param Company $company The company.
	 * @param WP_User $user    The person who registered.
	 * @return bool
	 */
	public function send_received( Company $company, WP_User $user ): bool {
		return $this->dispatch(
			'received',
			$user->user_email,
			sprintf(
				/* translators: %s: site name. */
				__( 'We have received your account application for %s', 'wpfy-b2b-wholesale' ),
				$this->site_name()
			),
			'emails/registration-received.php',
			array(
				'company' => $company,
				'user'    => $user,
			)
		);
	}

	/**
	 * Tell the applicant they have been approved.
	 *
	 * @param Company $company The company.
	 * @param WP_User $user    Recipient.
	 * @return bool
	 */
	public function send_approved( Company $company, WP_User $user ): bool {
		return $this->dispatch(
			'approved',
			$user->user_email,
			sprintf(
				/* translators: %s: company name. */
				__( '%s has been approved', 'wpfy-b2b-wholesale' ),
				$company->name
			),
			'emails/registration-approved.php',
			array(
				'company'     => $company,
				'user'        => $user,
				'account_url' => $this->account_url(),
			)
		);
	}

	/**
	 * Tell the applicant they have not been approved, and why.
	 *
	 * @param Company $company The company.
	 * @param WP_User $user    Recipient.
	 * @param string  $reason  Reason given by the shop. May be empty.
	 * @return bool
	 */
	public function send_rejected( Company $company, WP_User $user, string $reason ): bool {
		return $this->dispatch(
			'rejected',
			$user->user_email,
			sprintf(
				/* translators: %s: site name. */
				__( 'About your account application for %s', 'wpfy-b2b-wholesale' ),
				$this->site_name()
			),
			'emails/registration-rejected.php',
			array(
				'company' => $company,
				'user'    => $user,
				'reason'  => $reason,
			)
		);
	}

	/**
	 * Tell the shop there is a registration waiting.
	 *
	 * Not one of the customer-facing three, but a queue nobody is told about is
	 * a queue nobody works. Switchable off in Settings.
	 *
	 * @param Company $company The company.
	 * @param WP_User $user    The applicant.
	 * @param string  $to      Address to notify.
	 * @param string  $review_url Admin URL for the pending list.
	 * @return bool
	 */
	public function send_admin_notice( Company $company, WP_User $user, string $to, string $review_url ): bool {
		return $this->dispatch(
			'admin_notice',
			$to,
			sprintf(
				/* translators: %s: company name. */
				__( 'New company registration: %s', 'wpfy-b2b-wholesale' ),
				$company->name
			),
			'emails/registration-admin-notice.php',
			array(
				'company'    => $company,
				'user'       => $user,
				'review_url' => $review_url,
			)
		);
	}

	/**
	 * Send one message, with its subject filterable.
	 *
	 * @param string              $type     Short identifier, e.g. `approved`.
	 * @param string              $to       Recipient.
	 * @param string              $subject  Default subject.
	 * @param string              $template Template path.
	 * @param array<string,mixed> $args     Template variables.
	 * @return bool
	 */
	private function dispatch( string $type, string $to, string $subject, string $template, array $args ): bool {
		/**
		 * Filters the subject line of a registration email.
		 *
		 * @since 0.3.0
		 *
		 * @param string              $subject Subject line.
		 * @param string              $type    Message type: received, approved, rejected, admin_notice.
		 * @param array<string,mixed> $args    Template variables.
		 */
		$subject = (string) apply_filters( 'ofbcore_registration_email_subject', $subject, $type, $args );

		return $this->mailer->send( $to, $subject, $template, $args, 'registration_' . $type );
	}

	/**
	 * The store's name, decoded for use in a subject line.
	 *
	 * @return string
	 */
	private function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * The customer's account page.
	 *
	 * @return string
	 */
	private function account_url(): string {
		return function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : home_url( '/' );
	}
}
