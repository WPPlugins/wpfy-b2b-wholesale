<?php
/**
 * Bulk order CSV import.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\BulkOrder\Csv;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a customer's order sheet into rows for the pad.
 *
 * Parsing only. Nothing here decides whether a SKU exists or where a line
 * should go — that is {@see \OFB\Core\BulkOrder\LineResolver}'s job, and it is
 * the same job whether the row was typed or uploaded. Keeping the file reader
 * ignorant of products is what stops the two paths drifting apart.
 *
 * What it does own is being forgiving about shape. A purchasing department
 * exports from whatever system it has, so the header may say `part_number` or
 * `Item Code`, the quantity column may say `Qty`, and the file may well arrive
 * with a byte-order mark and Windows line endings on it.
 */
final class OrderImporter {

	/**
	 * Columns the template writes.
	 *
	 * @var string[]
	 */
	public const COLUMNS = array( 'sku', 'quantity' );

	/**
	 * Header labels accepted for each column.
	 *
	 * The keys are what the rest of the class works in; the values are what
	 * real files call them.
	 *
	 * @var array<string, string[]>
	 */
	private const ALIASES = array(
		'sku'      => array( 'sku', 'part', 'part_no', 'part_number', 'partnumber', 'item', 'item_code', 'itemcode', 'code', 'product', 'product_code', 'reference', 'ref' ),
		'quantity' => array( 'quantity', 'qty', 'qnty', 'amount', 'units', 'count', 'order_qty', 'quantity_required' ),
	);

	/**
	 * Rows read, as SKU and quantity only.
	 *
	 * @var array<int, array{sku: string, qty: int, line: int}>
	 */
	private array $rows = array();

	/**
	 * Rows the parser itself threw out, as line number => reason.
	 *
	 * @var array<int, string>
	 */
	private array $rejected = array();

	/**
	 * Read a file.
	 *
	 * @param string $path     Absolute path to the uploaded file.
	 * @param int    $max_rows Most rows to accept; 0 for no limit.
	 * @return array{rows: array<int, array{sku: string, qty: int, line: int}>, rejected: array<int, string>, total: int}|WP_Error
	 */
	public function parse( string $path, int $max_rows = 0 ): array|WP_Error {
		$this->rows     = array();
		$this->rejected = array();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a possibly large upload; WP_Filesystem reads whole files into memory.
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return new WP_Error( 'ofbcore_csv_unreadable', __( 'That file could not be opened.', 'wpfy-b2b-wholesale' ) );
		}

		$header = fgetcsv( $handle, 0, ',', '"', '\\' );
		$map    = $this->map_header( is_array( $header ) ? $header : array() );

