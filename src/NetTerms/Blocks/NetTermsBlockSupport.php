<?php
/**
 * Block checkout support for the net terms gateway.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use OFB\Core\Companies\Company;
use OFB\Core\NetTerms\CreditAccount;
use OFB\Core\NetTerms\Gateway;
use OFB\Core\NetTerms\NetTermsModule;

defined( 'ABSPATH' ) || exit;

/**
 * Makes "Pay on account" appear on the block checkout.
 *
 * A classic `WC_Payment_Gateway` is invisible to the Checkout block: the block
 * builds its payment list from a separate registry, and a gateway that has not
 * registered here simply is not offered. For a B2B plugin that is not a cosmetic
 * gap — it is the payment method the whole module exists for, missing from the
 * checkout most modern stores actually use.
 *
 * The script is written against the globals WooCommerce already puts on the
 * page (`wc.wcBlocksRegistry`, `wc.wcSettings`, `wp.element`) rather than being
 * compiled from a package, because this plugin ships no build step and a
 * checkout integration is not worth introducing one for.
 */
final class NetTermsBlockSupport extends AbstractPaymentMethodType {

	/**
	 * Payment method name, matching the gateway's id.
	 *
	 * @var string
	 */
	protected $name = Gateway::ID;

	/**
	 * Script handle.
	 */
	private const HANDLE = 'ofbcore-net-terms-blocks';

	/**
	 * Constructor.
	 *
	 * @param NetTermsModule $module Net terms module.
	 */
	public function __construct( private readonly NetTermsModule $module ) {
	}

	/**
	 * Read the gateway's own settings.
	 *
	 * @return void
	 */
	public function initialize(): void {
		$this->settings = (array) get_option( 'woocommerce_' . Gateway::ID . '_settings', array() );
	}

	/**
	 * Whether to offer the method on this checkout.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		$gateway = $this->gateway();

		return $gateway instanceof Gateway && $gateway->is_available();
	}

	/**
	 * Register the script and hand back its handle.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles(): array {
		$path = OFBCORE_PATH . 'assets/js/net-terms-blocks.js';

		if ( ! is_readable( $path ) ) {
			$this->module->logger()->error( 'Block checkout script missing.', array( 'path' => 'js/net-terms-blocks.js' ) );

			return array();
		}

		wp_register_script(
			self::HANDLE,
			OFBCORE_URL . 'assets/js/net-terms-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			OFBCORE_VERSION,
			true
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( self::HANDLE, 'wpfy-b2b-wholesale' );
		}

		return array( self::HANDLE );
	}

	/**
	 * What the script needs to know.
	 *
	 * @return array<string, mixed>
	 */
	public function get_payment_method_data(): array {
		$company = $this->module->current_company();
		$credit  = $this->module->credit();

		return array(
			'title'       => (string) ( $this->settings['title'] ?? __( 'Pay on account', 'wpfy-b2b-wholesale' ) ),
			'description' => (string) ( $this->settings['description'] ?? '' ),
			'supports'    => $this->gateway() instanceof Gateway ? array_filter( $this->gateway()->supports, array( $this->gateway(), 'supports' ) ) : array( 'products' ),
			'poField'     => Gateway::PO_FIELD,
			'poRequired'  => $this->module->purchase_orders()->is_required( $company ),
			'available'   => $company instanceof Company ? (float) $credit->available( $company ) : 0.0,
			'limit'       => $company instanceof Company ? (float) $company->credit_limit : 0.0,
			'companyName' => $company instanceof Company ? $company->name : '',
			'strings'     => array(
				'poLabel'    => __( 'Your purchase order reference', 'wpfy-b2b-wholesale' ),
				'poOptional' => __( 'Optional. If you give one, it goes on the invoice.', 'wpfy-b2b-wholesale' ),
				'poRequired' => __( 'Your account is set up to need one. It goes on the invoice.', 'wpfy-b2b-wholesale' ),
				'poMissing'  => __( 'Please enter your purchase order reference.', 'wpfy-b2b-wholesale' ),
				'balance'    => sprintf(
					/* translators: 1: credit still available, 2: the credit limit. */
					__( 'You have %1$s available of a %2$s limit.', 'wpfy-b2b-wholesale' ),
					$company instanceof Company ? CreditAccount::money( $credit->available( $company ) ) : '',
					$company instanceof Company ? CreditAccount::money( $company->credit_limit ) : ''
				),
			),
		);
	}

	/**
	 * The gateway instance WooCommerce is holding.
	 *
	 * @return Gateway|null
	 */
	private function gateway(): ?Gateway {
		if ( ! function_exists( 'WC' ) || null === WC()->payment_gateways() ) {
			return null;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();

		return $gateways[ Gateway::ID ] ?? null;
	}
}
