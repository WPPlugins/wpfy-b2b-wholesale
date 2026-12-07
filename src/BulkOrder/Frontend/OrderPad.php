<?php
/**
 * The bulk order pad.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\BulkOrder\Frontend;

use OFB\Core\BulkOrder\BulkOrderModule;
use OFB\Core\BulkOrder\Csv\OrderImporter;
use OFB\Core\BulkOrder\ResolvedLine;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The page a customer types their order into.
 *
 * Two ways in, one way through. Typed rows and an uploaded file both end up as
 * the same `{sku, qty}` pairs and both go through the same resolver, so the
 * answer a customer gets is the same either way.
 *
 * An upload never buys anything. It fills the pad in and shows what it made of
 * the file; the customer still presses the button. Reading someone's
 * spreadsheet straight into a cart would mean a mistyped quantity becomes a
 * purchase before anybody has seen it.
 */
final class OrderPad {

	/**
	 * Nonce action for the pad's forms.
	 */
	private const NONCE = 'ofbcore_bulk_order';

	/**
	 * AJAX action that looks up one row as it is typed.
	 */
	public const LOOKUP_ACTION = 'ofbcore_bulk_lookup';

	/**
	 * Query argument carrying a pending parse or summary.
	 */
	public const HANDOFF_ARG = 'ofbcore-pad';

	/**
	 * Query argument that asks for the CSV template.
	 */
	public const TEMPLATE_ARG = 'ofbcore-order-template';

	/**
	 * Transient prefix for a handoff.
	 */
	private const HANDOFF_PREFIX = 'ofbcore_pad_';

	/**
	 * How long a handoff survives.
	 */
	private const HANDOFF_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param BulkOrderModule $module Bulk order module.
	 */
	public function __construct( private readonly BulkOrderModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'ofbcore_bulk_order', array( $this, 'render' ) );

		add_action( 'template_redirect', array( $this, 'maybe_send_template' ), 1 );
		add_action( 'template_redirect', array( $this, 'handle' ) );

