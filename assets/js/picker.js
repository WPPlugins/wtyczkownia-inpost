/**
 * Wtyczkownia - Shipping for InPost: shared map picker.
 *
 * Usage: window.WtyczkowniaInPost.open({ query, current, onSelect })
 * Two engines: official InPost Geowidget v5 (token) or built-in Leaflet map.
 */
( function () {
	'use strict';

	var cfg = window.wtyczkowniaInPost || {};
	var t = cfg.i18n || {};
	var loaded = {};
	var NS = 'wtyczk-pl';

	/* ------------------------------------------------------------------ utils */

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( 'text' === k ) {
				node.textContent = attrs[ k ];
			} else if ( 'html' === k ) {
				node.innerHTML = attrs[ k ];
			} else if ( 0 === k.indexOf( 'on' ) && 'function' === typeof attrs[ k ] ) {
				node.addEventListener( k.slice( 2 ), attrs[ k ] );
			} else if ( null !== attrs[ k ] && undefined !== attrs[ k ] ) {
				node.setAttribute( k, attrs[ k ] );
			}
		} );
		( children || [] ).forEach( function ( c ) {
			if ( c ) {
				node.appendChild( 'string' === typeof c ? document.createTextNode( c ) : c );
			}
		} );
		return node;
	}

	function loadCss( href ) {
		if ( loaded[ href ] ) {
			return;
		}
		loaded[ href ] = true;
		document.head.appendChild( el( 'link', { rel: 'stylesheet', href: href } ) );
	}

	function loadJs( src, attrs ) {
		if ( ! loaded[ src ] ) {
			loaded[ src ] = new Promise( function ( resolve, reject ) {
				var s = el( 'script', Object.assign( { src: src, async: 'async' }, attrs || {} ) );
				s.onload = resolve;
				s.onerror = reject;
				document.head.appendChild( s );
			} );
		}
		return loaded[ src ];
	}

	function debounce( fn, ms ) {
		var timer;
		return function () {
			var args = arguments;
			clearTimeout( timer );
			timer = setTimeout( function () {
				fn.apply( null, args );
			}, ms );
		};
	}

	/** Normalise a Geowidget / API point to the plugin shape. */
	function normalize( p ) {
		if ( ! p || ! p.name ) {
			return null;
		}
		var d = p.address_details || {};
		var types = p.type || [];
		var street = ( ( d.street || '' ) + ' ' + ( d.building_number || '' ) ).trim();
		var loc = p.location || {};
		return {
			name: String( p.name ),
			type: types.indexOf( 'pop' ) > -1 || 0 === String( p.name ).indexOf( 'POP-' ) ? 'pop' : 'locker',
			line1: street || ( p.address && p.address.line1 ) || '',
			line2: ( ( d.post_code || '' ) + ' ' + ( d.city || '' ) ).trim() || ( p.address && p.address.line2 ) || '',
			city: d.city || '',
			postcode: d.post_code || '',
			description: p.location_description || '',
			hours: p.location_247 ? '24/7' : p.opening_hours || '',
			lat: Number( loc.latitude || 0 ),
			lng: Number( loc.longitude || 0 ),
		};
	}

	function typeLabel( point ) {
		return 'pop' === point.type ? t.pop : t.locker;
	}

	/* ------------------------------------------------------------------ modal */

	var state = null;

	function buildModal( bodyChildren, extraClass, title ) {
		var closeBtn = el( 'button', {
			type: 'button',
			class: NS + '-close',
			'aria-label': t.close,
			html: '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
			onclick: close,
		} );
		var head = el( 'header', { class: NS + '-head' }, [
			el( 'span', { class: NS + '-mark', 'aria-hidden': 'true' } ),
			el( 'h2', { id: NS + '-title', text: title || t.title } ),
			closeBtn,
		] );
		var modal = el(
			'div',
			{ class: NS + '-modal ' + ( extraClass || '' ), role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': NS + '-title' },
			[ head ].concat( bodyChildren )
		);
		var overlay = el( 'div', {
			class: NS + '-overlay',
			onmousedown: function ( e ) {
				if ( e.target === overlay ) {
					close();
				}
			},
		}, [ modal ] );
		document.body.appendChild( overlay );
		document.documentElement.classList.add( NS + '-locked' );
		document.addEventListener( 'keydown', onKey );
		requestAnimationFrame( function () {
			overlay.classList.add( 'is-open' );
		} );
		return overlay;
	}

	function onKey( e ) {
		if ( 'Escape' === e.key ) {
			close();
		}
	}

	function close() {
		if ( ! state ) {
			return;
		}
		var s = state;
		state = null;
		document.removeEventListener( 'keydown', onKey );
		document.documentElement.classList.remove( NS + '-locked' );
		if ( s.map ) {
			s.map.remove();
		}
		s.overlay.remove();
		if ( s.returnFocus && s.returnFocus.focus ) {
			s.returnFocus.focus();
		}
	}

	function choose( point ) {
		if ( ! state || ! point ) {
			return;
		}
		var cb = state.onSelect;
		close();
		if ( cb ) {
			cb( point );
		}
	}

	/* ------------------------------------------------------- geowidget engine */

	function openGeowidget( opts ) {
		var g = cfg.geowidget;
		loadCss( g.css );
		// Geowidget calls a global function or dispatches an event with this name.
		window.wtyczkowniaInPostOnPoint = function ( raw ) {
			choose( normalize( raw && ( raw.detail || raw.details ) ? raw.detail || raw.details : raw ) );
		};
		if ( ! loaded.gwEvent ) {
			loaded.gwEvent = true;
			document.addEventListener( 'wtyczkowniaInPostOnPoint', window.wtyczkowniaInPostOnPoint );
		}
		var widget = el( 'inpost-geowidget', {
			token: g.token,
			language: 'pl',
			config: g.config,
			onpoint: 'wtyczkowniaInPostOnPoint',
		} );
		var wrap = el( 'div', { class: NS + '-geowidget' }, [ widget ] );
		state.overlay = buildModal( [ wrap ], 'is-geowidget' );

		loadJs( g.js, { defer: 'defer' } ).then( function () {
			var api;
			widget.addEventListener( 'inpost.geowidget.init', function ( e ) {
				api = e.detail && e.detail.api;
				if ( ! api ) {
					return;
				}
				if ( opts.current && opts.current.lat && api.changePosition ) {
					api.changePosition( { latitude: opts.current.lat, longitude: opts.current.lng }, 16 );
				} else if ( opts.query && api.searchPlace ) {
					api.searchPlace( opts.query );
				}
			} );
		} );
	}

	/* -------------------------------------------------------- built-in engine */

	function openBuiltin( opts ) {
		loadCss( cfg.leaflet.css );

		var input = el( 'input', { type: 'search', class: NS + '-input', placeholder: t.search, 'aria-label': t.search, autocomplete: 'off' } );
		input.value = opts.query || '';
		var form = el( 'form', {
			class: NS + '-search',
			role: 'search',
			onsubmit: function ( e ) {
				e.preventDefault();
				search( input.value );
			},
		}, [
			input,
			el( 'button', { type: 'submit', class: NS + '-btn', 'aria-label': t.searchBtn, html: '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="M16.5 16.5L21 21" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>' } ),
		] );
		var locate = el( 'button', {
			type: 'button',
			class: NS + '-locate',
			html: '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><circle cx="12" cy="12" r="4" fill="currentColor"/><circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="2"/></svg><span></span>',
			onclick: locateMe,
		} );
		locate.querySelector( 'span' ).textContent = t.locate;

		var status = el( 'div', { class: NS + '-status', role: 'status', 'aria-live': 'polite' } );
		var list = el( 'ul', { class: NS + '-list' } );
		var side = el( 'aside', { class: NS + '-side' }, [ form, locate, status, list ] );
		var mapEl = el( 'div', { class: NS + '-map' } );
		var tabs = el( 'div', { class: NS + '-tabs', role: 'tablist' }, [
			el( 'button', { type: 'button', class: 'is-active', 'data-view': 'list', text: t.list } ),
			el( 'button', { type: 'button', 'data-view': 'map', text: t.map } ),
		] );
		var body = el( 'div', { class: NS + '-body is-view-list' }, [ side, mapEl ] );
		tabs.addEventListener( 'click', function ( e ) {
			var view = e.target.getAttribute( 'data-view' );
			if ( view ) {
				setView( view );
			}
		} );

		state.overlay = buildModal( [ tabs, body ], 'is-builtin' );
		state.ui = { input: input, status: status, list: list, body: body, tabs: tabs };
		state.points = [];
		state.markers = {};
		setTimeout( function () {
			input.focus();
		}, 50 );

		loadJs( cfg.leaflet.js ).then( function () {
			if ( ! state ) {
				return;
			}
			initMap( mapEl, opts );
		}, function () {
			setStatus( t.error, 'error' );
		} );
	}

	function setView( view ) {
		var ui = state && state.ui;
		if ( ! ui ) {
			return;
		}
		ui.body.classList.toggle( 'is-view-list', 'list' === view );
		ui.body.classList.toggle( 'is-view-map', 'map' === view );
		Array.prototype.forEach.call( ui.tabs.children, function ( b ) {
			b.classList.toggle( 'is-active', b.getAttribute( 'data-view' ) === view );
		} );
		if ( 'map' === view && state.map ) {
			setTimeout( function () {
				state.map.invalidateSize();
			}, 30 );
		}
	}

	function setStatus( text, type ) {
		if ( ! state ) {
			return;
		}
		state.ui.status.textContent = text || '';
		state.ui.status.className = NS + '-status' + ( type ? ' is-' + type : '' );
	}

	function initMap( mapEl, opts ) {
		var L = window.L;
		var map = L.map( mapEl, { zoomControl: true, attributionControl: true } ).setView( [ 52.07, 19.48 ], 6 );
		L.tileLayer( cfg.tiles.url, { maxZoom: 19, attribution: cfg.tiles.attribution } ).addTo( map );
		map.attributionControl.setPrefix( false );
		state.map = map;
		state.layer = L.layerGroup().addTo( map );
		state.selected = opts.current && opts.current.name ? opts.current.name : null;

		map.on( 'moveend', debounce( function () {
			if ( ! state ) {
				return;
			}
			if ( state.skipMove ) {
				state.skipMove = false;
				return;
			}
			if ( map.getZoom() < 12 ) {
				if ( ! state.points.length ) {
					setStatus( t.zoomIn );
				}
				return;
			}
			fetchNear( map.getCenter(), radiusFor( map ) );
		}, 350 ) );

		if ( opts.current && opts.current.lat ) {
			map.setView( [ opts.current.lat, opts.current.lng ], 15 );
		} else if ( opts.query ) {
			search( opts.query );
		} else {
			setStatus( t.start );
		}
		setTimeout( function () {
			map.invalidateSize();
		}, 200 );
	}

	function radiusFor( map ) {
		var b = map.getBounds();
		return Math.min( 30000, Math.max( 1000, Math.round( map.getCenter().distanceTo( b.getNorthEast() ) ) ) );
	}

	/** GET the points REST endpoint. */
	function api( params ) {
		var url = cfg.restUrl + ( cfg.restUrl.indexOf( '?' ) > -1 ? '&' : '?' ) + new URLSearchParams( params ).toString();
		return fetch( url, { headers: { Accept: 'application/json' } } ).then( function ( r ) {
			return r.json().then( function ( data ) {
				if ( ! r.ok ) {
					throw new Error( data && data.message ? data.message : t.error );
				}
				return data;
			} );
		} );
	}

	function request( params ) {
		state.reqId = ( state.reqId || 0 ) + 1;
		var id = state.reqId;
		setStatus( t.loading, 'loading' );
		return api( params )
			.then( function ( data ) {
				return state && id === state.reqId ? data : null;
			} )
			.catch( function ( err ) {
				if ( state && id === state.reqId ) {
					setStatus( err && err.message ? err.message : t.error, 'error' );
				}
				return null;
			} );
	}

	function fetchNear( center, radius ) {
		request( { lat: center.lat.toFixed( 5 ), lng: center.lng.toFixed( 5 ), radius: radius } ).then( function ( data ) {
			if ( data ) {
				render( data.points || [], center );
			}
		} );
	}

	function search( q ) {
		q = ( q || '' ).trim();
		if ( ! q || ! state || ! state.map ) {
			return;
		}
		request( { q: q } ).then( function ( data ) {
			if ( ! data ) {
				return;
			}
			if ( ! data.center ) {
				render( [], null );
				return;
			}
			state.skipMove = true;
			state.map.setView( [ data.center.lat, data.center.lng ], data.exact ? 16 : 14 );
			render( data.points || [], window.L.latLng( data.center.lat, data.center.lng ) );
			if ( data.exact && data.points[ 0 ] ) {
				focusPoint( data.points[ 0 ].name );
			}
		} );
	}

	function locateMe() {
		if ( ! navigator.geolocation ) {
			setStatus( t.locateError, 'error' );
			return;
		}
		setStatus( t.loading, 'loading' );
		navigator.geolocation.getCurrentPosition(
			function ( pos ) {
				if ( state && state.map ) {
					state.map.setView( [ pos.coords.latitude, pos.coords.longitude ], 15 );
				}
			},
			function () {
				setStatus( t.locateError, 'error' );
			},
			{ timeout: 10000, maximumAge: 300000 }
		);
	}

	function pinIcon( point, active ) {
		return window.L.divIcon( {
			className: NS + '-pin-wrap',
			html: '<span class="' + NS + '-pin' + ( 'pop' === point.type ? ' is-pop' : '' ) + ( active ? ' is-active' : '' ) + '"></span>',
			iconSize: [ 28, 36 ],
			iconAnchor: [ 14, 34 ],
			popupAnchor: [ 0, -30 ],
		} );
	}

	function render( points, center ) {
		var L = window.L;
		state.layer.clearLayers();
		state.markers = {};
		state.ui.list.innerHTML = '';

		if ( center ) {
			points.forEach( function ( p ) {
				p._d = center.distanceTo( [ p.lat, p.lng ] );
			} );
			points.sort( function ( a, b ) {
				return a._d - b._d;
			} );
		}
		state.points = points;

		if ( ! points.length ) {
			setStatus( t.empty );
			return;
		}
		setStatus( '' );

		points.forEach( function ( p ) {
			var marker = L.marker( [ p.lat, p.lng ], { icon: pinIcon( p, p.name === state.selected ), title: p.name, keyboard: false } );
			marker.bindPopup( function () {
				return popupContent( p );
			}, { closeButton: false, className: NS + '-popup', maxWidth: 260 } );
			marker.on( 'click', function () {
				highlight( p.name, false );
			} );
			marker.addTo( state.layer );
			state.markers[ p.name ] = marker;
			state.ui.list.appendChild( listItem( p ) );
		} );
	}

	function details( p ) {
		var dist = p._d ? ( p._d < 1000 ? Math.round( p._d ) + ' m' : ( p._d / 1000 ).toFixed( 1 ).replace( '.', ',' ) + ' km' ) : '';
		return [
			el( 'div', { class: NS + '-row1' }, [
				el( 'strong', { class: NS + '-code', text: p.name } ),
				el( 'span', { class: NS + '-tag' + ( 'pop' === p.type ? ' is-pop' : '' ), text: typeLabel( p ) } ),
				dist ? el( 'span', { class: NS + '-dist', text: dist } ) : null,
			] ),
			el( 'div', { class: NS + '-addr', text: [ p.line1, p.line2 ].filter( Boolean ).join( ', ' ) } ),
			p.description ? el( 'div', { class: NS + '-desc', text: p.description } ) : null,
			p.hours ? el( 'div', { class: NS + '-hours', text: p.hours } ) : null,
		];
	}

	function selectButton( p ) {
		return el( 'button', {
			type: 'button',
			class: NS + '-select',
			text: t.select,
			onclick: function ( e ) {
				e.stopPropagation();
				choose( stripPrivate( p ) );
			},
		} );
	}

	function stripPrivate( p ) {
		var out = {};
		Object.keys( p ).forEach( function ( k ) {
			if ( '_' !== k.charAt( 0 ) && 'distance' !== k ) {
				out[ k ] = p[ k ];
			}
		} );
		return out;
	}

	function popupContent( p ) {
		return el( 'div', { class: NS + '-pop' }, details( p ).concat( [ selectButton( p ) ] ) );
	}

	function listItem( p ) {
		var li = el( 'li', {
			class: NS + '-item' + ( p.name === state.selected ? ' is-active' : '' ),
			'data-name': p.name,
			tabindex: '0',
			onclick: function () {
				focusPoint( p.name );
			},
			onkeydown: function ( e ) {
				if ( 'Enter' === e.key ) {
					choose( stripPrivate( p ) );
				}
			},
		}, [ el( 'div', { class: NS + '-info' }, details( p ) ), selectButton( p ) ] );
		return li;
	}

	function highlight( name, scroll ) {
		var items = state.ui.list.querySelectorAll( '.' + NS + '-item' );
		Array.prototype.forEach.call( items, function ( li ) {
			var on = li.getAttribute( 'data-name' ) === name;
			li.classList.toggle( 'is-focus', on );
			if ( on && scroll ) {
				li.scrollIntoView( { block: 'nearest', behavior: 'smooth' } );
			}
		} );
	}

	function focusPoint( name ) {
		var marker = state.markers[ name ];
		if ( ! marker ) {
			return;
		}
		highlight( name, true );
		state.skipMove = true;
		state.map.setView( marker.getLatLng(), Math.max( state.map.getZoom(), 16 ) );
		if ( window.matchMedia( '(max-width: 782px)' ).matches ) {
			setView( 'map' );
		}
		setTimeout( function () {
			marker.openPopup();
		}, 60 );
	}

	/* ------------------------------------------------------ view-only map */

	/** Show where a point is (admin, thank-you page, My Account). */
	function openViewer( point ) {
		loadCss( cfg.leaflet.css );
		var mapEl = el( 'div', { class: NS + '-map' } );
		var info = el( 'div', { class: NS + '-viewinfo' }, [ el( 'div', { class: NS + '-info' }, details( point ) ) ] );
		state.overlay = buildModal( [ el( 'div', { class: NS + '-viewbody' }, [ mapEl, info ] ) ], 'is-viewer', t.viewTitle );
		loadJs( cfg.leaflet.js ).then( function () {
			if ( ! state ) {
				return;
			}
			var L = window.L;
			var map = L.map( mapEl ).setView( [ point.lat, point.lng ], 16 );
			L.tileLayer( cfg.tiles.url, { maxZoom: 19, attribution: cfg.tiles.attribution } ).addTo( map );
			map.attributionControl.setPrefix( false );
			L.marker( [ point.lat, point.lng ], { icon: pinIcon( point, true ), keyboard: false } ).addTo( map );
			state.map = map;
			setTimeout( function () {
				map.invalidateSize();
			}, 200 );
		} );
	}

	/* ------------------------------------------------- search + drop-down */

	var comboId = 0;

	/**
	 * Turn a container into a search field with a drop-down list of points.
	 *
	 * @param {HTMLElement} container Element to render into.
	 * @param {Object}      opts      { onSelect(point), query, placeholder }
	 */
	function combobox( container, opts ) {
		opts = opts || {};
		comboId++;
		var listId = NS + '-combo-list-' + comboId;
		var input = el( 'input', {
			type: 'text',
			class: NS + '-combo-input',
			role: 'combobox',
			'aria-autocomplete': 'list',
			'aria-expanded': 'false',
			'aria-controls': listId,
			'aria-label': t.search,
			placeholder: opts.placeholder || t.search,
			autocomplete: 'off',
		} );
		var listbox = el( 'ul', { class: NS + '-combo-list', id: listId, role: 'listbox', hidden: 'hidden' } );
		var wrap = el( 'div', { class: NS + '-combo' }, [ input, listbox ] );
		container.innerHTML = '';
		container.appendChild( wrap );

		var items = [];
		var active = -1;
		var reqNo = 0;

		function setOpen( open ) {
			listbox.hidden = ! open;
			input.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			wrap.classList.toggle( 'is-open', open );
		}

		function message( text, cls ) {
			items = [];
			active = -1;
			listbox.innerHTML = '';
			listbox.appendChild( el( 'li', { class: NS + '-combo-msg' + ( cls ? ' ' + cls : '' ), role: 'presentation', text: text } ) );
			setOpen( true );
		}

		function highlight( i ) {
			active = i;
			Array.prototype.forEach.call( listbox.children, function ( li, n ) {
				var on = n === i;
				li.classList.toggle( 'is-active', on );
				li.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				if ( on ) {
					input.setAttribute( 'aria-activedescendant', li.id );
					li.scrollIntoView( { block: 'nearest' } );
				}
			} );
		}

		function pick( i ) {
			var p = items[ i ];
			if ( ! p ) {
				return;
			}
			setOpen( false );
			input.value = p.name + ' - ' + [ p.line1, p.line2 ].filter( Boolean ).join( ', ' );
			if ( opts.onSelect ) {
				opts.onSelect( stripPrivate( p ) );
			}
		}

		function renderItems( points ) {
			items = points.slice( 0, 10 );
			active = -1;
			listbox.innerHTML = '';
			if ( ! items.length ) {
				message( t.empty );
				return;
			}
			items.forEach( function ( p, i ) {
				var li = el( 'li', {
					id: listId + '-' + i,
					class: NS + '-combo-item',
					role: 'option',
					'aria-selected': 'false',
					onmousedown: function ( e ) {
						e.preventDefault();
						pick( i );
					},
					onmousemove: function () {
						if ( active !== i ) {
							highlight( i );
						}
					},
				}, details( p ) );
				listbox.appendChild( li );
			} );
			setOpen( true );
		}

		var run = debounce( function ( q ) {
			var n = ++reqNo;
			message( t.loading, 'is-loading' );
			api( { q: q } ).then( function ( data ) {
				if ( n !== reqNo ) {
					return;
				}
				var pts = data.points || [];
				if ( data.center ) {
					pts.forEach( function ( p ) {
						p._d = distance( data.center, p );
					} );
					pts.sort( function ( a, b ) {
						return a._d - b._d;
					} );
				}
				renderItems( pts );
			}, function ( err ) {
				if ( n === reqNo ) {
					message( err && err.message ? err.message : t.error, 'is-error' );
				}
			} );
		}, 450 );

		input.addEventListener( 'input', function () {
			var q = input.value.trim();
			if ( q.length < 3 ) {
				reqNo++;
				setOpen( false );
				return;
			}
			run( q );
		} );
		input.addEventListener( 'keydown', function ( e ) {
			if ( 'ArrowDown' === e.key && items.length ) {
				e.preventDefault();
				setOpen( true );
				highlight( Math.min( items.length - 1, active + 1 ) );
			} else if ( 'ArrowUp' === e.key && items.length ) {
				e.preventDefault();
				highlight( Math.max( 0, active - 1 ) );
			} else if ( 'Enter' === e.key ) {
				e.preventDefault();
				if ( active > -1 ) {
					pick( active );
				} else if ( input.value.trim().length >= 3 ) {
					run( input.value.trim() );
				}
			} else if ( 'Escape' === e.key ) {
				setOpen( false );
			}
		} );
		input.addEventListener( 'blur', function () {
			setTimeout( function () {
				setOpen( false );
			}, 150 );
		} );
		input.addEventListener( 'focus', function () {
			if ( items.length ) {
				setOpen( true );
			}
		} );

		if ( opts.query ) {
			input.value = opts.query;
		}

		return {
			input: input,
			focus: function () {
				input.focus();
			},
		};
	}

	/** Great-circle distance in metres between {lat,lng} objects. */
	function distance( a, b ) {
		var R = 6371000;
		var toRad = Math.PI / 180;
		var dLat = ( b.lat - a.lat ) * toRad;
		var dLng = ( b.lng - a.lng ) * toRad;
		var h = Math.sin( dLat / 2 ) * Math.sin( dLat / 2 ) + Math.cos( a.lat * toRad ) * Math.cos( b.lat * toRad ) * Math.sin( dLng / 2 ) * Math.sin( dLng / 2 );
		return 2 * R * Math.asin( Math.sqrt( h ) );
	}

	/* --------------------------------------------------------------- public */

	function open( opts ) {
		opts = opts || {};
		if ( state ) {
			close();
		}
		state = { onSelect: opts.onSelect, returnFocus: document.activeElement };
		if ( opts.view ) {
			openViewer( opts.view );
		} else if ( 'geowidget' === cfg.mode && cfg.geowidget && cfg.geowidget.token ) {
			openGeowidget( opts );
		} else {
			openBuiltin( opts );
		}
	}

	/** Any element with data-wtyczk-pl-show='{point json}' opens the view-only map. */
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest && e.target.closest( '[data-wtyczk-pl-show]' );
		if ( ! btn ) {
			return;
		}
		e.preventDefault();
		try {
			var point = JSON.parse( btn.getAttribute( 'data-wtyczk-pl-show' ) );
			if ( point && point.lat ) {
				open( { view: point } );
			}
		} catch ( err ) {}
	} );

	window.WtyczkowniaInPost = {
		open: open,
		close: close,
		combobox: combobox,
		normalize: normalize,
		config: cfg,
	};
} )();
