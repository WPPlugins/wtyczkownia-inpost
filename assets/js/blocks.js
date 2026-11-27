/**
 * Cart & Checkout blocks integration (no build step, plain wp.element).
 */
( function () {
	'use strict';

	var picker = window.WtyczkowniaInPost;
	var blocksCheckout = window.wc && window.wc.blocksCheckout;
	if ( ! picker || ! blocksCheckout || ! window.wp || ! window.wp.plugins ) {
		return;
	}

	var el = window.wp.element.createElement;
	var useState = window.wp.element.useState;
	var useEffect = window.wp.element.useEffect;
	var useRef = window.wp.element.useRef;
	var SELECTION = picker.config.selection || {};
	var useSelect = window.wp.data.useSelect;
	var useDispatch = window.wp.data.useDispatch;
	var Fill = blocksCheckout.ExperimentalOrderShippingPackages;
	var extensionCartUpdate = blocksCheckout.extensionCartUpdate;

	var NS = 'wtyczkownia-inpost';
	var LOCKER_IDS = picker.config.lockerIds || [ 'wtyczkownia_parcel_locker' ];
	var COD_GATEWAYS = ( picker.config.cod && picker.config.cod.gateways ) || [];
	var ERROR_KEY = 'wtyczkownia-parcel-locker';
	var t = picker.config.i18n;

	function isCheckoutPage() {
		return !! document.querySelector( '.wp-block-woocommerce-checkout, .wc-block-checkout' );
	}

	function ParcelLockerField() {
		var data = useSelect( function ( select ) {
			var store = select( 'wc/store/cart' );
			var cart = store.getCartData();
			var validation = select( 'wc/store/validation' );
			return {
				packages: cart.shippingRates || [],
				point: ( cart.extensions && cart.extensions[ NS ] && cart.extensions[ NS ].point ) || null,
				address: cart.shippingAddress || {},
				error: validation ? validation.getValidationError( ERROR_KEY ) : null,
			};
		}, [] );
		var validationDispatch = useDispatch( 'wc/store/validation' );
		var saving = useState( false );

		var chosenRate = null;
		data.packages.forEach( function ( pkg ) {
			( pkg.shipping_rates || [] ).forEach( function ( r ) {
				if ( r.selected && LOCKER_IDS.indexOf( r.method_id ) > -1 ) {
					chosenRate = r;
				}
			} );
		} );
		var chosen = !! chosenRate;
		var mode = ( chosenRate && SELECTION[ chosenRate.instance_id ] ) || 'both';
		var editing = useState( false );
		var comboRef = useRef( null );
		var comboApi = useRef( null );
		var showChooser = ! data.point || editing[ 0 ];

		var needsError = chosen && ! data.point && isCheckoutPage();

		useEffect( function () {
			if ( ! validationDispatch ) {
				return;
			}
			if ( needsError ) {
				var errors = {};
				errors[ ERROR_KEY ] = { message: t.missingPoint, hidden: true };
				validationDispatch.setValidationErrors( errors );
			} else {
				validationDispatch.clearValidationError( ERROR_KEY );
			}
		}, [ needsError ] );

		useEffect( function () {
			return function () {
				if ( validationDispatch ) {
					validationDispatch.clearValidationError( ERROR_KEY );
				}
			};
		}, [] );

		// Mount the vanilla search drop-down into its slot.
		useEffect( function () {
			if ( ! comboRef.current || comboRef.current.getAttribute( 'data-ready' ) ) {
				return;
			}
			comboRef.current.setAttribute( 'data-ready', '1' );
			comboApi.current = picker.combobox( comboRef.current, { onSelect: savePoint } );
			if ( editing[ 0 ] ) {
				comboApi.current.focus();
			}
		} );

		if ( ! chosen ) {
			return null;
		}

		function savePoint( point ) {
			saving[ 1 ]( true );
			extensionCartUpdate( { namespace: NS, data: { point: point } } )
				.then( function () {
					editing[ 1 ]( false );
				} )
				.catch( function () {
					window.alert( t.saveError );
				} )
				.finally( function () {
					saving[ 1 ]( false );
				} );
		}

		function onChange() {
			if ( 'map' === mode ) {
				openPicker();
			} else {
				editing[ 1 ]( true );
			}
		}

		function openPicker() {
			var a = data.address;
			var query = [ a.address_1, a.postcode, a.city ].filter( Boolean ).join( ' ' ) || window.wtyczkowniaInPostQuery || '';
			picker.open( {
				query: data.point ? '' : query,
				current: data.point,
				onSelect: savePoint,
			} );
		}

		var showError = data.error && ! data.error.hidden;

		return el(
			'div',
			{ className: 'wtyczk-pl-field wtyczk-pl-field--blocks', style: saving[ 0 ] ? { opacity: 0.5 } : null },
			data.point && ! showChooser
				? el(
						'div',
						{ className: 'wtyczk-pl-card', key: 'card' },
						el( 'span', { className: 'wtyczk-pl-card-icon', 'aria-hidden': 'true' } ),
						el(
							'span',
							{ className: 'wtyczk-pl-card-text' },
							el( 'strong', null, data.point.name ),
							el( 'span', null, [ data.point.line1, data.point.line2 ].filter( Boolean ).join( ', ' ) ),
							data.point.description ? el( 'em', null, data.point.description ) : null
						),
						el( 'button', { type: 'button', className: 'wtyczk-pl-change', onClick: onChange }, t.change )
				  )
				: el(
						'div',
						{ className: 'wtyczk-pl-chooser', key: 'chooser' },
						'map' !== mode ? el( 'div', { className: 'wtyczk-pl-combo-slot', ref: comboRef } ) : null,
						'both' === mode ? el( 'span', { className: 'wtyczk-pl-or' }, t.or ) : null,
						'select' !== mode
							? el( 'button', { type: 'button', className: 'wtyczk-pl-trigger', onClick: openPicker }, 'both' === mode ? t.chooseOnMap : t.choose )
							: null,
						data.point
							? el( 'button', { type: 'button', className: 'wtyczk-pl-cancel', onClick: function () {
								editing[ 1 ]( false );
							} }, t.cancel )
							: null
				  ),
			showError ? el( 'div', { className: 'wtyczk-pl-error', role: 'alert' }, data.error.message ) : null
		);
	}

	/**
	 * Sends the active payment method to the server whenever it switches
	 * between COD and non-COD, so the shipping rates are recalculated.
	 */
	var lastCod = null;
	function PaymentWatcher() {
		var active = useSelect( function ( select ) {
			var payment = select( 'wc/store/payment' );
			return payment && payment.getActivePaymentMethod ? payment.getActivePaymentMethod() : '';
		}, [] );

		useEffect( function () {
			if ( ! active || ! isCheckoutPage() ) {
				return;
			}
			var cod = COD_GATEWAYS.indexOf( active ) > -1;
			if ( cod === lastCod ) {
				return;
			}
			lastCod = cod;
			// Also runs on first render, so a stale session value is corrected.
			extensionCartUpdate( { namespace: NS, data: { payment_method: active } } ).catch( function () {} );
		}, [ active ] );

		return null;
	}

	window.wp.plugins.registerPlugin( NS, {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( window.wp.element.Fragment, null, el( Fill, null, el( ParcelLockerField ) ), el( PaymentWatcher ) );
		},
	} );
} )();
