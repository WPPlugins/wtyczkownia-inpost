/**
 * Classic cart & checkout: opens the picker and stores the point.
 */
( function ( $ ) {
	'use strict';

	var picker = window.WtyczkowniaInPost;
	if ( ! picker ) {
		return;
	}
	var cfg = picker.config;
	var CLASSIC = '.wtyczk-pl-field:not(.wtyczk-pl-field--blocks) ';

	function queryFor( $field ) {
		var get = function ( id ) {
			var v = $( '#' + id ).val();
			return v ? String( v ).trim() : '';
		};
		var useShipping = $( '#ship-to-different-address-checkbox' ).is( ':checked' );
		var p = useShipping ? 'shipping_' : 'billing_';
		var q = [ get( p + 'address_1' ), get( p + 'postcode' ), get( p + 'city' ) ].filter( Boolean ).join( ' ' );
		return q || $field.data( 'query' ) || '';
	}

	function currentPoint( $field ) {
		try {
			return JSON.parse( $field.find( 'input[type=hidden]' ).val() || 'null' );
		} catch ( e ) {
			return null;
		}
	}

	/*
	 * Cash on delivery: refresh shipping methods when the customer switches
	 * between a COD and a non-COD payment method, so non-COD InPost methods
	 * can be hidden (and shown again).
	 */
	var codGateways = ( cfg.cod && cfg.cod.gateways ) || [];
	function isCod() {
		return codGateways.indexOf( $( 'input[name="payment_method"]:checked' ).val() ) > -1;
	}
	var lastCod = null;
	$( document.body ).on( 'updated_checkout', function () {
		lastCod = isCod();
	} );
	$( 'form.checkout' ).on( 'change', 'input[name="payment_method"]', function () {
		var cod = isCod();
		if ( null !== lastCod && cod !== lastCod ) {
			lastCod = cod;
			$( document.body ).trigger( 'update_checkout' );
		}
	} );

	function save( $field, point ) {
		$field.css( 'opacity', 0.5 );
		$.post( cfg.classic.ajaxUrl, {
			nonce: cfg.classic.nonce,
			point: JSON.stringify( point ),
			selection: $field.data( 'selection' ) || 'both',
		} )
			.done( function ( res ) {
				if ( res && res.success ) {
					$( '.wtyczk-pl-field' ).replaceWith( res.data.html );
					initCombos();
					$( '.woocommerce-error li[data-id="wtyczkownia_parcel_locker"]' ).closest( '.woocommerce-error' ).remove();
					$( document.body ).trigger( 'wtyczkownia_parcel_locker_selected', [ point ] );
				} else {
					window.alert( cfg.i18n.saveError );
				}
			} )
			.fail( function () {
				window.alert( cfg.i18n.saveError );
			} )
			.always( function () {
				$field.css( 'opacity', '' );
			} );
	}

	function openMap( $field ) {
		var current = currentPoint( $field );
		picker.open( {
			query: current ? '' : queryFor( $field ),
			current: current,
			onSelect: function ( point ) {
				save( $field, point );
			},
		} );
	}

	/** Attach the search drop-down to every not-yet-initialised slot. */
	function initCombos() {
		$( CLASSIC + '.wtyczk-pl-combo-slot' ).not( '.is-ready' ).each( function () {
			var $slot = $( this ).addClass( 'is-ready' );
			var $field = $slot.closest( '.wtyczk-pl-field' );
			$slot.data( 'combo', picker.combobox( this, {
				onSelect: function ( point ) {
					save( $field, point );
				},
			} ) );
		} );
	}

	$( initCombos );
	$( document.body ).on( 'updated_checkout updated_cart_totals updated_shipping_method updated_wc_div', initCombos );

	$( document.body ).on( 'click', CLASSIC + '.wtyczk-pl-trigger', function ( e ) {
		e.preventDefault();
		openMap( $( this ).closest( '.wtyczk-pl-field' ) );
	} );

	$( document.body ).on( 'click', CLASSIC + '.wtyczk-pl-cancel', function ( e ) {
		e.preventDefault();
		var $field = $( this ).closest( '.wtyczk-pl-field' );
		$field.find( '.wtyczk-pl-chooser' ).prop( 'hidden', true );
		$field.find( '.wtyczk-pl-card' ).show();
	} );

	$( document.body ).on( 'click', CLASSIC + '.wtyczk-pl-change', function ( e ) {
		e.preventDefault();
		var $field = $( this ).closest( '.wtyczk-pl-field' );
		if ( 'map' === $field.data( 'selection' ) ) {
			openMap( $field );
			return;
		}
		// Search field (+ map): show the chooser instead of the card.
		$field.find( '.wtyczk-pl-card' ).hide();
		$field.find( '.wtyczk-pl-chooser' ).prop( 'hidden', false );
		initCombos();
		var combo = $field.find( '.wtyczk-pl-combo-slot' ).data( 'combo' );
		if ( combo ) {
			combo.focus();
		}
	} );
} )( jQuery );
