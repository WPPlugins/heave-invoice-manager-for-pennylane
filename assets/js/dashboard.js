/**
 * Invoice Sync for Pennylane — « Dashboard » tab.
 *
 * Lists the orders of a period with their Pennylane invoice state, then lets
 * the shop manager link, create (draft) or finalize invoices, one by one or
 * in batch.
 * Data: ISPDashboard = { fetchNonce, actions: { fetch, create }, i18n }.
 */
( function () {
	'use strict';

	const A = window.ISPAdmin;
	const cfg = window.ISPDashboard || {};
	const t = cfg.i18n || {};
	const root = document.getElementById( 'isp-dashboard' );
	if ( ! A || ! root ) {
		return;
	}

	const fromEl = document.getElementById( 'isp-dash-from' );
	const toEl = document.getElementById( 'isp-dash-to' );
	const scopeEl = document.getElementById( 'isp-dash-scope' );
	const runBtn = document.getElementById( 'isp-dash-run' );
	const progress = document.getElementById( 'isp-dash-progress' );
	const tilesEl = document.getElementById( 'isp-dash-tiles' );
	const actionsEl = document.getElementById( 'isp-dash-actions' );
	const result = document.getElementById( 'isp-dash-result' );

	toEl.value = A.isoDay( 0 );
	fromEl.value = A.isoDay( 1 );

	const TODAY = A.isoDay( 0 );
	const RANK = { draft: 0, cancelled: 1, finalized: 2, partial: 3, paid: 4 };
	const WC_VARIANT = { completed: 'ok', processing: 'ok', 'on-hold': 'warn', pending: '', cancelled: '', refunded: '', failed: 'err' };
	let rows = [];

	// Finalized in Pennylane but never linked to the order.
	function linkable( r ) {
		return ! r.linked && -1 !== [ 'finalized', 'partial', 'paid' ].indexOf( r.state );
	}

	// Draft of a PAID order (the server re-checks payment before finalizing).
	function finalizable( r ) {
		return ! r.linked && r.paid && 'draft' === r.state;
	}

	// true = amounts differ, false = identical, null = unknown.
	function mismatch( r ) {
		if ( null === r.plamount || undefined === r.plamount ) {
			return null;
		}
		if ( r.plcur && r.cur && r.plcur !== r.cur ) {
			return null;
		}
		return Math.abs( r.plamount - r.raw ) >= 0.01;
	}

	// Paid order with no invoice at all in Pennylane: a draft can be created.
	function creatable( r ) {
		return ! r.linked && r.paid && 'absent' === r.state;
	}

	// Batch finalization only for drafts whose amount is VERIFIED identical.
	function bulkFinalizable( r ) {
		return finalizable( r ) && false === mismatch( r );
	}

	// A draft dated before today gets today's date when finalized.
	function willRedate( r ) {
		return !! r.pldate && r.pldate < TODAY;
	}

	function applyState( r, st ) {
		r.state = st.state || 'absent';
		r.plnum = st.number || '';
		r.plamount = ( null === st.amount || undefined === st.amount ) ? null : Number( st.amount );
		r.plcur = st.currency || '';
		r.pldate = st.date || '';
	}

	function invNum( r ) {
		const n = r.plnum || r.inv_num || '';
		return n ? ' <code>' + A.esc( n ) + '</code>' : '';
	}

	function cellInvoice( r ) {
		switch ( r.state ) {
			case 'absent':
				return ( r.paid ? A.badge( '✗ ' + t.stAbsent, 'err' ) : A.badge( t.stAbsentUnpaid ) )
					+ ( r.auto ? '<br><small class="isp-text-err">' + A.esc( r.auto ) + '</small>' : '' );
			case 'noref':
				return A.badge( t.stNoref, 'err' );
			case 'draft':
				return A.badge( t.stDraft, 'warn' )
					+ ( r.pldate ? ' <small>' + A.esc( A.sprintf( t.datedOn, A.date( r.pldate ) ) ) + '</small>' : '' )
					+ ( true === mismatch( r ) ? '<br><span class="isp-text-err">⚠ ' + A.esc( A.sprintf( t.draftMismatch, A.money( r.plamount, r.plcur ) ) ) + '</span>' : '' );
			case 'finalized':
				return A.badge( t.stFinalized, 'info' ) + invNum( r );
			case 'partial':
				return A.badge( t.stPartial, 'warn' ) + invNum( r );
			case 'paid':
				return A.badge( '✓ ' + t.stPaid, 'ok' ) + invNum( r );
			case 'cancelled':
				return A.badge( t.stCancelled );
			default:
				return '<span class="isp-muted">…</span>';
		}
	}

	function cellAction( r ) {
		if ( r.linked ) {
			return '<span class="isp-text-ok">✓ ' + A.esc( t.linked ) + '</span>';
		}
		if ( ! r.state ) {
			return '<span class="isp-muted">…</span>';
		}
		if ( finalizable( r ) ) {
			return '<button type="button" class="button button-small isp-do-finalize">' + A.esc( t.btnFinalize ) + '</button><span class="isp-msg"></span>';
		}
		if ( linkable( r ) ) {
			return '<button type="button" class="button button-small isp-do-fetch">' + A.esc( t.btnFetch ) + '</button><span class="isp-msg"></span>';
		}
		if ( creatable( r ) ) {
			return '<button type="button" class="button button-small isp-do-create">' + A.esc( t.btnCreate ) + '</button><span class="isp-msg"></span>';
		}
		if ( 'draft' === r.state && ! r.paid ) {
			return '<small>' + A.esc( t.finalizeBlocked ) + '</small>';
		}
		return '—';
	}

	function updateRow( r ) {
		const tr = result.querySelector( 'tr[data-order="' + r.id + '"]' );
		if ( tr ) {
			tr.querySelector( '.isp-cell-inv' ).innerHTML = cellInvoice( r );
			tr.querySelector( '.isp-cell-act' ).innerHTML = cellAction( r );
		}
	}

	function updateActions() {
		const nLink = rows.filter( linkable ).length;
		const nCreate = rows.filter( creatable ).length;
		const nFinal = rows.filter( bulkFinalizable ).length;
		const nSkip = rows.filter( finalizable ).length - nFinal;
		let html = '';
		if ( nCreate ) {
			html += '<button type="button" class="button" id="isp-dash-create-all">' + A.esc( A.sprintf( t.btnCreateAll, nCreate ) ) + '</button>';
		}
		if ( nLink ) {
			html += '<button type="button" class="button" id="isp-dash-link-all">' + A.esc( A.sprintf( t.btnLinkAll, nLink ) ) + '</button>';
		}
		if ( nFinal ) {
			html += '<button type="button" class="button button-primary" id="isp-dash-final-all">' + A.esc( A.sprintf( t.btnFinalizeAll, nFinal ) ) + '</button>';
		}
		if ( nSkip > 0 ) {
			html += '<span class="isp-muted">' + A.esc( A.sprintf( t.skippedDrafts, nSkip ) ) + '</span>';
		}
		actionsEl.innerHTML = html;
	}

	function summarize() {
		const count = function ( fn ) { return rows.filter( fn ).length; };
		let html = A.tile( rows.length, t.tilesOrders );
		html += A.tile( count( function ( r ) { return r.paid && 'absent' === r.state; } ), t.tilesNoInvoice, 'err' );
		html += A.tile( count( function ( r ) { return 'draft' === r.state; } ), t.tilesDrafts, 'warn' );
		html += A.tile( count( linkable ), t.tilesToLink );
		html += A.tile( count( function ( r ) { return 'paid' === r.state; } ), t.tilesPaid );
		const noref = count( function ( r ) { return 'noref' === r.state; } );
		if ( noref ) {
			html += A.tile( noref, t.tilesNoRef, 'err' );
		}
		tilesEl.innerHTML = html;
	}

	function render() {
		if ( ! rows.length ) {
			result.innerHTML = '<p>' + A.esc( t.noOrders ) + '</p>';
			return;
		}
		let html = '<div class="isp-table-wrap"><table class="widefat striped isp-table"><thead><tr>'
			+ '<th>' + A.esc( t.colOrder ) + '</th><th>' + A.esc( t.colDate ) + '</th><th>' + A.esc( t.colWc ) + '</th>'
			+ '<th>' + A.esc( t.colCustomer ) + '</th><th class="isp-num">' + A.esc( t.colTotal ) + '</th>'
			+ '<th>' + A.esc( t.colInvoice ) + '</th><th>' + A.esc( t.colLink ) + '</th></tr></thead><tbody>';
		rows.forEach( function ( r ) {
			html += '<tr data-order="' + Number( r.id ) + '">'
				+ '<td><a href="' + A.esc( r.edit ) + '" target="_blank" rel="noopener">#' + A.esc( r.number ) + '</a></td>'
				+ '<td>' + A.esc( r.date ) + '</td>'
				+ '<td>' + A.badge( r.status, WC_VARIANT[ r.wc ] || '' ) + ( r.paid ? '' : '<br><small>' + A.esc( t.notPaid ) + '</small>' ) + '</td>'
				+ '<td>' + A.esc( r.name ) + '</td>'
				+ '<td class="isp-num">' + A.esc( r.total ) + '</td>'
				+ '<td class="isp-cell-inv">' + cellInvoice( r ) + '</td>'
				+ '<td class="isp-cell-act">' + cellAction( r ) + '</td></tr>';
		} );
		result.innerHTML = html + '</tbody></table></div>';
	}

	// Step 2: read the Pennylane invoices dated around the period (100 per
	// call), indexed by external reference (the API has no batch lookup).
	function runScan( from, to, done ) {
		const found = {};
		let pages = 0;
		let scanned = 0;
		( function page( cursor ) {
			if ( pages++ > 200 ) {
				done( found, null );
				return;
			}
			A.post( 'pennylane_sync_overview_scan', { from: from, to: to, cursor: cursor || '' }, function ( res ) {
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

	// Step 3 (fallback): exact per-order lookup for orders the scan missed.
	function runCheck( done ) {
		const pending = rows.filter( function ( r ) { return ! r.state; } );
		if ( ! pending.length ) {
			done( null );
			return;
		}
		progress.textContent = A.sprintf( t.checkingOrders, pending.length );
		const chunk = pending.slice( 0, 10 );
		A.post( 'pennylane_sync_overview_check', { order_ids: chunk.map( function ( r ) { return r.id; } ).join( ',' ) }, function ( res ) {
			if ( ! res || ! res.success ) {
				done( A.errorOf( res ) );
				return;
			}
			const states = res.data.states || {};
			chunk.forEach( function ( r ) {
				applyState( r, states[ r.id ] || {} );
				updateRow( r );
			} );
			setTimeout( function () { runCheck( done ); }, 300 );
		} );
	}

	// finalize = true only after a browser confirmation: the server never
	// finalizes a draft without this flag.
	function recover( id, finalize, done ) {
		const params = { _ajax_nonce: cfg.fetchNonce, order_id: id };
		if ( finalize ) {
			params.finalize = '1';
		}
		A.post( cfg.actions.fetch, params, function ( res ) {
			const ok = !! ( res && res.success );
			const row = rows.find( function ( r ) { return r.id === id; } );
			const tr = result.querySelector( 'tr[data-order="' + id + '"]' );
			if ( ok && row ) {
				row.linked = true;
				if ( 'draft' === row.state ) {
					row.state = 'finalized';
				}
				updateRow( row );
			} else if ( ! ok && tr ) {
				const m = tr.querySelector( '.isp-msg' );
				if ( m ) {
					m.textContent = '⚠ ' + A.errorOf( res );
				}
				const b = tr.querySelector( 'button' );
				if ( b ) {
					b.disabled = false;
				}
			}
			updateActions();
			summarize();
			done( ok );
		} );
	}

	// Create a DRAFT for one paid order without invoice (confirmed beforehand).
	function createDraft( id, done ) {
		const row = rows.find( function ( r ) { return r.id === id; } );
		const tr = result.querySelector( 'tr[data-order="' + id + '"]' );
		A.post( cfg.actions.create, { _ajax_nonce: cfg.fetchNonce, order_id: id }, function ( res ) {
			const ok = !! ( res && res.success );
			if ( ok && row ) {
				row.auto = '';
				applyState( row, { state: 'draft', number: '', amount: res.data.raw_amount, currency: res.data.currency, date: TODAY } );
				updateRow( row );
			} else if ( ! ok && tr ) {
				const m = tr.querySelector( '.isp-msg' );
				if ( m ) {
					m.textContent = '⚠ ' + A.errorOf( res );
				}
				const b = tr.querySelector( 'button' );
				if ( b ) {
					b.disabled = false;
				}
			}
			updateActions();
			summarize();
			done( ok );
		} );
	}

	// Sequential with a pause: stays under the Pennylane rate limit.
	// action( id, done ) handles one order.
	function runSequence( ids, action, button ) {
		button.disabled = true;
		( function next( i ) {
			if ( i >= ids.length ) {
				updateActions();
				return;
			}
			const tr = result.querySelector( 'tr[data-order="' + ids[ i ] + '"]' );
			if ( tr ) {
				const b = tr.querySelector( 'button' );
				if ( b ) {
					b.disabled = true;
				}
				const m = tr.querySelector( '.isp-msg' );
				if ( m ) {
					m.textContent = '…';
				}
			}
			action( ids[ i ], function () {
				setTimeout( function () { next( i + 1 ); }, 400 );
			} );
		}( 0 ) );
	}

	runBtn.addEventListener( 'click', function () {
		const from = fromEl.value;
		const to = toEl.value;
		if ( ! from || ! to ) {
			progress.textContent = t.choosePeriod;
			return;
		}
		runBtn.disabled = true;
		rows = [];
		result.innerHTML = '';
		tilesEl.innerHTML = '';
		actionsEl.innerHTML = '';
		progress.textContent = '…';
		let guard = 0;
		( function step( paged ) {
			if ( guard++ > 100 ) {
				progress.textContent = t.safetyStop;
				runBtn.disabled = false;
				return;
			}
			A.post( 'pennylane_sync_overview', { from: from, to: to, paged: paged, scope: scopeEl.value }, function ( res ) {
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
				render();
				if ( ! rows.length ) {
					progress.textContent = '';
					runBtn.disabled = false;
					return;
				}
				progress.textContent = A.sprintf( t.readingInvoices, 0 );
				runScan( from, to, function ( found, err ) {
					if ( err ) {
						progress.textContent = '⚠ ' + err;
						runBtn.disabled = false;
						return;
					}
					rows.forEach( function ( r ) {
						if ( ! r.ref ) {
							r.state = 'noref';
						} else if ( found[ r.ref ] ) {
							applyState( r, found[ r.ref ] );
						}
						if ( r.state ) {
							updateRow( r );
						}
					} );
					runCheck( function ( err2 ) {
						summarize();
						updateActions();
						progress.textContent = err2 ? '⚠ ' + err2 + ' — ' + t.checkInterrupted : '';
						runBtn.disabled = false;
					} );
				} );
			} );
		}( 1 ) );
	} );

	result.addEventListener( 'click', function ( ev ) {
		const btn = ev.target.closest( 'button' );
		if ( ! btn ) {
			return;
		}
		const tr = btn.closest( 'tr' );
		const id = parseInt( tr.dataset.order, 10 );
		const row = rows.find( function ( r ) { return r.id === id; } );
		const msg = tr.querySelector( '.isp-msg' );

		if ( btn.classList.contains( 'isp-do-fetch' ) ) {
			btn.disabled = true;
			msg.textContent = '…';
			recover( id, false, function () {} );
			return;
		}

		if ( btn.classList.contains( 'isp-do-create' ) ) {
			const q = A.sprintf( t.confirmCreate, row.number, A.money( row.raw, row.cur ) ) + '\n\n' + t.createDetails;
			if ( ! window.confirm( q ) ) {
				return;
			}
			btn.disabled = true;
			msg.textContent = '…';
			createDraft( id, function () {} );
			return;
		}

		if ( btn.classList.contains( 'isp-do-finalize' ) ) {
			let q = A.sprintf( t.confirmFinalize, row.number );
			if ( null !== row.plamount ) {
				q += '\n' + A.sprintf( t.draftVsOrder, A.money( row.plamount, row.plcur ), A.money( row.raw, row.cur ) );
			}
			if ( willRedate( row ) ) {
				q += '\n' + A.sprintf( t.redate, A.date( row.pldate ), A.date( TODAY ) );
			}
			if ( true === mismatch( row ) ) {
				q = t.mismatchWarn + '\n\n' + q;
			}
			if ( ! window.confirm( q + '\n\n' + t.irreversible ) ) {
				return;
			}
			btn.disabled = true;
			msg.textContent = '…';
			recover( id, true, function () {} );
		}
	} );

	actionsEl.addEventListener( 'click', function ( ev ) {
		const link = function ( id, done ) { recover( id, false, done ); };
		const finalize = function ( id, done ) { recover( id, true, done ); };
		if ( 'isp-dash-link-all' === ev.target.id ) {
			runSequence( rows.filter( linkable ).map( function ( r ) { return r.id; } ), link, ev.target );
			return;
		}
		if ( 'isp-dash-create-all' === ev.target.id ) {
			const batch = rows.filter( creatable );
			if ( window.confirm( A.sprintf( t.confirmCreateAll, batch.length ) + '\n\n' + t.createDetails ) ) {
				runSequence( batch.map( function ( r ) { return r.id; } ), createDraft, ev.target );
			}
			return;
		}
		if ( 'isp-dash-final-all' === ev.target.id ) {
			const batch = rows.filter( bulkFinalizable );
			const nOld = batch.filter( willRedate ).length;
			let q = A.sprintf( t.confirmFinalizeAll, batch.length );
			if ( nOld ) {
				q += '\n' + A.sprintf( t.redateAll, nOld, A.date( TODAY ) );
			}
			if ( window.confirm( q + '\n\n' + t.irreversible ) ) {
				runSequence( batch.map( function ( r ) { return r.id; } ), finalize, ev.target );
			}
		}
	} );
}() );
