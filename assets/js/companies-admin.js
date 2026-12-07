/**
 * OFB Core — Companies admin behaviour.
 *
 * Two small jobs: the shipping-address repeater, and a confirmation on the
 * actions that remove somebody. No build step and no dependencies — this is
 * enhancement over markup that already works without it, apart from adding a
 * second address, which is the one thing that genuinely needs script.
 *
 * @since 0.2.0
 */
( function ( document ) {
	'use strict';

	var strings = window.ofbCoreCompaniesAdmin || {};

	/**
	 * Wire one repeater.
	 *
	 * @param {HTMLElement} root Repeater container.
	 */
	function initRepeater( root ) {
		var items = root.querySelector( '[data-ofbcore-repeater-items]' );
		var template = root.querySelector( '[data-ofbcore-repeater-template]' );
		var addButton = root.querySelector( '[data-ofbcore-repeater-add]' );

		if ( ! items || ! template || ! addButton ) {
			return;
		}

		// Start the counter past every row already on the page, so a new row
		// never reuses an index and silently overwrites an existing address.
		var nextIndex = items.querySelectorAll( '[data-ofbcore-repeater-item]' ).length;

		addButton.addEventListener( 'click', function () {
			var markup = template.innerHTML.replace( /__index__/g, String( nextIndex ) );
			var holder = document.createElement( 'div' );

			holder.innerHTML = markup;

			var row = holder.firstElementChild;

			if ( ! row ) {
				return;
			}

			items.appendChild( row );
			nextIndex += 1;

			var firstField = row.querySelector( 'input, select, textarea' );

			if ( firstField ) {
				firstField.focus();
			}
		} );

		items.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-ofbcore-repeater-remove]' );

			if ( ! button ) {
				return;
			}

			event.preventDefault();

			var row = button.closest( '[data-ofbcore-repeater-item]' );

			if ( ! row ) {
				return;
			}

			// A saved address is real data, so removing one is confirmed. The
			// list is re-indexed on save, so gaps left behind do not matter.
			if ( ! window.confirm( strings.confirmRemoveAddress || 'Remove this address?' ) ) {
				return;
			}

			row.remove();
		} );
	}

	function initConfirmations() {
		document.addEventListener( 'click', function ( event ) {
			var trigger = event.target.closest( '[data-ofbcore-confirm]' );

			if ( ! trigger ) {
				return;
			}

			if ( ! window.confirm( strings.confirmRemoveMember || 'Are you sure?' ) ) {
				event.preventDefault();
			}
		} );
	}

	function start() {
		document.querySelectorAll( '[data-ofbcore-repeater]' ).forEach( initRepeater );
		initConfirmations();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )( document );

/**
 * Conditional form rows.
 *
 * A control marked `data-ofbcore-toggle="scope"` shows only the rows whose
 * class is `ofbcore-when-scope-<value>` for whatever it is currently set to.
 * Every row exists in the markup either way, so with script unavailable the
 * whole form is visible and the server validates it exactly the same.
 *
 * @since 0.4.0
 */
( function ( document ) {
	'use strict';

	function sync( control ) {
		var group = control.getAttribute( 'data-ofbcore-toggle' );

		if ( ! group ) {
			return;
		}

		var prefix = 'ofbcore-when-' + group + '-';

		document.querySelectorAll( '[class*="' + prefix + '"]' ).forEach( function ( row ) {
			var wanted = prefix + control.value;

			row.hidden = ! row.classList.contains( wanted );
		} );
	}

	function start() {
		var controls = document.querySelectorAll( '[data-ofbcore-toggle]' );

		controls.forEach( function ( control ) {
			sync( control );
			control.addEventListener( 'change', function () {
				sync( control );
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )( document );
