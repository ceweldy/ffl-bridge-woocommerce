( function () {
	'use strict';

	const panel = document.querySelector( '#ffl-pricing' );
	if ( ! panel ) {
		return;
	}

	const base = panel.querySelector( '#ffl-default' );
	const clear = panel.querySelector( '.ffl-summary button' );
	const summary = panel.querySelector( '.ffl-summary strong' );
	const rows = Array.from( panel.querySelectorAll( '.ffl-state' ) );

	function format( value ) {
		if ( ! /^[+-]?(?:[0-9]{1,4}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})$/.test( value ) ) {
			return '—';
		}
		const amount = Number( value );
		return ( amount < 0 ? '-' : amount > 0 ? '+' : '' ) + '$' + Math.abs( amount ).toFixed( 2 );
	}

	function refresh() {
		const changes = [];
		const fallback = base.value.trim() || '0.00';
		rows.forEach( function ( row ) {
			const field = row.querySelector( 'input' );
			const value = field.value.trim();
			const amount = format( value || fallback );
			field.placeholder = fallback;
			row.classList.toggle( 'is-custom', !! value );
			row.querySelector( '.ffl-badge' ).hidden = ! value;
			row.querySelector( 'button' ).hidden = ! value;
			row.querySelector( 'output' ).value = amount;
			if ( value ) {
				changes.push( row.dataset.code + ' ' + amount );
			}
		} );
		clear.hidden = ! changes.length;
		summary.textContent = changes.length + ' ' + ( changes.length === 1 ? panel.dataset.single : panel.dataset.plural ) + ( changes.length ? ' · ' + changes.join( ', ' ) : '' );
	}

	rows.forEach( function ( row ) {
		row.querySelector( 'button' ).addEventListener( 'click', function () {
			const field = row.querySelector( 'input' );
			field.value = '';
			field.focus();
			refresh();
		} );
	} );
	clear.addEventListener( 'click', function () {
		rows.forEach( function ( row ) {
			row.querySelector( 'input' ).value = '';
		} );
		base.focus();
		refresh();
	} );
	const search = panel.querySelector( '.ffl-search input' );
	search.parentElement.hidden = false;
	search.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
		}
	} );
	search.addEventListener( 'input', function () {
		const query = search.value.trim().toLowerCase();
		rows.forEach( function ( row ) {
			row.hidden = ! row.querySelector( 'label' ).textContent.toLowerCase().includes( query );
		} );
		panel.querySelector( '.ffl-empty' ).hidden = rows.some( row => ! row.hidden );
	} );
	panel.addEventListener( 'input', function ( event ) {
		if ( event.target === base || event.target.closest( '.ffl-state' ) ) {
			refresh();
		}
	} );
	refresh();
}() );
