<?php
/**
 * Quotes admin.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Admin;

use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Quotes\Quote;
use OFB\Core\Quotes\QuotesModule;
use OFB\Core\Quotes\QuoteStatus;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The queue a seller works, and the screen where a request becomes a price.
 */
final class QuoteAdmin {

	/**
	 * Submenu slug.
	 */
	public const PAGE_SLUG = 'ofb-core-quotes';

	/**
	 * Nonce action for quote writes.
	 */
	private const NONCE = 'ofbcore_quote_admin';

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ofbcore_admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_ofbcore_save_quote', array( $this, 'handle_save' ) );

		// The threshold that routes a product to a quote belongs on the product,
		// where the person setting it is already standing.
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'render_product_field' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_field' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_term_field' ) );
		add_action( 'edited_product_cat', array( $this, 'save_term_field' ) );
	}

	/**
	 * Register the Quotes submenu, with a count of what is waiting.
	 *
	 * @param string $parent_slug Parent menu slug.
	 * @return void
	 */
	public function add_page( string $parent_slug ): void {
		$waiting = $this->module->quotes()->count( array( 'status' => QuoteStatus::REQUESTED ) );

		$label = __( 'Quotes', 'wpfy-b2b-wholesale' );

		if ( $waiting > 0 ) {
			$label .= sprintf( ' <span class="awaiting-mod"><span class="pending-count">%d</span></span>', $waiting );
		}

		add_submenu_page(
			$parent_slug,
			__( 'Quotes', 'wpfy-b2b-wholesale' ),
			$label,
			QuotesModule::CAP_MANAGE,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Load the shared admin assets on this module's screens.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! str_contains( $hook_suffix, self::PAGE_SLUG ) ) {
			return;
		}

		wp_enqueue_style( 'ofbcore-companies-admin', OFBCORE_URL . 'assets/css/companies-admin.css', array(), OFBCORE_VERSION );
		wp_enqueue_script( 'ofbcore-companies-admin', OFBCORE_URL . 'assets/js/companies-admin.js', array(), OFBCORE_VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * Render the current screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( QuotesModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to work with quotes.', 'wpfy-b2b-wholesale' ), 403 );
		}

		if ( 'edit' === $this->current_action() ) {
			( new QuoteEditScreen( $this->module ) )->render( $this->current_quote_id() );

			return;
		}

		$table = new QuoteListTable( $this->module );

		$table->prepare_items();

		echo '<div class="wrap ofbcore-admin">';
		printf( '<h1>%s</h1>', esc_html__( 'Quotes', 'wpfy-b2b-wholesale' ) );

		$table->views();

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::PAGE_SLUG ) );

		$table->search_box( __( 'Search by email', 'wpfy-b2b-wholesale' ), 'ofbcore-quote-search' );
		$table->display();

		echo '</form></div>';
	}

	/**
	 * Price a quote, and optionally send it.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		if ( ! current_user_can( QuotesModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to work with quotes.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE );

		$id    = isset( $_POST['quote_id'] ) ? absint( wp_unslash( $_POST['quote_id'] ) ) : 0;
		$quote = $this->module->quotes()->find( $id );

		if ( ! $quote instanceof Quote ) {
			CompanyAdmin::add_notice( 'error', __( 'That quote no longer exists.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );

			wp_safe_redirect( self::url() );

			exit;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above.
		$prices      = isset( $_POST['price'] ) && is_array( $_POST['price'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['price'] ) ) : array();
		$admin_notes = isset( $_POST['admin_notes'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['admin_notes'] ) ) : '';
		$expires     = isset( $_POST['expires_at'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['expires_at'] ) ) : '';
		$send        = ! empty( $_POST['send'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$timestamp = '' === $expires ? false : strtotime( $expires . ' 23:59:59' );

		$saved = $this->module->manager()->save_pricing(
			$quote,
			$prices,
			false === $timestamp ? '' : gmdate( 'Y-m-d H:i:s', $timestamp ),
			$admin_notes
		);

		if ( $saved instanceof WP_Error ) {
			$this->fail( $saved, $quote->id );
		}

		if ( ! $send ) {
			CompanyAdmin::add_notice( 'success', __( 'Saved. Nothing has been sent to the customer yet.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );

			wp_safe_redirect( self::url( 'edit', $quote->id ) );

			exit;
		}

		$sent = $this->module->manager()->send( $quote );

		if ( $sent instanceof WP_Error ) {
			$this->fail( $sent, $quote->id );
		}

		CompanyAdmin::add_notice( 'success', __( 'Quote sent. The customer can accept it from their own copy.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );

		wp_safe_redirect( self::url( 'edit', $quote->id ) );

		exit;
	}

	/**
	 * The quantity field on the product edit screen.
	 *
	 * @return void
	 */
	public function render_product_field(): void {
		wp_nonce_field( 'ofbcore_save_product_quote_threshold', '_ofbcore_product_quote_nonce', false );

		woocommerce_wp_text_input(
			array(
				'id'                => \OFB\Core\Quotes\ThresholdRouter::PRODUCT_META,
				'label'             => __( 'Quote from quantity', 'wpfy-b2b-wholesale' ),
				'desc_tip'          => true,
				'description'       => __( 'Orders of this many or more go through a quote instead of the cart. Set 1 to make this product quote-only. Leave empty to use the category or store setting.', 'wpfy-b2b-wholesale' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			)
		);
	}

	/**
	 * Store the product's threshold.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function save_product_field( $product_id ): void {
		$product_id = (int) $product_id;
		$field      = \OFB\Core\Quotes\ThresholdRouter::PRODUCT_META;
		if ( ! current_user_can( 'edit_post', $product_id ) || ! isset( $_POST['_ofbcore_product_quote_nonce'], $_POST[ $field ] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_ofbcore_product_quote_nonce'] ) ), 'ofbcore_save_product_quote_threshold' ) ) {
			return;
		}

		$value = absint( wp_unslash( $_POST[ $field ] ) );

		if ( $value > 0 ) {
			update_post_meta( (int) $product_id, \OFB\Core\Quotes\ThresholdRouter::PRODUCT_META, $value );
		} else {
			delete_post_meta( (int) $product_id, \OFB\Core\Quotes\ThresholdRouter::PRODUCT_META );
		}
	}

	/**
	 * The quantity field on a product category.
	 *
	 * @param mixed $term The term.
	 * @return void
	 */
	public function render_term_field( $term ): void {
		$value = is_object( $term ) ? (int) get_term_meta( (int) $term->term_id, \OFB\Core\Quotes\ThresholdRouter::TERM_META, true ) : 0;

		printf(
			'<tr class="form-field"><th scope="row"><label for="%1$s">%2$s</label></th><td>%5$s<input type="number" min="0" step="1" name="%1$s" id="%1$s" value="%3$s" /><p class="description">%4$s</p></td></tr>',
			esc_attr( \OFB\Core\Quotes\ThresholdRouter::TERM_META ),
			esc_html__( 'Quote from quantity', 'wpfy-b2b-wholesale' ),
			esc_attr( $value > 0 ? (string) $value : '' ),
			esc_html__( 'Applies to every product in this category that does not set its own.', 'wpfy-b2b-wholesale' ),
			wp_nonce_field( 'ofbcore_save_term_quote_threshold', '_ofbcore_term_quote_nonce', false, false ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated by WordPress.
		);
	}

	/**
	 * Store the category's threshold.
	 *
	 * @param int $term_id Term id.
	 * @return void
	 */
	public function save_term_field( $term_id ): void {
		$term_id = (int) $term_id;
		$field   = \OFB\Core\Quotes\ThresholdRouter::TERM_META;
		if ( ! current_user_can( 'edit_term', $term_id ) || ! isset( $_POST['_ofbcore_term_quote_nonce'], $_POST[ $field ] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_ofbcore_term_quote_nonce'] ) ), 'ofbcore_save_term_quote_threshold' ) ) {
			return;
		}

		$value = absint( wp_unslash( $_POST[ $field ] ) );

		if ( $value > 0 ) {
			update_term_meta( (int) $term_id, \OFB\Core\Quotes\ThresholdRouter::TERM_META, $value );
		} else {
			delete_term_meta( (int) $term_id, \OFB\Core\Quotes\ThresholdRouter::TERM_META );
		}
	}

	/**
	 * Record an error and go back to the quote.
	 *
	 * @param WP_Error $error    The failure.
	 * @param int      $quote_id Quote id.
	 * @return never
	 */
	private function fail( WP_Error $error, int $quote_id ): void {
		CompanyAdmin::add_notice( 'error', $error->get_error_message(), self::PAGE_SLUG );

		wp_safe_redirect( self::url( 'edit', $quote_id ) );

		exit;
	}

	/**
	 * Build a URL into this screen.
	 *
	 * @param string $action   Screen action.
	 * @param int    $quote_id Quote id.
	 * @return string
	 */
	public static function url( string $action = '', int $quote_id = 0 ): string {
		$args = array( 'page' => self::PAGE_SLUG );

		if ( '' !== $action ) {
			$args['action'] = $action;
		}

		if ( $quote_id > 0 ) {
			$args['quote'] = $quote_id;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Nonce action for quote writes.
	 *
	 * @return string
	 */
	public static function nonce(): string {
		return self::NONCE;
	}

	/**
	 * The screen action being requested.
	 *
	 * @return string
	 */
	private function current_action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses which screen to render; each does its own checks.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : '';

		return 'edit' === $action ? 'edit' : '';
	}

	/**
	 * The quote id being requested.
	 *
	 * @return int
	 */
	private function current_quote_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen state; the record is loaded and checked by the screen.
		return isset( $_GET['quote'] ) ? absint( wp_unslash( $_GET['quote'] ) ) : 0;
	}
}
