/**
 * OFB Core — the bulk order pad.
 *
 * Progressive enhancement, strictly. Everything the pad does works with this
 * file absent: the rows are real inputs in a real form, and the server resolves
 * every one of them on submit whatever the browser did or did not manage. What
 * this adds is the answer arriving while you type instead of after you commit,
 * which on a fifty-line order is the difference between a tool and a chore.
 *
 * @since 0.6.0
 */
( function ( window, document ) {
	'use strict';

	var settings = window.ofbCoreBulkOrder || {};

	/**
	 * Fetch what the server makes of one row.
	 *
	 * @param {string}   sku  Part number.
	 * @param {number}   qty  Quantity.
	 * @param {Function} done Called with the payload, or null on any failure.
	 */
	function lookup( sku, qty, done ) {
		var body = new window.FormData();

		body.append( 'action', settings.action );
		body.append( 'nonce', settings.nonce );
		body.append( 'sku', sku );
		body.append( 'qty', String( qty ) );

		window
			.fetch( settings.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: body
			} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				done( payload && payload.success ? payload.data : null );
			} )
			.catch( function () {
				// A failed lookup is a cosmetic loss, not an error worth
				// shouting about: the row still submits and the server still
				// has the last word on it.
				done( null );
			} );
	}

	/**
	 * Write a lookup result into its row.
	 *
	 * @param {HTMLElement} row  The row.
	 * @param {Object|null} data The payload.
	 */
	function paint( row, data ) {
		var name = row.querySelector( '[data-ofbcore-name]' );
		var price = row.querySelector( '[data-ofbcore-price]' );
		var total = row.querySelector( '[data-ofbcore-total]' );

		if ( ! data ) {
			row.classList.remove( 'ofbcore-bulk-order__row--error', 'ofbcore-bulk-order__row--quote' );

			if ( name ) {
				name.textContent = '';
			}

			if ( price ) {
				price.textContent = '';
			}

			if ( total ) {
				total.textContent = '';
			}

			return;
		}

		row.classList.toggle( 'ofbcore-bulk-order__row--error', ! data.ok );
		row.classList.toggle( 'ofbcore-bulk-order__row--quote', data.destination === 'quote' );

		if ( name ) {
			name.textContent = '';

			if ( data.ok && data.name ) {
				var strong = document.createElement( 'strong' );
				strong.textContent = data.name;
				name.appendChild( strong );
			}

			if ( data.reason ) {
				var note = document.createElement( 'span' );
				note.className = 'ofbcore-bulk-order__reason';
				note.textContent = data.reason;
				name.appendChild( note );
			}
		}

		// The server sends `wc_price()` markup — a currency span, not user
		// input — so innerHTML is what it is for. Everything a customer typed
		// goes through textContent above.
		if ( price ) {
			price.innerHTML = data.priceHtml || '';
		}

		if ( total ) {
			total.innerHTML = data.totalHtml || '';
		}
	}

	/**
	 * Watch one row and keep it resolved.
	 *
	 * @param {HTMLElement} row The row.
	 */
	function watch( row ) {
		if ( row.ofbcoreWatched ) {
			return;
		}

		row.ofbcoreWatched = true;

		var sku = row.querySelector( '[data-ofbcore-sku]' );
		var qty = row.querySelector( '[data-ofbcore-qty]' );
		var timer = null;
		var last = '';

		function refresh( immediate ) {
			var value = sku ? sku.value.trim() : '';
			var amount = qty ? parseInt( qty.value, 10 ) || 1 : 1;
			var key = value + '|' + amount;

			window.clearTimeout( timer );

			if ( value === '' ) {
				last = '';
				paint( row, null );

				return;
			}

			if ( key === last ) {
				return;
			}

			timer = window.setTimeout(
				function () {
					last = key;

					lookup( value, amount, function ( data ) {
						paint( row, data );
					} );
				},
				immediate ? 0 : 350
			);
		}

		if ( sku ) {
			sku.addEventListener( 'input', function () {
				refresh( false );
			} );

			sku.addEventListener( 'change', function () {
				refresh( true );
			} );
		}

		if ( qty ) {
			qty.addEventListener( 'input', function () {
				refresh( false );
			} );
		}

		var remove = row.querySelector( '[data-ofbcore-remove]' );

		if ( remove ) {
			remove.addEventListener( 'click', function () {
				var body = row.parentNode;

				// Never leave the pad with nothing to type into.
				if ( body && body.querySelectorAll( '[data-ofbcore-bulk-row]' ).length > 1 ) {
					row.parentNode.removeChild( row );
				} else if ( sku ) {
					sku.value = '';
					refresh( true );
				}
			} );
		}
	}

	/**
	 * Add an empty row by cloning the last one.
	 *
	 * @param {HTMLElement} body The table body.
	 * @return {HTMLElement|null} The new row.
	 */
	function addRow( body ) {
		var rows = body.querySelectorAll( '[data-ofbcore-bulk-row]' );
		var last = rows[ rows.length - 1 ];

		if ( ! last ) {
			return null;
		}

		var max = parseInt( body.parentNode.getAttribute( 'data-max-rows' ), 10 ) || 0;

		if ( max > 0 && rows.length >= max ) {
			return null;
		}

		var fresh = last.cloneNode( true );

		fresh.ofbcoreWatched = false;
		fresh.classList.remove( 'ofbcore-bulk-order__row--error', 'ofbcore-bulk-order__row--quote' );

		Array.prototype.forEach.call( fresh.querySelectorAll( 'input' ), function ( input ) {
			input.value = input.getAttribute( 'type' ) === 'number' ? '1' : '';
		} );

		Array.prototype.forEach.call(
			fresh.querySelectorAll( '[data-ofbcore-name], [data-ofbcore-price], [data-ofbcore-total]' ),
			function ( cell ) {
				cell.textContent = '';
			}
		);

		body.appendChild( fresh );
		watch( fresh );

		return fresh;
	}

	window.OFBCore.register( 'bulk-order', function ( doc ) {
		var table = doc.querySelector( '[data-ofbcore-bulk-table]' );

		if ( ! table || ! settings.ajaxUrl ) {
			return;
		}

		var body = table.querySelector( '[data-ofbcore-bulk-rows]' );

		if ( ! body ) {
			return;
		}

		Array.prototype.forEach.call( body.querySelectorAll( '[data-ofbcore-bulk-row]' ), watch );

		var button = doc.querySelector( '[data-ofbcore-add-row]' );

		if ( button ) {
			button.addEventListener( 'click', function () {
				var fresh = addRow( body );

				if ( ! fresh ) {
					return;
				}

				var input = fresh.querySelector( '[data-ofbcore-sku]' );

				if ( input ) {
					input.focus();
				}
			} );
		}

		// Typing into the last row means the customer is not finished, so give
		// them somewhere to go next without asking for it.
		body.addEventListener( 'input', function ( event ) {
			if ( ! event.target.matches( '[data-ofbcore-sku]' ) || event.target.value === '' ) {
				return;
			}

			var rows = body.querySelectorAll( '[data-ofbcore-bulk-row]' );

			if ( rows[ rows.length - 1 ].contains( event.target ) ) {
				addRow( body );
			}
		} );
	} );
} )( window, document );
