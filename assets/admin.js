/**
 * Mentora Remote Zones — pannello admin.
 *
 * Gli interruttori sono <button role="switch"> e scrivono in un campo
 * nascosto: il form resta un form normale, con la tastiera che funziona.
 */
( function () {
	'use strict';

	var root = document.querySelector( '.mrz-root' );
	if ( ! root ) {
		return;
	}

	/* ---------- tab ---------- */
	var seg = root.querySelector( '.mrz-seg' );
	if ( seg ) {
		var thumb = seg.querySelector( '.mrz-thumb' );
		var tabs = Array.prototype.slice.call( seg.querySelectorAll( 'button' ) );

		var place = function ( btn ) {
			if ( thumb ) {
				thumb.style.width = btn.offsetWidth + 'px';
				thumb.style.transform = 'translateX(' + ( btn.offsetLeft - 6 ) + 'px)';
			}
		};

		var select = function ( btn, focus ) {
			tabs.forEach( function ( tab ) {
				var on = tab === btn;
				tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				tab.tabIndex = on ? 0 : -1;
				var panel = document.getElementById( tab.getAttribute( 'aria-controls' ) );
				if ( panel ) {
					panel.hidden = ! on;
				}
			} );
			place( btn );
			if ( focus ) {
				btn.focus();
			}
		};

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				select( tab, false );
			} );
		} );

		seg.addEventListener( 'keydown', function ( e ) {
			var i = tabs.indexOf( document.activeElement );
			if ( i < 0 ) {
				return;
			}
			if ( 'ArrowRight' === e.key ) {
				e.preventDefault();
				select( tabs[ ( i + 1 ) % tabs.length ], true );
			}
			if ( 'ArrowLeft' === e.key ) {
				e.preventDefault();
				select( tabs[ ( i - 1 + tabs.length ) % tabs.length ], true );
			}
		} );

		if ( tabs.length ) {
			// Il cursore va sulla scheda che il server ha gia aperto, non
			// sulla prima: chi arriva da un filtro e gia dentro «Zone».
			var iniziale = tabs.filter( function ( t ) {
				return 'true' === t.getAttribute( 'aria-selected' );
			} )[ 0 ] || tabs[ 0 ];

			requestAnimationFrame( function () {
				place( iniziale );
			} );
			window.addEventListener( 'resize', function () {
				var current = tabs.filter( function ( t ) {
					return 'true' === t.getAttribute( 'aria-selected' );
				} )[ 0 ];
				if ( current ) {
					place( current );
				}
			} );
		}
	}

	/* ---------- interruttori ---------- */
	root.querySelectorAll( '.mrz-sw' ).forEach( function ( sw ) {
		sw.addEventListener( 'click', function () {
			var on = 'true' === sw.getAttribute( 'aria-checked' );
			var next = ! on;

			sw.setAttribute( 'aria-checked', next ? 'true' : 'false' );

			var targetId = sw.getAttribute( 'data-target' );
			if ( targetId ) {
				var input = document.getElementById( targetId );
				if ( input ) {
					input.value = next ? '1' : '0';
				}

				var state = root.querySelector( '[data-state-for="' + targetId + '"]' );
				if ( state ) {
					state.textContent = next
						? sw.getAttribute( 'data-label-on' )
						: sw.getAttribute( 'data-label-off' );
				}
			}
		} );
	} );

	/* ---------- prova indirizzo ---------- */
	var verify = document.getElementById( 'mrz-verify' );
	var readout = document.getElementById( 'mrz-readout' );

	if ( ! verify || ! readout || 'undefined' === typeof mrzonesAdmin ) {
		return;
	}

	var field = function ( name ) {
		return readout.querySelector( '[data-field="' + name + '"]' );
	};

	var show = function ( data ) {
		var chip = field( 'tier' );

		if ( data && data.matched ) {
			chip.textContent = mrzonesAdmin.strings.tier + ' ' + data.tier;
			chip.classList.remove( 'mrz-none' );
			field( 'locality' ).textContent = data.locality || '';
			field( 'amount' ).innerHTML = data.enabled ? data.amount : mrzonesAdmin.strings.disabled;
			field( 'matched_on' ).textContent = data.matched_on;
			field( 'zone_type' ).textContent = data.zone_type;
			field( 'dataset' ).textContent = data.dataset || '—';
		} else {
			chip.textContent = mrzonesAdmin.strings.noMatch;
			chip.classList.add( 'mrz-none' );
			field( 'locality' ).textContent = mrzonesAdmin.strings.ordinary;
			field( 'amount' ).textContent = '';
			field( 'matched_on' ).textContent = '—';
			field( 'zone_type' ).textContent = '—';
			field( 'dataset' ).textContent = '—';
		}

		readout.hidden = false;
		readout.classList.remove( 'mrz-flashing' );
		void readout.offsetWidth;
		readout.classList.add( 'mrz-flashing' );
	};

	verify.addEventListener( 'click', function () {
		var body = new URLSearchParams();
		body.set( 'action', 'mrzones_lookup' );
		body.set( 'nonce', mrzonesAdmin.nonce );
		body.set( 'country', document.getElementById( 'mrz-country' ).value );
		body.set( 'postcode', document.getElementById( 'mrz-postcode' ).value );
		body.set( 'city', document.getElementById( 'mrz-city' ).value );

		verify.disabled = true;

		fetch( mrzonesAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				show( json && json.success ? json.data : null );
			} )
			.catch( function () {
				field( 'locality' ).textContent = mrzonesAdmin.strings.error;
				readout.hidden = false;
			} )
			.finally( function () {
				verify.disabled = false;
			} );
	} );
} )();
