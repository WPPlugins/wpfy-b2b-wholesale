<?php
/**
 * Catalog access gating module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Catalog;

use OFB\Core\Accounts\AccountsModule;
use OFB\Core\Catalog\Admin\ProductDocuments;
use OFB\Core\Catalog\Frontend\DocumentList;
use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Contracts\ProvidesAssets;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\Pricing\PricingModule;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;
use OFB\Core\Support\Logger;
use OFB\Core\Support\PrivateFiles;
use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Datasheets and spec sheets, given only to the people entitled to them.
 *
 * Trade catalogues are full of documents that are not for everyone: a price
 * list, an OEM installation guide, a certificate of conformity that competitors
 * would rather like a copy of. WooCommerce has no notion of this — its
 * "downloadable" products are things a customer buys, unlocked by an order,
 * which is a different question from "who is this person".
 *
 * The gate is not the missing link on the page. It is the download route, which
 * asks again on every request. A link merely omitted from a page is not a gate,
 * because the URL is shareable by anyone who saw it once, and a file in the
 * media library is not gated at all.
 */
final class CatalogModule extends AbstractModule implements ProvidesSettings, ProvidesAssets {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'catalog';

	/**
	 * Where the files live, under `uploads/`.
	 */
	private const FOLDER = 'ofb-core-documents';

	/**
	 * Document storage.
	 *
	 * @var PrivateFiles|null
	 */
	private ?PrivateFiles $files = null;

	/**
	 * The document library.
	 *
	 * @var DocumentLibrary|null
	 */
	private ?DocumentLibrary $documents = null;

	/**
	 * The access gate.
	 *
	 * @var AccessGate|null
	 */
	private ?AccessGate $gate = null;

	/**
	 * The download route.
	 *
	 * @var Downloads|null
	 */
	private ?Downloads $downloads = null;

	/**
	 * The front-end panel.
	 *
	 * @var DocumentList|null
	 */
	private ?DocumentList $list = null;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return __( 'Catalogue documents', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Datasheets and spec sheets on a product, each given only to the people entitled to it — anyone, signed-in customers, approved accounts, or named price tiers.', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Nothing hard. A store with no companies can still gate a datasheet to
	 * signed-in customers; tier gating simply has no tiers to offer.
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'ofbcore_settings_defaults', array( $this, 'settings_defaults' ) );

		$this->downloads()->register();
		$this->list()->register();

