<?php
/**
 * A very small PDF writer.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Enough PDF to put an invoice on a page, and no more.
 *
 * ## Why this exists at all
 *
 * A ground rule of this plugin is no runtime Composer dependencies: whatever it
 * ships has to coexist with whatever a client site already has, and PDF
 * libraries are exactly the kind of thing two plugins end up fighting over.
 * That rules out dompdf and TCPDF, so an invoice PDF means writing the file.
 *
 * The good news is that a text-and-rules document needs a genuinely small
 * subset of PDF: a catalogue, a page tree, one content stream per page, and the
 * two standard Helvetica faces, which every reader already has and which
 * therefore need no font embedding at all.
 *
 * ## What it deliberately does not do
 *
 * No images, no colour beyond greys, no wrapping cleverness, and — the
 * limitation worth knowing about — **no character outside Windows-1252**. The
 * standard fonts are 8-bit; showing Bengali, Chinese or Arabic would mean
 * embedding a font and building a CID mapping, which is a different project.
 * Text is transliterated where it can be and a currency symbol that will not
 * encode is replaced by its ISO code, so a Taka invoice reads "BDT 1,337.50"
 * rather than losing the symbol silently.
 *
 * A store that needs true Unicode replaces the whole renderer through
 * `ofbcore_invoice_pdf` and pulls in the library of its choice. That hook is
 * the escape hatch this class is designed around.
 *
 * Coordinates are millimetres from the **top left**, because that is how a
 * person describes a page. The conversion to PDF's bottom-left points happens
 * on the way out.
 */
final class Pdf {

	/**
	 * Points per millimetre.
	 */
	private const MM = 2.834645669;

	/**
	 * The regular face.
	 */
	public const REGULAR = 'F1';

	/**
	 * The bold face.
	 */
	public const BOLD = 'F2';

	/**
	 * Glyph widths per 1000 units for printable ASCII, Helvetica.
	 *
	 * From the standard AFM metrics. Anything outside this range is measured at
	 * {@see self::DEFAULT_WIDTH}, which is close enough for a layout that never
	 * justifies text.
	 *
	 * Provenance, because a reviewer will reasonably ask: these are the
	 * character widths published by Adobe in the Core 14 AFM files, whose own
	 * notice permits them to be "used, copied, and distributed for any purpose
	 * and without charge". They are measurements of a typeface rather than any
	 * part of the typeface itself — no font data is bundled here, and the PDF
	 * references Helvetica by name for the reader to supply.
	 *
	 * @var int[]
	 */
	// The two tables below are a metrics grid copied from the font's AFM file,
	// not a list of items. One value per line would turn 190 numbers into 190
	// lines and make a table nobody can scan, so the newline rule is lifted for
	// exactly these two constants and turned straight back on afterwards.
	// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine
	private const WIDTHS_REGULAR = array(
		278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
		556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
		1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
		667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
		333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
		556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
	);

	/**
	 * Glyph widths per 1000 units for printable ASCII, Helvetica-Bold.
	 *
	 * @var int[]
	 */
	private const WIDTHS_BOLD = array(
		278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
		556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
		975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
		667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
		333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
		611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
	);
	// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine

	/**
	 * Width assumed for a glyph with no measurement.
	 */
	private const DEFAULT_WIDTH = 556;

	/**
	 * Page width in millimetres.
	 *
	 * @var float
	 */
	private float $width;

	/**
	 * Page height in millimetres.
	 *
	 * @var float
	 */
	private float $height;

	/**
	 * Finished page content streams.
	 *
	 * @var string[]
	 */
	private array $pages = array();

	/**
	 * The page being drawn on.
	 *
	 * @var string
	 */
	private string $current = '';

	/**
	 * Constructor.
	 *
	 * @param float $width  Page width in millimetres. A4 by default.
	 * @param float $height Page height in millimetres.
	 */
	public function __construct( float $width = 210.0, float $height = 297.0 ) {
		$this->width  = $width;
		$this->height = $height;
	}

	/**
	 * Start a new page.
	 *
	 * @return void
	 */
	public function add_page(): void {
		if ( '' !== $this->current ) {
			$this->pages[] = $this->current;
		}

		$this->current = '';
	}

	/**
	 * How many pages have been started.
	 *
	 * @return int
	 */
	public function page_count(): int {
		return count( $this->pages ) + ( '' !== $this->current ? 1 : 0 );
	}

