/**
 * Invoice Sync for Pennylane — « VAT checks » tab.
 *
 * Scans the orders of a period (local VAT rules, computed server-side), then
 * optionally compares each order with its Pennylane invoice (amounts, VAT,
 * money actually collected through Stripe). Filters + CSV export.
 * Data: ISPVat = { i18n }.
 */
( function () {
	'use strict';

	const A = window.ISPAdmin;
	const t = ( window.ISPVat || {} ).i18n || {};
	const root = document.getElementById( 'isp-vat' );
	if ( ! A || ! root ) {
		return;
	}

	const TYPES = t.types || {};
	const PL_STATES = t.plStates || {};
	const RANK = { draft: 0, cancelled: 1, finalized: 2, partial: 3, paid: 4 };

	const fromEl = document.getElementById( 'isp-vat-from' );
	const toEl = document.getElementById( 'isp-vat-to' );
	const scopeEl = document.getElementById( 'isp-vat-scope' );
	const withPlEl = document.getElementById( 'isp-vat-pl' );
	const runBtn = document.getElementById( 'isp-vat-run' );
	const progress = document.getElementById( 'isp-vat-progress' );
	const tilesEl = document.getElementById( 'isp-vat-tiles' );
	const filtEl = document.getElementById( 'isp-vat-filters' );
	const resEl = document.getElementById( 'isp-vat-result' );

	toEl.value = A.isoDay( 0 );
	fromEl.value = A.isoDay( 3 );

	let rows = [];
	const active = {};
	Object.keys( TYPES ).forEach( function ( k ) { active[ k ] = true; } );

	function flagged() {
		return rows.filter( function ( r ) {
			return r.issues.some( function ( i ) { return active[ i.code ]; } );
		} );
	}

	function plCell( r ) {
		const num = r.pl_number || r.inv_num || '';
		const state = r.pl_state ? ( PL_STATES[ r.pl_state ] || r.pl_state ) : '';
		if ( ! num && ! state ) {
			return '—';
		}
		const variant = { absent: 'err', noref: 'err', draft: 'warn', paid: 'ok', finalized: 'info', partial: 'warn' }[ r.pl_state ] || '';
		return ( num ? '<code>' + A.esc( num ) + '</code>' : '' )
			+ ( state ? ( num ? '<br>' : '' ) + A.badge( state, variant ) : '' );
	}

	function payCell( r ) {
		if ( ! r.pay ) {
			return '—';
		}
		return A.esc( A.money( r.pay.gross ) )
			+ '<br><small>' + A.esc( t.net ) + ' ' + A.esc( A.money( r.pay.net ) ) + ' · ' + A.esc( t.fee ) + ' ' + A.esc( A.money( r.pay.fee ) ) + '</small>'
			+ ( r.pay.refunded > 0 ? '<br><small>' + A.esc( t.refunded ) + ' ' + A.esc( A.money( r.pay.refunded ) ) + '</small>' : '' );
	}

	function renderFilters() {
		const counts = {};
		rows.forEach( function ( r ) {
			r.issues.forEach( function ( i ) { counts[ i.code ] = ( counts[ i.code ] || 0 ) + 1; } );
		} );
		let html = '';
		Object.keys( TYPES ).forEach( function ( k ) {
			if ( counts[ k ] ) {
				html += '<label class="isp-chip"><input type="checkbox" class="isp-vat-type" value="' + A.esc( k ) + '"' + ( active[ k ] ? ' checked' : '' ) + '> '
					+ A.esc( TYPES[ k ] ) + ' (' + counts[ k ] + ')</label>';
			}
		} );
		const n = flagged().length;
		if ( n ) {
			html += '<button type="button" class="button" id="isp-vat-csv">' + A.esc( A.sprintf( t.exportCsv, n ) ) + '</button>';
		}
		filtEl.innerHTML = html;
	}

	function renderTable() {
		const list = flagged();
		if ( ! rows.length ) {
			resEl.innerHTML = '';
			return;
		}
		if ( ! list.length ) {
			resEl.innerHTML = '<p class="isp-text-ok">' + A.esc( t.noAnomaly ) + '</p>';
			return;
		}
		const c = t.cols || {};
		let html = '<div class="isp-table-wrap"><table class="widefat striped isp-table"><thead><tr>'
			+ '<th>' + A.esc( c.order ) + '</th><th>' + A.esc( c.date ) + '</th><th>' + A.esc( c.invoice ) + '</th>'
			+ '<th>' + A.esc( c.customer ) + '</th><th>' + A.esc( c.country ) + '</th>'
			+ '<th class="isp-num">' + A.esc( c.ht ) + '</th><th class="isp-num">' + A.esc( c.tax ) + '</th><th class="isp-num">' + A.esc( c.ttc ) + '</th>'
			+ '<th class="isp-num">' + A.esc( c.expTtc ) + '</th><th class="isp-num">' + A.esc( c.plTtc ) + '</th><th class="isp-num">' + A.esc( c.collected ) + '</th>'
			+ '<th>' + A.esc( c.issues ) + '</th></tr></thead><tbody>';
		list.forEach( function ( r ) {
			const gap = Math.abs( r.exp_ttc - r.ttc ) >= 0.01;
			html += '<tr>'
				+ '<td><a href="' + A.esc( r.edit ) + '" target="_blank" rel="noopener">#' + A.esc( r.number ) + '</a><br><small>' + A.esc( r.status ) + '</small></td>'
				+ '<td>' + A.esc( r.date ) + '</td>'
				+ '<td>' + plCell( r ) + '</td>'
				+ '<td>' + A.esc( r.name ) + '<br><small>' + A.esc( r.email ) + '</small></td>'
				+ '<td>' + A.esc( r.country ) + '</td>'
				+ '<td class="isp-num">' + A.esc( A.money( r.ht ) ) + '</td>'
				+ '<td class="isp-num">' + A.esc( A.money( r.tax ) ) + '</td>'
				+ '<td class="isp-num">' + A.esc( A.money( r.ttc ) ) + '</td>'
				+ '<td class="isp-num' + ( gap ? ' isp-text-err' : '' ) + '">' + A.esc( A.money( r.exp_ttc ) ) + '</td>'
				+ '<td class="isp-num">' + ( null !== r.pl_amount && undefined !== r.pl_amount ? A.esc( A.money( r.pl_amount ) ) : '—' ) + '</td>'
				+ '<td class="isp-num">' + payCell( r ) + '</td>'
				+ '<td>' + r.issues.map( function ( i ) {
					return '<div' + ( active[ i.code ] ? '' : ' class="isp-muted"' ) + '>⚠ ' + A.esc( i.label ) + '</div>';
				} ).join( '' ) + '</td>'
				+ '</tr>';
		} );
		resEl.innerHTML = html + '</tbody></table></div>';
	}

	function summarize() {
		const n = rows.filter( function ( r ) { return r.issues.length; } ).length;
		let gross = 0;
		let fees = 0;
		let nPay = 0;
		rows.forEach( function ( r ) {
			if ( r.pay ) {
				gross += r.pay.gross;
				fees += r.pay.fee;
				nPay++;
			}
		} );
		let html = A.tile( rows.length, t.tiles.analysed, 'info' ) + A.tile( n, t.tiles.withIssues, n ? 'err' : 'ok' );
		if ( nPay ) {
			html += A.tile( A.money( gross ), A.sprintf( t.tiles.collected, nPay ), 'info' )
				+ A.tile( A.money( fees ), t.tiles.fees, 'warn' )
				+ A.tile( A.money( gross - fees ), t.tiles.net, 'ok' );
		}
		tilesEl.innerHTML = html;
	}

	function refresh() {
		summarize();
		renderFilters();
		renderTable();
	}

	// Pennylane comparison: invoices dated around the period (same endpoint
	// as the dashboard), matched by external reference.
	function comparePennylane( done ) {
		const found = {};
		let pages = 0;
		let scanned = 0;
		( function page( cursor ) {
			if ( pages++ > 200 ) {
				done( found, null );
				return;
			}
			A.post( 'pennylane_sync_overview_scan', { from: fromEl.value, to: toEl.value, cursor: cursor || '' }, function ( res ) {
				if ( ! res || ! res.success ) {
					done( found, A.errorOf( res ) );
					return;
				}
				const f = res.data.found || {};
				Object.keys( f ).forEach( function ( ref ) {
					if ( ! found[ ref ] || RANK[ f[ ref ].state ] > RANK[ found[ ref ].state ] ) {
						found[ ref ] = f[ ref ];
					}
				} );
				scanned += res.data.scanned || 0;
				progress.textContent = A.sprintf( t.readingInvoices, scanned );
				if ( res.data.done || ! res.data.cursor ) {
					done( found, null );
					return;
				}
				setTimeout( function () { page( res.data.cursor ); }, 250 );
			} );
		}( '' ) );
	}

	// Invoice of one row: number + state always; amount comparisons only when
	// the amount is known and in the same currency.
	function applyInvoice( r, inv ) {
		r.pl_state = inv.state || '';
		r.pl_number = inv.number || r.pl_number || '';
		if ( null === inv.amount || undefined === inv.amount ) {
			return;
		}
		if ( inv.currency && r.cur && inv.currency !== r.cur ) {
			return;
		}
		r.pl_amount = inv.amount;
		r.pl_tax = ( null === inv.tax || undefined === inv.tax ) ? null : inv.tax;

		const parts = [];
		if ( Math.abs( inv.amount - r.ttc ) >= 0.01 ) {
			parts.push( A.sprintf( t.gapTtc, A.money( inv.amount ), A.money( r.ttc ) ) );
		}
		if ( null !== r.pl_tax && Math.abs( r.pl_tax - r.tax ) >= 0.01 ) {
			parts.push( A.sprintf( t.gapTax, A.money( r.pl_tax ), A.money( r.tax ) ) );
		}
		if ( parts.length ) {
			r.issues.push( { code: 'pl_mismatch', label: A.sprintf( t.plMismatch, parts.join( ', ' ) ) + ( 'draft' === inv.state ? t.draftSuffix : '' ) } );
		}

		// Collected (gross = net paid out + fee) vs invoiced. The fee is never a
		// gap; after a refund, "invoiced − refunded" is accepted too.
		const p = r.pay;
		if ( p && ( ! inv.currency || p.currency === inv.currency ) ) {
			r.pay_gap = Math.round( ( inv.amount - p.gross ) * 100 ) / 100;
			if ( Math.abs( r.pay_gap ) >= 0.01 && Math.abs( inv.amount - p.refunded - p.gross ) >= 0.01 ) {
				r.issues.push( {
					code: 'pay_mismatch',
					label: A.sprintf( t.payMismatch, A.money( p.gross ), A.money( p.net ), A.money( p.fee ), A.money( inv.amount ), A.money( r.pay_gap ) )
						+ ( p.refunded > 0 ? A.sprintf( t.refundedSuffix, A.money( p.refunded ) ) : '' ),
				} );
			}
		}
	}

	function applyPennylane( found ) {
		rows.forEach( function ( r ) {
			const inv = r.ref ? found[ r.ref ] : null;
			if ( inv ) {
				applyInvoice( r, inv );
			}
		} );
	}

	// Orders WITH an anomaly that the date scan missed: exact lookup, 10 per
	// call, so every exported line carries its invoice number.
	function lookupMissing( done ) {
		const pending = rows.filter( function ( r ) { return r.issues.length && ! r.pl_state && ! r.pl_checked; } );
		if ( ! pending.length ) {
			done( null );
			return;
		}
		progress.textContent = A.sprintf( t.lookupMissing, pending.length );
		const chunk = pending.slice( 0, 10 );
		chunk.forEach( function ( r ) { r.pl_checked = true; } );
		A.post( 'pennylane_sync_overview_check', { order_ids: chunk.map( function ( r ) { return r.id; } ).join( ',' ) }, function ( res ) {
			if ( ! res || ! res.success ) {
				done( A.errorOf( res ) );
				return;
			}
			const states = res.data.states || {};
			chunk.forEach( function ( r ) {
				if ( states[ r.id ] ) {
					applyInvoice( r, states[ r.id ] );
				}
			} );
			setTimeout( function () { lookupMissing( done ); }, 300 );
		} );
	}

	runBtn.addEventListener( 'click', function () {
		runBtn.disabled = true;
		rows = [];
		resEl.innerHTML = '';
		filtEl.innerHTML = '';
		tilesEl.innerHTML = '';
		progress.textContent = '…';
		let guard = 0;
		( function step( paged ) {
			if ( guard++ > 200 ) {
				progress.textContent = t.safetyStop;
				runBtn.disabled = false;
				return;
			}
			A.post( 'pennylane_sync_vat_scan', { from: fromEl.value, to: toEl.value, paged: paged, scope: scopeEl.value }, function ( res ) {
				if ( ! res || ! res.success ) {
					progress.textContent = '⚠ ' + A.errorOf( res );
					runBtn.disabled = false;
					return;
				}
				rows = rows.concat( res.data.rows || [] );
				progress.textContent = rows.length + '…';
				if ( res.data.more ) {
					step( paged + 1 );
					return;
				}
				if ( ! withPlEl.checked || ! rows.length ) {
					progress.textContent = '';
					refresh();
					runBtn.disabled = false;
					return;
				}
				comparePennylane( function ( found, err ) {
					applyPennylane( found );
					lookupMissing( function ( err2 ) {
						refresh();
						const e = err || err2;
						progress.textContent = e ? '⚠ ' + A.sprintf( t.plIncomplete, e ) : '';
						runBtn.disabled = false;
					} );
				} );
			} );
		}( 1 ) );
	} );

	filtEl.addEventListener( 'change', function ( ev ) {
		if ( ev.target.classList.contains( 'isp-vat-type' ) ) {
			active[ ev.target.value ] = ev.target.checked;
			renderFilters();
			renderTable();
		}
	} );

	// CSV for spreadsheet apps: ';' separator, decimal comma for French
	// locales, UTF-8 BOM so Excel opens it with accents.
	filtEl.addEventListener( 'click', function ( ev ) {
		if ( 'isp-vat-csv' !== ev.target.id ) {
			return;
		}
		const comma = ',' === ( 1.5 ).toLocaleString( document.documentElement.lang || undefined ).charAt( 1 );
		// Amounts: generated here, never prefixed (a "-5,00" must stay a number).
		const num = function ( n ) {
			if ( null === n || undefined === n || '' === n ) {
				return '';
			}
			const s = Number( n ).toFixed( 2 );
			return { v: comma ? s.replace( '.', ',' ) : s };
		};
		// Text (names, emails, labels typed by customers): content starting with
		// = + - @ TAB or CR would run as a FORMULA in Excel/LibreOffice (CSV
		// injection) → prefixed with an apostrophe. A spreadsheet set to another
		// separator (comma, tab) can start a new cell anywhere in the text, so
		// every such boundary is guarded too, and line breaks are flattened.
		const cell = function ( v ) {
			const isNum = v && 'object' === typeof v;
			let s = isNum ? String( v.v ) : String( v );
			if ( ! isNum ) {
				s = s.replace( /[\r\n]+/g, ' ' ).replace( /(^|[,;\t|])(\s*)([=+\-@])/g, "$1$2'$3" );
			}
			return '"' + s.replace( /"/g, '""' ) + '"';
		};
		const lines = [ ( t.csvHead || [] ).map( cell ).join( ';' ) ];
		flagged().forEach( function ( r ) {
			lines.push( [
				r.number, r.date, r.status,
				r.pl_number || r.inv_num || '', r.pl_state ? ( PL_STATES[ r.pl_state ] || r.pl_state ) : '',
				r.name, r.email, r.country,
				num( r.ht ), num( r.tax ), num( r.ttc ), num( r.exp_tax ), num( r.exp_ttc ), num( r.exp_ttc - r.ttc ),
				num( r.pl_amount ), num( r.pl_tax ),
				num( r.pay ? r.pay.gross : null ), num( r.pay ? r.pay.fee : null ), num( r.pay ? r.pay.net : null ), num( r.pay ? r.pay.refunded : null ),
				num( undefined === r.pay_gap ? null : r.pay_gap ),
				r.issues.filter( function ( i ) { return active[ i.code ]; } ).map( function ( i ) { return i.label; } ).join( ' | ' ),
			].map( cell ).join( ';' ) );
		} );
		const blob = new Blob( [ '\uFEFF' + lines.join( '\r\n' ) ], { type: 'text/csv;charset=utf-8' } );
		const a = document.createElement( 'a' );
		a.href = URL.createObjectURL( blob );
		a.download = ( t.csvFile || 'vat-anomalies' ) + '-' + fromEl.value + '_' + toEl.value + '.csv';
		document.body.appendChild( a );
		a.click();
		setTimeout( function () {
			URL.revokeObjectURL( a.href );
			a.remove();
		}, 1000 );
	} );
}() );
