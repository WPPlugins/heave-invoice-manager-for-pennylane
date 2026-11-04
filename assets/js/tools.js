/**
 * Invoice Sync for Pennylane — « Sync & tools » tab: connection test, manual
 * date-range fetch, matching diagnostic, storage check.
 * Data: ISPTools = { i18n }.
 */
( function () {
	'use strict';

	const A = window.ISPAdmin;
	const t = ( window.ISPTools || {} ).i18n || {};
	if ( ! A || ! document.getElementById( 'isp-tools' ) ) {
		return;
	}

	function on( id, handler ) {
		const el = document.getElementById( id );
		if ( el ) {
			el.addEventListener( 'click', handler );
		}
	}

	// Connection test ----------------------------------------------------
	on( 'isp-test-connection', function () {
		const out = document.getElementById( 'isp-test-result' );
		out.textContent = '…';
		A.post( 'pennylane_sync_test', {}, function ( res ) {
			out.innerHTML = res && res.success
				? A.badge( res.data.message, 'ok' )
				: A.badge( A.errorOf( res ), 'err' );
		} );
	} );

	// Manual date-range fetch, page by page for live progress ------------
	const rangeFrom = document.getElementById( 'isp-range-from' );
	const rangeTo = document.getElementById( 'isp-range-to' );
	if ( rangeFrom && rangeTo ) {
		rangeTo.value = A.isoDay( 0 );
		rangeFrom.value = A.isoDay( 1 );
	}

	on( 'isp-run-range', function () {
		const out = document.getElementById( 'isp-range-result' );
		const btn = document.getElementById( 'isp-run-range' );
		let scanned = 0;
		let matched = 0;
		let linked = 0;
		let page = 0;
		let guard = 0;
		btn.disabled = true;
		out.textContent = t.rangeStart;

		( function step( cursor ) {
			if ( guard++ > 500 ) {
				out.textContent = t.safetyStop;
				btn.disabled = false;
				return;
			}
			A.post( 'pennylane_sync_range', { from: rangeFrom.value, to: rangeTo.value, cursor: cursor || '' }, function ( res ) {
				if ( ! res || ! res.success ) {
					out.textContent = '⚠ ' + A.errorOf( res );
					btn.disabled = false;
					return;
				}
				const d = res.data;
				page++;
				scanned += d.scanned || 0;
				matched += d.matched || 0;
				linked += d.linked || 0;
				if ( d.done || ! d.cursor ) {
					out.textContent = A.sprintf( t.rangeDone, scanned, matched, linked );
					btn.disabled = false;
					return;
				}
				out.textContent = A.sprintf( t.rangeProgress, page, scanned, matched, linked );
				step( d.cursor );
			} );
		}( '' ) );
	} );

	// Matching diagnostic -------------------------------------------------
	on( 'isp-run-diag', function () {
		const out = document.getElementById( 'isp-diag-result' );
		out.textContent = '…';
		A.post( 'pennylane_sync_diag', { order_id: document.getElementById( 'isp-diag-order' ).value }, function ( res ) {
			if ( ! res || ! res.success ) {
				out.textContent = A.errorOf( res );
				return;
			}
			const d = res.data;
			let html = '<p><strong>' + A.esc( A.sprintf( t.diagOrder, d.order_id ) ) + '</strong> — ' + A.esc( t.diagNumber ) + ' <code>' + A.esc( d.order_number ) + '</code></p>';
			html += '<p>' + A.esc( t.diagKey ) + ' <code>' + A.esc( d.configured_key ) + '</code> → <code>' + A.esc( d.configured_val || t.empty ) + '</code></p>';
			html += '<div class="isp-table-wrap"><table class="widefat striped isp-table"><thead><tr><th>' + A.esc( t.colKey ) + '</th><th>' + A.esc( t.colValue ) + '</th></tr></thead><tbody>';
			( d.meta || [] ).forEach( function ( row ) {
				// Highlight values that look like a formatted order number (2026-00767).
				const hit = /\d{3,}/.test( String( row.value ) ) && String( row.value ).indexOf( '-' ) > -1;
				html += '<tr' + ( hit ? ' class="isp-highlight"' : '' ) + '><td><code>' + A.esc( row.key ) + '</code></td><td>' + A.esc( row.value ) + '</td></tr>';
			} );
			out.innerHTML = html + '</tbody></table></div>';
		} );
	} );

	// Storage check ------------------------------------------------------
	on( 'isp-run-storage', function () {
		const out = document.getElementById( 'isp-storage-result' );
		out.textContent = '…';
		A.post( 'pennylane_sync_storage', {}, function ( res ) {
			if ( ! res || ! res.success ) {
				out.textContent = A.errorOf( res );
				return;
			}
			const d = res.data;
			const item = function ( ok, text ) {
				return '<li class="' + ( ok ? 'isp-text-ok' : 'isp-text-err' ) + '">' + ( ok ? '✓ ' : '⚠ ' ) + A.esc( text ) + '</li>';
			};
			let html = '<ul class="isp-checklist">';
			html += item( d.exists, t.folderPresent );
			html += '<li>' + A.esc( A.sprintf( t.pdfCount, d.pdf_count ) ) + '</li>';
			html += item( d.has_htaccess, d.has_htaccess ? t.htaccessOk : t.htaccessMissing );
			html += item( d.has_index, t.indexFile );
			html += d.unexpected && d.unexpected.length
				? item( false, A.sprintf( t.unexpected, d.unexpected.length, d.unexpected.join( ', ' ) ) )
				: item( true, t.noUnexpected );
			out.innerHTML = html + '</ul>';
		} );
	} );
}() );
