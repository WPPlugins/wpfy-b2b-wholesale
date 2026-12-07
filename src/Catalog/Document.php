<?php
/**
 * A document attached to a product.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * A datasheet, a spec sheet, a certificate, an installation guide.
 *
 * Not a WooCommerce downloadable product: those are things a customer *buys*,
 * unlocked by an order. These are things a customer *reads before* buying, and
 * whether they may read one depends on who they are rather than on what they
 * have bought.
 */
final class Document {

	/**
	 * Anyone, signed in or not.
	 */
	public const OPEN = 'open';

	/**
	 * Any signed-in customer.
	 */
	public const LOGGED_IN = 'logged_in';

	/**
	 * Signed in, and approved to trade.
	 */
	public const APPROVED = 'approved';

	/**
	 * Signed in, and on one of the named price tiers.
	 */
	public const TIER = 'tier';

	/**
	 * Stable identifier, so a link survives the list being reordered.
	 *
	 * @var string
	 */
	public string $id = '';

	/**
	 * The stored filename, which is random and tells nobody anything.
	 *
	 * @var string
	 */
	public string $file = '';

	/**
	 * The filename the customer uploaded, and downloads it under.
	 *
	 * @var string
	 */
	public string $filename = '';

	/**
	 * What it is called on the product page.
	 *
	 * @var string
	 */
	public string $label = '';

	/**
	 * Mime type.
	 *
	 * @var string
	 */
	public string $type = '';

	/**
	 * Size in bytes.
	 *
	 * @var int
	 */
	public int $size = 0;

	/**
	 * Who may have it.
	 *
	 * @var string
	 */
	public string $gate = self::LOGGED_IN;

	/**
	 * Price tiers that may have it, when the gate is {@see TIER}.
	 *
	 * @var string[]
	 */
	public array $tiers = array();

	/**
	 * Build from stored data.
	 *
	 * @param array<string, mixed> $row Stored row.
	 * @return self
	 */
	public static function from_array( array $row ): self {
		$document = new self();

		$document->id       = (string) ( $row['id'] ?? '' );
		$document->file     = (string) ( $row['file'] ?? '' );
		$document->filename = (string) ( $row['filename'] ?? '' );
		$document->label    = (string) ( $row['label'] ?? '' );
		$document->type     = (string) ( $row['type'] ?? '' );
		$document->size     = (int) ( $row['size'] ?? 0 );
		$document->gate     = (string) ( $row['gate'] ?? self::LOGGED_IN );
		$document->tiers    = array_values( array_filter( array_map( 'strval', (array) ( $row['tiers'] ?? array() ) ) ) );

		if ( ! in_array( $document->gate, self::gates(), true ) ) {
			// An unrecognised gate is treated as the strictest thing it could
			// have meant. Falling back to "open" would turn a typo, or a
			// setting removed by a later version, into a public document.
			$document->gate = self::APPROVED;
		}

		return $document;
	}

	/**
	 * Convert to stored data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'       => $this->id,
			'file'     => $this->file,
			'filename' => $this->filename,
			'label'    => $this->label,
			'type'     => $this->type,
			'size'     => $this->size,
			'gate'     => $this->gate,
			'tiers'    => array_values( $this->tiers ),
		);
	}

	/**
	 * What it is called, falling back to its filename.
	 *
	 * @return string
	 */
	public function title(): string {
		return '' !== trim( $this->label ) ? $this->label : $this->filename;
	}

	/**
	 * Whether anyone at all may have it.
	 *
	 * @return bool
	 */
	public function is_open(): bool {
		return self::OPEN === $this->gate;
	}

	/**
	 * The gate identifiers.
	 *
	 * @return string[]
	 */
	public static function gates(): array {
		return array( self::OPEN, self::LOGGED_IN, self::APPROVED, self::TIER );
	}

	/**
	 * The gates, labelled for an admin screen.
	 *
	 * @return array<string, string>
	 */
	public static function gate_labels(): array {
		/**
		 * Filters the gate options a document may be given.
		 *
		 * Adding one here also needs teaching {@see AccessGate::allows()} what
		 * it means, or it will fall through to the strictest answer.
		 *
		 * @since 0.9.0
		 *
		 * @param array<string, string> $gates Gate slug => label.
		 */
		return (array) apply_filters(
			'ofbcore_document_gates',
			array(
				self::OPEN      => __( 'Anyone', 'wpfy-b2b-wholesale' ),
				self::LOGGED_IN => __( 'Signed-in customers', 'wpfy-b2b-wholesale' ),
				self::APPROVED  => __( 'Approved trade accounts', 'wpfy-b2b-wholesale' ),
				self::TIER      => __( 'Only these price tiers', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * This document's gate, in words.
	 *
	 * @return string
	 */
	public function gate_label(): string {
		return self::gate_labels()[ $this->gate ] ?? $this->gate;
	}
}
