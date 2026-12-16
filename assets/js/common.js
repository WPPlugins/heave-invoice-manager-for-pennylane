/**
 * Invoice Sync for Pennylane — shared admin helpers.
 *
 * Data comes from wp_localize_script( 'isp-common', 'ISPCommon', … ):
 * ajaxUrl, nonce (admin AJAX nonce), locale (BCP 47), i18n.
 */
( function () {
	'use strict';

	const cfg = window.ISPCommon || {};
	const t = cfg.i18n || {};
	const locale = cfg.locale || 'en-US';

	/** Escape any server/user value before it goes into innerHTML. */
	function esc( value ) {
		return String( value === null || value === undefined ? '' : value ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	/**
	 * POST to admin-ajax. The admin nonce is sent unless `extra._ajax_nonce`
	 * overrides it. Always calls back with a { success, data } object.
	 */
	function post( action, extra, onDone ) {
		const body = new URLSearchParams( Object.assign( { action: action, _ajax_nonce: cfg.nonce }, extra || {} ) );
		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( onDone )
			.catch( function () { onDone( { success: false, data: { message: t.networkError || 'Network error.' } } ); } );
	}

	function errorOf( res ) {
		return ( res && res.data && res.data.message ) ? res.data.message : ( t.error || 'Error.' );
	}

	function money( value, currency ) {
		if ( null === value || undefined === value || '' === value ) {
			return '';
		}
		const n = Number( value ).toLocaleString( locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
		return currency ? n + ' ' + currency : n;
	}

	/** YYYY-MM-DD → localized short date. */
	function date( iso ) {
		if ( ! iso ) {
			return '';
		}
		const parts = String( iso ).slice( 0, 10 ).split( '-' );
		const d = new Date( Number( parts[ 0 ] ), Number( parts[ 1 ] ) - 1, Number( parts[ 2 ] ) );
		return d.toLocaleDateString( locale );
	}

	/** Local date as YYYY-MM-DD, optionally shifted by a number of months. */
	function isoDay( monthsAgo ) {
		const d = new Date();
		if ( monthsAgo ) {
			d.setMonth( d.getMonth() - monthsAgo );
		}
		return d.getFullYear() + '-' + String( d.getMonth() + 1 ).padStart( 2, '0' ) + '-' + String( d.getDate() ).padStart( 2, '0' );
	}

	/**
	 * Placeholder replacement for localized strings: "%s" / "%d" in order, and
	 * positional "%1$s" / "%2$s" so translations can reorder the values.
	 */
	function sprintf( format ) {
		const args = Array.prototype.slice.call( arguments, 1 );
		let i = 0;
		return String( format ).replace( /%(?:(\d+)\$)?[sd]/g, function ( match, pos ) {
			const v = pos ? args[ Number( pos ) - 1 ] : args[ i++ ];
			return undefined === v ? '' : String( v );
		} );
	}

	function tile( value, label, variant ) {
		// A zero is not a problem: keep it neutral.
		if ( 0 === value ) {
			variant = '';
		}
		return '<div class="isp-tile' + ( variant ? ' isp-tile--' + variant : '' ) + '">'
			+ '<span class="isp-tile__value">' + esc( value ) + '</span>'
			+ '<span class="isp-tile__label">' + esc( label ) + '</span></div>';
	}

	function badge( text, variant ) {
		return '<span class="isp-badge' + ( variant ? ' isp-badge--' + variant : '' ) + '">' + esc( text ) + '</span>';
	}

	window.ISPAdmin = {
		esc: esc,
		post: post,
		errorOf: errorOf,
		money: money,
		date: date,
		isoDay: isoDay,
		sprintf: sprintf,
		tile: tile,
		badge: badge,
	};
}() );