		add_action( 'wp_ajax_' . self::LOOKUP_ACTION, array( $this, 'handle_lookup' ) );
		add_action( 'wp_ajax_nopriv_' . self::LOOKUP_ACTION, array( $this, 'handle_lookup' ) );
	}

	/**
	 * Render the pad.
	 *
	 * @return string
	 */
	public function render(): string {
		if ( ! $this->module->can_use() ) {
			return $this->module->templates()->get(
				'bulk-order/unavailable.php',
				array(
					'reason'    => $this->module->unavailable_reason(),
					'login_url' => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url(),
					'logged_in' => is_user_logged_in(),
				)
			);
		}

		$handoff = $this->read_handoff();
		$rows    = $this->rows_from_handoff( $handoff );

		return $this->module->templates()->get(
			'bulk-order/pad.php',
			array(
				'rows'          => $rows,
				'blank_rows'    => max( 0, $this->module->starting_rows() - count( $rows ) ),
				'summary'       => $handoff['summary'] ?? array(),
				'rejected'      => $handoff['rejected'] ?? array(),
				'allow_csv'     => $this->module->allows_csv(),
				'max_rows'      => $this->module->max_rows(),
				'prices_hidden' => $this->module->prices_hidden(),
				'nonce_action'  => self::NONCE,
				'form_action'   => $this->module->pad_url(),
				'template_url'  => $this->template_url(),
				'cart_url'      => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
				'quote_url'     => $this->module->quotes()?->basket_url() ?? '',
				'shop_url'      => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ),
			)
		);
	}

	/**
	 * Re-resolve a pending parse into lines to show.
	 *
	 * Prices are worked out here rather than carried across the redirect, so
	 * nothing anyone else's price was calculated from is ever stored between
	 * requests.
	 *
	 * @param array<string, mixed> $handoff The handoff payload.
	 * @return ResolvedLine[]
	 */
	private function rows_from_handoff( array $handoff ): array {
		$rows = $handoff['rows'] ?? array();

		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		return $this->module->resolver()->resolve_all( array_slice( $rows, 0, $this->module->max_rows() ) );
	}

	/**
	 * Handle a submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! isset( $_POST['ofbcore_bulk_action'] ) ) {
			return;
		}

		// Entitlement first, nonce second: a valid nonce from someone who may
		// not use the pad at all is still not permission to use it.
		if ( ! $this->module->can_use() ) {
			$this->notice( $this->module->unavailable_reason(), 'error' );

			$this->bounce();
		}

		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( (string) $_POST['ofbcore_bulk_action'] ) );

		if ( 'upload' === $action ) {
			$this->upload();
		}

		if ( 'add' === $action ) {
			$this->add();
		}

		$this->bounce();
	}

	/**
	 * Take the typed rows and put them where they belong.
	 *
	 * @return never
	 */
	private function add(): void {
		$lines = $this->module->resolver()->resolve_all( $this->posted_rows() );

		if ( array() === $lines ) {
			$this->notice( __( 'Nothing was filled in.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		/**
		 * Fires before a bulk order pad submission is acted on.
		 *
		 * @since 0.6.0
		 *
		 * @param ResolvedLine[] $lines The resolved lines.
		 */
		do_action( 'ofbcore_before_bulk_order_add', $lines );

		$summary = array(
			'cart'     => 0,
			'quote'    => 0,
			'rejected' => 0,
			'lines'    => array(),
		);

		foreach ( $lines as $line ) {
			$outcome = $this->place( $line );

			++$summary[ $outcome ];

			$summary['lines'][] = array(
				'sku'         => $line->sku(),
				'name'        => $line->name(),
				'qty'         => $line->qty,
				'destination' => $outcome,
				'reason'      => $line->reason,
			);
		}

		/**
		 * Fires after a bulk order pad submission has been acted on.
		 *
		 * @since 0.6.0
		 *
		 * @param array<string, mixed> $summary What went where.
		 * @param ResolvedLine[]       $lines   The resolved lines.
		 */
		do_action( 'ofbcore_after_bulk_order_add', $summary, $lines );

		$this->announce( $summary );

		// Rejected rows stay on the pad so they can be corrected; anything that
		// went somewhere is gone from here and lives in the cart or the basket.
		$rows = array();

		foreach ( $lines as $line ) {
			if ( ! $line->is_accepted() ) {
				$rows[] = array(
					'sku' => $line->input,
					'qty' => $line->qty,
				);
			}
		}

		$this->bounce(
			$this->write_handoff(
				array(
					'rows'    => $rows,
					'summary' => $summary,
				)
			)
		);
	}

	/**
	 * Put one resolved line where it goes.
	 *
	 * @param ResolvedLine $line The line.
	 * @return string `cart`, `quote` or `rejected`.
	 */
	private function place( ResolvedLine $line ): string {
		if ( ResolvedLine::QUOTE === $line->destination ) {
			$quotes = $this->module->quotes();

			if ( null === $quotes ) {
				return 'rejected';
			}

			$quotes->basket()->add_product( $line->product_id(), $line->qty );

			return 'quote';
		}

		if ( ResolvedLine::CART !== $line->destination ) {
			return 'rejected';
		}

		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			$line->reason = __( 'The cart is not available right now.', 'wpfy-b2b-wholesale' );

			return 'rejected';
		}

		// WooCommerce's own validation runs inside this call, which is the
		// point: the ordering gate and the quote router both get their say
		// through exactly the hooks they already use everywhere else.
		$added = WC()->cart->add_to_cart( $line->product_id(), $line->qty );

		if ( false === $added || '' === $added ) {
			if ( '' === $line->reason ) {
				$line->reason = sprintf(
					/* translators: %s: a product name. */
					__( '%s could not be added to the cart.', 'wpfy-b2b-wholesale' ),
					$line->name()
				);
			}

			return 'rejected';
		}

		return 'cart';
	}

	/**
	 * Say what happened, in one message per destination.
	 *
	 * @param array<string, mixed> $summary The summary.
	 * @return void
	 */
	private function announce( array $summary ): void {
		$cart  = (int) $summary['cart'];
		$quote = (int) $summary['quote'];
		$bad   = (int) $summary['rejected'];

		if ( $cart > 0 ) {
			$this->notice(
				sprintf(
					/* translators: 1: a number of lines, 2: opening link tag, 3: closing link tag. */
					_n(
						'%1$d line added to your cart. %2$sGo to the cart%3$s',
						'%1$d lines added to your cart. %2$sGo to the cart%3$s',
						$cart,
						'wpfy-b2b-wholesale'
					),
					$cart,
					'<a href="' . esc_url( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ) ) . '">',
					'</a>'
				)
			);
		}

		if ( $quote > 0 ) {
			$basket_url = $this->module->quotes()?->basket_url() ?? home_url( '/' );

			$this->notice(
				sprintf(
					/* translators: 1: a number of lines, 2: opening link tag, 3: closing link tag. */
					_n(
						'%1$d line needs a quote and is in your quote basket. %2$sReview and send it%3$s',
						'%1$d lines need a quote and are in your quote basket. %2$sReview and send them%3$s',
						$quote,
						'wpfy-b2b-wholesale'
					),
					$quote,
					'<a href="' . esc_url( $basket_url ) . '">',
					'</a>'
				),
				'notice'
			);
		}

		if ( $bad > 0 ) {
			$this->notice(
				sprintf(
					/* translators: %d: a number of lines. */
					_n(
						'%d line could not be added. It is still on the pad below, with the reason.',
						'%d lines could not be added. They are still on the pad below, with the reasons.',
						$bad,
						'wpfy-b2b-wholesale'
					),
					$bad
				),
				'error'
			);
		}
	}

	/**
	 * Read an uploaded file into the pad.
	 *
	 * @return never
	 */
	private function upload(): void {
		if ( ! $this->module->allows_csv() ) {
			$this->notice( __( 'Uploading a file is not available here.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		$file = $this->uploaded_file();

		if ( $file instanceof WP_Error ) {
			$this->notice( $file->get_error_message(), 'error' );

			$this->bounce();
		}

		$result = ( new OrderImporter() )->parse( $file, $this->module->max_rows() );

		if ( $result instanceof WP_Error ) {
			$this->notice( $result->get_error_message(), 'error' );

			$this->bounce();
		}

		if ( array() === $result['rows'] && array() === $result['rejected'] ) {
			$this->notice( __( 'That file had no rows in it.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		$this->notice(
			sprintf(
				/* translators: %d: a number of rows. */
				_n(
					'%d row read from your file. Check it over and add it when you are happy.',
					'%d rows read from your file. Check them over and add them when you are happy.',
					count( $result['rows'] ),
					'wpfy-b2b-wholesale'
				),
				count( $result['rows'] )
			)
		);

		$this->bounce(
			$this->write_handoff(
				array(
					'rows'     => $result['rows'],
					'rejected' => $result['rejected'],
				)
			)
		);
	}

	/**
	 * The uploaded file's temporary path, once it is known to be safe.
	 *
	 * @return string|WP_Error
	 */
	private function uploaded_file(): string|WP_Error {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by handle(), the only caller.
		if ( empty( $_FILES['order_file'] ) || ! isset( $_FILES['order_file']['tmp_name'] ) ) {
			return new WP_Error( 'ofbcore_csv_missing', __( 'No file was chosen.', 'wpfy-b2b-wholesale' ) );
		}

		$error = isset( $_FILES['order_file']['error'] ) ? absint( wp_unslash( $_FILES['order_file']['error'] ) ) : UPLOAD_ERR_NO_FILE;
		$name  = sanitize_file_name( wp_unslash( (string) ( $_FILES['order_file']['name'] ?? '' ) ) );
		$tmp   = sanitize_text_field( wp_unslash( (string) $_FILES['order_file']['tmp_name'] ) );
		$size  = isset( $_FILES['order_file']['size'] ) ? absint( wp_unslash( $_FILES['order_file']['size'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return new WP_Error( 'ofbcore_csv_too_large', __( 'That file is too big for this server to accept.', 'wpfy-b2b-wholesale' ) );
		}

		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return new WP_Error( 'ofbcore_csv_missing', __( 'That file did not arrive. Please try again.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $size > self::max_upload_size() ) {
			return new WP_Error(
				'ofbcore_csv_too_large',
				sprintf(
					/* translators: %s: the largest accepted file size. */
					__( 'That file is too big. The limit is %s.', 'wpfy-b2b-wholesale' ),
					size_format( self::max_upload_size() )
				)
			);
		}

		$checked = wp_check_filetype_and_ext(
			$tmp,
			$name,
			array(
				'csv' => 'text/csv',
				'txt' => 'text/plain',
			)
		);

		// A CSV is plain text, and every system that writes one labels it
		// differently — text/csv, application/vnd.ms-excel, application/octet-
		// stream. The extension plus the fact that it parses is as far as
		// sniffing usefully goes here; nothing is executed either way.
		if ( empty( $checked['ext'] ) && ! str_ends_with( strtolower( $name ), '.csv' ) ) {
			return new WP_Error( 'ofbcore_csv_type', __( 'Please upload a CSV file.', 'wpfy-b2b-wholesale' ) );
		}

		return $tmp;
	}

	/**
	 * The largest order file accepted.
	 *
	 * @return int
	 */
	public static function max_upload_size(): int {
		/**
		 * Filters the largest bulk order file accepted, in bytes.
		 *
		 * @since 0.6.0
		 *
		 * @param int $bytes Maximum size in bytes.
		 */
		return (int) apply_filters( 'ofbcore_bulk_order_max_upload', 2 * MB_IN_BYTES );
	}

	/**
	 * Look one row up, for the pad's script.
	 *
	 * @return void
	 */
	public function handle_lookup(): void {
		if ( ! $this->module->can_use() ) {
			wp_send_json_error( array( 'message' => $this->module->unavailable_reason() ), 403 );
		}

		check_ajax_referer( self::LOOKUP_ACTION, 'nonce' );

		$sku = isset( $_POST['sku'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sku'] ) ) : '';
		$qty = isset( $_POST['qty'] ) ? absint( wp_unslash( $_POST['qty'] ) ) : 1;

		if ( '' === $sku ) {
			wp_send_json_error( array( 'message' => __( 'No part number given.', 'wpfy-b2b-wholesale' ) ), 400 );
		}

		$line = $this->module->resolver()->resolve( $sku, max( 1, $qty ) );

		wp_send_json_success(
			array(
				'ok'          => $line->is_accepted(),
				'destination' => $line->destination,
				'name'        => $line->name(),
				'sku'         => $line->sku(),
				'reason'      => $line->reason,
				'priceHtml'   => $this->price_html( $line ),
				'totalHtml'   => $this->total_html( $line ),
			)
		);
	}

	/**
	 * A line's unit price, ready to drop into the pad.
	 *
	 * @param ResolvedLine $line The line.
	 * @return string
	 */
	private function price_html( ResolvedLine $line ): string {
		if ( ! $line->is_accepted() || ! $line->price_visible ) {
			return '';
		}

		if ( ResolvedLine::QUOTE === $line->destination ) {
			return esc_html__( 'To be quoted', 'wpfy-b2b-wholesale' );
		}

		return function_exists( 'wc_price' ) ? wc_price( $line->unit_price ) : (string) $line->unit_price;
	}

	/**
	 * A line's total, ready to drop into the pad.
	 *
	 * @param ResolvedLine $line The line.
	 * @return string
	 */
	private function total_html( ResolvedLine $line ): string {
		if ( ! $line->is_accepted() || ! $line->price_visible || ResolvedLine::QUOTE === $line->destination ) {
			return '';
		}

		return function_exists( 'wc_price' ) ? wc_price( $line->total() ) : (string) $line->total();
	}

	/**
	 * Send the CSV template, if this request is asking for it.
	 *
	 * @return void
	 */
	public function maybe_send_template(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; serves a fixed example file and nothing about this site.
		if ( ! isset( $_GET[ self::TEMPLATE_ARG ] ) ) {
			return;
		}

		if ( ! $this->module->can_use() || ! $this->module->allows_csv() ) {
			wp_die( esc_html__( 'That file is not available.', 'wpfy-b2b-wholesale' ), 403 );
		}

		nocache_headers();

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="order-template.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body, not markup; every field is quoted by the writer.
		echo OrderImporter::template();

		exit;
	}

	/**
	 * The URL that serves the CSV template.
	 *
	 * @return string
	 */
	private function template_url(): string {
		return add_query_arg( self::TEMPLATE_ARG, '1', $this->module->pad_url() );
	}

	/**
	 * The rows the customer typed.
	 *
	 * @return array<int, array{sku: string, qty: int}>
	 */
	private function posted_rows(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by handle(), the only caller.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every element goes through sanitize_text_field on the next line; the sniff cannot see through the nested array_map.
		$raw_skus = isset( $_POST['sku'] ) && is_array( $_POST['sku'] ) ? wp_unslash( $_POST['sku'] ) : array();

		$skus = array_map( 'sanitize_text_field', array_map( 'strval', $raw_skus ) );

		$quantities = isset( $_POST['qty'] ) && is_array( $_POST['qty'] )
			? array_map( 'absint', wp_unslash( $_POST['qty'] ) )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$rows = array();

		foreach ( $skus as $index => $sku ) {
			if ( '' === trim( $sku ) ) {
				continue;
			}

			$rows[] = array(
				'sku' => $sku,
				'qty' => (int) ( $quantities[ $index ] ?? 1 ),
			);

			if ( count( $rows ) >= $this->module->max_rows() ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * Stash something for the page we are about to redirect to.
	 *
	 * Only what the customer typed and what we made of it — never a price. A
	 * resolved price belongs to whoever asked for it, and the cheapest way to
	 * guarantee one never reaches the wrong reader is never to store it.
	 *
	 * @param array<string, mixed> $payload What to carry across.
	 * @return string The token.
	 */
	private function write_handoff( array $payload ): string {
		$token = wp_generate_password( 32, false, false );

		$payload['user_id'] = get_current_user_id();

		set_transient( self::HANDOFF_PREFIX . $token, $payload, self::HANDOFF_TTL );

		return $token;
	}

	/**
	 * Pick up whatever the last request stashed.
	 *
	 * @return array<string, mixed>
	 */
	private function read_handoff(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; the token is checked against storage and the payload against the reader.
		$token = isset( $_GET[ self::HANDOFF_ARG ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::HANDOFF_ARG ] ) ) : '';

		if ( '' === $token ) {
			return array();
		}

		$payload = get_transient( self::HANDOFF_PREFIX . $token );

		if ( ! is_array( $payload ) ) {
			return array();
		}

		// A signed-in customer's handoff is theirs alone. A guest's is guarded
		// only by the token, which is why it holds nothing but their own input.
		$owner = (int) ( $payload['user_id'] ?? 0 );

		if ( $owner > 0 && get_current_user_id() !== $owner ) {
			return array();
		}

		delete_transient( self::HANDOFF_PREFIX . $token );

		return $payload;
	}

	/**
	 * Show a message on the next page.
	 *
	 * @param string $message Message.
	 * @param string $type    WooCommerce notice type.
	 * @return void
	 */
	private function notice( string $message, string $type = 'success' ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, $type );
		}
	}

	/**
	 * Back to the pad, so a refresh does not resubmit.
	 *
	 * @param string $token A handoff token to carry, if there is one.
	 * @return never
	 */
	private function bounce( string $token = '' ): void {
		$url = $this->module->pad_url();

		if ( '' !== $token ) {
			$url = add_query_arg( self::HANDOFF_ARG, $token, $url );
		}

		wp_safe_redirect( $url );

		exit;
	}
}
