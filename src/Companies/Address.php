<?php
/**
 * Address value object.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

defined( 'ABSPATH' ) || exit;

/**
 * A postal address belonging to a company.
 *
 * Field names deliberately mirror WooCommerce's own address keys, so a company
 * address can be handed straight to an order or a customer object in Phase 6
 * without a translation layer in between.
 *
 * Addresses are stored as JSON rather than PHP-serialised. Serialised data in a
 * database column is an object-injection surface the moment anything else can
 * write to that row, and it cannot be read by anything but PHP.
 */
final class Address {

	/**
	 * The only keys an address may contain.
	 *
	 * Anything else submitted is discarded rather than stored, so a malformed
	 * or hostile payload cannot smuggle extra data into the column.
	 *
	 * @var string[]
	 */
	private const FIELDS = array(
		'label',
		'first_name',
		'last_name',
		'company',
		'address_1',
		'address_2',
		'city',
		'state',
		'postcode',
		'country',
		'phone',
		'email',
	);

	/**
	 * Address values, keyed by field.
	 *
	 * @var array<string, string>
	 */
	private array $values;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $values Raw address values.
	 */
	public function __construct( array $values = array() ) {
		$this->values = self::sanitize( $values );
	}

	/**
	 * Build from a stored or submitted array.
	 *
	 * @param mixed $values Raw values.
	 * @return self
	 */
	public static function from( mixed $values ): self {
		return new self( is_array( $values ) ? $values : array() );
	}

	/**
	 * Build a list of addresses from a stored or submitted array of arrays.
	 *
	 * @param mixed $entries Raw list.
	 * @return self[]
	 */
	public static function list_from( mixed $entries ): array {
		if ( ! is_array( $entries ) ) {
			return array();
		}

		$addresses = array();

		foreach ( $entries as $values ) {
			$address = self::from( $values );

			if ( ! $address->is_empty() ) {
				$addresses[] = $address;
			}
		}

		return $addresses;
	}

	/**
	 * Sanitise a raw address, dropping unknown keys.
	 *
	 * @param array<string, mixed> $values Raw values.
	 * @return array<string, string>
	 */
	private static function sanitize( array $values ): array {
		$clean = array();

		foreach ( self::FIELDS as $field ) {
			$value = $values[ $field ] ?? '';
			$raw   = is_scalar( $value ) ? (string) $value : '';

			$clean[ $field ] = match ( $field ) {
				'email'   => self::sanitize_email( $raw ),
				'country' => self::sanitize_country( $raw ),
				default   => sanitize_text_field( $raw ),
			};
		}

		return $clean;
	}

	/**
	 * Sanitise and validate an optional email address.
	 *
	 * @param string $value Submitted email.
	 * @return string
	 */
	private static function sanitize_email( string $value ): string {
		$email = sanitize_email( $value );

		return is_email( $email ) ? $email : '';
	}

	/**
	 * Sanitise and validate an optional ISO 3166-1 alpha-2 country code.
	 *
	 * @param string $value Submitted country code.
	 * @return string
	 */
	private static function sanitize_country( string $value ): string {
		$value = strtoupper( sanitize_text_field( trim( $value ) ) );

		return 1 === preg_match( '/^[A-Z]{2}$/', $value ) ? $value : '';
	}

	/**
	 * One field's value.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	public function get( string $field ): string {
		return $this->values[ $field ] ?? '';
	}

	/**
	 * The whole address as an array.
	 *
	 * @return array<string, string>
	 */
	public function to_array(): array {
		return $this->values;
	}

	/**
	 * Whether every field is blank.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		foreach ( $this->values as $value ) {
			if ( '' !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The field names an address may contain.
	 *
	 * @return string[]
	 */
	public static function fields(): array {
		return self::FIELDS;
	}

	/**
	 * A single-line, human-readable rendering.
	 *
	 * @param string $separator Separator between parts.
	 * @return string
	 */
	public function to_string( string $separator = ', ' ): string {
		$parts = array_filter(
			array(
				trim( $this->get( 'first_name' ) . ' ' . $this->get( 'last_name' ) ),
				$this->get( 'company' ),
				$this->get( 'address_1' ),
				$this->get( 'address_2' ),
				$this->get( 'city' ),
				$this->get( 'state' ),
				$this->get( 'postcode' ),
				$this->get( 'country' ),
			),
			static fn( string $part ): bool => '' !== $part
		);

		/**
		 * Filters the single-line rendering of a company address.
		 *
		 * @since 0.2.0
		 *
		 * @param string  $formatted Formatted address.
		 * @param Address $address   The address.
		 */
		return (string) apply_filters( 'ofbcore_company_address_string', implode( $separator, $parts ), $this );
	}
}
