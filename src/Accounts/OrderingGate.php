<?php
/**
 * Ordering gate for accounts awaiting approval.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Stops an unapproved account from ordering, and says so.
 *
 * Two things have to be true for a company account to buy: the person holds
 * the `ofbcore_place_orders` capability — which the pending role does not — and
 * the company they act for is active. Either failing blocks the purchase.
 *
 * Guests and ordinary retail customers are never touched. A store selling to
 * both B2B and the public keeps working exactly as it did for the public half.
 */
final class OrderingGate {

	/**
	 * Capability a person needs in order to buy.
	 */
	public const CAP_PLACE_ORDERS = 'ofbcore_place_orders';

	/**
	 * Whether the persistent notice has already been rendered this request.
	 *
	 * @var bool
	 */
	private bool $notice_rendered = false;

	/**
	 * Memoised gate decisions, keyed by user id.
	 *
	 * Keyed rather than a single flag: a request can change who the current
	 * user is — WP-CLI, cron, an admin acting for someone else — and a decision
	 * cached against "whoever asked first" would then be applied to the wrong
	 * person, in the direction of letting them buy.
	 *
	 * @var array<int, bool>
	 */
	private array $blocked = array();

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule|null $companies Companies module, if it is active.
	 * @param TemplateLoader       $templates Template loader.
	 */
	public function __construct(
		private readonly ?CompaniesModule $companies,
		private readonly TemplateLoader $templates
	) {
	}

	/**
	 * The company the current user is acting for, if any.
	 *
	 * @return Company|null
	 */
	private function company(): ?Company {
		if ( null === $this->companies ) {
			return null;
		}

		$user_id = get_current_user_id();

		return $user_id > 0 ? $this->companies->context()->acting_company_for( $user_id ) : null;
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_is_purchasable', array( $this, 'filter_purchasable' ), 20 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'block_add_to_cart' ), 20 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'block_cart' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'block_checkout' ) );

		// Rendered on both hooks, guarded, because a block theme may fire only
		// one of them.
		add_action( 'wp_body_open', array( $this, 'render_notice' ), 5 );
		add_action( 'woocommerce_before_main_content', array( $this, 'render_notice' ), 5 );
	}

	/**
	 * Whether the current user is barred from buying.
	 *
	 * @return bool
	 */
	public function is_blocked(): bool {
		$user_id = get_current_user_id();

		if ( ! array_key_exists( $user_id, $this->blocked ) ) {
			$this->blocked[ $user_id ] = $this->decide();
		}

		return $this->blocked[ $user_id ];
	}

	/**
	 * Work out whether the current user may buy.
	 *
	 * @return bool
	 */
	private function decide(): bool {
		$blocked = false;
		$user_id = get_current_user_id();

		if ( $user_id > 0 ) {
			$company = $this->company();

			// A real capability check, not a role-name comparison: the pending
			// role is simply a role that does not hold this.
			$blocked = ! user_can( $user_id, self::CAP_PLACE_ORDERS )
				|| ( $company instanceof Company && ! $company->is_active() );
		}

		/**
		 * Filters whether the current user is barred from ordering.
		 *
		 * @since 0.3.0
		 *
		 * @param bool $blocked Whether ordering is blocked.
		 * @param int  $user_id Current user id, or 0 for a guest.
		 */
		return (bool) apply_filters( 'ofbcore_block_ordering', $blocked, $user_id );
	}

	/**
	 * The reason ordering is blocked, for showing to the customer.
	 *
	 * @return string
	 */
	public function reason(): string {
		$company = $this->company();
		$reason  = __( 'Your account is under review. You can browse the catalogue, but ordering is unavailable until it has been approved.', 'wpfy-b2b-wholesale' );

		if ( $company instanceof Company ) {
			$reason = match ( $company->status ) {
				Company::STATUS_PENDING   => __( 'Your account is under review. You can browse the catalogue, but ordering is unavailable until it has been approved.', 'wpfy-b2b-wholesale' ),
				Company::STATUS_REJECTED  => __( 'Your account application was not approved. Please get in touch if you think this is a mistake.', 'wpfy-b2b-wholesale' ),
				Company::STATUS_SUSPENDED => __( 'Your account is suspended. Please get in touch to restore it.', 'wpfy-b2b-wholesale' ),
				default                   => $reason,
			};
		}

		/**
		 * Filters the message shown to a customer who cannot order.
		 *
		 * @since 0.3.0
		 *
		 * @param string       $reason  The message.
		 * @param Company|null $company The company, if there is one.
		 */
		return (string) apply_filters( 'ofbcore_ordering_blocked_message', $reason, $company );
	}

	/**
	 * Hide the buy button for a blocked customer.
	 *
	 * @param bool $purchasable Whether the product can be bought.
	 * @return bool
	 */
	public function filter_purchasable( $purchasable ): bool {
		return $this->is_blocked() ? false : (bool) $purchasable;
	}

	/**
	 * Refuse an add-to-cart from a blocked customer.
	 *
	 * @param bool $passed Whether validation passed so far.
	 * @return bool
	 */
	public function block_add_to_cart( $passed ): bool {
		if ( ! $this->is_blocked() ) {
			return (bool) $passed;
		}

		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $this->reason(), 'error' );
		}

		return false;
	}

	/**
	 * Refuse a cart that a blocked customer somehow still holds.
	 *
	 * @return void
	 */
	public function block_cart(): void {
		if ( $this->is_blocked() && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $this->reason(), 'error' );
		}
	}

	/**
	 * Refuse checkout.
	 *
	 * The last line, and the one that actually matters: everything above it is
	 * there so the customer is not walked to the end of a flow they were never
	 * going to be allowed to finish.
	 *
	 * @return void
	 */
	public function block_checkout(): void {
		if ( $this->is_blocked() && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $this->reason(), 'error' );
		}
	}

	/**
	 * Render the persistent explanation.
	 *
	 * @return void
	 */
	public function render_notice(): void {
		if ( $this->notice_rendered || is_admin() || ! $this->is_blocked() ) {
			return;
		}

		$company = $this->company();

		if ( ! $company instanceof Company ) {
			return;
		}

		$this->notice_rendered = true;

		$this->templates->render(
			'account/pending-notice.php',
			array(
				'company' => $company,
				'reason'  => $this->reason(),
				'status'  => $company->status,
			)
		);
	}
}
