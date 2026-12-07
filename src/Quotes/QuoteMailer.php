<?php
/**
 * Quote emails.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use OFB\Core\Support\Mailer;

defined( 'ABSPATH' ) || exit;

/**
 * The messages a quote produces.
 *
 * The one that matters most is the first: a guest gets a link that opens their
 * quote at any time without signing in, and if that email does not arrive they
 * have no way back to it at all.
 */
final class QuoteMailer {

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 * @param Mailer       $mailer Outgoing mail.
	 */
	public function __construct(
		private readonly QuotesModule $module,
		private readonly Mailer $mailer
	) {
	}

	/**
	 * Confirm a request, and give a guest their way back in.
	 *
	 * @param Quote  $quote   The quote.
	 * @param string $raw_key The guest key, when there is one.
	 * @return bool
	 */
	public function send_received( Quote $quote, string $raw_key = '' ): bool {
		return $this->dispatch(
			'received',
			$quote->email(),
			sprintf(
				/* translators: %s: a quote reference, e.g. Q-00007. */
				__( 'We have your request for a price (%s)', 'wpfy-b2b-wholesale' ),
				$quote->reference()
			),
			'emails/quote-received.php',
			array(
				'quote'    => $quote,
				'view_url' => $this->module->quote_url( $quote, $raw_key ),
				'is_guest' => $quote->is_guest(),
			)
		);
	}

	/**
	 * Tell the shop a request is waiting.
	 *
	 * @param Quote $quote The quote.
	 * @return bool
	 */
	public function send_admin_notice( Quote $quote ): bool {
		if ( ! $this->module->notify_admin() ) {
			return false;
		}

		return $this->dispatch(
			'admin_notice',
			$this->module->admin_notification_address(),
			sprintf(
				/* translators: %s: a quote reference. */
				__( 'New quote request: %s', 'wpfy-b2b-wholesale' ),
				$quote->reference()
			),
			'emails/quote-admin-notice.php',
			array(
				'quote'      => $quote,
				'review_url' => admin_url( 'admin.php?page=' . Admin\QuoteAdmin::PAGE_SLUG . '&action=edit&quote=' . $quote->id ),
			)
		);
	}

	/**
	 * Send the priced quote.
	 *
	 * @param Quote $quote The quote.
	 * @return bool
	 */
	public function send_quoted( Quote $quote ): bool {
		return $this->dispatch(
			'quoted',
			$quote->email(),
			sprintf(
				/* translators: %s: a quote reference. */
				__( 'Your quote is ready (%s)', 'wpfy-b2b-wholesale' ),
				$quote->reference()
			),
			'emails/quote-sent.php',
			array(
				'quote'    => $quote,
				'view_url' => $this->module->quote_url( $quote ),
			)
		);
	}

	/**
	 * Tell the customer a quote has lapsed.
	 *
	 * @param Quote $quote The quote.
	 * @return bool
	 */
	public function send_expired( Quote $quote ): bool {
		return $this->dispatch(
			'expired',
			$quote->email(),
			sprintf(
				/* translators: %s: a quote reference. */
				__( 'Your quote has expired (%s)', 'wpfy-b2b-wholesale' ),
				$quote->reference()
			),
			'emails/quote-expired.php',
			array(
				'quote'    => $quote,
				'view_url' => $this->module->quote_url( $quote ),
			)
		);
	}

	/**
	 * Tell the shop the customer has decided.
	 *
	 * @param Quote  $quote    The quote.
	 * @param string $decision The status they moved it to.
	 * @return bool
	 */
	public function send_decision_notice( Quote $quote, string $decision ): bool {
		if ( ! $this->module->notify_admin() ) {
			return false;
		}

		return $this->dispatch(
			'decision',
			$this->module->admin_notification_address(),
			sprintf(
				/* translators: 1: a quote reference, 2: what the customer decided. */
				__( 'Quote %1$s was %2$s', 'wpfy-b2b-wholesale' ),
				$quote->reference(),
				strtolower( QuoteStatus::label( $decision ) )
			),
			'emails/quote-decision.php',
			array(
				'quote'      => $quote,
				'decision'   => $decision,
				'review_url' => admin_url( 'admin.php?page=' . Admin\QuoteAdmin::PAGE_SLUG . '&action=edit&quote=' . $quote->id ),
			)
		);
	}

	/**
	 * Send one message, with its subject filterable.
	 *
	 * @param string              $type     Short identifier.
	 * @param string              $to       Recipient.
	 * @param string              $subject  Default subject.
	 * @param string              $template Template path.
	 * @param array<string,mixed> $args     Template variables.
	 * @return bool
	 */
	private function dispatch( string $type, string $to, string $subject, string $template, array $args ): bool {
		/**
		 * Filters the subject line of a quote email.
		 *
		 * @since 0.5.0
		 *
		 * @param string              $subject Subject line.
		 * @param string              $type    Message type.
		 * @param array<string,mixed> $args    Template variables.
		 */
		$subject = (string) apply_filters( 'ofbcore_quote_email_subject', $subject, $type, $args );

		return $this->mailer->send( $to, $subject, $template, $args, 'quote_' . $type );
	}
}