		if ( ! isset( $map['sku'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Matching the fopen above.
			fclose( $handle );

			return new WP_Error(
				'ofbcore_csv_header',
				__( 'The first row of that file does not name a part-number column. Download the template and start from that.', 'wpfy-b2b-wholesale' )
			);
		}

		$line    = 1;
		$total   = 0;
		$stopped = false;

		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading the next row is the loop's condition; that is the idiom for streaming a file.
		while ( false !== ( $row = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) {
			++$line;

			if ( array() === array_filter( array_map( 'trim', array_map( 'strval', $row ) ) ) ) {
				continue;
			}

			++$total;

			if ( $max_rows > 0 && count( $this->rows ) >= $max_rows ) {
				$stopped = true;

				break;
			}

			$this->handle_row( $row, $map, $line );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Matching the fopen above.
		fclose( $handle );

		if ( $stopped ) {
			$this->rejected[ $line ] = sprintf(
				/* translators: %s: the largest number of rows accepted. */
				__( 'Stopped here — this pad takes %s rows at a time. Split the file and send the rest after.', 'wpfy-b2b-wholesale' ),
				number_format_i18n( $max_rows )
			);
		}

		/**
		 * Filters the rows read from an uploaded order file.
		 *
		 * @since 0.6.0
		 *
		 * @param array<int, array{sku: string, qty: int, line: int}> $rows     Rows read.
		 * @param array<int, string>                                  $rejected Rejections, line number => reason.
		 */
		$this->rows = (array) apply_filters( 'ofbcore_bulk_csv_rows', $this->rows, $this->rejected );

		return array(
			'rows'     => $this->rows,
			'rejected' => $this->rejected,
			'total'    => $total,
		);
	}

	/**
	 * Read one row.
	 *
	 * @param array<int, mixed>  $row  Raw row.
	 * @param array<string, int> $map  Column name => position.
	 * @param int                $line Line number.
	 * @return void
	 */
	private function handle_row( array $row, array $map, int $line ): void {
		$sku = sanitize_text_field( trim( (string) ( $row[ $map['sku'] ] ?? '' ) ) );

		if ( '' === $sku ) {
			$this->rejected[ $line ] = __( 'No part number in this row.', 'wpfy-b2b-wholesale' );

			return;
		}

		// A quantity column is optional; a sheet that is just a list of parts
		// is a perfectly reasonable thing to be sent, and one of each is the
		// only sensible reading of it.
		$raw = isset( $map['quantity'] ) ? trim( (string) ( $row[ $map['quantity'] ] ?? '' ) ) : '1';
		$raw = '' === $raw ? '1' : $raw;

		// Thousands separators and stray units are what exports actually
		// contain: "1,200" and "500 ea" both mean a number.
		$cleaned = str_replace( array( ',', ' ' ), '', $raw );

		if ( ! is_numeric( $cleaned ) ) {
			$this->rejected[ $line ] = sprintf(
				/* translators: %s: whatever was in the quantity column. */
				__( '“%s” is not a quantity.', 'wpfy-b2b-wholesale' ),
				$raw
			);

			return;
		}

		$qty = (float) $cleaned;

		if ( $qty < 1 || floor( $qty ) !== $qty ) {
			$this->rejected[ $line ] = sprintf(
				/* translators: %s: whatever was in the quantity column. */
				__( '“%s” is not a whole quantity of one or more.', 'wpfy-b2b-wholesale' ),
				$raw
			);

			return;
		}

		$this->rows[] = array(
			'sku'  => $sku,
			'qty'  => (int) $qty,
			'line' => $line,
		);
	}

	/**
	 * Match the file's header row to the columns we understand.
	 *
	 * @param array<int, mixed> $header Header row.
	 * @return array<string, int> Column name => position.
	 */
	private function map_header( array $header ): array {
		$map = array();

		foreach ( $header as $position => $label ) {
			$key = $this->normalise( (string) $label );

			foreach ( self::ALIASES as $column => $aliases ) {
				if ( isset( $map[ $column ] ) || ! in_array( $key, $aliases, true ) ) {
					continue;
				}

				$map[ $column ] = (int) $position;
			}
		}

		return $map;
	}

	/**
	 * Reduce a header label to something comparable.
	 *
	 * Strips the byte-order mark Excel writes on a UTF-8 export, which
	 * otherwise makes the very first column — always the SKU — the one column
	 * that fails to match.
	 *
	 * @param string $label Header label.
	 * @return string
	 */
	private function normalise( string $label ): string {
		$label = trim( str_replace( "\xEF\xBB\xBF", '', $label ) );

		return sanitize_key( str_replace( array( ' ', '-', '.', '/' ), '_', $label ) );
	}

	/**
	 * The template file's contents.
	 *
	 * @return string
	 */
	public static function template(): string {
		$rows = array(
			self::COLUMNS,
			array( 'WIDGET-01', '25' ),
			array( 'WIDGET-02', '100' ),
			array( 'FASTENER-M8', '1000' ),
		);

		$out = '';

		foreach ( $rows as $row ) {
			$out .= implode( ',', array_map( array( self::class, 'escape' ), $row ) ) . "\r\n";
		}

		return $out;
	}

	/**
	 * Quote one CSV field.
	 *
	 * @param string $value Field value.
	 * @return string
	 */
	private static function escape( string $value ): string {
		return '"' . str_replace( '"', '""', $value ) . '"';
	}
}
