<?php
/**
 * Invitation email.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

use OFB\Core\Support\Mailer;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the "you have been invited to join a company" email.
 *
 * Subject and body both resolve through the template loader, so a client site
 * restyles or rewrites the message without touching PHP.
 */
final class InviteMailer {

	/**
	 * Query argument carrying an invitation token.
	 */
	public const TOKEN_ARG = 'ofbcore-invite';

	/**
	 * Constructor.
	 *
	 * @param Mailer $mailer Outgoing mail.
	 */
	public function __construct( private readonly Mailer $mailer ) {
	}

	/**
	 * The URL that accepts an invitation.
	 *
	 * @param string $token Raw invitation token.
	 * @return string
	 */
	public function accept_url( string $token ): string {
		$base = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' );

		$url = add_query_arg( self::TOKEN_ARG, rawurlencode( $token ), $base );

		/**
		 * Filters the URL that accepts a company invitation.
		 *
		 * @since 0.2.0
		 *
		 * @param string $url   Accept URL.
		 * @param string $token Raw invitation token.
		 */
		return (string) apply_filters( 'ofbcore_company_invite_url', $url, $token );
	}

	/**
	 * Send an invitation.
	 *
	 * @param CompanyUser $link    The invitation.
	 * @param Company     $company The company.
	 * @param string      $token   Raw invitation token.
	 * @return bool Whether the message was handed to the mailer.
	 */
	public function send( CompanyUser $link, Company $company, string $token ): bool {
		/**
		 * Filters how long a company invitation stays valid.
		 *
		 * Days. Read when the message is composed, so changing it does not
		 * extend invitations already sent — the number in the email and the
		 * number the acceptance checks are the same one.
		 *
		 * @since 0.2.0
		 *
		 * @param int $days How long the invitation is good for.
		 */
		$lifetime = max( 1, (int) apply_filters( 'ofbcore_company_invite_lifetime_days', 14 ) );

		$args = array(
			'company'     => $company,
			'link'        => $link,
			'accept_url'  => $this->accept_url( $token ),
			'role_label'  => CompanyRoles::label( $link->role ),
			'expiry_days' => $lifetime,
		);

		$subject = sprintf(
			/* translators: 1: company name, 2: site name. */
			__( 'You have been invited to join %1$s on %2$s', 'wpfy-b2b-wholesale' ),
			$company->name,
			wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
		);

		/**
		 * Filters the subject line of a company invitation email.
		 *
		 * @since 0.2.0
		 *
		 * @param string              $subject Subject line.
		 * @param array<string,mixed> $args    Template arguments.
		 */
		$subject = (string) apply_filters( 'ofbcore_company_invite_subject', $subject, $args );

		$sent = $this->mailer->send( $link->invite_email, $subject, 'emails/company-invite.php', $args, 'company_invite' );

		/**
		 * Fires after an invitation email has been attempted.
		 *
		 * @since 0.2.0
		 *
		 * @param bool        $sent    Whether the mailer accepted the message.
		 * @param CompanyUser $link    The invitation.
		 * @param Company     $company The company.
		 */
		do_action( 'ofbcore_after_company_invite_sent', $sent, $link, $company );

		return $sent;
	}
}
