/**
 * OFB Core — "Pay on account" on the block checkout.
 *
 * Written against the globals WooCommerce already puts on a checkout page
 * rather than compiled from @woocommerce/blocks-registry, because this plugin
 * ships no build step and a payment method is not worth introducing one for.
 *
 * The purchase order reference travels back to PHP through `paymentMethodData`,
 * which the Store API unpacks into `$_POST` before the gateway runs — so the
 * gateway reads one field name whether the order came from this checkout or the
 * classic one.
 *
 * @since 0.7.0
 */
( function ( wc, wp ) {
	'use strict';

	if ( ! wc || ! wc.wcBlocksRegistry || ! wc.wcSettings || ! wp || ! wp.element ) {
		return;
	}

	var registry = wc.wcBlocksRegistry;
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var decode = wp && wp.htmlEntities ? wp.htmlEntities.decodeEntities : function ( s ) {
		return s;
	};

	var settings = wc.wcSettings.getSetting( 'ofbcore_net_terms_data', null );

	// Nothing to register when the gateway did not declare itself active — the
	// customer has no company, no credit account, or the method is switched off.
	if ( ! settings ) {
		return;
	}

	var strings = settings.strings || {};

	/**
	 * The label shown in the payment method list.
	 */
	function Label( props ) {
		var PaymentMethodLabel = props.components.PaymentMethodLabel;

		return el( PaymentMethodLabel, { text: decode( settings.title || '' ) } );
	}

	/**
	 * The panel that opens when the method is chosen.
	 */
	function Content( props ) {
		var state = useState( '' );
		var reference = state[ 0 ];
		var setReference = state[ 1 ];

		// WooCommerce's text field is a floating-label control, and `is-active`
		// is what drives it: the label lifts and shrinks, and the input gains
		// the top padding that makes room for it. Their own React component
		// sets the class; this markup is hand-written, so it has to keep the
		// same state itself or the label sits over the value being typed.
		var focusState = useState( false );
		var focused = focusState[ 0 ];
		var setFocused = focusState[ 1 ];

		var eventRegistration = props.eventRegistration || {};
		var emitResponse = props.emitResponse || {};
		var onPaymentSetup = eventRegistration.onPaymentSetup;

		useEffect(
			function () {
				if ( typeof onPaymentSetup !== 'function' ) {
					return;
				}

				var unsubscribe = onPaymentSetup(
					function () {
						if ( settings.poRequired && reference.trim() === '' ) {
							return {
								type: emitResponse.responseTypes ? emitResponse.responseTypes.ERROR : 'error',
								message: strings.poMissing,
								messageContext: emitResponse.noticeContexts
									? emitResponse.noticeContexts.PAYMENTS
									: undefined
							};
						}

						var data = {};
						data[ settings.poField ] = reference.trim();

						return {
							type: emitResponse.responseTypes ? emitResponse.responseTypes.SUCCESS : 'success',
							meta: { paymentMethodData: data }
						};
					}
				);

				return unsubscribe;
			},
			[ onPaymentSetup, reference, emitResponse ]
		);

		var inputId = 'ofbcore-po-reference';
		var active = focused || reference !== '';

		return el(
			'div',
			{ className: 'ofbcore-net-terms' },
			settings.description
				? el( 'p', { className: 'ofbcore-net-terms__description' }, decode( settings.description ) )
				: null,
			strings.balance
				? el( 'p', { className: 'ofbcore-net-terms__balance' }, decode( strings.balance ) )
				: null,
			el(
				'div',
				{
					className: 'ofbcore-net-terms__field wc-block-components-text-input'
						+ ( active ? ' is-active' : '' )
				},
				// Input first, label immediately after it, nothing in between —
				// the same shape WooCommerce's own address fields render. The
				// stylesheet reaches the label through `input:-webkit-autofill +
				// label`, which only works on an adjacent sibling.
				el( 'input', {
					id: inputId,
					type: 'text',
					value: reference,
					maxLength: 64,
					autoComplete: 'off',
					required: !! settings.poRequired,
					onFocus: function () {
						setFocused( true );
					},
					onBlur: function () {
						setFocused( false );
					},
					onChange: function ( event ) {
						setReference( event.target.value );
					}
				} ),
				el(
					'label',
					{ htmlFor: inputId },
					decode( strings.poLabel || '' ),
					settings.poRequired ? ' *' : ''
				)
			),
			// Outside the field, not inside it. `.wc-block-components-text-input`
			// sets `line-height: 0` and `white-space: nowrap` so its absolutely
			// positioned label cannot wrap; anything else parked in there is laid
			// out on one collapsed line and runs past the edge of the box.
			el(
				'p',
				{ className: 'ofbcore-net-terms__hint' },
				decode( settings.poRequired ? strings.poRequired : strings.poOptional )
			)
		);
	}

	registry.registerPaymentMethod( {
		name: 'ofbcore_net_terms',
		label: el( Label, null ),
		content: el( Content, null ),
		edit: el( Content, null ),
		placeOrderButtonLabel: undefined,
		canMakePayment: function () {
			// Availability is the server's decision, and it has already made it:
			// this script is only enqueued when the gateway said it was active.
			return true;
		},
		ariaLabel: decode( settings.title || '' ),
		supports: {
			features: settings.supports || [ 'products' ]
		}
	} );
} )( window.wc, window.wp );