	/**
	 * Draw a line of text.
	 *
	 * @param float  $x     Millimetres from the left edge.
	 * @param float  $y     Millimetres from the top edge, to the text baseline.
	 * @param string $text  The text.
	 * @param float  $size  Point size.
	 * @param string $font  {@see self::REGULAR} or {@see self::BOLD}.
	 * @param float  $grey  0 for black, 1 for white.
	 * @return void
	 */
	public function text( float $x, float $y, string $text, float $size = 10.0, string $font = self::REGULAR, float $grey = 0.0 ): void {
		$encoded = $this->escape( $this->encode( $text ) );

		$this->current .= sprintf(
			"BT %s g /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET\n",
			$this->number( $grey ),
			self::BOLD === $font ? self::BOLD : self::REGULAR,
			$size,
			$x * self::MM,
			( $this->height - $y ) * self::MM,
			$encoded
		);
	}

	/**
	 * Draw a line of text ending at an x position rather than starting at one.
	 *
	 * What every money column on an invoice needs.
	 *
	 * @param float  $right Millimetres from the left edge to the text's right edge.
	 * @param float  $y     Millimetres from the top edge.
	 * @param string $text  The text.
	 * @param float  $size  Point size.
	 * @param string $font  Face.
	 * @param float  $grey  0 for black, 1 for white.
	 * @return void
	 */
	public function text_right( float $right, float $y, string $text, float $size = 10.0, string $font = self::REGULAR, float $grey = 0.0 ): void {
		$this->text( $right - $this->width_of( $text, $size, $font ), $y, $text, $size, $font, $grey );
	}

	/**
	 * Draw a horizontal rule.
	 *
	 * @param float $x1        Start, millimetres from the left.
	 * @param float $y         Millimetres from the top.
	 * @param float $x2        End, millimetres from the left.
	 * @param float $thickness Line width in points.
	 * @param float $grey      0 for black, 1 for white.
	 * @return void
	 */
	public function rule( float $x1, float $y, float $x2, float $thickness = 0.4, float $grey = 0.7 ): void {
		$this->current .= sprintf(
			"%s G %.2F w %.2F %.2F m %.2F %.2F l S\n",
			$this->number( $grey ),
			$thickness,
			$x1 * self::MM,
			( $this->height - $y ) * self::MM,
			$x2 * self::MM,
			( $this->height - $y ) * self::MM
		);
	}

	/**
	 * Fill a rectangle, for a table header band.
	 *
	 * @param float $x      Millimetres from the left.
	 * @param float $y      Millimetres from the top.
	 * @param float $width  Width in millimetres.
	 * @param float $height Height in millimetres.
	 * @param float $grey   0 for black, 1 for white.
	 * @return void
	 */
	public function fill( float $x, float $y, float $width, float $height, float $grey = 0.93 ): void {
		$this->current .= sprintf(
			"%s g %.2F %.2F %.2F %.2F re f\n",
			$this->number( $grey ),
			$x * self::MM,
			( $this->height - $y - $height ) * self::MM,
			$width * self::MM,
			$height * self::MM
		);
	}

	/**
	 * How wide a string will be, in millimetres.
	 *
	 * @param string $text The text.
	 * @param float  $size Point size.
	 * @param string $font Face.
	 * @return float
	 */
	public function width_of( string $text, float $size = 10.0, string $font = self::REGULAR ): float {
		$widths = self::BOLD === $font ? self::WIDTHS_BOLD : self::WIDTHS_REGULAR;
		$total  = 0;
		$string = $this->encode( $text );
		$length = strlen( $string );

		for ( $i = 0; $i < $length; $i++ ) {
			$code = ord( $string[ $i ] );

			$total += ( $code >= 32 && $code <= 126 )
				? $widths[ $code - 32 ]
				: self::DEFAULT_WIDTH;
		}

		return ( $total / 1000 ) * $size / self::MM;
	}

	/**
	 * Break a string into lines that fit a width.
	 *
	 * @param string $text  The text.
	 * @param float  $width Available width in millimetres.
	 * @param float  $size  Point size.
	 * @param string $font  Face.
	 * @return string[]
	 */
	public function wrap( string $text, float $width, float $size = 10.0, string $font = self::REGULAR ): array {
		$split = preg_split( '/\s+/', trim( $text ) );
		$words = is_array( $split ) ? $split : array();
		$lines = array();
		$line  = '';

		foreach ( $words as $word ) {
			$candidate = '' === $line ? $word : $line . ' ' . $word;

			if ( $this->width_of( $candidate, $size, $font ) <= $width || '' === $line ) {
				$line = $candidate;

				continue;
			}

			$lines[] = $line;
			$line    = $word;
		}

		if ( '' !== $line ) {
			$lines[] = $line;
		}

		return array() === $lines ? array( '' ) : $lines;
	}

	/**
	 * Whether a string survives the encoding this writer can manage.
	 *
	 * Callers use it to decide between a currency symbol and its ISO code
	 * before handing text over, rather than discovering the loss afterwards.
	 *
	 * @param string $text The text.
	 * @return bool
	 */
	public function can_render( string $text ): bool {
		return '' === $text || str_replace( '?', '', $text ) === str_replace( '?', '', $this->to_utf8( $this->encode( $text ) ) );
	}

