<?php
/**
 * Settings field value object.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One declared settings field.
 *
 * Fields are declared by modules and rendered, sanitised and stored by core.
 * A module never writes a form input or an `update_option()` call of its own.
 */
final class Field {

	public const TYPE_TEXT       = 'text';
	public const TYPE_TEXTAREA   = 'textarea';
	public const TYPE_NUMBER     = 'number';
	public const TYPE_CHECKBOX   = 'checkbox';
	public const TYPE_SELECT     = 'select';
	public const TYPE_RADIO      = 'radio';
	public const TYPE_MULTICHECK = 'multicheck';
	public const TYPE_EMAIL      = 'email';
	public const TYPE_URL        = 'url';
	public const TYPE_COLOR      = 'color';

	/**
	 * Constructor.
	 *
	 * @param string               $id          Field key, stored under the owning group.
	 * @param string               $type        One of the TYPE_* constants.
	 * @param string               $label       Translated label.
	 * @param string               $description Translated help text rendered under the input.
	 * @param mixed                $default     Value used when nothing is stored.
	 * @param array<string,string> $choices     Value => label, for select/radio/multicheck.
	 * @param array<string,mixed>  $attributes  Extra input attributes, e.g. min, max, step, placeholder.
	 * @param callable|null        $sanitize    Overrides the type's default sanitiser.
	 * @param callable|null        $render      Renders the control instead of the built-in types.
	 *                                          Receives ( string $name_prefix, mixed $value, Field $field ).
	 *                                          A module supplying one must also supply `$sanitize`.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $type = self::TYPE_TEXT,
		public readonly string $label = '',
		public readonly string $description = '',
		public readonly mixed $default = '',
		public readonly array $choices = array(),
		public readonly array $attributes = array(),
		private $sanitize = null,
		private $render = null
	) {
	}

	/**
	 * Sanitise a submitted value for storage.
	 *
	 * Every value that reaches the option passes through here. A field with no
	 * explicit sanitiser still gets a type-appropriate one; there is no path
	 * that stores raw input.
	 *
	 * @param mixed $value Raw submitted value.
	 * @return mixed Sanitised value.
	 */
	public function sanitize( mixed $value ): mixed {
		if ( is_callable( $this->sanitize ) ) {
			return call_user_func( $this->sanitize, $value, $this );
		}

		switch ( $this->type ) {
			case self::TYPE_CHECKBOX:
				return (bool) $value;

			case self::TYPE_NUMBER:
				$number = is_numeric( $value ) ? $value + 0 : ( is_numeric( $this->default ) ? $this->default + 0 : 0 );

				if ( isset( $this->attributes['min'] ) && $number < $this->attributes['min'] ) {
					$number = $this->attributes['min'] + 0;
				}

				if ( isset( $this->attributes['max'] ) && $number > $this->attributes['max'] ) {
					$number = $this->attributes['max'] + 0;
				}

				$step = $this->attributes['step'] ?? 1;

				return ( is_numeric( $step ) && floor( (float) $step ) === (float) $step ) ? (int) $number : (float) $number;

			case self::TYPE_TEXTAREA:
				return sanitize_textarea_field( (string) $value );

			case self::TYPE_EMAIL:
				return sanitize_email( (string) $value );

			case self::TYPE_URL:
				return esc_url_raw( (string) $value );

			case self::TYPE_COLOR:
				$color = sanitize_hex_color( (string) $value );

				return null === $color ? (string) $this->default : $color;

			case self::TYPE_SELECT:
			case self::TYPE_RADIO:
				$value = sanitize_text_field( (string) $value );

				return array_key_exists( $value, $this->choices ) ? $value : (string) $this->default;

			case self::TYPE_MULTICHECK:
				$values = is_array( $value ) ? $value : array();
				$values = array_map( 'sanitize_text_field', array_map( 'strval', $values ) );

				return array_values( array_intersect( $values, array_keys( $this->choices ) ) );

			default:
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * Render the input.
	 *
	 * @param string $name_prefix Form field name prefix, e.g. `ofbcore_settings[general]`.
	 * @param mixed  $value       Current value.
	 * @return void
	 */
	public function render( string $name_prefix, mixed $value ): void {
		// A module can supply a control core knows nothing about — the company
		// role/permission grid, for one — without core growing a field type for
		// every module's idea of an input.
		if ( is_callable( $this->render ) ) {
			call_user_func( $this->render, $name_prefix, $value, $this );

			if ( '' !== $this->description ) {
				printf( '<p class="description">%s</p>', wp_kses_post( $this->description ) );
			}

			return;
		}

		$name = $name_prefix . '[' . $this->id . ']';
		$id   = 'ofbcore-field-' . sanitize_html_class( $this->id );

		switch ( $this->type ) {
			case self::TYPE_CHECKBOX:
				printf(
					'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( (bool) $value, true, false )
				);
				$this->render_attributes();
				printf( ' /> %s</label>', esc_html( $this->label ) );
				break;

			case self::TYPE_TEXTAREA:
				printf( '<textarea id="%1$s" name="%2$s" class="large-text" rows="5"', esc_attr( $id ), esc_attr( $name ) );
				$this->render_attributes();
				printf( '>%s</textarea>', esc_textarea( (string) $value ) );
				break;

			case self::TYPE_SELECT:
				printf( '<select id="%1$s" name="%2$s"', esc_attr( $id ), esc_attr( $name ) );
				$this->render_attributes();
				echo '>';

				foreach ( $this->choices as $choice_value => $choice_label ) {
					printf(
						'<option value="%1$s" %2$s>%3$s</option>',
						esc_attr( (string) $choice_value ),
						selected( (string) $value, (string) $choice_value, false ),
						esc_html( (string) $choice_label )
					);
				}

				echo '</select>';
				break;

			case self::TYPE_RADIO:
				echo '<fieldset>';

				foreach ( $this->choices as $choice_value => $choice_label ) {
					printf(
						'<label style="display:block;margin-bottom:4px;"><input type="radio" name="%1$s" value="%2$s" %3$s /> %4$s</label>',
						esc_attr( $name ),
						esc_attr( (string) $choice_value ),
						checked( (string) $value, (string) $choice_value, false ),
						esc_html( (string) $choice_label )
					);
				}

				echo '</fieldset>';
				break;

			case self::TYPE_MULTICHECK:
				$selected = is_array( $value ) ? array_map( 'strval', $value ) : array();

				echo '<fieldset>';

				foreach ( $this->choices as $choice_value => $choice_label ) {
					printf(
						'<label style="display:block;margin-bottom:4px;"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label>',
						esc_attr( $name ),
						esc_attr( (string) $choice_value ),
						checked( in_array( (string) $choice_value, $selected, true ), true, false ),
						esc_html( (string) $choice_label )
					);
				}

				echo '</fieldset>';
				break;

			default:
				printf(
					'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" class="regular-text"',
					esc_attr( $this->type ),
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value )
				);
				$this->render_attributes();
				echo ' />';
				break;
		}

		if ( '' !== $this->description ) {
			printf( '<p class="description">%s</p>', wp_kses_post( $this->description ) );
		}
	}

	/**
	 * Print allowlisted attributes, escaping each value at output time.
	 *
	 * @return void
	 */
	private function render_attributes(): void {
		$allowed = array( 'min', 'max', 'step', 'placeholder', 'pattern', 'required', 'readonly', 'disabled', 'autocomplete', 'maxlength' );

		foreach ( $this->attributes as $key => $value ) {
			if ( ! in_array( $key, $allowed, true ) || ( ! is_bool( $value ) && ! is_scalar( $value ) ) ) {
				continue;
			}

			if ( is_bool( $value ) ) {
				if ( $value ) {
					printf( ' %s', esc_attr( $key ) );
				}

				continue;
			}

			printf( ' %1$s="%2$s"', esc_attr( $key ), esc_attr( (string) $value ) );
		}
	}
}
