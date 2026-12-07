<?php
/**
 * Documents on the product page.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Catalog\Frontend;

use OFB\Core\Catalog\CatalogModule;
use OFB\Core\Catalog\Document;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * The documents panel a customer sees under a product.
 *
 * A locked document is **shown, not hidden**, and this is the whole design
 * decision of the phase. Somebody reading about a product and finding "Full
 * datasheet — sign in to your trade account to download this" learns two useful
 * things: that the datasheet exists, and how to get it. Hiding the row instead
 * tells them the shop has no datasheet, which is both untrue and the end of the
 * conversation.
 *
 * A shop that would rather hide them entirely can, with one setting — but it is
 * not the default, because a locked door with a sign on it beats a blank wall.
 */
final class DocumentList {

	/**
	 * Constructor.
	 *
	 * @param CatalogModule $module Catalog module.
	 */
	public function __construct( private readonly CatalogModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_after_single_product_summary', array( $this, 'render' ), $this->module->position() );

		add_shortcode( 'ofbcore_product_documents', array( $this, 'shortcode' ) );
	}

	/**
	 * Render the panel for the product being viewed.
	 *
	 * @return void
	 */
	public function render(): void {
		global $product;

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$this->render_for( (int) $product->get_id() );
	}

	/**
	 * The panel as a shortcode, for a theme that wants it elsewhere.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array( 'product' => 0 ),
			is_array( $atts ) ? $atts : array(),
			'ofbcore_product_documents'
		);

		$product_id = (int) $atts['product'];

		if ( $product_id <= 0 ) {
			global $product;

			$product_id = $product instanceof WC_Product ? (int) $product->get_id() : 0;
		}

		ob_start();

		$this->render_for( $product_id );

		return (string) ob_get_clean();
	}

	/**
	 * Render the panel for a product.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	private function render_for( int $product_id ): void {
		$gate = $this->module->gate();
		if ( $product_id <= 0 || ! $gate->can_view_product( $product_id ) ) {
			return;
		}

		$downloads = $this->module->downloads();
		$rows      = array();

		foreach ( $this->module->documents()->for_product( $product_id ) as $document ) {
			$allowed = $gate->allows( $document );

			// A shop that has chosen to hide what a visitor cannot have gets a
			// list with nothing in it rather than a list of locks.
			if ( ! $allowed && ! $this->module->shows_locked() ) {
				continue;
			}

			$rows[] = array(
				'document' => $document,
				'allowed'  => $allowed,
				'url'      => $allowed ? $downloads->url( $product_id, $document ) : '',
				'reason'   => $allowed ? '' : $gate->reason( $document ),
			);
		}

		if ( array() === $rows ) {
			return;
		}

		$this->module->templates()->render(
			'catalog/documents.php',
			array(
				'rows'       => $rows,
				'product_id' => $product_id,
				'heading'    => $this->module->heading(),
				'login_url'  => $this->login_url(),
				'logged_in'  => is_user_logged_in(),
				'has_locked' => (bool) array_filter( $rows, static fn( array $row ): bool => ! $row['allowed'] ),
			)
		);
	}

	/**
	 * Where a visitor signs in, coming back here afterwards.
	 *
	 * @return string
	 */
	private function login_url(): string {
		$account = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url();

		$current = is_singular() ? get_permalink() : '';

		// Sent back to the product they were reading. A sign-in that lands on a
		// dashboard leaves them to find their way back to the datasheet, which
		// plenty of people simply will not do.
		return is_string( $current ) && '' !== $current
			? add_query_arg( 'redirect_to', rawurlencode( $current ), $account )
			: (string) $account;
	}

	/**
	 * Whether a product has any documents worth a panel.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public function has_documents( int $product_id ): bool {
		return array() !== $this->module->documents()->for_product( $product_id );
	}

	/**
	 * How many of a product's documents a visitor may actually have.
	 *
	 * @param int $product_id Product id.
	 * @return int
	 */
	public function available_count( int $product_id ): int {
		return count( $this->module->documents()->visible_to( $product_id ) );
	}

	/**
	 * A document's kind, for an icon or a label.
	 *
	 * @param Document $document The document.
	 * @return string
	 */
	public static function extension( Document $document ): string {
		$parts = explode( '.', $document->filename );

		return strtoupper( (string) end( $parts ) );
	}
}