	/**
	 * Assemble the file.
	 *
	 * @return string The PDF bytes.
	 */
	public function output(): string {
		$this->add_page();

		if ( array() === $this->pages ) {
			$this->pages[] = '';
		}

		$count = count( $this->pages );

		// 1 catalogue, 2 page tree, 3 and 4 the fonts, then a page object and a
		// content stream for each page.
		$objects   = array();
		$objects[] = '<< /Type /Catalog /Pages 2 0 R >>';

		$kids = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$kids[] = ( 5 + ( $i * 2 ) ) . ' 0 R';
		}

		$objects[] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $count . ' >>';
		$objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

		foreach ( $this->pages as $index => $stream ) {
			$objects[] = sprintf(
				'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /%s 3 0 R /%s 4 0 R >> >> /Contents %d 0 R >>',
				$this->width * self::MM,
				$this->height * self::MM,
				self::REGULAR,
				self::BOLD,
				6 + ( $index * 2 )
			);

			$objects[] = '<< /Length ' . strlen( $stream ) . " >>\nstream\n" . $stream . 'endstream';
		}

		$out     = "%PDF-1.4\n";
		$offsets = array();

		foreach ( $objects as $index => $body ) {
			$offsets[] = strlen( $out );
			$out      .= ( $index + 1 ) . " 0 obj\n" . $body . "\nendobj\n";
		}

		$xref = strlen( $out );

		$out .= "xref\n" . '0 ' . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";

		foreach ( $offsets as $offset ) {
			$out .= sprintf( "%010d 00000 n \n", $offset );
		}

		$out .= '<< /Size ' . ( count( $objects ) + 1 ) . ' /Root 1 0 R >>';
		$out  = str_replace( '<< /Size', "trailer\n<< /Size", $out );
		$out .= "\nstartxref\n" . $xref . "\n%%EOF\n";

		return $out;
	}

	/**
	 * Turn UTF-8 into the 8-bit encoding the standard fonts speak.
	 *
	 * @param string $text UTF-8 text.
	 * @return string Windows-1252 bytes.
	 */
	private function encode( string $text ): string {
		// A non-breaking space is the one character worth normalising up front:
		// it is invisible, it arrives from copy-pasted addresses constantly, and
		// nothing downstream treats it as a space.
		$text = str_replace( "\u{00A0}", ' ', $text );

		// iconv maps the whole Windows-1252 repertoire natively — curly quotes,
		// dashes, the ellipsis, the euro — so it is left to do that on its own.
		// An earlier version pre-substituted those by hand into raw bytes, which
		// iconv then rejected as invalid UTF-8 and replaced with question marks:
		// the hand-mapping broke exactly the characters it was meant to protect.
		if ( function_exists( 'iconv' ) ) {
			$converted = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- iconv fails on characters with no Latin-1 equivalent at all; the fallback below handles that.

			if ( is_string( $converted ) ) {
				return $converted;
			}
		}

		// Second, not first, on purpose. mb_convert_encoding never raises a
		// diagnostic, so it looks like the tidier call — but it replaces what it
		// cannot map with a question mark, where iconv transliterates (€ → EUR,
		// ü → u). Reordering these to quieten the notice above would reintroduce
		// the question marks by another route.
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return (string) mb_convert_encoding( $text, 'Windows-1252', 'UTF-8' );
		}

		// Last resort: drop anything that is not plain ASCII rather than emit
		// bytes that would render as noise.
		return (string) preg_replace( '/[^\x20-\x7E\n]/', '', $text );
	}

	/**
	 * Turn encoded bytes back into UTF-8, for the round-trip test.
	 *
	 * @param string $bytes Windows-1252 bytes.
	 * @return string
	 */
	private function to_utf8( string $bytes ): string {
		if ( function_exists( 'iconv' ) ) {
			$converted = @iconv( 'Windows-1252', 'UTF-8', $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort round trip; failure is handled below.

			if ( is_string( $converted ) ) {
				return $converted;
			}
		}

		return $bytes;
	}

	/**
	 * Escape a string for a PDF literal.
	 *
	 * @param string $text Encoded bytes.
	 * @return string
	 */
	private function escape( string $text ): string {
		return str_replace(
			array( '\\', '(', ')', "\r", "\n" ),
			array( '\\\\', '\\(', '\\)', '', ' ' ),
			$text
		);
	}

	/**
	 * Format a number for the content stream, clamped to a sane range.
	 *
	 * @param float $value The value.
	 * @return string
	 */
	private function number( float $value ): string {
		return sprintf( '%.3F', max( 0.0, min( 1.0, $value ) ) );
	}
}
