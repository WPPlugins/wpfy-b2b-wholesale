<?php
/**
 * Recording who placed an order, and for whom.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Reps;

use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyContext;
use OFB\Core\Quotes\Quote;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Every order placed in a switched context says so, on the order itself.
 *
 * This is the whole reason the switcher is safe to have. A rep ordering for a
 * customer is ordinary trade — someone rings the counter, the rep types it in.
 * A rep ordering for a customer **and the record looking exactly like the
 * customer did it themselves** is the problem: a query six months later has no
 * way to tell, the customer disputes an order nobody can account for, and the
 * shop has no answer.
 *
 * So both facts are written at the moment of the order and never derived
 * afterwards. Derivation would be wrong within a week: reps change accounts,
 * customers move between companies, and capabilities get revoked. What was true
 * at the time is only knowable if it was recorded at the time.
 */
final class Attribution {

	/**
	 * Order meta naming the rep who placed it.
	 */
	public const REP_META = '_ofbcore_placed_by_rep';

	/**
	 * Order meta holding the rep's name, as it was.
	 *
	 * Stored alongside the id because a user can be deleted, and an order that
	 * says "placed by user 47" once user 47 is gone tells nobody anything.
	 */
	public const REP_NAME_META = '_ofbcore_placed_by_rep_name';

