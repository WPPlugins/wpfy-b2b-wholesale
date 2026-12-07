/**
 * OFB Core — front-end runtime.
 *
 * Deliberately small. The plugin renders server-side; this exists so modules
 * have one place to hang behaviour and one event bus to talk over, rather than
 * each shipping its own bundle and its own conventions.
 *
 * @since 0.1.0
 */
( function ( window, document ) {
	'use strict';

	/**
	 * Public namespace. Modules attach to this rather than to `window`.
	 */
	var OFBCore = {
		version: '0.1.0',

		/**
		 * Registered module initialisers, in registration order.
		 */
		modules: [],

		/**
		 * Register a behaviour to run once the DOM is ready.
		 *
		 * @param {string}   name Module identifier, for debugging.
		 * @param {Function} init Called with the document as its argument.
		 */
		register: function ( name, init ) {
			if ( typeof init !== 'function' ) {
				return;
			}

			OFBCore.modules.push( { name: name, init: init } );

			if ( OFBCore.ready ) {
				OFBCore.run( { name: name, init: init } );
			}
		},

		/**
		 * Run one registered module, isolating a failure to that module.
		 *
		 * @param {Object} module Registered module.
		 */
		run: function ( module ) {
			try {
				module.init( document );
			} catch ( error ) {
				if ( window.console && window.console.error ) {
					window.console.error( 'OFB Core: module "' + module.name + '" failed to start.', error );
				}
			}
		},

		/**
		 * Emit a namespaced event other code can listen for.
		 *
		 * @param {string} name   Event name, without the `ofbcore:` prefix.
		 * @param {Object} detail Event payload.
		 */
		emit: function ( name, detail ) {
			document.dispatchEvent(
				new CustomEvent( 'ofbcore:' + name, {
					bubbles: true,
					detail: detail || {}
				} )
			);
		},

		/**
		 * Whether the DOM is ready and registered modules have run.
		 */
		ready: false
	};

	function start() {
		OFBCore.ready = true;
		OFBCore.modules.forEach( OFBCore.run );
		OFBCore.emit( 'ready', {} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}

	window.OFBCore = OFBCore;
} )( window, document );
