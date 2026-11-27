/**
 * Order edit screen: change the parcel locker with the search drop-down or the map.
 */
( function () {
	'use strict';

	var picker = window.WtyczkowniaInPost;
	var box = document.querySelector( '.wtyczk-pl-admin' );
	if ( ! picker || ! box ) {
		return;
	}
	var l10n = window.wtyczkowniaInPostAdmin || {};
	var hidden = box.querySelector( 'input[name="wtyczkownia_parcel_locker_point"]' );
	var pending = box.querySelector( '.wtyczk-pl-admin-pending' );
	var slot = box.querySelector( '.wtyczk-pl-combo-slot' );
	var current = null;

	var showBtn = box.querySelector( '[data-wtyczk-pl-show]' );
	if ( showBtn ) {
		try {
			current = JSON.parse( showBtn.getAttribute( 'data-wtyczk-pl-show' ) );
		} catch ( e ) {}
	}

	function setPoint( point ) {
		current = point;
		hidden.value = JSON.stringify( point );
		pending.textContent = ( l10n.pending || '%s' ).replace( '%s', point.name + ' - ' + [ point.line1, point.line2 ].filter( Boolean ).join( ', ' ) );
		pending.hidden = false;
	}

	if ( slot ) {
		picker.combobox( slot, { onSelect: setPoint } );
	}

	var pickBtn = box.querySelector( '.wtyczk-pl-admin-pick' );
	if ( pickBtn ) {
		pickBtn.addEventListener( 'click', function () {
			picker.open( { current: current, onSelect: setPoint } );
		} );
	}
} )();
