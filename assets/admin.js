/* VAT ID Check – Backend: Tabs, die den gewählten Reiter behalten. */
( function () {
	'use strict';

	var SPEICHER = 'axvatTab';

	function waehle( name ) {
		var tabs   = document.querySelectorAll( '.axvat-tab' );
		var felder = document.querySelectorAll( '.axvat-tabpanel' );

		Array.prototype.forEach.call( tabs, function ( tab ) {
			var aktiv = tab.getAttribute( 'data-axvat-tab' ) === name;
			tab.classList.toggle( 'is-active', aktiv );
			tab.setAttribute( 'aria-selected', aktiv ? 'true' : 'false' );
		} );

		Array.prototype.forEach.call( felder, function ( feld ) {
			feld.hidden = feld.getAttribute( 'data-axvat-panel' ) !== name;
		} );

		try {
			window.sessionStorage.setItem( SPEICHER, name );
		} catch ( e ) {
			// Ohne Sitzungsspeicher bleibt der Reiter eben nicht gemerkt.
		}
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var tab = ereignis.target.closest ? ereignis.target.closest( '.axvat-tab' ) : null;
		if ( ! tab ) {
			return;
		}
		ereignis.preventDefault();
		waehle( tab.getAttribute( 'data-axvat-tab' ) );
	} );

	document.addEventListener( 'DOMContentLoaded', function () {
		var gemerkt = null;
		try {
			gemerkt = window.sessionStorage.getItem( SPEICHER );
		} catch ( e ) {
			gemerkt = null;
		}

		// Nach dem Speichern oder bei einem Prüfergebnis gewinnt die Adresse.
		var ausAdresse = new URLSearchParams( window.location.search ).get( 'axvat_tab' );
		var ziel       = ausAdresse || gemerkt;

		if ( ziel && document.querySelector( '.axvat-tab[data-axvat-tab="' + ziel + '"]' ) ) {
			waehle( ziel );
		}
	} );
} )();
