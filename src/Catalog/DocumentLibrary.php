<?php
/**
 * Reading and writing a product's documents.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Catalog;

use OFB\Core\Support\PrivateFiles;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A product's documents, stored on the product.
 *
 * Post meta rather than a table: documents belong to one product, there are a
 * handful of them, they are only ever read alongside the product itself, and
 * they are edited on the product screen. A table would buy nothing and cost a
 * migration.
 *
 * Files themselves never go in the media library. See {@see PrivateFiles} for
 * why — in short, a gated document in a public uploads directory is not gated.
 */
final class DocumentLibrary {

	/**
	 * Post meta the document list lives under.
	 */
	public const META = '_ofbcore_documents';

	/**
	 * Constructor.
	 *
	 * @param CatalogModule $module Catalog module.
	 */
	public function __construct( private readonly CatalogModule $module ) {
	}

	/**
	 * The documents stored on a product itself, inheriting nothing.
	 *
	 * Kept separate from {@see for_product()} and it matters: anything that
	 * *writes* — the editor, the delete-with-the-product cleanup — must see
	 * only what this product owns. Purging a variation through the inheriting
	 * reader would delete the parent's files out from under every other
	 * variation.
	 *
	 * @param int $product_id Product id.
	 * @return Document[]
	 */
	public function own( int $product_id ): array {
		if ( $product_id <= 0 ) {
			return array();
		}

		$stored = get_post_meta( $product_id, self::META, true );
		$rows   = is_array( $stored ) ? $stored : array();

		$documents = array();

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$documents[] = Document::from_array( $row );
			}
		}

		return $documents;
	}

	/**
	 * Every document that applies to a product, inherited ones included.
	 *
	 * @param int $product_id Product id.
	 * @return Document[]
	 */
	public function for_product( int $product_id ): array {
		$documents = $this->own( $product_id );

		// A variation shows its parent's documents: a datasheet describes the
		// product, and repeating it on forty variations would be a filing job
		// nobody would keep up with.
		if ( array() === $documents && $product_id > 0 ) {
			$parent = (int) wp_get_post_parent_id( $product_id );

			if ( $parent > 0 && 'product' === get_post_type( $parent ) ) {
				$documents = $this->own( $parent );
			}
		}

		/**
		 * Filters the documents attached to a product.
		 *
		 * @since 0.9.0
		 *
		 * @param Document[] $documents  The documents.
		 * @param int        $product_id Product id.
		 */
		return (array) apply_filters( 'ofbcore_product_documents', $documents, $product_id );
	}

	/**
	 * The documents on a product this visitor may actually have.
	 *
	 * @param int $product_id Product id.
	 * @param int $user_id    User id. Defaults to the current user.
	 * @return Document[]
	 */
	public function visible_to( int $product_id, int $user_id = 0 ): array {
		$gate = $this->module->gate();

		return array_values(
			array_filter(
				$this->for_product( $product_id ),
				static fn( Document $document ): bool => $gate->allows( $document, $user_id )
			)
		);
	}

	/**
	 * One document, by its id.
	 *
	 * @param int    $product_id Product id.
	 * @param string $id         Document id.
	 * @return Document|null
	 */
	public function find( int $product_id, string $id ): ?Document {
		foreach ( $this->for_product( $product_id ) as $document ) {
			if ( $document->id === $id ) {
				return $document;
			}
		}

		return null;
	}

	/**
	 * Replace a product's whole document list.
	 *
	 * @param int        $product_id Product id.
	 * @param Document[] $documents  The documents.
	 * @return void
	 */
	public function save( int $product_id, array $documents ): void {
		if ( $product_id <= 0 ) {
			return;
		}

		$rows = array();

		foreach ( $documents as $document ) {
			if ( $document instanceof Document && '' !== $document->file ) {
				$rows[] = $document->to_array();
			}
		}

		if ( array() === $rows ) {
			delete_post_meta( $product_id, self::META );
		} else {
			update_post_meta( $product_id, self::META, $rows );
		}

		/**
		 * Fires after a product's documents have been written.
		 *
		 * @since 0.9.0
		 *
		 * @param int        $product_id Product id.
		 * @param Document[] $documents  The documents.
		 */
		do_action( 'ofbcore_after_documents_saved', $product_id, $documents );
	}

	/**
	 * Take an uploaded file and turn it into a document.
	 *
	 * @param array<string, mixed> $file One entry of `$_FILES`, already unslashed.
	 * @return Document|WP_Error
	 */
	public function accept_upload( array $file ): Document|WP_Error {
		$stored = $this->module->files()->store(
			$file,
			$this->module->allowed_types(),
			$this->module->max_size()
		);

		if ( $stored instanceof WP_Error ) {
			return $stored;
		}

		$document = new Document();

		$document->id       = wp_generate_password( 12, false, false );
		$document->file     = (string) $stored['file'];
		$document->filename = (string) $stored['name'];
		$document->label    = (string) preg_replace( '/\.[A-Za-z0-9]+$/', '', (string) $stored['name'] );
		$document->type     = (string) $stored['type'];
		$document->size     = (int) $stored['size'];

		return $document;
	}

	/**
	 * Delete a document's file, having removed it from a product.
	 *
	 * Only ever called for a document that is going away. The file is shared
	 * with nothing — every upload gets its own stored copy — so removing it
	 * cannot orphan another product's link.
	 *
	 * @param Document $document The document.
	 * @return void
	 */
	public function delete_file( Document $document ): void {
		if ( '' !== $document->file ) {
			$this->module->files()->delete( $document->file );
		}
	}

	/**
	 * Remove everything belonging to a product that has been deleted.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function purge( int $product_id ): void {
		// `own()`, never `for_product()`: a variation inherits its parent's
		// documents for display, and purging through the inheriting reader
		// would delete the parent's files when a single variation went.
		foreach ( $this->own( $product_id ) as $document ) {
			$this->delete_file( $document );
		}

		delete_post_meta( $product_id, self::META );
	}
}
