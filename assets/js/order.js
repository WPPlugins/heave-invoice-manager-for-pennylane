/**
 * Invoice Sync for Pennylane — « Pennylane invoice » box on the order screen.
 * Data: ISPOrder = { actions: { fetch, create, email }, i18n }; the order id
 * and the nonce are read from the box's data attributes.
 */
( function () {
	'use strict';

	const A = window.ISPAdmin;
	const cfg = window.ISPOrder || {};
	const t = cfg.i18n || {};
	const box = document.getElementById( 'isp-order-box' );
	if ( ! A || ! box ) {
		return;
	}

	const fetchBtn = document.getElementById( 'isp-order-fetch' );
	const finalizeBtn = document.getElementById( 'isp-order-finalize' );
	const createBtn = document.getElementById( 'isp-order-create' );
	const emailBtn = document.getElementById( 'isp-order-email' );
	const msg = document.getElementById( 'isp-order-msg' );
	let draft = null;

	function call( action, extra, onDone ) {
		A.post( action, Object.assign( { _ajax_nonce: box.dataset.nonce, order_id: box.dataset.order }, extra || {} ), onDone );
	}

	function busy( state ) {
		[ fetchBtn, finalizeBtn, createBtn, emailBtn ].forEach( function ( b ) {
			if ( b ) {
				b.disabled = state;
			}
		} );
	}

	// Draft found or just created: amounts + « Finalize » button.
	function showDraft( d ) {
		draft = d;
		let text = d.message || '';
		if ( d.amount ) {
			text += ' ' + A.sprintf( t.draftVsOrder, d.amount, d.order_total );
		}
		if ( false === d.matches ) {
			text += ' ⚠ ' + t.amountsDiffer;
		}
		if ( d.redate_to ) {
			text += ' ' + A.sprintf( t.redateInfo, d.draft_date, d.redate_to );
		}
		msg.textContent = text;
		finalizeBtn.hidden = ! d.can_finalize;
		createBtn.hidden = true;
	}

	function fetchInvoice( finalize ) {
		busy( true );
		msg.textContent = '…';
		call( cfg.actions.fetch, finalize ? { finalize: '1' } : {}, function ( res ) {
			const d = ( res && res.data ) || {};
			if ( d.draft ) {
				showDraft( d );
			} else {
				finalizeBtn.hidden = true;
				createBtn.hidden = ! ( d.absent && d.can_create );
				msg.textContent = d.message || A.errorOf( res );
			}
			if ( res && res.success ) {
				setTimeout( function () { window.location.reload(); }, 800 );
				return;
			}
			busy( false );
		} );
	}

	fetchBtn.addEventListener( 'click', function () { fetchInvoice( false ); } );

	finalizeBtn.addEventListener( 'click', function () {
		let q = t.confirmFinalize;
		if ( draft && draft.redate_to ) {
			q += '\n\n' + A.sprintf( t.redateConfirm, draft.draft_date, draft.redate_to );
		}
		if ( draft && false === draft.matches ) {
			q = t.mismatchConfirm + '\n\n' + q;
		}
		if ( window.confirm( q ) ) {
			fetchInvoice( true );
		}
	} );

	createBtn.addEventListener( 'click', function () {
		if ( ! window.confirm( t.confirmCreate ) ) {
			return;
		}
		busy( true );
		msg.textContent = '…';
		call( cfg.actions.create, {}, function ( res ) {
			busy( false );
			if ( res && res.success ) {
				showDraft( res.data );
				return;
			}
			msg.textContent = '⚠ ' + A.errorOf( res );
		} );
	} );

	if ( emailBtn ) {
		emailBtn.addEventListener( 'click', function () {
			if ( '1' === emailBtn.dataset.emailed && ! window.confirm( t.resendConfirm ) ) {
				return;
			}
			busy( true );
			msg.textContent = '…';
			call( cfg.actions.email, {}, function ( res ) {
				busy( false );
				msg.textContent = res && res.success ? res.data.message : A.errorOf( res );
				if ( res && res.success ) {
					emailBtn.dataset.emailed = '1';
					emailBtn.textContent = t.resend;
					const st = document.getElementById( 'isp-order-email-status' );
					if ( st ) {
						st.textContent = t.emailSent;
							const skip = box.querySelector( '.isp-email-skip' );
							if ( skip ) {
								skip.remove();
							}
					}
				}
			} );
		} );
	}
}() );
