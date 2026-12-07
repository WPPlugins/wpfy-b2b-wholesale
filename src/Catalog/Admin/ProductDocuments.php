<?php
/**
 * The Documents panel on the product screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Catalog\Admin;

use OFB\Core\Catalog\CatalogModule;
use OFB\Core\Catalog\Document;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Where a shop attaches datasheets to a product and says who may read them.
 *
 * A tab on WooCommerce's own product data box, because that is where the person
 * setting it up is already standing. Nothing here is a separate screen to find.
 */
final class ProductDocuments {

	/**
	 * Nonce action for the panel's writes.
	 */
	private const NONCE = 'ofbcore_product_documents';

	/**
	 * Field the uploads arrive under.
	 */
	private const UPLOAD_FIELD = 'ofbcore_document_files';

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
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save' ) );

		// WooCommerce's product form has no enctype of its own until something
		// asks for one, and without it every upload arrives empty.
		add_action( 'post_edit_form_tag', array( $this, 'add_enctype' ) );

		add_action( 'before_delete_post', array( $this, 'purge_on_delete' ) );
	}

	/**
	 * Add the tab.
	 *
	 * @param array<string, array<string, mixed>> $tabs Existing tabs.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_tab( $tabs ): array {
		$tabs = (array) $tabs;

		$tabs['ofbcore_documents'] = array(
			'label'    => __( 'Documents', 'wpfy-b2b-wholesale' ),
			'target'   => 'ofbcore_documents_panel',
			'class'    => array(),
			'priority' => 65,
		);

		return $tabs;
	}

	/**
	 * Let the product form carry files.
	 *
	 * @return void
	 */
	public function add_enctype(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( $screen instanceof \WP_Screen && 'product' === $screen->post_type ) {
			echo ' enctype="multipart/form-data"';
		}
	}

	/**
	 * Render the panel.
	 *
	 * @return void
	 */
	public function render_panel(): void {
		global $post;

		$product_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$documents  = $this->module->documents()->own( $product_id );
		$tiers      = $this->module->tiers();

		echo '<div id="ofbcore_documents_panel" class="panel woocommerce_options_panel">';

		wp_nonce_field( self::NONCE, '_ofbcore_documents_nonce' );

		printf(
			'<div class="options_group"><p style="padding:0 12px">%s</p></div>',
			esc_html__( 'Attach datasheets, spec sheets and certificates and choose who can download them.', 'wpfy-b2b-wholesale' )
		);

		if ( ! $this->module->files()->is_protected() ) {
			printf(
				'<div class="options_group"><p style="padding:0 12px" class="ofbcore-warning">%s</p></div>',
				esc_html__( 'Private uploads are unavailable. Ask your host to block direct web access to the private upload folders.', 'wpfy-b2b-wholesale' )
			);
		}

		echo '<div class="options_group ofbcore-documents">';

		if ( array() === $documents ) {
			printf( '<p style="padding:0 12px">%s</p>', esc_html__( 'No documents on this product yet.', 'wpfy-b2b-wholesale' ) );
		}

		foreach ( $documents as $index => $document ) {
			$this->render_row( $index, $document, $tiers );
		}

		echo '</div>';

		printf(
			'<div class="options_group"><p class="form-field"><label for="%1$s">%2$s</label>
			<input type="file" id="%1$s" name="%1$s[]" multiple="multiple" accept="%3$s" />
			<span class="description">%4$s</span></p></div>',
			esc_attr( self::UPLOAD_FIELD ),
			esc_html__( 'Add documents', 'wpfy-b2b-wholesale' ),
			esc_attr( $this->module->accept_attribute() ),
			esc_html(
				sprintf(
					/* translators: %s: the largest accepted file size. */
					__( 'Up to %s each. New files start locked to signed-in customers; change that below after saving.', 'wpfy-b2b-wholesale' ),
					size_format( $this->module->max_size() )
				)
			)
		);

		echo '</div>';
	}

	/**
	 * One document's row of controls.
	 *
	 * @param int                   $index    Position in the list.
	 * @param Document              $document The document.
	 * @param array<string, string> $tiers    Available price tiers.
	 * @return void
	 */
	private function render_row( int $index, Document $document, array $tiers ): void {
		$name = 'ofbcore_documents[' . $index . ']';

		echo '<div class="ofbcore-document-row" style="border-top:1px solid #eee;padding:10px 12px">';

		printf(
			'<input type="hidden" name="%1$s[id]" value="%2$s" /><input type="hidden" name="%1$s[file]" value="%3$s" />',
			esc_attr( $name ),
			esc_attr( $document->id ),
			esc_attr( $document->file )
		);

		printf(
			'<p class="form-field"><label>%1$s</label><input type="text" name="%2$s[label]" value="%3$s" class="short" />
			<span class="description">%4$s &middot; %5$s</span></p>',
			esc_html__( 'Title', 'wpfy-b2b-wholesale' ),
			esc_attr( $name ),
			esc_attr( $document->label ),
			esc_html( $document->filename ),
			esc_html( size_format( $document->size ) )
		);

		echo '<p class="form-field"><label>' . esc_html__( 'Who may download it', 'wpfy-b2b-wholesale' ) . '</label>';
		printf( '<select name="%s[gate]" class="short">', esc_attr( $name ) );

		foreach ( Document::gate_labels() as $slug => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $slug ),
				selected( $document->gate, $slug, false ),
				esc_html( $label )
			);
		}

		echo '</select></p>';

		if ( array() === $tiers ) {
			printf(
				'<p class="form-field"><span class="description">%s</span></p>',
				esc_html__( 'No price tiers are defined yet, so the tier option cannot be used. Add tiers under wpfy B2B Wholesale → Settings → Pricing.', 'wpfy-b2b-wholesale' )
			);
		} else {
			// WooCommerce's own markup for a group of boxes inside this panel:
			// a fieldset, a legend, then `ul.wc-radios`. The structure is not
			// decoration. `.woocommerce_options_panel label` styles every label
			// in the panel as that field's left-gutter label — floated, 150px
			// wide, pulled -150px into the margin — because the panel lays its
			// fields out as a hanging indent. A nested label inherits all three,
			// so a plain list of them lands one on top of another, and `float`
			// blockifies the element, which is why an inline `display` on them
			// has no effect either. The fieldset is what WooCommerce's own CSS
			// looks for to opt those labels out.
			echo '<fieldset class="form-field"><legend>' . esc_html__( 'Tiers', 'wpfy-b2b-wholesale' ) . '</legend><ul class="wc-radios">';

			foreach ( $tiers as $slug => $label ) {
				printf(
					'<li><label><input type="checkbox" name="%s[tiers][]" value="%s" %s /> %s</label></li>',
					esc_attr( $name ),
					esc_attr( $slug ),
					checked( in_array( $slug, $document->tiers, true ), true, false ),
					esc_html( $label )
				);
			}

			printf(
				'</ul><span class="description">%s</span></fieldset>',
				esc_html__( 'Only used when the gate above is set to price tiers.', 'wpfy-b2b-wholesale' )
			);
		}

		// A single box uses the other WooCommerce pattern — a short label in the
		// gutter, the box in the field area, the sentence as a description.
		// Carrying the whole sentence in the label would put it in that same
		// 150px gutter and wrap it to three lines.
		$remove_id = 'ofbcore-document-remove-' . $index;

		printf(
			'<p class="form-field"><label for="%1$s">%2$s</label><input type="checkbox" class="checkbox" id="%1$s" name="%3$s[remove]" value="1" /><span class="description">%4$s</span></p>',
			esc_attr( $remove_id ),
			esc_html__( 'Remove', 'wpfy-b2b-wholesale' ),
			esc_attr( $name ),
			esc_html__( 'Delete this document and its file when you save.', 'wpfy-b2b-wholesale' )
		);

		echo '</div>';
	}

	/**
	 * Save the panel.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function save( $product_id ): void {
		$product_id = (int) $product_id;

		// Capability first, nonce second.
		if ( ! current_user_can( 'edit_post', $product_id ) ) {
			return;
		}

		if ( ! isset( $_POST['_ofbcore_documents_nonce'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_ofbcore_documents_nonce'] ) ), self::NONCE ) ) {
			return;
		}

		$existing = $this->module->documents()->own( $product_id );
		$by_id    = array();

		foreach ( $existing as $document ) {
			$by_id[ $document->id ] = $document;
		}

		$kept = array();

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A list of rows; every field of every row is sanitised individually in the loop below, which the sniff cannot follow.
		$rows = isset( $_POST['ofbcore_documents'] ) && is_array( $_POST['ofbcore_documents'] )
			? wp_unslash( $_POST['ofbcore_documents'] )
			: array();
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$id       = sanitize_text_field( (string) ( $row['id'] ?? '' ) );
			$document = $by_id[ $id ] ?? null;

			// Only a document already on this product can be edited. A row
			// naming an id from somewhere else is simply ignored, so a crafted
			// post cannot attach another product's file to this one.
			if ( ! $document instanceof Document ) {
				continue;
			}

			if ( ! empty( $row['remove'] ) ) {
				$this->module->documents()->delete_file( $document );

				continue;
			}

			$document->label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			$gate            = sanitize_key( (string) ( $row['gate'] ?? Document::LOGGED_IN ) );
			$document->gate  = in_array( $gate, Document::gates(), true ) ? $gate : Document::LOGGED_IN;

			$tiers           = isset( $row['tiers'] ) && is_array( $row['tiers'] ) ? $row['tiers'] : array();
			$allowed         = array_keys( $this->module->tiers() );
			$document->tiers = array_values(
				array_intersect( array_map( 'sanitize_key', array_map( 'strval', $tiers ) ), $allowed )
			);

			$kept[] = $document;
		}

		foreach ( $this->collect_uploads() as $uploaded ) {
			$kept[] = $uploaded;
		}

		$this->module->documents()->save( $product_id, $kept );
	}

	/**
	 * Take whatever files were attached to this save.
	 *
	 * @return Document[]
	 */
	private function collect_uploads(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by save(), the only caller.
		if ( empty( $_FILES[ self::UPLOAD_FIELD ] ) || ! isset( $_FILES[ self::UPLOAD_FIELD ]['name'] ) || ! is_array( $_FILES[ self::UPLOAD_FIELD ]['name'] ) ) {
			return array();
		}

		$files = $_FILES[ self::UPLOAD_FIELD ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitised in PrivateFiles::store().
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$added = array();

		foreach ( array_keys( $files['name'] ) as $index ) {
			if ( '' === (string) $files['name'][ $index ] ) {
				continue;
			}

			$document = $this->module->documents()->accept_upload(
				array(
					'name'     => sanitize_file_name( wp_unslash( (string) $files['name'][ $index ] ) ),
					'tmp_name' => sanitize_text_field( wp_unslash( (string) $files['tmp_name'][ $index ] ) ),
					'size'     => (int) $files['size'][ $index ],
				)
			);

			if ( $document instanceof WP_Error ) {
				$this->module->logger()->warning(
					'Product document rejected.',
					array( 'reason' => $document->get_error_message() )
				);

				continue;
			}

			$added[] = $document;
		}

		return $added;
	}

	/**
	 * Delete a product's documents when the product itself goes.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function purge_on_delete( $post_id ): void {
		$post_id = (int) $post_id;

		if ( in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			$this->module->documents()->purge( $post_id );
		}
	}
}