	/**
	 * Constructor.
	 *
	 * @param RepsModule $module Reps module.
	 */
	public function __construct( private readonly RepsModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// Both checkouts. The classic one creates the order through
		// WC_Checkout; the block one goes through the Store API, and neither
		// fires the other's hook.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'stamp_order' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'stamp_order' ), 20 );

		add_action( 'ofbcore_after_quote_submit', array( $this, 'stamp_quote' ), 10, 1 );

		// Companies renders the customer-facing order list and asks here who
		// placed each row, so it never has to know this module exists.
		add_filter( 'ofbcore_order_placed_by_label', array( $this, 'label_for' ), 10, 2 );

		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_admin' ) );

		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ) );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_column' ), 10, 2 );
	}

	/**
	 * Stamp an order being created in a switched context.
	 *
	 * @param mixed $order The order.
	 * @return void
	 */
	public function stamp_order( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$user_id = get_current_user_id();
		$company = $this->module->session()->acting_company( $user_id );

		if ( ! $company instanceof Company ) {
			return;
		}

		$user = get_userdata( $user_id );
		$name = $user ? $user->display_name : (string) $user_id;

		$order->update_meta_data( self::REP_META, (string) $user_id );
		$order->update_meta_data( self::REP_NAME_META, $name );

		// The attribution is on the order either way; the note is what makes it
		// visible in the order's own history, which some shops want and some
		// would rather the customer did not see.
		if ( $this->module->notes_on_order() ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: a person's name, 2: a company name. */
					__( 'Placed by %1$s on behalf of %2$s.', 'wpfy-b2b-wholesale' ),
					$name,
					$company->name
				)
			);
		}

		/**
		 * Fires when an order is attributed to a rep.
		 *
		 * @since 0.8.0
		 *
		 * @param WC_Order $order   The order.
		 * @param int      $user_id The rep.
		 * @param Company  $company The company it was placed for.
		 */
		do_action( 'ofbcore_after_order_attributed', $order, $user_id, $company );
	}

	/**
	 * Stamp a quote submitted in a switched context.
	 *
	 * @param mixed $quote The quote.
	 * @return void
	 */
	public function stamp_quote( $quote ): void {
		if ( ! $quote instanceof Quote ) {
			return;
		}

		$user_id = get_current_user_id();

		if ( ! $this->module->session()->is_switched( $user_id ) ) {
			return;
		}

		$user = get_userdata( $user_id );
		$name = $user ? $user->display_name : (string) $user_id;

		// A quote already carries its company; what it is missing is who typed
		// it. Appended to the notes because the quote table has no column for
		// it and adding one for a string this small is not worth a migration.
		$quote->admin_notes = trim(
			$quote->admin_notes . "\n" . sprintf(
				/* translators: %s: a person's name. */
				__( 'Requested by %s on the customer’s behalf.', 'wpfy-b2b-wholesale' ),
				$name
			)
		);

		$this->module->quotes()?->quotes()->update( $quote );
	}

	/**
	 * The rep who placed an order, if one did.
	 *
	 * @param WC_Order $order The order.
	 * @return array{id: int, name: string}|null
	 */
	public function rep_for( WC_Order $order ): ?array {
		$id = (int) $order->get_meta( self::REP_META );

		if ( $id <= 0 ) {
			return null;
		}

		$stored = (string) $order->get_meta( self::REP_NAME_META );
		$user   = get_userdata( $id );

		return array(
			'id'   => $id,
			// The live name where the account still exists, the recorded one
			// where it does not.
			'name' => $user ? $user->display_name : ( '' !== $stored ? $stored : (string) $id ),
		);
	}

	/**
	 * Say, for a customer-facing list, that a rep typed this one in.
	 *
	 * @param string $label The label so far.
	 * @param mixed  $order The order.
	 * @return string
	 */
	public function label_for( $label, $order = null ): string {
		if ( '' !== (string) $label || ! $order instanceof WC_Order ) {
			return (string) $label;
		}

		$rep = $this->rep_for( $order );

		if ( null === $rep ) {
			return (string) $label;
		}

		return sprintf(
			/* translators: %s: a person's name. */
			__( '%s (on your behalf)', 'wpfy-b2b-wholesale' ),
			$rep['name']
		);
	}

	/**
	 * Show the attribution on the admin order screen.
	 *
	 * @param mixed $order The order.
	 * @return void
	 */
	public function render_admin( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$rep     = $this->rep_for( $order );
		$company = $this->company_for( $order );

		if ( null === $rep && ! $company instanceof Company ) {
			return;
		}

		echo '<p class="form-field form-field-wide ofbcore-attribution">';

		if ( $company instanceof Company ) {
			printf(
				'<strong>%s</strong><br />%s<br />',
				esc_html__( 'Ordered for', 'wpfy-b2b-wholesale' ),
				esc_html( $company->name )
			);
		}

		if ( null !== $rep ) {
			printf(
				'<strong>%s</strong><br />%s',
				esc_html__( 'Placed by', 'wpfy-b2b-wholesale' ),
				esc_html( $rep['name'] )
			);
		}

		echo '</p>';
	}

	/**
	 * Add the column to the orders list.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_column( $columns ): array {
		$columns = (array) $columns;
		$out     = array();

		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;

			// Right after the customer, which is what it qualifies.
			if ( 'order_status' === $key ) {
				$out['ofbcore_rep'] = __( 'Placed by', 'wpfy-b2b-wholesale' );
			}
		}

		if ( ! isset( $out['ofbcore_rep'] ) ) {
			$out['ofbcore_rep'] = __( 'Placed by', 'wpfy-b2b-wholesale' );
		}

		return $out;
	}

	/**
	 * Render the column.
	 *
	 * @param string $column Column key.
	 * @param mixed  $order  Order or post id.
	 * @return void
	 */
	public function render_column( $column, $order = null ): void {
		if ( 'ofbcore_rep' !== $column ) {
			return;
		}

		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$rep = $this->rep_for( $order );

		echo null === $rep
			? '&mdash;'
			: esc_html( $rep['name'] );
	}

	/**
	 * The company an order was placed for.
	 *
	 * @param WC_Order $order The order.
	 * @return Company|null
	 */
	private function company_for( WC_Order $order ): ?Company {
		$company_id = (int) $order->get_meta( '_ofbcore_company_id' );

		if ( $company_id <= 0 ) {
			return null;
		}

		return $this->module->companies()?->companies()->find( $company_id );
	}

	/**
	 * The capability a rep does not gain by switching.
	 *
	 * Exposed so the switcher screen can say plainly what the boundary is
	 * rather than leaving the rep to discover it by being refused.
	 *
	 * @return string[]
	 */
	public static function withheld_permissions(): array {
		return array_values(
			array_diff(
				array_keys( \OFB\Core\Companies\CompanyPermissions::all() ),
				CompanyContext::rep_context_permissions()
			)
		);
	}
}
