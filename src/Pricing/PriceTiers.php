<?php
/**
 * Price tier registry.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing;

use OFB\Core\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The named price bands a company can sit on — Trade, Gold, OEM, whatever the
 * shop calls them.
 *
 * A tier is not a company role. Owner, Buyer and Approver describe what someone
 * may do inside their company; a tier describes what their company pays, and
 * everyone at that company pays it regardless of their role. Phase 1's
 * `default_price_tier_id` on the company record is which tier they are on; a
 * rule scoped to `role` names the tier it prices.
 *
 * Which tiers exist is admin-UI data — a commercial decision that changes
 * nothing structural — so it is a setting rather than a filter. The setting
 * feeds `ofbcore_price_tiers`, which is the filter Phase 1 already reads to
 * decide whether to show a tier selector on the company screen.
 */
final class PriceTiers {

	/**
	 * Settings key the tier definitions live under.
	 */
	public const SETTING_KEY = 'tiers';

	/**
	 * Memoised tiers.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $tiers = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings store.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * Wire the hook Phase 1's company screen reads.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'ofbcore_price_tiers', array( $this, 'all' ) );
		add_action( 'ofbcore_after_settings_save', array( $this, 'flush' ) );
	}

	/**
	 * Every tier.
	 *
	 * @return array<string, string> Tier slug => label.
	 */
	public function all(): array {
		if ( null !== $this->tiers ) {
			return $this->tiers;
		}

		$this->tiers = self::parse( (string) $this->settings->get( PricingModule::ID . '.' . self::SETTING_KEY, '' ) );

		return $this->tiers;
	}

	/**
	 * Whether a tier exists.
	 *
	 * @param string $slug Tier slug.
	 * @return bool
	 */
	public function exists( string $slug ): bool {
		return '' !== $slug && array_key_exists( $slug, $this->all() );
	}

	/**
	 * Translated label for a tier, falling back to the raw slug.
	 *
	 * @param string $slug Tier slug.
	 * @return string
	 */
	public function label( string $slug ): string {
		return $this->all()[ $slug ] ?? $slug;
	}

	/**
	 * Drop the memoised list after a settings save.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->tiers = null;
	}

	/**
	 * Parse the stored definition into slug => label.
	 *
	 * One tier per line, either `slug|Label` or just a label, from which a slug
	 * is derived. Deliberately a plain textarea: a repeater UI for four lines of
	 * text is a lot of JavaScript to maintain for very little.
	 *
	 * @param string $raw Stored value.
	 * @return array<string, string>
	 */
	public static function parse( string $raw ): array {
		$tiers = array();

		$lines = preg_split( '/\r\n|\r|\n/', $raw );

		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$line = trim( (string) $line );

			if ( '' === $line ) {
				continue;
			}

			if ( str_contains( $line, '|' ) ) {
				list( $slug, $label ) = array_map( 'trim', explode( '|', $line, 2 ) );
			} else {
				$slug  = $line;
				$label = $line;
			}

			$slug  = sanitize_key( $slug );
			$label = sanitize_text_field( '' !== $label ? $label : $slug );

			if ( '' === $slug ) {
				continue;
			}

			$tiers[ $slug ] = $label;
		}

		return $tiers;
	}

	/**
	 * Sanitise the settings field.
	 *
	 * Round-trips through the parser so what is stored is always something the
	 * parser will read back the same way.
	 *
	 * @param mixed $value Raw submitted value.
	 * @return string
	 */
	public static function sanitize_setting( mixed $value ): string {
		$lines = array();

		foreach ( self::parse( (string) $value ) as $slug => $label ) {
			$lines[] = $slug . '|' . $label;
		}

		return implode( "\n", $lines );
	}
}
