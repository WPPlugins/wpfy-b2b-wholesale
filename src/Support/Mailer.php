<?php
/**
 * Outgoing mail.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Support;

use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's only path to `wp_mail()`.
 *
 * Every message body is a template, so a site restyles or rewrites any of them
 * without touching PHP. Subjects go through a filter for the same reason.
 *
 * The HTML content-type filter is added immediately before the send and
 * removed immediately after: leaving it in place would quietly turn every
 * other plugin's plain-text mail on the site into HTML.
 */
final class Mailer {

	/**
	 * Constructor.
	 *
	 * @param TemplateLoader $templates Template loader.
	 * @param Logger         $logger    Logger.
	 */
	public function __construct(
		private readonly TemplateLoader $templates,
		private readonly Logger $logger
	) {
	}

	/**
	 * Render a template and send it.
	 *
	 * @param string              $to       Recipient address.
	 * @param string              $subject  Subject line, already translated.
	 * @param string              $template Template path under `emails/`.
	 * @param array<string,mixed> $args     Template variables.
	 * @param string              $context  Short identifier for the log, e.g. `registration_approved`.
	 * @return bool Whether the mailer accepted the message.
	 */
	public function send( string $to, string $subject, string $template, array $args = array(), string $context = '' ): bool {
		$to = sanitize_email( $to );

		if ( '' === $to || ! is_email( $to ) ) {
			$this->logger->warning( 'Email not sent: no valid recipient.', array( 'context' => $context ) );

			return false;
		}

		$args = array_merge(
			array(
				'site_name' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'site_url'  => home_url( '/' ),
			),
			$args
		);

		$body = $this->templates->get( $template, $args );

		if ( '' === trim( $body ) ) {
			$this->logger->error(
				'Email not sent: the template produced nothing.',
				array(
					'template' => $template,
					'context'  => $context,
				)
			);

			return false;
		}

		$html_type = static fn(): string => 'text/html';

		add_filter( 'wp_mail_content_type', $html_type );

		$sent = wp_mail( $to, $subject, $body );

		remove_filter( 'wp_mail_content_type', $html_type );

		if ( ! $sent ) {
			$this->logger->error(
				'Email could not be sent.',
				array(
					'template' => $template,
					'context'  => $context,
				)
			);
		}

		/**
		 * Fires after OFB Core has attempted to send a message.
		 *
		 * @since 0.3.0
		 *
		 * @param bool                $sent     Whether the mailer accepted it.
		 * @param string              $to       Recipient.
		 * @param string              $template Template that was rendered.
		 * @param array<string,mixed> $args     Template variables.
		 * @param string              $context  Short identifier for the message type.
		 */
		do_action( 'ofbcore_after_mail', $sent, $to, $template, $args, $context );

		return $sent;
	}
}
