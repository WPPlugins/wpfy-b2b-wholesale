<?php
/**
 * Serving a catalogue document.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * The only way a document reaches a browser.
 *
 * The product page decides whether to draw a link or a lock, but that decision
 * is cosmetic: a URL that has been seen once can be pasted anywhere, and a link
 * merely omitted from a page is not a gate. This route asks the same question
 * again, on every request, and is what actually stops the file.
 *
 * No nonce. A datasheet link is meant to be bookmarkable and shareable with a
 * colleague at the same account, and a nonce would expire in a day and turn
 * every saved link into a mystery failure. Nonces defend against a request the
 * visitor did not intend to make; downloading a datasheet is not that. What
 * defends this is the entitlement check, which runs whoever is asking and
 * however they arrived.
 */
final class Downloads {

	/**
	 * Query argument that requests a document.
	 */
	public const ARG = 'ofbcore-document';

	/**
	 * Constructor.
	 *
	 * @param CatalogModule $module Catalog module.
	 */
	public function __construct( private readonly CatalogModule $module ) {
	}

	/**
	 * Wire the route.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 1 );
	}

	/**
	 * The URL that serves a document.
	 *
	 * @param int      $product_id Product id.
	 * @param Document $document   The document.
	 * @return string
	 */
	public function url( int $product_id, Document $document ): string {
		return add_query_arg(
			array(
				self::ARG => rawurlencode( $document->id ),
				'product' => $product_id,
			),
			home_url( '/' )
		);
	}

	/**
	 * Serve a document, if this request is asking for one.
	 *
	 * @return void
	 */
	public function maybe_serve(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A shareable download link, deliberately not nonced; see the class docblock. Entitlement is checked below on every request.
		if ( ! isset( $_GET[ self::ARG ] ) ) {
			return;
		}

		$id         = sanitize_text_field( wp_unslash( (string) $_GET[ self::ARG ] ) );
		$product_id = isset( $_GET['product'] ) ? absint( wp_unslash( $_GET['product'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $id || $product_id <= 0 ) {
			$this->refuse();
		}

		if ( ! $this->module->gate()->can_view_product( $product_id ) ) {
			$this->refuse();
		}

		$document = $this->module->documents()->find( $product_id, $id );

		if ( null === $document ) {
			$this->refuse();
		}

		if ( ! $this->module->gate()->allows( $document ) ) {
			/**
			 * Fires when a document download is refused.
			 *
			 * @since 0.9.0
			 *
			 * @param Document $document   The document.
			 * @param int      $product_id Product id.
			 * @param int      $user_id    Who asked, or 0 for a guest.
			 */
			do_action( 'ofbcore_document_refused', $document, $product_id, get_current_user_id() );

			$this->refuse( $this->module->gate()->reason( $document ) );
		}

		/**
		 * Fires when a document is about to be served.
		 *
		 * @since 0.9.0
		 *
		 * @param Document $document   The document.
		 * @param int      $product_id Product id.
		 * @param int      $user_id    Who asked.
		 */
		do_action( 'ofbcore_before_document_served', $document, $product_id, get_current_user_id() );

		$this->module->files()->send(
			$document->file,
			$document->filename,
			$document->type,
			$this->module->opens_inline()
		);
	}

	/**
	 * Refuse, saying as little as possible about what exists.
	 *
	 * The same answer whether the document is missing, the product is not
	 * published, or the visitor simply may not have it — otherwise the
	 * difference between the replies maps out a shop's gated catalogue.
	 *
	 * @param string $message Message to show.
	 * @return never
	 */
	private function refuse( string $message = '' ): void {
		wp_die(
			esc_html( '' !== $message ? $message : __( 'That document is not available.', 'wpfy-b2b-wholesale' ) ),
			esc_html__( 'Not available', 'wpfy-b2b-wholesale' ),
			array( 'response' => 403 )
		);
	}
}