		if ( is_admin() ) {
			( new ProductDocuments( $this ) )->register();
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function assets(): array {
		return array(
			'styles' => array(
				'src'     => 'css/catalog.css',
				'context' => 'frontend',
				'deps'    => array( 'ofbcore-core' ),
			),
			// Visual layer, dropped with the rest of the skin.
			'skin'   => array(
				'src'     => 'css/catalog-skin.css',
				'context' => 'frontend',
				'deps'    => array( 'ofbcore-catalog-styles', 'ofbcore-skin' ),
				'skin'    => true,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_sections(): array {
		return array(
			new Section(
				'documents',
				__( 'Documents on a product', 'wpfy-b2b-wholesale' ),
				__( 'Who may download each document is set on the document itself, on the product’s Documents tab. What is here is how the panel behaves.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'heading',
						Field::TYPE_TEXT,
						__( 'Panel heading', 'wpfy-b2b-wholesale' ),
						__( 'Shown above the list on a product page.', 'wpfy-b2b-wholesale' ),
						__( 'Documents', 'wpfy-b2b-wholesale' )
					),
					new Field(
						'show_locked',
						Field::TYPE_CHECKBOX,
						__( 'Show documents a visitor cannot download', 'wpfy-b2b-wholesale' ),
						__( 'Recommended. A locked row with "sign in to download" tells a prospect the document exists and how to get it; hiding it tells them there is nothing to have.', 'wpfy-b2b-wholesale' ),
						true
					),
					new Field(
						'inline',
						Field::TYPE_CHECKBOX,
						__( 'Open documents in the browser', 'wpfy-b2b-wholesale' ),
						__( 'Rather than downloading them. Convenient for PDFs; turn it off if you would rather people kept a copy.', 'wpfy-b2b-wholesale' ),
						false
					),
					new Field(
						'max_size',
						Field::TYPE_NUMBER,
						__( 'Largest document', 'wpfy-b2b-wholesale' ),
						__( 'Megabytes. Your server’s own upload limit still applies and may be lower.', 'wpfy-b2b-wholesale' ),
						20,
						array(),
						array(
							'min'  => 1,
							'max'  => 512,
							'step' => 1,
						)
					),
				)
			),
		);
	}

	/**
	 * Contribute this module's defaults so they resolve on the front end too.
	 *
	 * @param array<string, mixed> $defaults Existing defaults.
	 * @return array<string, mixed>
	 */
	public function settings_defaults( array $defaults ): array {
		$defaults[ self::ID ] = array_merge(
			array(
				'heading'     => __( 'Documents', 'wpfy-b2b-wholesale' ),
				'show_locked' => true,
				'inline'      => false,
				'max_size'    => 20,
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * The panel heading.
	 *
	 * @return string
	 */
	public function heading(): string {
		$heading = trim( (string) $this->setting( 'heading', '' ) );

		return '' !== $heading ? $heading : __( 'Documents', 'wpfy-b2b-wholesale' );
	}

	/**
	 * Whether locked documents are listed rather than hidden.
	 *
	 * @return bool
	 */
	public function shows_locked(): bool {
		return (bool) $this->setting( 'show_locked', true );
	}

	/**
	 * Whether documents open in the browser.
	 *
	 * @return bool
	 */
	public function opens_inline(): bool {
		return (bool) $this->setting( 'inline', false );
	}

	/**
	 * The largest document accepted, in bytes.
	 *
	 * @return int
	 */
	public function max_size(): int {
		$megabytes = max( 1, (int) $this->setting( 'max_size', 20 ) );

		/**
		 * Filters the largest catalogue document accepted, in bytes.
		 *
		 * @since 0.9.0
		 *
		 * @param int $bytes Maximum size.
		 */
		return (int) apply_filters( 'ofbcore_document_max_size', $megabytes * MB_IN_BYTES );
	}

	/**
	 * Where the panel sits under a product.
	 *
	 * @return int
	 */
	public function position(): int {
		/**
		 * Filters the hook priority the documents panel renders at.
		 *
		 * WooCommerce puts the tabs at 10 and related products at 20; 15 lands
		 * between them.
		 *
		 * @since 0.9.0
		 *
		 * @param int $priority Hook priority.
		 */
		return (int) apply_filters( 'ofbcore_documents_position', 15 );
	}

	/**
	 * File types a document may be.
	 *
	 * @return array<string, string> Extension pattern => mime type.
	 */
	public function allowed_types(): array {
		/**
		 * Filters the file types a catalogue document may be.
		 *
		 * Anything executable is absent on purpose and should stay that way.
		 *
		 * @since 0.9.0
		 *
		 * @param array<string, string> $types Extension pattern => mime type.
		 */
		return (array) apply_filters(
			'ofbcore_document_types',
			array(
				'pdf'          => 'application/pdf',
				'jpg|jpeg|jpe' => 'image/jpeg',
				'png'          => 'image/png',
				'gif'          => 'image/gif',
				'webp'         => 'image/webp',
				'svg'          => 'image/svg+xml',
				'dxf'          => 'image/vnd.dxf',
				'dwg'          => 'image/vnd.dwg',
				'csv'          => 'text/csv',
				'txt'          => 'text/plain',
				'xls'          => 'application/vnd.ms-excel',
				'xlsx'         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
				'doc'          => 'application/msword',
				'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'ppt'          => 'application/vnd.ms-powerpoint',
				'pptx'         => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
				'zip'          => 'application/zip',
			)
		);
	}

	/**
	 * The `accept` attribute for the upload field.
	 *
	 * @return string
	 */
	public function accept_attribute(): string {
		$extensions = array();

		foreach ( array_keys( $this->allowed_types() ) as $pattern ) {
			foreach ( explode( '|', (string) $pattern ) as $extension ) {
				$extensions[] = '.' . $extension;
			}
		}

		return implode( ',', $extensions );
	}

	/**
	 * The price tiers a document may be gated to.
	 *
	 * @return array<string, string> Tier slug => label.
	 */
	public function tiers(): array {
		$pricing = $this->pricing();

		return $pricing instanceof PricingModule ? $pricing->tiers()->all() : array();
	}

	/**
	 * Document storage.
	 *
	 * @return PrivateFiles
	 */
	public function files(): PrivateFiles {
		if ( null === $this->files ) {
			$this->files = new PrivateFiles(
				self::FOLDER,
				$this->plugin()->logger(),
				static function ( string $directory ): string {
					/**
					 * Filters where catalogue documents are stored.
					 *
					 * @since 0.9.0
					 *
					 * @param string $directory Dedicated directory under the site's uploads base, with trailing slash.
					 */
					return (string) apply_filters( 'ofbcore_document_directory', $directory );
				}
			);
		}

		return $this->files;
	}

	/**
	 * The document library.
	 *
	 * @return DocumentLibrary
	 */
	public function documents(): DocumentLibrary {
		if ( null === $this->documents ) {
			$this->documents = new DocumentLibrary( $this );
		}

		return $this->documents;
	}

	/**
	 * The access gate.
	 *
	 * @return AccessGate
	 */
	public function gate(): AccessGate {
		if ( null === $this->gate ) {
			$this->gate = new AccessGate( $this );
		}

		return $this->gate;
	}

	/**
	 * The download route.
	 *
	 * @return Downloads
	 */
	public function downloads(): Downloads {
		if ( null === $this->downloads ) {
			$this->downloads = new Downloads( $this );
		}

		return $this->downloads;
	}

	/**
	 * The front-end panel.
	 *
	 * @return DocumentList
	 */
	public function list(): DocumentList {
		if ( null === $this->list ) {
			$this->list = new DocumentList( $this );
		}

		return $this->list;
	}

	/**
	 * The Accounts module, if it is active.
	 *
	 * @return AccountsModule|null
	 */
	public function accounts(): ?AccountsModule {
		$module = $this->plugin()->modules()->get( AccountsModule::ID );

		if ( ! $module instanceof AccountsModule || ! $this->plugin()->modules()->is_active( AccountsModule::ID ) ) {
			return null;
		}

		return $module;
	}

	/**
	 * The Companies module, if it is active.
	 *
	 * @return CompaniesModule|null
	 */
	public function companies(): ?CompaniesModule {
		$module = $this->plugin()->modules()->get( CompaniesModule::ID );

		if ( ! $module instanceof CompaniesModule || ! $this->plugin()->modules()->is_active( CompaniesModule::ID ) ) {
			return null;
		}

		return $module;
	}

	/**
	 * The Pricing module, if it is active.
	 *
	 * @return PricingModule|null
	 */
	public function pricing(): ?PricingModule {
		$module = $this->plugin()->modules()->get( PricingModule::ID );

		if ( ! $module instanceof PricingModule || ! $this->plugin()->modules()->is_active( PricingModule::ID ) ) {
			return null;
		}

		return $module;
	}

	/**
	 * Template loader.
	 *
	 * @return TemplateLoader
	 */
	public function templates(): TemplateLoader {
		return $this->plugin()->templates();
	}

	/**
	 * Logger.
	 *
	 * @return Logger
	 */
	public function logger(): Logger {
		return $this->plugin()->logger();
	}
}
