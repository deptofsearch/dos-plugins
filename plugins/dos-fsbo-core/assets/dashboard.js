/* Seller dashboard: listings, edit form, photo manager and inbox. Vanilla JS against fsbo/v1; no build step. */
( function () {
	'use strict';

	var cfg = window.fsboDashboard;
	var root = document.getElementById( 'fsbo-dashboard' );
	var disclaimer = document.querySelector( '.fsbo-dash-disclaimer' );
	if ( ! cfg || ! root ) {
		return;
	}

	var VIEWS = [ 'overview', 'listings', 'inbox', 'resources', 'quizzes', 'paperwork', 'services', 'news' ];

	function hashView() {
		var name = window.location.hash.replace( /^#/, '' );
		return VIEWS.indexOf( name ) >= 0 ? name : '';
	}

	var state = { view: hashView() || 'overview', loaded: false, topic: '', listings: [], foreign: null, editing: null, newDraft: null, step: 0, started: false, uploading: false, threads: [], unread: 0, thread: null, notice: null, act: { entries: {}, loading: {}, reload: {}, form: null, all: {}, prompt: null }, agent: { form: null, done: {} }, seller: null, an: { open: {}, html: {}, loading: {} }, comp: { data: {}, loading: {}, error: {} }, agentAsk: {}, zl: { data: {}, loading: {}, msg: {}, pending: {}, error: {}, sig: {}, busy: false } };

	/* ---------- Helpers ---------- */

	/** Build an element. Text goes in as text, never as HTML. */
	function h( tag, attrs, children ) {
		var el = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			var value = attrs[ key ];
			if ( null === value || undefined === value || false === value ) {
				return;
			}
			if ( 'class' === key ) {
				el.className = value;
			} else if ( 'text' === key ) {
				el.textContent = value;
			} else if ( 'on' === key.slice( 0, 2 ) ) {
				el.addEventListener( key.slice( 2 ), value );
			} else if ( true === value ) {
				el.setAttribute( key, '' );
			} else {
				el.setAttribute( key, value );
			}
		} );
		( Array.isArray( children ) ? children : children ? [ children ] : [] ).forEach( function ( child ) {
			if ( null === child || undefined === child || false === child ) {
				return;
			}
			el.appendChild( 'string' === typeof child ? document.createTextNode( child ) : child );
		} );
		return el;
	}

	function api( method, path, body ) {
		var options = { method: method, credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } };
		if ( body instanceof FormData ) {
			options.body = body;
		} else if ( undefined !== body ) {
			options.headers[ 'Content-Type' ] = 'application/json';
			options.body = JSON.stringify( body );
		}
		return fetch( cfg.root + path, options ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! response.ok ) {
					var expired = 'rest_cookie_invalid_nonce' === data.code;
					var error = new Error( expired ? 'This page has expired, reload to continue.' : ( data.message || 'Something went wrong.' ) );
					error.data = data;
					error.status = response.status;
					throw error;
				}
				return data;
			} );
		} );
	}

	function money( value ) {
		return '' === value || null === value || undefined === value ? '' : '$' + Number( value ).toLocaleString( 'en-US' );
	}

	function say( kind, message ) {
		state.notice = message ? { kind: kind, text: message } : null;
	}

	function address( listing ) {
		var f = listing.fields;
		var parts = [ [ f.street, f.unit ].filter( Boolean ).join( ' ' ), f.city ].filter( Boolean );
		return parts.join( ', ' );
	}

	function findListing( id ) {
		if ( 'new' === id ) {
			return state.newDraft;
		}
		if ( state.foreign && state.foreign.id === id ) {
			return state.foreign;
		}
		for ( var i = 0; i < state.listings.length; i++ ) {
			if ( state.listings[ i ].id === id ) {
				return state.listings[ i ];
			}
		}
		return null;
	}

	function replaceListing( listing ) {
		// A moderator's view of someone else's listing never joins "My listings".
		if ( false === listing.own ) {
			state.foreign = listing;
			return listing;
		}
		var found = false;
		state.listings = state.listings.map( function ( item ) {
			if ( item.id === listing.id ) {
				found = true;
				return listing;
			}
			return item;
		} );
		if ( ! found ) {
			state.listings.unshift( listing );
		}
		return listing;
	}

	/** A moderator done with someone else's listing goes back to the Review page. */
	function leaveForeign( listing ) {
		if ( listing && false === listing.own && cfg.reviewUrl ) {
			window.location.href = cfg.reviewUrl + '&listing=' + listing.id;
			return true;
		}
		return false;
	}

	/* ---------- Shell ---------- */

	var NAV = [
		{ view: 'overview', label: 'Overview', icon: '⌂' },
		{ view: 'listings', label: 'My listings', icon: '▣' },
		{ view: 'inbox', label: 'Inbox', icon: '✉' },
		{ group: 'Learn' },
		{ view: 'resources', label: 'Seller resources', icon: '✎' },
		{ view: 'quizzes', label: 'Quizzes', icon: '?', when: hasQuizzes },
		{ view: 'paperwork', label: 'Paperwork', icon: '☑', when: hasPaperwork },
		{ view: 'services', label: 'Pros to line up', icon: '⚒', when: hasServices },
		{ view: 'news', label: 'Real estate news', icon: '◉' }
	];

	function renderNav() {
		// The builder belongs to My listings.
		var current = state.editing ? 'listings' : state.view;
		var items = [];
		NAV.forEach( function ( item ) {
			if ( item.group ) {
				items.push( h( 'p', { class: 'fsbo-nav-group' }, item.group ) );
				return;
			}
			if ( item.when && ! item.when() ) {
				return;
			}
			items.push( h( 'button', { type: 'button', class: 'fsbo-nav-item', 'aria-current': current === item.view ? 'page' : null, onclick: function () { go( item.view ); } }, [
				h( 'span', { class: 'fsbo-nav-ico', 'aria-hidden': 'true' }, item.icon ),
				h( 'span', { class: 'fsbo-nav-label' }, item.label ),
				'inbox' === item.view && state.unread ? h( 'span', { class: 'fsbo-unread fsbo-nav-badge', 'aria-label': state.unread + ' unread' }, String( state.unread ) ) : null
			] ) );
		} );
		if ( cfg.buyerMessagesUrl ) {
			items.push( h( 'a', { class: 'fsbo-nav-item', href: cfg.buyerMessagesUrl }, [ h( 'span', { class: 'fsbo-nav-ico', 'aria-hidden': 'true' }, '✉' ), h( 'span', { class: 'fsbo-nav-label' }, 'My messages' ) ] ) );
		}
		items.push( h( 'span', { class: 'fsbo-nav-sep', 'aria-hidden': 'true' } ) );
		items.push( h( 'a', { class: 'fsbo-nav-item', href: cfg.accountUrl }, [ h( 'span', { class: 'fsbo-nav-ico', 'aria-hidden': 'true' }, '⚙' ), h( 'span', { class: 'fsbo-nav-label' }, 'Account' ) ] ) );
		return h( 'aside', { class: 'fsbo-dash-side' }, h( 'nav', { 'aria-label': 'Seller dashboard' }, items ) );
	}

	function render() {
		var focusId = document.activeElement && document.activeElement.id;
		root.textContent = '';
		state.agentRefresh = null;
		state.sellerLocation = null;

		var main = h( 'div', { class: 'fsbo-dash-main' } );
		root.appendChild( h( 'div', { class: 'fsbo-dash-shell' }, [ renderNav(), main ] ) );

		if ( ! cfg.verified && ! cfg.moderator && ! /[?&]fsbo_notice=registered\b/.test( window.location.search ) ) {
			main.appendChild( h( 'div', { class: 'fsbo-notice fsbo-notice-error', role: 'status' }, [
				'Confirm your email address (' + cfg.email + ') before you submit a listing. ',
				h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { resendVerification(); } }, 'Send the link again' )
			] ) );
		}
		if ( state.notice ) {
			main.appendChild( h( 'p', { class: 'fsbo-notice fsbo-notice-' + state.notice.kind, role: 'error' === state.notice.kind ? 'alert' : 'status' }, state.notice.text ) );
		}

		var body;
		if ( state.editing ) {
			body = renderWizard( state.editing );
		} else if ( 'inbox' === state.view ) {
			body = state.thread ? renderThread() : renderInbox();
		} else if ( 'overview' === state.view ) {
			body = renderOverview();
		} else if ( 'resources' === state.view ) {
			body = renderResources();
		} else if ( 'quizzes' === state.view && hasQuizzes() ) {
			body = renderQuizzes();
		} else if ( 'paperwork' === state.view ) {
			body = renderChecklist( 'paperwork' );
		} else if ( 'services' === state.view ) {
			body = renderChecklist( 'services' );
		} else if ( 'news' === state.view ) {
			body = renderNews();
		} else {
			body = renderListings();
		}
		main.appendChild( body );
		// The server prints the professional-advice note after the dashboard; move it under the
		// view so it lines up with the content column, not the menu.
		if ( disclaimer ) {
			main.appendChild( disclaimer );
		}

		if ( focusId ) {
			var again = document.getElementById( focusId );
			if ( again ) {
				again.focus();
			}
		}
	}

	/** Keep the address bar in step with the view without scrolling to a same-named element on the theme's page. */
	function setHash( view ) {
		if ( hashView() === view ) {
			return;
		}
		try {
			window.history.pushState( null, '', '#' + view );
		} catch ( e ) {
			window.location.hash = view;
		}
	}

	function go( view, fromHash ) {
		state.view = view;
		state.editing = null;
		state.thread = null;
		say( null, null );
		if ( ! fromHash ) {
			setHash( view );
		}
		if ( 'inbox' === view ) {
			loadInbox();
		} else if ( 'overview' === view ) {
			loadListings();
			loadInbox();
		} else if ( 'listings' === view ) {
			loadListings();
		} else if ( 'paperwork' === view || 'services' === view ) {
			loadListings().then( function () {
				loadChecklist( view );
			} );
		} else if ( 'resources' === view && hasPaperwork() ) {
			// The "For homes in [City]" section ticks paperwork items, so it needs the listing's checklist.
			loadListings().then( function () {
				loadChecklist( 'paperwork' );
			} );
		}
		render();
		if ( ! fromHash ) {
			var top = root.getBoundingClientRect().top;
			if ( top < 0 && root.scrollIntoView ) {
				root.scrollIntoView();
			}
		}
	}

	// Back and forward move between views.
	window.addEventListener( 'hashchange', function () {
		// An empty hash is the first URL: that's the overview.
		var view = hashView() || ( '' === window.location.hash.replace( /^#/, '' ) ? 'overview' : '' );
		if ( view && ( view !== state.view || state.editing || state.thread ) ) {
			go( view, true );
		}
	} );

	function fail( error ) {
		say( 'error', error.message );
		render();
	}

	function resendVerification( prefix ) {
		api( 'POST', 'my/verification/resend' ).then( function () {
			say( prefix ? 'error' : 'ok', ( prefix || '' ) + 'We sent a new confirmation link to ' + cfg.email + '.' );
			render();
		} ).catch( fail );
	}

	/* ---------- My listings ---------- */

	function loadListings() {
		return api( 'GET', 'my/listings' ).then( function ( data ) {
			state.listings = data.listings;
			state.seller = data.agent || null;
			state.loaded = true;
			// A new seller goes straight into the listing builder the first time.
			if ( ! state.started && ! state.listings.length && ! state.editing && ( 'listings' === state.view || 'overview' === state.view ) ) {
				state.started = true;
				newListing();
				return;
			}
			state.started = true;
			if ( ! state.editing ) {
				render();
			}
		} ).catch( function ( error ) {
			state.loaded = true;
			fail( error );
		} );
	}

	function renderListings() {
		var wrap = h( 'div', { class: 'fsbo-dash-body' } );
		dashHead( wrap, 'listings', 'My listings', 'Edit a listing, manage its photos, or change its status.',
			h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: newListing }, state.listings.length ? '+ List another home' : 'List a home' ) );

		if ( ! state.listings.length ) {
			wrap.appendChild( renderEmptyListings() );
			var slot = agentSlot( 'empty' );
			if ( slot ) {
				wrap.appendChild( slot );
			}
			return wrap;
		}

		var list = h( 'ul', { class: 'fsbo-dash-list' } );
		state.listings.forEach( function ( listing ) {
			list.appendChild( renderListingRow( listing ) );
		} );
		wrap.appendChild( list );
		return wrap;
	}

	// No listings yet: what listing here involves, and two ways to start (0.21.2).
	function renderEmptyListings() {
		var steps = [];
		if ( cfg.homeValueUrl ) {
			steps.push( [ 'See what it’s worth', 'Start with your address for a free value range and how fast homes like yours are selling.' ] );
		}
		steps.push( [ 'Add details and photos', 'Fill your listing in a step at a time. Your progress saves as you go.' ] );
		steps.push( [ 'Go live and hear from buyers', 'Every listing is reviewed before it goes live. Buyers message you here, and your email and phone stay private.' ] );
		return h( 'div', { class: 'fsbo-empty-card' }, [
			h( 'h3', { class: 'fsbo-empty-title' }, 'You have no listings yet' ),
			h( 'p', { class: 'fsbo-empty-lede' }, 'Listing your home here is free. Here’s how it works.' ),
			h( 'ol', { class: 'fsbo-empty-steps' }, steps.map( function ( s, i ) {
				return h( 'li', null, [ h( 'span', { class: 'fsbo-empty-num', 'aria-hidden': 'true' }, String( i + 1 ) ), h( 'strong', null, s[ 0 ] ), h( 'span', null, s[ 1 ] ) ] );
			} ) ),
			// A div: the agent spot can be a paragraph.
			h( 'div', { class: 'fsbo-empty-actions' }, [
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', onclick: newListing }, 'List my home' ),
				cfg.homeValueUrl ? h( 'a', { class: 'fsbo-button fsbo-button-secondary', href: cfg.homeValueUrl }, 'Start with my home value' ) : null,
				agentHeadButton( 'empty' )
			] )
		] );
	}

	function renderListingRow( listing ) {
		var cover = listing.photos.length ? h( 'img', { src: listing.photos[ 0 ].thumb, alt: '', loading: 'lazy' } ) : h( 'span', { class: 'fsbo-noimg', 'aria-hidden': 'true' } );
		var title = listing.title || address( listing ) || 'Untitled listing';
		var actions = h( 'div', { class: 'fsbo-row-actions' } );

		if ( listing.editable ) {
			actions.appendChild( h( 'button', { type: 'button', class: 'fsbo-button' + ( 'draft' === listing.status ? ' fsbo-button-primary' : ' fsbo-button-secondary' ), onclick: function () { openEditor( listing.id ); } }, 'draft' === listing.status ? 'Continue' : 'Edit' ) );
		}
		listing.actions.forEach( function ( action ) {
			actions.appendChild( h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { runAction( listing, action ); } }, cfg.actionLabel[ action ] || action ) );
		} );
		if ( listing.view_url ) {
			actions.appendChild( h( 'a', { class: 'fsbo-button fsbo-button-secondary', href: listing.view_url }, 'View' ) );
		}
		if ( listing.deletable ) {
			actions.appendChild( h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-danger', onclick: function () { removeListing( listing ); } }, 'Delete' ) );
		}

		var meta = [
			h( 'span', { class: 'fsbo-status fsbo-status-' + listing.status }, listing.status_label ),
			h( 'span', { class: 'fsbo-row-price' }, money( listing.fields.price ) ),
			h( 'span', null, listing.inquiries + ( 1 === listing.inquiries ? ' inquiry' : ' inquiries' ) ),
			h( 'span', null, 'Views: ' + ( listing.views || 0 ) )
		];
		var info = h( 'div', { class: 'fsbo-row-info' }, [
			h( 'strong', { class: 'fsbo-row-title' }, title ),
			h( 'span', { class: 'fsbo-row-address' }, address( listing ) ),
			h( 'span', { class: 'fsbo-row-meta' }, meta )
		] );
		if ( 'fsbo_rejected' === listing.status && listing.reject_reason ) {
			info.appendChild( h( 'span', { class: 'fsbo-reject' }, 'Needs changes: ' + listing.reject_reason ) );
		}
		var extra = [];
		var panel = activityPanel( listing );
		// The agent button doesn't depend on the activity panel: the server says who may ask.
		var ask = agentHeadButton( 'listing:' + listing.id );
		var slot = agentSlot( 'listing:' + listing.id );
		if ( panel || slot ) {
			extra.push( h( 'div', { class: 'fsbo-row-extra' }, [ panel, slot ] ) );
		}
		var alerts = agentAlertCards( listing );
		if ( alerts.length ) {
			extra.push( h( 'div', { class: 'fsbo-row-extra' }, alerts ) );
		}
		return h( 'li', { class: 'fsbo-dash-row' + ( ask ? ' fsbo-has-agent' : '' ) }, [ h( 'div', { class: 'fsbo-row-cover' }, cover ), info, ask ? h( 'div', { class: 'fsbo-row-agent' }, ask ) : null, actions ].concat( extra ) );
	}

	function runAction( listing, action ) {
		say( null, null );
		api( 'POST', 'my/listings/' + listing.id + '/status', { action: action } ).then( function ( updated ) {
			replaceListing( updated );
			state.editing = null;
			say( 'ok', 'submit' === action || 'resume' === action || 'renew' === action ? 'Sent for review. We will email you when it is decided.' : 'Updated.' );
			render();
		} ).catch( function ( error ) {
			var extra = null;
			if ( error.data && error.data.data && error.data.data.can_resend ) {
				extra = true;
			}
			if ( extra ) {
				resendVerification( 'Confirm your email address before you submit. ' );
				return;
			}
			fail( error );
		} );
	}

	function removeListing( listing ) {
		if ( ! window.confirm( 'Delete this listing? This cannot be undone.' ) ) {
			return;
		}
		api( 'DELETE', 'my/listings/' + listing.id ).then( function () {
			state.listings = state.listings.filter( function ( item ) {
				return item.id !== listing.id;
			} );
			say( 'ok', 'Listing deleted.' );
			render();
		} ).catch( fail );
	}

	/** Nothing is created on the server until the seller first saves, so empty drafts never pile up. */
	function newListing() {
		say( null, null );
		state.view = 'listings';
		setHash( 'listings' );
		// A "Request sent" card from an earlier new listing doesn't belong to this one.
		delete state.agent.done[ 'editor:new' ];
		state.newDraft = { id: null, status: 'draft', status_label: 'Draft', title: '', description: '', fields: {}, photos: [], actions: [], editable: true, deletable: false, inquiries: 0 };
		state.editing = 'new';
		state.step = 0;
		render();
		var heading = document.getElementById( 'fsbo-step-title' );
		if ( heading ) {
			heading.focus();
		}
	}

	function openEditor( id ) {
		say( null, null );
		state.view = 'listings';
		setHash( 'listings' );
		state.editing = id;
		// Drafts reopen at the first unfinished step; anything else starts at the top.
		var listing = findListing( id );
		state.step = 0;
		if ( listing && 'draft' === listing.status ) {
			var gaps = missingItems( listing );
			state.step = gaps.length ? gaps[ 0 ].step : STEPS.length - 1;
		}
		render();
	}

	/* ---------- Showings and offers log, and "talk to a listing agent" (0.11.0) ---------- */

	var A = window.FSBOActivity;
	// Entries can be logged once a listing has been approved, so history can be added late.
	var LOGGABLE = [ 'publish', 'fsbo_under_contract', 'fsbo_paused', 'fsbo_sold', 'fsbo_expired' ];
	var SHOW_FIRST = 10;

	function canLog( listing ) {
		return LOGGABLE.indexOf( listing.status ) >= 0;
	}

	function agentOn() {
		return !! ( cfg.agentConfig && cfg.agentConfig.enabled );
	}

	function nowSec() {
		return Date.now() / 1000;
	}

	/** Keep the summary on whichever copy of the listing is current. */
	function setSummary( id, summary, agent ) {
		var current = findListing( id );
		if ( current ) {
			current.activity = summary;
			if ( agent ) {
				// The activity routes don't send the market summary: keep the one already loaded.
				if ( agent.card && current.agent && current.agent.summary ) {
					agent.summary = current.agent.summary;
				}
				current.agent = agent;
			}
		}
	}

	function loadActivity( listing, force ) {
		var id = listing.id;
		if ( state.act.loading[ id ] ) {
			// A load is already in flight and may predate this write: load again when it lands.
			if ( force ) {
				state.act.reload[ id ] = true;
			}
			return;
		}
		if ( ! force && state.act.entries[ id ] ) {
			return;
		}
		state.act.loading[ id ] = true;
		api( 'GET', 'my/listings/' + id + '/activity' ).then( function ( data ) {
			state.act.entries[ id ] = data.entries;
			setSummary( id, data.summary, data.agent );
		} ).catch( function () {
			state.act.entries[ id ] = state.act.entries[ id ] || [];
		} ).then( function () {
			state.act.loading[ id ] = false;
			if ( state.act.reload[ id ] ) {
				state.act.reload[ id ] = false;
				loadActivity( listing, true );
				return;
			}
			if ( ! state.editing ) {
				render();
			}
		} );
	}

	function openActivityForm( listing, type, entry ) {
		var values = { happened_on: cfg.today || '', note: '' };
		if ( 'showing' === type ) {
			values.kind = 'private';
			values.groups = '1';
		} else {
			values.price = '';
			values.financing = 'conventional';
			values.status = 'received';
		}
		if ( entry ) {
			Object.keys( values ).forEach( function ( key ) {
				if ( undefined !== entry[ key ] && null !== entry[ key ] ) {
					values[ key ] = String( entry[ key ] );
				}
			} );
		}
		state.act.form = { listingId: listing.id, type: type, entry: entry || null, values: values, error: '', busy: false };
		state.act.prompt = null;
		render();
		var first = document.getElementById( 'fsbo-act-date' );
		if ( first ) {
			first.focus();
		}
	}

	function closeActivityForm() {
		state.act.form = null;
		render();
	}

	function activityBody( form ) {
		var v = form.values;
		var body = { happened_on: v.happened_on, note: v.note };
		if ( 'showing' === form.type ) {
			body.kind = v.kind;
			body.groups = 'open_house' === v.kind ? Number( v.groups ) : 1;
		} else {
			// Only $, commas and spaces are stripped here; the server decides what a valid price is.
			body.price = String( v.price ).replace( /[$,\s]/g, '' );
			body.financing = v.financing;
			body.status = v.status;
		}
		if ( ! form.entry ) {
			body.type = form.type;
		}
		return body;
	}

	function saveActivity( listing ) {
		var form = state.act.form;
		if ( ! form || form.busy ) {
			return;
		}
		form.busy = true;
		form.error = '';
		var path = 'my/listings/' + listing.id + '/activity' + ( form.entry ? '/' + form.entry.id : '' );
		var accepted = 'offer' === form.type && 'accepted' === form.values.status && ( ! form.entry || 'accepted' !== form.entry.status );
		render();
		api( form.entry ? 'PATCH' : 'POST', path, activityBody( form ) ).then( function ( data ) {
			state.act.form = null;
			setSummary( listing.id, data.summary, data.agent );
			// An accepted offer on a live listing asks whether to mark it under contract.
			state.act.prompt = accepted && 'publish' === listing.status ? listing.id : null;
			// Close the form and show the prompt now; the entry list refreshes behind it.
			render();
			loadActivity( listing, true );
		} ).catch( function ( error ) {
			form.busy = false;
			form.error = error.message;
			render();
		} );
	}

	function deleteActivity( listing, entry ) {
		if ( ! window.confirm( 'Delete this entry? This cannot be undone.' ) ) {
			return;
		}
		api( 'DELETE', 'my/listings/' + listing.id + '/activity/' + entry.id ).then( function ( data ) {
			setSummary( listing.id, data.summary, data.agent );
			loadActivity( listing, true );
		} ).catch( fail );
	}

	function setShowActivity( listing, show ) {
		api( 'POST', 'my/listings/' + listing.id + '/show-activity', { show: show } ).then( function ( updated ) {
			replaceListing( updated );
			render();
		} ).catch( fail );
	}

	/** A labelled control bound to state: typing updates the saved values, so a re-render never loses them. */
	function bound( values, key, el, rerender ) {
		var sync = function () {
			values[ key ] = el.value;
			if ( rerender ) {
				render();
			}
		};
		el.addEventListener( 'input', function () {
			if ( ! rerender ) {
				sync();
			}
		} );
		el.addEventListener( 'change', sync );
		return el;
	}

	function selectOf( id, options, current ) {
		var select = h( 'select', { id: id } );
		Object.keys( options ).forEach( function ( key ) {
			var option = h( 'option', { value: key }, options[ key ] );
			if ( key === current ) {
				option.selected = true;
			}
			select.appendChild( option );
		} );
		return select;
	}

	function field( label, id, control, hint ) {
		return h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: id }, label ), control, hint ? h( 'span', { class: 'fsbo-hint' }, hint ) : null ] );
	}

	function activityForm( listing ) {
		var form = state.act.form;
		var v = form.values;
		var offer = 'offer' === form.type;
		var date = bound( v, 'happened_on', h( 'input', { type: 'date', id: 'fsbo-act-date', value: v.happened_on, max: cfg.today || null, min: listing.posted_on || null, required: true } ) );
		var fields = [ field( 'Date', 'fsbo-act-date', date ) ];
		if ( offer ) {
			fields.push( field( 'Offer price', 'fsbo-act-price', bound( v, 'price', h( 'input', { type: 'text', inputmode: 'numeric', id: 'fsbo-act-price', value: v.price, placeholder: '$', autocomplete: 'off' } ) ) ) );
			fields.push( field( 'Financing', 'fsbo-act-fin', bound( v, 'financing', selectOf( 'fsbo-act-fin', { cash: 'Cash', conventional: 'Conventional', fha_va: 'FHA or VA', other: 'Other' }, v.financing ) ) ) );
			fields.push( field( 'Status', 'fsbo-act-status', bound( v, 'status', selectOf( 'fsbo-act-status', { received: 'Received', countered: 'Countered', accepted: 'Accepted', declined: 'Declined', expired: 'Expired' }, v.status ) ) ) );
		} else {
			fields.push( field( 'Type', 'fsbo-act-kind', bound( v, 'kind', selectOf( 'fsbo-act-kind', { 'private': 'Private showing', open_house: 'Open house', virtual: 'Virtual' }, v.kind ), true ) ) );
			if ( 'open_house' === v.kind ) {
				fields.push( field( 'Groups', 'fsbo-act-groups', bound( v, 'groups', h( 'input', { type: 'number', id: 'fsbo-act-groups', min: 1, max: 500, step: 1, value: v.groups } ) ), 'How many parties came through.' ) );
			}
		}
		fields.push( field( 'Note (optional)', 'fsbo-act-note', bound( v, 'note', h( 'textarea', { id: 'fsbo-act-note', rows: 2, maxlength: 500 }, v.note ) ) ) );
		return h( 'form', { class: 'fsbo-form fsbo-step-form fsbo-act-form', novalidate: true, 'aria-label': ( form.entry ? 'Edit ' : 'Log ' ) + ( offer ? 'an offer' : 'a showing' ), onsubmit: function ( event ) {
			event.preventDefault();
			saveActivity( listing );
		} }, [
			h( 'h5', { class: 'fsbo-act-formtitle' }, ( form.entry ? 'Edit ' : 'Log ' ) + ( offer ? 'an offer' : 'a showing' ) ),
			h( 'div', { class: 'fsbo-act-fields' }, fields ),
			form.error ? h( 'p', { class: 'fsbo-notice fsbo-notice-error', role: 'alert' }, form.error ) : null,
			h( 'div', { class: 'fsbo-act-formbtns' }, [
				h( 'button', { type: 'submit', class: 'fsbo-button fsbo-button-primary', disabled: form.busy }, form.busy ? 'Saving…' : 'Save' ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: closeActivityForm }, 'Cancel' )
			] )
		] );
	}

	function contractPrompt( listing ) {
		return h( 'div', { class: 'fsbo-act-prompt', role: 'status' }, [
			h( 'b', null, 'Mark this listing Under contract?' ),
			h( 'span', { class: 'fsbo-act-promptbtns' }, [
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', onclick: function () { state.act.prompt = null; runAction( listing, 'under_contract' ); } }, 'Yes' ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { state.act.prompt = null; render(); } }, 'Not now' )
			] )
		] );
	}

	function activityEntry( listing, entry ) {
		return h( 'li', { class: 'fsbo-act-entry' }, [
			h( 'span', { class: 'fsbo-act-date' }, A.fmtDate( entry.happened_on ) ),
			h( 'span', { class: 'fsbo-act-what' }, [ A.entryLabel( entry ), entry.note ? h( 'small', null, entry.note ) : null ] ),
			h( 'span', { class: 'fsbo-act-entrybtns' }, [
				h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { openActivityForm( listing, entry.type, entry ); } }, 'Edit' ),
				h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { deleteActivity( listing, entry ); } }, 'Delete' )
			] )
		] );
	}

	function activityPanel( listing ) {
		if ( ! canLog( listing ) ) {
			return null;
		}
		loadActivity( listing );
		var form = state.act.form && state.act.form.listingId === listing.id ? state.act.form : null;
		var panel = h( 'section', { class: 'fsbo-act', id: 'fsbo-act-' + listing.id, tabindex: '-1', 'aria-label': 'Activity' }, [
			h( 'h4', { class: 'fsbo-act-title' }, 'Activity' ),
			h( 'p', { class: 'fsbo-act-totals' }, A.totalsLine( listing.activity ) ),
			h( 'div', { class: 'fsbo-act-btns' }, [
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { openActivityForm( listing, 'showing' ); } }, 'Log a showing' ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { openActivityForm( listing, 'offer' ); } }, 'Log an offer' )
			] )
		] );
		if ( state.act.prompt === listing.id ) {
			panel.appendChild( contractPrompt( listing ) );
		}
		if ( form ) {
			panel.appendChild( activityForm( listing ) );
		}
		var entries = state.act.entries[ listing.id ] || [];
		if ( entries.length ) {
			var shown = state.act.all[ listing.id ] ? entries : entries.slice( 0, SHOW_FIRST );
			var list = h( 'ul', { class: 'fsbo-act-list' } );
			shown.forEach( function ( entry ) {
				list.appendChild( activityEntry( listing, entry ) );
			} );
			panel.appendChild( list );
			if ( entries.length > SHOW_FIRST ) {
				panel.appendChild( h( 'p', { class: 'fsbo-card-more' }, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { state.act.all[ listing.id ] = ! state.act.all[ listing.id ]; render(); } }, state.act.all[ listing.id ] ? 'Show fewer' : 'Show all ' + entries.length ) ) );
			}
		}
		var toggle = h( 'input', { type: 'checkbox', id: 'fsbo-act-public-' + listing.id, checked: listing.show_activity, onchange: function () { setShowActivity( listing, toggle.checked ); } } );
		panel.appendChild( h( 'p', { class: 'fsbo-act-public' }, [
			h( 'label', { for: 'fsbo-act-public-' + listing.id }, [ toggle, ' Show showing and offer activity on my listing' ] ),
			h( 'span', { class: 'fsbo-hint' }, 'Off by default. When on, the public page shows only counts from the last 14 days, never prices, names or notes.' )
		] ) );
		return panel;
	}

	/** Jump to a listing's Activity panel from the to-do list. */
	function openActivity( id ) {
		state.view = 'listings';
		state.editing = null;
		setHash( 'listings' );
		render();
		window.setTimeout( function () {
			var panel = document.getElementById( 'fsbo-act-' + id );
			if ( panel ) {
				if ( panel.scrollIntoView ) {
					panel.scrollIntoView( { block: 'center' } );
				}
				panel.focus( { preventScroll: true } );
			}
		}, 0 );
	}

	/* ---- Talk to a listing agent ---- */

	function agentEligible() {
		return agentOn() ? state.listings.filter( function ( listing ) {
			return listing.own !== false && listing.agent && listing.agent.can_request;
		} ) : [];
	}

	/** Where a seller with no listing to ask about can ask: the overview banner, the empty list and a new listing. */
	function sellerSpotAt( where ) {
		// Not for admins and moderators: the server refuses them.
		return agentOn() && ! cfg.moderator && ( 'overview' === where || 'empty' === where || 'editor:new' === where ) ? A.sellerSpot( state.seller, state.listings ) : null;
	}

	/** The address as typed on a new listing's first step. */
	function sellerLocation() {
		var typed = state.sellerLocation ? state.sellerLocation() : {};
		var zip = /^(\d{5})(-\d{4})?$/.exec( String( typed.zip || '' ).trim() );
		return { street: String( typed.street || '' ).trim(), unit: String( typed.unit || '' ).trim(), city: String( typed.city || '' ).trim(), state: String( typed.state || '' ).trim(), zip: zip ? zip[ 1 ] : '' };
	}

	/** "Address" once a street is typed, else "Location". */
	function locationLabel( at ) {
		return at.street ? 'Address' : 'Location';
	}

	function locationText( at ) {
		var street = at.street ? [ at.street, at.unit ].filter( Boolean ).join( ' ' ) : '';
		return [ street, at.city, [ at.state, at.zip ].filter( Boolean ).join( ' ' ) ].filter( Boolean ).join( ', ' );
	}

	/** `listing` is null for a request with no listing. */
	function openAgentForm( where, listing, trigger, redraw ) {
		// A second press on the same button keeps what the seller has typed.
		if ( ! state.agent.form || state.agent.form.where !== where || state.agent.form.seller !== ! listing ) {
			state.agent.form = { where: where, seller: ! listing, trigger: trigger || 'link', listingId: listing ? listing.id : null, values: { phone: '', best_time: '', note: '', consent: false }, error: '', busy: false };
		}
		( redraw || render )();
		// With several listings the form asks which one first.
		var first = document.getElementById( 'fsbo-agent-listing' ) || document.getElementById( 'fsbo-agent-phone' );
		if ( first ) {
			first.focus();
		}
	}

	/** Redraw after a change to the agent form. In the editor only its own area is redrawn, so typed input on the step stays. */
	function agentRefresh() {
		if ( state.agentRefresh ) {
			state.agentRefresh();
		} else {
			render();
		}
	}

	function closeAgentForm() {
		state.agent.form = null;
		agentRefresh();
	}

	function snoozeOrDismiss( listing, action ) {
		api( 'POST', 'my/listings/' + listing.id + '/agent-card', { action: action } ).then( function ( updated ) {
			replaceListing( updated );
			render();
		} ).catch( fail );
	}

	function sendAgentRequest( listing ) {
		var form = state.agent.form;
		if ( ! form || form.busy ) {
			return;
		}
		var v = form.values;
		if ( ! v.consent ) {
			form.error = 'Tick the box to share your details with an agent.';
			agentRefresh();
			return;
		}
		form.busy = true;
		form.error = '';
		agentRefresh();
		var body = { phone: v.phone, best_time: v.best_time, note: v.note, consent: true, trigger: form.trigger };
		if ( form.seller ) {
			Object.assign( body, sellerLocation() );
		}
		api( 'POST', form.seller ? 'my/agent-request' : 'my/listings/' + listing.id + '/agent-request', body ).then( function ( updated ) {
			if ( form.seller ) {
				state.listings = updated.listings;
				state.seller = updated.agent;
			} else {
				replaceListing( updated );
			}
			state.agent.done[ form.where ] = true;
			state.agent.form = null;
			agentRefresh();
			var thanks = document.getElementById( 'fsbo-agent-thanks-' + form.where );
			if ( thanks ) {
				thanks.focus();
			}
		} ).catch( function ( error ) {
			form.busy = false;
			form.error = error.message;
			agentRefresh();
		} );
	}

	function agentForm( where ) {
		var form = state.agent.form;
		var eligible = agentEligible();
		var listing = form.seller ? null : findListing( form.listingId );
		if ( ! listing && ! form.seller ) {
			return null;
		}
		var v = form.values;
		var children = [ h( 'h3', { class: 'fsbo-card-title' }, 'Talk to a listing agent' ) ];
		// Banner buttons (no listing id in `where`) ask which listing.
		if ( ! form.seller && where.indexOf( ':' ) < 0 && eligible.length > 1 ) {
			var options = {};
			eligible.forEach( function ( item ) {
				options[ item.id ] = listingName( item );
			} );
			var pick = selectOf( 'fsbo-agent-listing', options, String( form.listingId ) );
			pick.addEventListener( 'change', function () {
				form.listingId = parseInt( pick.value, 10 );
				agentRefresh();
			} );
			children.push( field( 'Which listing?', 'fsbo-agent-listing', pick ) );
		}
		var facts = [
			h( 'div', null, [ h( 'dt', null, 'Name' ), h( 'dd', null, cfg.sellerName || cfg.firstName || '' ) ] ),
			h( 'div', null, [ h( 'dt', null, 'Email' ), h( 'dd', null, cfg.email ) ] )
		];
		if ( form.seller ) {
			// Kept current while the seller types on the step (see renderWizard).
			var typed = sellerLocation();
			var at = locationText( typed );
			facts.push( h( 'div', { id: 'fsbo-agent-location', hidden: ! at }, [ h( 'dt', null, locationLabel( typed ) ), h( 'dd', null, at ) ] ) );
		} else {
			facts.push(
				h( 'div', null, [ h( 'dt', null, 'Address' ), h( 'dd', null, address( listing ) ) ] ),
				h( 'div', null, [ h( 'dt', null, 'Price' ), h( 'dd', null, money( listing.fields.price ) ) ] )
			);
		}
		children.push( h( 'dl', { class: 'fsbo-agent-sum' }, facts ) );
		var times = selectOf( 'fsbo-agent-time', { '': 'Choose…', morning: 'Morning', afternoon: 'Afternoon', evening: 'Evening' }, v.best_time );
		var consent = h( 'input', { type: 'checkbox', id: 'fsbo-agent-consent', checked: v.consent } );
		consent.addEventListener( 'change', function () {
			v.consent = consent.checked;
		} );
		children.push( h( 'form', { class: 'fsbo-form fsbo-step-form fsbo-agent-form', novalidate: true, onsubmit: function ( event ) {
			event.preventDefault();
			sendAgentRequest( listing );
		} }, [
			h( 'div', { class: 'fsbo-act-fields' }, [
				field( 'Phone', 'fsbo-agent-phone', bound( v, 'phone', h( 'input', { type: 'tel', id: 'fsbo-agent-phone', value: v.phone, autocomplete: 'tel', maxlength: 20, required: true } ) ) ),
				field( 'Best time to reach you', 'fsbo-agent-time', bound( v, 'best_time', times ) )
			] ),
			field( 'Note (optional)', 'fsbo-agent-note', bound( v, 'note', h( 'textarea', { id: 'fsbo-agent-note', rows: 3, maxlength: 1000 }, v.note ) ) ),
			h( 'p', { class: 'fsbo-agent-consent' }, h( 'label', { for: 'fsbo-agent-consent' }, [ consent, ' ' + ( cfg.agentConfig.consentText || '' ) ] ) ),
			form.error ? h( 'p', { class: 'fsbo-notice fsbo-notice-error', role: 'alert' }, form.error ) : null,
			h( 'div', { class: 'fsbo-act-formbtns' }, [
				h( 'button', { type: 'submit', class: 'fsbo-button fsbo-button-primary', disabled: form.busy }, form.busy ? 'Sending…' : 'Send request' ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: closeAgentForm }, 'Cancel' )
			] ),
			h( 'p', { class: 'fsbo-agent-fine' }, 'This site is not a real estate brokerage and does not represent you.' )
		] ) );
		return h( 'div', { class: 'fsbo-card fsbo-agent-card fsbo-agent-open', id: 'fsbo-agent-' + where }, children );
	}

	function agentThanks( where ) {
		return h( 'div', { class: 'fsbo-card fsbo-agent-card', id: 'fsbo-agent-thanks-' + where, role: 'status', tabindex: '-1' }, [
			h( 'h3', { class: 'fsbo-card-title' }, 'Request sent' ),
			h( 'p', { class: 'fsbo-agent-thanks' }, 'Thanks. An agent will reach out within one business day.' )
		] );
	}

	function agentCardFor( listing ) {
		var days = A.daysSince( listing.live_since_ts || nowSec(), nowSec() );
		return h( 'div', { class: 'fsbo-card fsbo-agent-card', id: 'fsbo-agent-card-' + listing.id }, [
			many() ? h( 'span', { class: 'fsbo-todo-where' }, listingName( listing ) ) : null,
			h( 'h3', { class: 'fsbo-card-title' }, 'It’s been ' + days + ' days. Want a second opinion?' ),
			h( 'p', { class: 'fsbo-agent-facts' }, A.agentFacts( listing, nowSec() ) ),
			marketSummary( listing.agent.summary ),
			h( 'p', { class: 'fsbo-agent-body' }, 'A listing agent can review your price, put your home on the MLS and handle showings. It’s optional, and you can keep selling on your own.' ),
			h( 'div', { class: 'fsbo-act-formbtns' }, [
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary fsbo-agent-ask', onclick: function () { openAgentForm( 'card:' + listing.id, listing, 'card_30_day' ); } }, 'Talk to an agent' ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { snoozeOrDismiss( listing, 'snooze' ); } }, 'Not now' ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { snoozeOrDismiss( listing, 'dismiss' ); } }, 'Don’t show again' )
			] )
		] );
	}

	/** Homes for sale and recently sold, on the 30-day card; null when there is nothing to show. */
	function marketSummary( summary ) {
		if ( ! summary ) {
			return null;
		}
		var tiles = A.summaryTiles( summary ).map( function ( tile ) {
			return h( 'li', null, [ h( 'b', null, tile.value ), h( 'span', null, tile.label ) ] );
		} );
		var sold = A.soldLine( summary );
		return h( 'div', { class: 'fsbo-mkt' }, [
			h( 'h4', { class: 'fsbo-mkt-title' }, A.summaryHeading( summary ) ),
			tiles.length ? h( 'ul', { class: 'fsbo-mkt-tiles' }, tiles ) : null,
			sold ? h( 'p', { class: 'fsbo-mkt-sold' }, sold ) : null,
			h( 'p', { class: 'fsbo-mkt-note' }, A.summaryNote( summary ) )
		] );
	}

	function many() {
		return state.listings.length > 1;
	}

	/** The cards at the top of the overview's guide area: at most two qualifying listings. */
	function agentCards() {
		if ( ! agentOn() ) {
			return [];
		}
		var out = [];
		state.listings.forEach( function ( listing ) {
			if ( out.length >= 2 ) {
				return;
			}
			var where = 'card:' + listing.id;
			// One ask per listing: the market card, its form or its thanks stands in for the 30-day card.
			var market = 'market:' + listing.id;
			if ( ( listing.agent && listing.agent.market ) || state.agent.done[ market ] || ( state.agent.form && state.agent.form.where === market ) ) {
				return;
			}
			if ( state.agent.form && state.agent.form.where === where ) {
				var open = agentForm( where );
				if ( open ) {
					out.push( open );
				}
			} else if ( state.agent.done[ where ] ) {
				out.push( agentThanks( where ) );
			} else if ( listing.own !== false && listing.agent && listing.agent.card && ! ( listing.activity && listing.activity.open_offer ) ) {
				out.push( agentCardFor( listing ) );
			}
		} );
		return out;
	}

	/** This week's "a home like yours came on or off the market" cards, one per listing. */
	function marketCards() {
		if ( ! agentOn() ) {
			return [];
		}
		var out = [];
		state.listings.forEach( function ( listing ) {
			var where = 'market:' + listing.id;
			if ( state.agent.form && state.agent.form.where === where ) {
				var open = agentForm( where );
				if ( open ) {
					out.push( open );
				}
			} else if ( state.agent.done[ where ] ) {
				out.push( agentThanks( where ) );
			} else if ( listing.own !== false && listing.agent && listing.agent.market ) {
				out.push( marketCard( listing, listing.agent.market ) );
			}
		} );
		return out;
	}

	function marketCard( listing, market ) {
		return h( 'div', { class: 'fsbo-card fsbo-agent-card fsbo-agent-market', id: 'fsbo-agent-market-' + listing.id }, [
			many() ? h( 'span', { class: 'fsbo-todo-where' }, listingName( listing ) ) : null,
			h( 'h3', { class: 'fsbo-card-title' }, 'News about homes like yours' ),
			h( 'p', { class: 'fsbo-agent-body' }, A.marketText( market ) ),
			h( 'div', { class: 'fsbo-act-formbtns' }, [
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', onclick: function () { openAgentForm( 'market:' + listing.id, listing, market.trigger ); } }, 'Talk to an agent' ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { snoozeOrDismiss( listing, 'market_later' ); } }, 'Not now' )
			] )
		] );
	}

	/** An email's button (?fsbo_agent=market_new|market_gone|link|email_N_day&fsbo_for=ID) opens the form on the overview. */
	function openAgentFromLink() {
		var params = new URLSearchParams( window.location.search );
		var trigger = params.get( 'fsbo_agent' );
		if ( 'market_new' !== trigger && 'market_gone' !== trigger && 'link' !== trigger && ! /^email_\d+_day$/.test( trigger ) ) {
			return;
		}
		var id = parseInt( params.get( 'fsbo_for' ) || '', 10 );
		var listing = agentEligible().filter( function ( item ) {
			return ! id || item.id === id;
		} )[ 0 ];
		// Once only: a reload shouldn't open it again.
		params.delete( 'fsbo_agent' );
		params.delete( 'fsbo_for' );
		var query = params.toString();
		var open = !! listing && ! state.editing;
		try {
			window.history.replaceState( null, '', window.location.pathname + ( query ? '?' + query : '' ) + ( open ? '#overview' : window.location.hash ) );
		} catch ( e ) {
			// The form still opens.
		}
		if ( ! open ) {
			if ( ! listing ) {
				say( 'error', 'This listing can’t take an agent request right now.' );
				render();
			}
			return;
		}
		state.view = 'overview';
		openAgentForm( 'market:' + listing.id, listing, trigger );
	}

	/** The listings a button speaks for: one for "listing:ID" and "editor:ID", all of them for a view's banner. */
	function agentListings( where ) {
		var at = where.indexOf( ':' );
		return at < 0 ? state.listings : state.listings.filter( function ( item ) {
			return String( item.id ) === where.slice( at + 1 );
		} );
	}

	/** "Talk to an agent" for a row, banner or the editor's top bar; the "request sent" note once asked; else null. */
	function agentHeadButton( where, onOpen ) {
		var spot = ( agentOn() ? A.agentSpot( agentListings( where ) ) : null ) || sellerSpotAt( where );
		if ( ! spot ) {
			return null;
		}
		if ( 'note' === spot.type ) {
			return h( 'p', { class: 'fsbo-agent-note' }, A.sentNote( spot.ts ) );
		}
		var open = !! state.agent.form && state.agent.form.where === where;
		return h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary fsbo-agent-ask', 'aria-expanded': open ? 'true' : 'false', onclick: onOpen || function () { openAgentForm( where, spot.eligible ? spot.eligible[ 0 ] : null ); } }, 'Talk to an agent' );
	}

	/** The open form, or the thanks after sending it, for a button's `where`. */
	function agentSlot( where ) {
		if ( ! agentOn() ) {
			return null;
		}
		var form = state.agent.form;
		if ( form && form.where === where && form.seller ) {
			var spot = sellerSpotAt( where );
			if ( spot && 'button' === spot.type ) {
				return agentForm( where );
			}
		} else if ( form && form.where === where ) {
			var ids = agentListings( where ).filter( function ( item ) {
				return item.own !== false && item.agent && item.agent.can_request;
			} ).map( function ( item ) {
				return item.id;
			} );
			if ( ids.length ) {
				// The chosen listing may have been asked about from somewhere else since.
				if ( ids.indexOf( form.listingId ) < 0 ) {
					form.listingId = ids[ 0 ];
				}
				return agentForm( where );
			}
		}
		return state.agent.done[ where ] ? agentThanks( where ) : null;
	}

	/**
	 * A view's blue banner: title, the agent button and the view's own action, with the agent form underneath.
	 * My listings leaves the agent button out of its banner: each listing row has its own (0.41.2).
	 */
	function dashHead( wrap, where, title, sub, action ) {
		var actions = [ 'listings' === where ? null : agentHeadButton( where ), action ].filter( Boolean );
		wrap.appendChild( h( 'div', { class: 'fsbo-dash-head' }, [
			h( 'div', null, [ h( 'h2', { class: 'fsbo-dash-title' }, title ), h( 'p', { class: 'fsbo-dash-sub' }, sub ) ] ),
			actions.length ? h( 'div', { class: 'fsbo-dash-actions' }, actions ) : null
		] ) );
		var slot = agentSlot( where );
		if ( slot ) {
			wrap.appendChild( slot );
		}
	}

	/* ---------- Import from the seller's own Zillow listing (0.12.0) ---------- */

	function zlDismissed( id ) {
		try {
			return '1' === window.localStorage.getItem( 'fsbo-zl-dismiss-' + id );
		} catch ( e ) {
			return false;
		}
	}

	function zlDismiss( id ) {
		try {
			window.localStorage.setItem( 'fsbo-zl-dismiss-' + id, '1' );
		} catch ( e ) {
			// Private mode: the box simply comes back next time.
		}
		render();
	}

	function loadZillowMatch( listing ) {
		var id = listing.id;
		if ( state.zl.loading[ id ] || state.zl.data[ id ] || state.zl.error[ id ] ) {
			return;
		}
		state.zl.loading[ id ] = true;
		api( 'GET', 'my/listings/' + id + '/zillow-match' ).then( function ( data ) {
			state.zl.data[ id ] = data;
		} ).catch( function () {
			// Not cached as "no match": the box just stays away until the address changes.
			state.zl.error[ id ] = true;
		} ).then( function () {
			state.zl.loading[ id ] = false;
			if ( state.editing ) {
				render();
			}
		} );
	}

	function zlFieldNames( names ) {
		return names.map( function ( name ) {
			var def = schemaDef( name );
			return def ? def.label.replace( / \(.*\)$/, '' ).toLowerCase() : name;
		} ).join( ', ' );
	}

	function zillowBox( listing ) {
		var zi = listing.zillowImport;
		if ( ! listing.id || ! zi || ! zi.match || zlDismissed( listing.id ) ) {
			return null;
		}
		// A new address means a new match: forget what was fetched, said or pending for the old one.
		var f = listing.fields || {};
		var sig = [ f.street, f.unit, f.zip, f.city ].join( '|' );
		if ( undefined !== state.zl.sig[ listing.id ] && state.zl.sig[ listing.id ] !== sig ) {
			delete state.zl.data[ listing.id ];
			delete state.zl.msg[ listing.id ];
			delete state.zl.error[ listing.id ];
			state.zl.pending[ listing.id ] = null;
		}
		state.zl.sig[ listing.id ] = sig;
		loadZillowMatch( listing );
		if ( state.zl.error[ listing.id ] ) {
			return null;
		}
		var data = state.zl.data[ listing.id ];
		var msg = state.zl.msg[ listing.id ] || {};
		var box = h( 'div', { class: 'fsbo-zillow-import', id: 'fsbo-zillow-import' }, [ h( 'b', null, 'We found this home listed by its owner on Zillow.' ) ] );
		if ( ! data ) {
			return box;
		}

		// Facts: no phone check, they are already public on our own pages.
		if ( data.facts && Object.keys( data.facts ).length ) {
			var replaceBox = h( 'input', { type: 'checkbox', id: 'fsbo-zl-replace' } );
			var factsStatus = h( 'p', { class: 'fsbo-hint', role: 'status', 'aria-live': 'polite' }, msg.facts || '' );
			box.appendChild( h( 'div', { class: 'fsbo-zl-part' }, [
				h( 'p', { class: 'fsbo-hint' }, 'We can fill in the bedrooms, bathrooms, size, year built and price from it.' ),
				h( 'label', { for: 'fsbo-zl-replace' }, [ replaceBox, ' Replace what I’ve entered' ] ),
				h( 'p', null, h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () {
					api( 'POST', 'my/listings/' + listing.id + '/zillow-facts', { replace: replaceBox.checked } ).then( function ( updated ) {
						var info = updated.zillow || { filled: [], skipped: [] };
						replaceListing( updated );
						var text = 'Filled in ' + plural( info.filled.length, 'detail', 'details' ) + ' from Zillow. Check them before you continue.';
						if ( info.skipped.length ) {
							text += ' Left as you entered them: ' + zlFieldNames( info.skipped ) + '.';
						}
						state.zl.msg[ listing.id ] = { facts: text };
						render();
					} ).catch( function ( error ) {
						state.zl.msg[ listing.id ] = { facts: error.message };
						render();
					} );
				} }, 'Fill in the details' ) ),
				factsStatus
			] ) );
		}

		// Description: needs the phone check.
		if ( data.canImportDescription ) {
			var phone = h( 'input', { type: 'tel', id: 'fsbo-zl-phone', autocomplete: 'tel', maxlength: 20, inputmode: 'tel' } );
			var descStatus = h( 'p', { class: 'fsbo-hint', role: 'status', 'aria-live': 'polite' } );
			if ( msg.desc ) {
				descStatus.textContent = msg.desc + ' ';
				if ( msg.descDone ) {
					descStatus.appendChild( h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { goToStepKey( 'description' ); } }, 'Open the Description step' ) );
				}
			}
			var importBtn = h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () {
				importBtn.disabled = true;
				descStatus.textContent = 'Checking…';
				// The number is sent once and never kept: not in state, storage or the page after this call.
				api( 'POST', 'my/listings/' + listing.id + '/zillow-description', { phone: phone.value } ).then( function ( res ) {
					phone.value = '';
					if ( 'imported' === res.result ) {
						replaceListing( res.listing );
						state.zl.msg[ listing.id ] = { desc: res.message, descDone: true };
					} else if ( 'confirm' === res.result ) {
						state.zl.pending[ listing.id ] = res.description || '';
						state.zl.msg[ listing.id ] = {};
					} else {
						state.zl.msg[ listing.id ] = { desc: res.message };
					}
					render();
				} ).catch( function ( error ) {
					phone.value = '';
					state.zl.msg[ listing.id ] = { desc: error.message };
					render();
				} );
			} }, 'Import description' );
			var part = h( 'div', { class: 'fsbo-zl-part' }, [ h( 'p', { class: 'fsbo-hint' }, 'Import your description from Zillow. To confirm it’s your listing, enter the phone number shown on it.' ) ] );
			if ( null !== state.zl.pending[ listing.id ] && undefined !== state.zl.pending[ listing.id ] ) {
				part.appendChild( h( 'p', null, h( 'b', null, 'Replace your current description?' ) ) );
				// The text from Zillow, to compare with yours before replacing it (shown as text, scrollable).
				part.appendChild( h( 'div', { class: 'fsbo-zl-preview', tabindex: '0', 'aria-label': 'Description from Zillow' }, state.zl.pending[ listing.id ] ) );
				part.appendChild( h( 'p', null, [
					h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', onclick: function () {
						api( 'POST', 'my/listings/' + listing.id + '/zillow-description', { replace: true, confirm: true } ).then( function ( res ) {
							state.zl.pending[ listing.id ] = null;
							replaceListing( res.listing );
							state.zl.msg[ listing.id ] = { desc: res.message, descDone: true };
							render();
						} ).catch( function ( error ) {
							state.zl.pending[ listing.id ] = null;
							state.zl.msg[ listing.id ] = { desc: error.message };
							render();
						} );
					} }, 'Replace it' ),
					h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { state.zl.pending[ listing.id ] = null; render(); } }, 'Keep mine' )
				] ) );
			} else {
				part.appendChild( h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: 'fsbo-zl-phone' }, 'Phone number on your Zillow listing' ), phone ] ) );
				part.appendChild( h( 'p', null, importBtn ) );
			}
			part.appendChild( descStatus );
			box.appendChild( part );
		}
		box.appendChild( h( 'p', { class: 'fsbo-zl-dismiss' }, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { zlDismiss( listing.id ); } }, 'No thanks' ) ) );
		return box;
	}

	function goToStepKey( key ) {
		for ( var i = 0; i < STEPS.length; i++ ) {
			if ( STEPS[ i ].key === key ) {
				state.step = i;
			}
		}
		render();
	}

	/* ---------- Edit form ---------- */

	function fieldInput( def, value, id ) {
		var common = { id: id, name: def.name };
		if ( 'enum' === def.type ) {
			var select = h( 'select', common, [ h( 'option', { value: '' }, 'Choose…' ) ] );
			Object.keys( def.options ).forEach( function ( key ) {
				var option = h( 'option', { value: key }, def.options[ key ] );
				if ( key === value ) {
					option.selected = true;
				}
				select.appendChild( option );
			} );
			return select;
		}
		var attrs = Object.assign( {}, common, { value: undefined === value || null === value ? '' : value } );
		if ( 'int' === def.type || 'float' === def.type ) {
			attrs.type = 'number';
			attrs.inputmode = 'decimal';
			attrs.min = undefined !== def.min ? def.min : null;
			attrs.max = undefined !== def.max ? def.max : null;
			attrs.step = def.step || 1;
		} else if ( 'url' === def.type ) {
			attrs.type = 'url';
			attrs.placeholder = 'https://';
		} else {
			attrs.type = 'text';
			if ( def.max ) {
				attrs.maxlength = def.max;
			}
			if ( 'state' === def.type ) {
				attrs.maxlength = 2;
				attrs.autocapitalize = 'characters';
			}
		}
		return h( 'input', attrs );
	}

	/* ---------- Listing builder: one step per screen ---------- */

	var STEPS = [
		{ key: 'location', label: 'Location', title: 'What is the address of the home for sale?', fields: [ 'street', 'unit', 'city', 'state', 'zip' ], required: [ 'street', 'city', 'state', 'zip' ] },
		{ key: 'details', label: 'Details', title: 'Tell buyers about the home', hint: 'Fill in what you know. You can change any of this later.', fields: [ 'property_type', 'beds', 'baths', 'sqft', 'lot_sqft', 'year_built', 'hoa_monthly' ], required: [] },
		{ key: 'features', label: 'Features', title: 'What does the home have?', hint: 'Tick everything that applies.', fields: [ 'features', 'feature_details' ], required: [] },
		{ key: 'price', label: 'Asking price', title: 'What is your asking price?', hint: 'Buyers see this on your listing and in search. You can change it later; the site team takes another look when a live price changes.', fields: [ 'price' ], required: [ 'price' ] },
		{ key: 'photos', label: 'Photos', title: 'Add photos of the home', fields: [], required: [] },
		{ key: 'description', label: 'Description', title: 'Describe the home', fields: [ 'title', 'description' ], required: [ 'title' ] },
		{ key: 'extras', label: 'Video and open houses', title: 'Add a video tour or open house times', hint: 'Both are optional.', fields: [ 'virtual_tour_url', 'open_houses' ], required: [] },
		{ key: 'review', label: 'Review and submit', title: 'Review and submit', fields: [], required: [] }
	];

	/** A step's required fields; ZIP only when the server marks it required (a service area is set). */
	function requiredFor( step ) {
		return step.required.filter( function ( name ) {
			var def = schemaDef( name );
			return 'zip' !== name || ( def && def.required );
		} );
	}

	var LABELS = { street: 'Street address', city: 'City', state: 'State', zip: 'ZIP code', price: 'Asking price', title: 'Headline', photos: 'At least one photo' };

	function schemaDef( name ) {
		for ( var i = 0; i < cfg.schema.length; i++ ) {
			if ( cfg.schema[ i ].name === name ) {
				return cfg.schema[ i ];
			}
		}
		return null;
	}

	function valueOf( listing, name ) {
		if ( 'title' === name || 'description' === name ) {
			return listing[ name ] || '';
		}
		var value = listing.fields[ name ];
		return undefined === value || null === value ? '' : value;
	}

	function filled( value ) {
		return Array.isArray( value ) ? value.length > 0 : '' !== String( value ).trim();
	}

	/** What still blocks submitting, as [ { name, step } ]. Mirrors Repository::missing_for_submit. */
	function missingItems( listing ) {
		var out = [];
		STEPS.forEach( function ( step, index ) {
			requiredFor( step ).forEach( function ( name ) {
				if ( ! filled( valueOf( listing, name ) ) ) {
					out.push( { name: name, step: index } );
				}
			} );
			if ( 'photos' === step.key && ! listing.photos.length ) {
				out.push( { name: 'photos', step: index } );
			}
		} );
		return out;
	}

	function stepDone( listing, index ) {
		var step = STEPS[ index ];
		if ( ! listing.id ) {
			return false;
		}
		if ( 'photos' === step.key ) {
			return listing.photos.length > 0;
		}
		if ( 'review' === step.key ) {
			return 'draft' !== listing.status && 'fsbo_rejected' !== listing.status;
		}
		if ( requiredFor( step ).length ) {
			return requiredFor( step ).every( function ( name ) {
				return filled( valueOf( listing, name ) );
			} );
		}
		return step.fields.some( function ( name ) {
			return filled( valueOf( listing, name ) );
		} );
	}

	function zipOutside( zip ) {
		var area = cfg.area || {};
		if ( ! area.zips || ! area.zips.length || ! /^\d{5}/.test( zip ) ) {
			return false;
		}
		return area.zips.indexOf( zip.slice( 0, 5 ) ) < 0;
	}

	function areaName() {
		return ( cfg.area && cfg.area.name ) || 'the area this site covers';
	}

	/** Label + control. Returns { row, get }. */
	function fieldRow( def, value, markOptional ) {
		var id = 'fsbo-f-' + def.name;
		var input = fieldInput( def, value, id );
		var labelText = def.label + ( markOptional && ! def.required ? ' (optional)' : '' );
		return { row: h( 'p', { class: 'fsbo-field fsbo-field-' + def.name }, [ h( 'label', { for: id }, labelText ), input ] ), get: function () { return input.value; }, input: input };
	}

	/** City: a dropdown of the site's cities with an "Other" box, or plain text when there are none. */
	function cityRow( value ) {
		var def = schemaDef( 'city' );
		if ( ! cfg.cities || ! cfg.cities.length ) {
			return fieldRow( def, value );
		}
		var known = cfg.cities.indexOf( value ) >= 0;
		var select = h( 'select', { id: 'fsbo-f-city', name: 'city' }, [ h( 'option', { value: '' }, 'Choose…' ) ] );
		cfg.cities.forEach( function ( name ) {
			var option = h( 'option', { value: name }, name );
			option.selected = name === value;
			select.appendChild( option );
		} );
		var other = h( 'option', { value: '__other' }, 'Another city in ' + areaName() );
		other.selected = '' !== value && ! known;
		select.appendChild( other );
		var text = h( 'input', { type: 'text', id: 'fsbo-f-city-other', maxlength: def.max || 80, value: known ? '' : value, 'aria-label': 'City name' } );
		var textRow = h( 'p', { class: 'fsbo-field', hidden: ! other.selected }, [ h( 'label', { for: 'fsbo-f-city-other' }, 'City name' ), text ] );
		select.addEventListener( 'change', function () {
			textRow.hidden = '__other' !== select.value;
			if ( ! textRow.hidden ) {
				text.focus();
			}
		} );
		var wrap = h( 'div', { class: 'fsbo-field-city' }, [ h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: 'fsbo-f-city' }, def.label ), select ] ), textRow ] );
		// Set from a picked address: the first of its names that is on the list, else "another city".
		function set( names ) {
			names = ( names || [] ).filter( Boolean );
			if ( ! names.length ) {
				return;
			}
			var match = '';
			names.some( function ( n ) {
				var lower = String( n ).toLowerCase();
				return cfg.cities.some( function ( c ) {
					if ( c.toLowerCase() === lower ) {
						match = c;
						return true;
					}
					return false;
				} );
			} );
			select.value = match || '__other';
			text.value = match ? '' : names[ 0 ];
			textRow.hidden = !! match;
		}
		return { row: wrap, get: function () { return '__other' === select.value ? text.value.trim() : select.value; }, input: select, set: set };
	}

	/** State: fixed when the site covers one state. */
	function stateRow( value ) {
		var def = schemaDef( 'state' );
		var fixed = cfg.area && cfg.area.state;
		if ( ! fixed ) {
			return fieldRow( def, value );
		}
		var input = h( 'input', { type: 'text', id: 'fsbo-f-state', value: fixed, readonly: true, 'aria-describedby': 'fsbo-f-state-hint' } );
		return { row: h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: 'fsbo-f-state' }, def.label ), input, h( 'span', { class: 'fsbo-hint', id: 'fsbo-f-state-hint' }, 'This site lists homes in ' + fixed + ' only.' ) ] ), get: function () { return fixed; }, input: input };
	}

	function zipRow( value ) {
		var row = fieldRow( schemaDef( 'zip' ), value );
		row.input.setAttribute( 'inputmode', 'numeric' );
		row.input.setAttribute( 'autocomplete', 'postal-code' );
		row.input.setAttribute( 'maxlength', '10' );
		var note = h( 'span', { class: 'fsbo-hint', id: 'fsbo-f-zip-hint', role: 'status' } );
		if ( cfg.area && cfg.area.zips && cfg.area.zips.length ) {
			note.textContent = 'Homes in ' + areaName() + ' only.';
		}
		row.input.setAttribute( 'aria-describedby', 'fsbo-f-zip-hint' );
		row.input.addEventListener( 'input', function () {
			var outside = zipOutside( row.input.value.trim() );
			note.textContent = outside ? 'That ZIP code is outside ' + areaName() + '. This site only lists homes there.' : ( cfg.area && cfg.area.zips && cfg.area.zips.length ? 'Homes in ' + areaName() + ' only.' : '' );
			note.className = outside ? 'fsbo-hint fsbo-hint-error' : 'fsbo-hint';
		} );
		row.row.appendChild( note );
		return row;
	}

	/**
	 * Google address suggestions on the listing's street box, through DoS - City Search (2.2.1+, with a
	 * browser key saved). A pick fills unit, city, state and ZIP; the seller can still change any of them.
	 * Without City Search or a key, the box stays a plain text field.
	 */
	function suggestAddress( input, fields ) {
		function go() {
			var api = window.dosCitySearch;
			if ( ! api || ! api.on || ! input.parentNode ) {
				return;
			}
			api.attach( input, function ( d ) {
				input.value = d.street || input.value;
				if ( fields.unit && d.unit ) {
					fields.unit.value = d.unit;
				}
				if ( fields.city.set ) {
					fields.city.set( [ d.postal_city ].concat( d.cities || [], [ d.city ] ) );
				} else if ( fields.city.input ) {
					fields.city.input.value = d.postal_city || d.city || '';
				}
				if ( fields.state && ! fields.state.readOnly && d.state ) {
					fields.state.value = d.state;
				}
				if ( fields.zip ) {
					fields.zip.value = ( d.zip || '' ).slice( 0, 5 );
					fields.zip.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				}
				( d.unit || ! fields.unit ? fields.zip : fields.unit ).focus();
			} );
		}
		if ( window.dosCitySearch ) {
			go();
		} else {
			document.addEventListener( 'dos-city-search:ready', go, { once: true } );
		}
	}

	/** Controls for one step. Returns { nodes, collect } where collect() gives the payload for its fields. */
	function stepControls( step, listing ) {
		var getters = {};
		var nodes = [];
		if ( 'location' === step.key ) {
			var street = fieldRow( schemaDef( 'street' ), valueOf( listing, 'street' ) );
			street.input.setAttribute( 'autocomplete', 'address-line1' );
			var unit = fieldRow( schemaDef( 'unit' ), valueOf( listing, 'unit' ), true );
			unit.input.setAttribute( 'autocomplete', 'address-line2' );
			unit.input.setAttribute( 'placeholder', 'Apartment, unit or suite' );
			var city = cityRow( valueOf( listing, 'city' ) );
			var st = stateRow( valueOf( listing, 'state' ) );
			var zip = zipRow( valueOf( listing, 'zip' ) );
			getters = { street: street.get, unit: unit.get, city: city.get, state: st.get, zip: zip.get };
			nodes = [ street.row, unit.row, city.row, h( 'div', { class: 'fsbo-pair' }, [ st.row, zip.row ] ) ];
			// A live listing's address is fixed for sellers: it is what ties the listing to its place on the site.
			if ( ! cfg.moderator && [ 'publish', 'fsbo_under_contract', 'fsbo_paused', 'fsbo_sold' ].indexOf( listing.status ) >= 0 ) {
				nodes.forEach( function ( node ) {
					Array.prototype.forEach.call( node.querySelectorAll( 'input, select' ), function ( el ) {
						if ( 'SELECT' === el.tagName ) {
							el.disabled = true;
						} else {
							el.readOnly = true;
						}
					} );
				} );
				nodes.push( h( 'p', { class: 'fsbo-hint fsbo-address-locked' }, 'To change the address of a live listing, contact us.' ) );
			} else {
				suggestAddress( street.input, { unit: unit.input, city: city, state: st.input, zip: zip.input } );
			}
		} else if ( 'features' === step.key ) {
			var holder = h( 'div', { class: 'fsbo-fields-features' } );
			var picked = renderFeatures( holder, valueOf( listing, 'features' ) || [], valueOf( listing, 'feature_details' ) || [] );
			getters.features = picked.features;
			getters.feature_details = picked.details;
			nodes = [ holder ];
		} else if ( 'description' === step.key ) {
			var title = h( 'input', { id: 'fsbo-f-title', type: 'text', name: 'title', maxlength: 150, value: listing.title, placeholder: 'Updated three-bedroom home with a big backyard', 'aria-describedby': 'fsbo-f-title-hint' } );
			var description = h( 'textarea', { id: 'fsbo-f-description', name: 'description', rows: 10, maxlength: 10000, 'aria-describedby': 'fsbo-f-description-hint' }, listing.description );
			getters = { title: function () { return title.value; }, description: function () { return description.value; } };
			nodes = [
				h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: 'fsbo-f-title' }, 'Headline' ), title, h( 'span', { class: 'fsbo-hint', id: 'fsbo-f-title-hint' }, 'One line that sums up the home. It shows above your photos.' ) ] ),
				h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: 'fsbo-f-description' }, 'Description (optional)' ), description ] ),
				listing.zillowImport && listing.zillowImport.descriptionImported ? h( 'p', { class: 'fsbo-hint fsbo-zl-imported' }, 'Imported from Zillow. Read it over and edit anything that doesn’t sound like you.' ) : null,
				h( 'div', { class: 'fsbo-hint fsbo-prompts', id: 'fsbo-f-description-hint' }, [
					h( 'p', null, 'Not sure what to write? Buyers like to know:' ),
					h( 'ul', null, [
						h( 'li', null, 'What you love most about the home' ),
						h( 'li', null, 'Recent updates, and the year they were done' ),
						h( 'li', null, 'The layout: where the bedrooms, kitchen and yard are' ),
						h( 'li', null, 'The neighborhood: parks, shops and commute' ),
						h( 'li', null, 'Anything a buyer should know before visiting' )
					] )
				] )
			];
		} else if ( 'extras' === step.key ) {
			var tour = fieldRow( schemaDef( 'virtual_tour_url' ), valueOf( listing, 'virtual_tour_url' ) );
			var oh = h( 'fieldset', { class: 'fsbo-fields fsbo-fields-open_houses' }, [ h( 'legend', null, 'Open house times (optional)' ) ] );
			getters.virtual_tour_url = tour.get;
			getters.open_houses = renderOpenHouses( oh, valueOf( listing, 'open_houses' ) || [] );
			nodes = [ tour.row, h( 'p', { class: 'fsbo-hint' }, 'A YouTube, Vimeo or 3D tour link.' ), oh ];
			// This home replaced its Zillow card: the seller chooses whether the page links to the Zillow listing.
			if ( listing.zillowLink && false !== listing.own ) {
				var zbox = h( 'input', { type: 'checkbox', id: 'fsbo-f-zillow-link', checked: listing.zillowLink.shown } );
				getters.hide_zillow_link = function () {
					return ! zbox.checked;
				};
				nodes.push( h( 'div', { class: 'fsbo-field fsbo-zillow-link' }, [
					h( 'label', { for: 'fsbo-f-zillow-link' }, [ zbox, ' Show a link to this home’s Zillow listing' ] ),
					h( 'span', { class: 'fsbo-hint' }, 'Buyers see “Also listed on Zillow” under the facts. ' ),
					h( 'input', { type: 'text', readonly: true, value: listing.zillowLink.url, 'aria-label': 'Zillow listing address' } )
				] ) );
			}
		} else {
			step.fields.forEach( function ( name ) {
				var def = schemaDef( name );
				if ( ! def ) {
					return;
				}
				var row = fieldRow( def, valueOf( listing, name ) );
				if ( 'price' === name ) {
					row.input.setAttribute( 'step', '1000' );
					row.input.setAttribute( 'placeholder', 'e.g. 850000' );
				}
				getters[ name ] = row.get;
				nodes.push( row.row );
			} );
			if ( 'details' === step.key ) {
				nodes = [ h( 'div', { class: 'fsbo-grid-fields' }, nodes ) ];
			}
		}
		return {
			nodes: nodes,
			collect: function () {
				var payload = {};
				Object.keys( getters ).forEach( function ( name ) {
					payload[ name ] = getters[ name ]();
				} );
				return payload;
			}
		};
	}

	function renderReview( listing, wrap, goStep ) {
		var missing = missingItems( listing );
		var f = listing.fields;
		var facts = [
			[ 'Address', [ [ f.street, f.unit ].filter( Boolean ).join( ' ' ), f.city, [ f.state, f.zip ].filter( Boolean ).join( ' ' ) ].filter( Boolean ).join( ', ' ), 0 ],
			[ 'Details', [ f.beds ? f.beds + ' bd' : '', f.baths ? f.baths + ' ba' : '', f.sqft ? Number( f.sqft ).toLocaleString( 'en-US' ) + ' sq ft' : '', f.property_type && schemaDef( 'property_type' ) ? schemaDef( 'property_type' ).options[ f.property_type ] : '' ].filter( Boolean ).join( ' · ' ), 1 ],
			[ 'Features', ( f.features || [] ).map( function ( name ) {
				var more = ( f.feature_details || [] ).filter( function ( row ) {
					return row.feature === name;
				} ).map( function ( row ) {
					return row.label + ': ' + row.value;
				} ).join( ', ' );
				return more ? name + ' (' + more + ')' : name;
			} ).join( '; ' ), 2 ],
			[ 'Asking price', money( f.price ), 3 ],
			[ 'Photos', listing.photos.length ? listing.photos.length + ( 1 === listing.photos.length ? ' photo' : ' photos' ) : '', 4 ],
			[ 'Headline', listing.title, 5 ],
			[ 'Video and open houses', [ f.virtual_tour_url ? 'Video tour' : '', ( f.open_houses || [] ).length ? f.open_houses.length + ' open house' + ( 1 === f.open_houses.length ? '' : 's' ) : '' ].filter( Boolean ).join( ', ' ), 6 ]
		];
		if ( listing.photos.length ) {
			wrap.appendChild( h( 'img', { class: 'fsbo-review-cover', src: listing.photos[ 0 ].thumb, alt: 'Cover photo' } ) );
		}
		var list = h( 'dl', { class: 'fsbo-review' } );
		facts.forEach( function ( row ) {
			list.appendChild( h( 'div', null, [
				h( 'dt', null, row[ 0 ] ),
				h( 'dd', null, [ row[ 1 ] || h( 'span', { class: 'fsbo-empty' }, 'Not added' ), ' ', h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { goStep( row[ 2 ] ); } }, 'Edit' ) ] )
			] ) );
		} );
		wrap.appendChild( list );

		if ( false === listing.own ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-hint' }, [
				'Approve or reject this listing on the ',
				cfg.reviewUrl ? h( 'a', { href: cfg.reviewUrl + '&listing=' + listing.id }, 'Review page' ) : 'Review page',
				'. Your changes here are already saved.'
			] ) );
			return null;
		}
		var canSubmit = listing.actions.indexOf( 'submit' ) >= 0 || listing.actions.indexOf( 'resume' ) >= 0 || listing.actions.indexOf( 'renew' ) >= 0;
		if ( missing.length ) {
			wrap.appendChild( h( 'div', { class: 'fsbo-notice fsbo-notice-error', role: 'status' }, [
				h( 'p', null, 'Finish these before you submit:' ),
				h( 'ul', null, missing.map( function ( item ) {
					return h( 'li', null, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { goStep( item.step ); } }, LABELS[ item.name ] || item.name ) );
				} ) )
			] ) );
		}
		if ( 'pending' === listing.status ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-notice fsbo-notice-ok' }, 'Submitted. We are reviewing it and will email you when it is decided.' ) );
		} else if ( 'publish' === listing.status || 'fsbo_under_contract' === listing.status ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-notice fsbo-notice-ok' }, 'This listing is live. Your changes are already saved.' ) );
		}
		if ( canSubmit ) {
			var action = listing.actions.indexOf( 'submit' ) >= 0 ? 'submit' : ( listing.actions.indexOf( 'resume' ) >= 0 ? 'resume' : 'renew' );
			wrap.appendChild( h( 'p', { class: 'fsbo-hint' }, 'Every listing is reviewed before it goes live. We will email you when it is approved.' ) );
			return h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', disabled: missing.length > 0, onclick: function ( event ) {
				event.currentTarget.disabled = true;
				runAction( listing, action );
			} }, cfg.actionLabel[ action ] || 'Submit for review' );
		}
		return null;
	}

	function renderWizard( id ) {
		var listing = findListing( id );
		if ( ! listing ) {
			state.editing = null;
			return renderListings();
		}
		var index = Math.max( 0, Math.min( state.step || 0, STEPS.length - 1 ) );
		if ( ! listing.id ) {
			index = 0;
		}
		var step = STEPS[ index ];

		function goStep( n ) {
			state.step = n;
			say( null, null );
			render();
			var heading = document.getElementById( 'fsbo-step-title' );
			if ( heading ) {
				heading.focus();
			}
		}

		// Step list on the left; a compact "Step 3 of 8" line on narrow screens.
		var rail = h( 'ol', { class: 'fsbo-steps' } );
		STEPS.forEach( function ( s, n ) {
			var reachable = !! listing.id || 0 === n;
			var done = stepDone( listing, n );
			var label = [ h( 'span', { class: 'fsbo-step-mark', 'aria-hidden': 'true' }, done ? '✓' : String( n + 1 ) ), h( 'span', { class: 'fsbo-step-label' }, s.label ), done ? h( 'span', { class: 'screen-reader-text fsbo-sr' }, ' (completed)' ) : null ];
			rail.appendChild( h( 'li', { class: 'fsbo-step' + ( n === index ? ' is-current' : '' ) + ( done ? ' is-done' : '' ) }, reachable ?
				h( 'button', { type: 'button', class: 'fsbo-step-link', 'aria-current': n === index ? 'step' : null, onclick: function () { save( n, true ); } }, label ) :
				h( 'span', { class: 'fsbo-step-link' }, label ) ) );
		} );

		var panel = h( 'section', { class: 'fsbo-step-panel', 'aria-labelledby': 'fsbo-step-title' } );
		panel.appendChild( h( 'p', { class: 'fsbo-step-count' }, 'Step ' + ( index + 1 ) + ' of ' + STEPS.length + ': ' + step.label ) );
		panel.appendChild( h( 'progress', { class: 'fsbo-step-progress', max: String( STEPS.length ), value: String( index + 1 ), 'aria-hidden': 'true' } ) );
		panel.appendChild( h( 'h2', { id: 'fsbo-step-title', class: 'fsbo-step-title', tabindex: '-1' }, step.title ) );
		if ( 'publish' === listing.status || 'fsbo_under_contract' === listing.status ) {
			panel.appendChild( h( 'p', { class: 'fsbo-hint' }, false === listing.own ? 'This listing is live. Changes show right away.' : 'This listing is live. Changes show right away. A change to the price or the photos also alerts the site team to take another look.' ) );
		}
		if ( step.hint ) {
			panel.appendChild( h( 'p', { class: 'fsbo-hint' }, step.hint ) );
		}

		var status = h( 'p', { class: 'fsbo-form-status', role: 'status', 'aria-live': 'polite' } );
		var form = h( 'form', { class: 'fsbo-form fsbo-step-form', novalidate: true } );
		var controls = null;
		var submitButton = null;

		if ( 'photos' === step.key ) {
			form.appendChild( renderPhotos( listing ) );
		} else if ( 'review' === step.key ) {
			submitButton = renderReview( listing, form, goStep );
		} else {
			if ( 'details' === step.key ) {
				var zbox = zillowBox( listing );
				if ( zbox ) {
					form.appendChild( zbox );
				}
			}
			controls = stepControls( step, listing );
			// Optional rows come back as null (the Zillow import note on Description); skip them (0.22.3).
			controls.nodes.forEach( function ( node ) {
				if ( node ) {
					form.appendChild( node );
				}
			} );
		}

		var nav = h( 'div', { class: 'fsbo-step-nav' } );
		if ( index > 0 ) {
			nav.appendChild( h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { save( index - 1 ); } }, 'Back' ) );
		}
		nav.appendChild( h( 'span', { class: 'fsbo-step-spacer' } ) );
		if ( listing.id ) {
			nav.appendChild( h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { save( null ); } }, 'Save and finish later' ) );
		}
		var next = null;
		if ( submitButton ) {
			nav.appendChild( submitButton );
		} else if ( index < STEPS.length - 1 ) {
			next = h( 'button', { type: 'submit', class: 'fsbo-button fsbo-button-primary' }, 'Next' );
			nav.appendChild( next );
		}
		form.appendChild( status );
		form.appendChild( nav );

		var token = state.editing;
		var busy = false;

		function lockNav( locked ) {
			busy = locked;
			Array.prototype.forEach.call( panel.querySelectorAll( '.fsbo-step-nav button' ), function ( button ) {
				button.disabled = locked || ( button === submitButton && missingItems( findListing( listing.id || 'new' ) || listing ).length > 0 );
			} );
		}

		function showError( message, field ) {
			status.textContent = message;
			status.className = 'fsbo-form-status fsbo-notice-error';
			var input = field && document.getElementById( 'fsbo-f-' + field );
			if ( input ) {
				input.setAttribute( 'aria-invalid', 'true' );
				input.focus();
			}
		}

		// Why "Talk to an agent" couldn't save first; shown under the top bar, where the seller pressed.
		var agentError = '';

		function showAgentError( message, field ) {
			status.textContent = '';
			status.className = 'fsbo-form-status';
			var input = field && document.getElementById( 'fsbo-f-' + field );
			if ( input ) {
				input.setAttribute( 'aria-invalid', 'true' );
			}
			agentError = message;
			if ( state.agentRefresh ) {
				state.agentRefresh();
			}
		}

		/**
		 * Save this step's fields, then go to step `to` (null = back to the list).
		 * Back, "finish later" and rail jumps (`skipChecks`) save without the required-field check.
		 * `to` = 'agent' saves the same way, stays on the step and opens the agent form.
		 */
		function save( to, skipChecks ) {
			if ( busy ) {
				return;
			}
			if ( state.uploading ) {
				( 'agent' === to ? showAgentError : showError )( 'Wait for the photos to finish uploading.' );
				return;
			}
			if ( to === index ) {
				return;
			}
			var payload = controls ? controls.collect() : null;
			var leaving = null === to || to < index || !! skipChecks;
			if ( payload && leaving && listing.id && 'draft' !== listing.status && 'fsbo_rejected' !== listing.status ) {
				// A live or pending listing keeps its required fields; an emptied one is simply not sent.
				requiredFor( step ).forEach( function ( name ) {
					if ( ! filled( payload[ name ] ) ) {
						delete payload[ name ];
					}
				} );
			}
			if ( payload && ! leaving ) {
				var gaps = requiredFor( step ).filter( function ( name ) {
					return ! filled( payload[ name ] );
				} );
				if ( 'location' === step.key && filled( payload.zip ) && zipOutside( String( payload.zip ).trim() ) ) {
					showError( 'That ZIP code is outside ' + areaName() + '. This site only lists homes there.', 'zip' );
					return;
				}
				if ( gaps.length ) {
					showError( 'Please fill in: ' + gaps.map( function ( name ) {
						return ( LABELS[ name ] || name ).toLowerCase();
					} ).join( ', ' ) + '.', gaps[ 0 ] );
					return;
				}
			}
			function done( updated ) {
				lockNav( false );
				if ( state.editing !== token ) {
					// The seller left the builder while this was saving.
					if ( updated ) {
						replaceListing( updated );
					}
					return;
				}
				if ( updated ) {
					replaceListing( updated );
					if ( ! listing.id ) {
						state.newDraft = null;
						state.editing = updated.id;
					}
				}
				if ( 'agent' === to ) {
					openAgentForm( 'editor:' + listing.id, findListing( listing.id ), 'link' );
					return;
				}
				if ( null === to ) {
					if ( leaveForeign( listing ) ) {
						return;
					}
					state.editing = null;
					state.newDraft = null;
					say( 'ok', 'Saved. Pick up where you left off any time.' );
					loadListings();
					return;
				}
				goStep( to );
			}
			// Nothing to send on the photo and review steps, and nothing worth creating from an empty first step.
			if ( ! payload || ( ! listing.id && leaving ) ) {
				done( null );
				return;
			}
			lockNav( true );
			status.textContent = 'Saving…';
			status.className = 'fsbo-form-status';
			( listing.id ? api( 'PATCH', 'my/listings/' + listing.id, payload ) : api( 'POST', 'my/listings', payload ) ).then( done ).catch( function ( error ) {
				lockNav( false );
				var fields = error.data && error.data.data && error.data.data.fields ? Object.keys( error.data.data.fields ) : [];
				if ( 'agent' === to ) {
					showAgentError( error.message, fields[ 0 ] );
					return;
				}
				showError( error.message, fields[ 0 ] );
				if ( leaving ) {
					// Never trap the seller on a step the server will not accept.
					status.appendChild( document.createTextNode( ' ' ) );
					status.appendChild( h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { done( null ); } }, 'Leave this step without saving' ) );
				}
			} );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			save( index + 1 );
		} );
		panel.appendChild( form );

		var top = h( 'div', { class: 'fsbo-wizard-top' }, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { save( null, true ); } }, false === listing.own && cfg.reviewUrl ? '← Back to Review' : '← My listings' ) );
		var agentBar = top;
		var agentArea = h( 'div', null, agentBar );
		if ( ! listing.id && controls ) {
			// Asking before the first save: the form takes the address from the step, and follows it.
			state.sellerLocation = controls.collect;
			var showLocation = function () {
				var row = document.getElementById( 'fsbo-agent-location' );
				if ( row ) {
					var typed = sellerLocation();
					var at = locationText( typed );
					row.hidden = ! at;
					row.firstChild.textContent = locationLabel( typed );
					row.lastChild.textContent = at;
				}
			};
			form.addEventListener( 'input', showLocation );
			form.addEventListener( 'change', showLocation );
		}
		if ( ! listing.id || false !== listing.own ) {
			// Redrawn on its own after the form changes, so the step's typed input isn't rebuilt.
			var fillAgent = function () {
				var focusId = document.activeElement && document.activeElement.id;
				var where = 'editor:' + ( listing.id || 'new' );
				var ask = agentHeadButton( where, function () {
					if ( ! listing.id ) {
						// No save: there is no listing to make from a half-typed step.
						openAgentForm( where, null, 'link', agentRefresh );
						return;
					}
					agentError = '';
					save( 'agent', true );
				} );
				var slot = agentSlot( where );
				var failed = null;
				if ( ask && agentError && ! ( state.agent.form && state.agent.form.where === where ) ) {
					failed = h( 'p', { class: 'fsbo-notice fsbo-notice-error', role: 'alert' }, [ agentError + ' ', h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () {
						agentError = '';
						openAgentForm( where, findListing( listing.id ), 'link', agentRefresh );
					} }, 'Talk to an agent without saving' ) ] );
				}
				while ( agentBar.childNodes.length > 1 ) {
					agentBar.removeChild( agentBar.lastChild );
				}
				if ( ask ) {
					agentBar.appendChild( ask );
				}
				agentArea.textContent = '';
				agentArea.appendChild( agentBar );
				if ( failed ) {
					agentArea.appendChild( failed );
				}
				if ( slot ) {
					agentArea.appendChild( slot );
				}
				var again = focusId && document.getElementById( focusId );
				if ( again ) {
					again.focus();
				}
			};
			fillAgent();
			state.agentRefresh = fillAgent;
		}
		top = agentArea;
		if ( false === listing.own ) {
			top = h( 'div', null, [ top, h( 'p', { class: 'fsbo-notice fsbo-notice-ok fsbo-admin-edit', role: 'note' }, [
				h( 'strong', null, 'Editing as the site admin. ' ),
				'This listing belongs to ' + ( listing.seller_name || 'another seller' ) + '. Changes save to it as you go, without emailing them.'
			] ) ] );
		}
		return h( 'div', { class: 'fsbo-dash-body' }, [ top, h( 'div', { class: 'fsbo-wizard' }, [ h( 'nav', { class: 'fsbo-wizard-rail', 'aria-label': 'Listing steps' }, rail ), panel ] ) ] );
	}

	/**
	 * Feature checkboxes, each with its follow-up questions opening underneath when ticked.
	 * Custom features already saved (not in the catalog) are kept as plain boxes.
	 * Returns { features: getter, details: getter }.
	 */
	function renderFeatures( fieldset, selected, savedDetails ) {
		var catalog = ( cfg.catalog && cfg.catalog.length ? cfg.catalog : cfg.features.map( function ( name ) {
			return { name: name, details: [] };
		} ) ).slice();
		selected.forEach( function ( name ) {
			if ( ! catalog.some( function ( item ) { return item.name === name; } ) ) {
				catalog.push( { name: name, details: [] } );
			}
		} );
		function saved( feature, label ) {
			for ( var i = 0; i < savedDetails.length; i++ ) {
				if ( savedDetails[ i ].feature === feature && savedDetails[ i ].label === label ) {
					return savedDetails[ i ].value;
				}
			}
			return '';
		}

		var list = h( 'ul', { class: 'fsbo-checks fsbo-feature-list' } );
		var entries = [];
		catalog.forEach( function ( item, index ) {
			var id = 'fsbo-feature-' + index;
			var box = h( 'input', { type: 'checkbox', id: id, value: item.name } );
			box.checked = selected.indexOf( item.name ) >= 0;
			var li = h( 'li', { class: 'fsbo-feature' }, h( 'label', { for: id }, [ box, ' ' + item.name ] ) );
			var answers = [];
			if ( item.details && item.details.length ) {
				var more = h( 'div', { class: 'fsbo-feature-details', id: id + '-more', hidden: ! box.checked } );
				box.setAttribute( 'aria-controls', id + '-more' );
				box.setAttribute( 'aria-expanded', box.checked ? 'true' : 'false' );
				item.details.forEach( function ( detail, n ) {
					var did = id + '-d' + n;
					var current = saved( item.name, detail.label );
					if ( 'multi' === detail.type ) {
						var chosen = String( current ).split( ',' ).map( function ( v ) { return v.trim(); } );
						var boxes = detail.options.map( function ( option, k ) {
							var opt = h( 'input', { type: 'checkbox', id: did + '-' + k, value: option } );
							opt.checked = chosen.indexOf( option ) >= 0;
							return opt;
						} );
						more.appendChild( h( 'fieldset', { class: 'fsbo-feature-multi' }, [ h( 'legend', null, detail.label ) ].concat( boxes.map( function ( opt, k ) {
							return h( 'label', { for: did + '-' + k }, [ opt, ' ' + detail.options[ k ] ] );
						} ) ) ) );
						answers.push( { label: detail.label, get: function () {
							return boxes.filter( function ( opt ) { return opt.checked; } ).map( function ( opt ) { return opt.value; } );
						} } );
						return;
					}
					var control;
					if ( 'number' === detail.type ) {
						control = h( 'input', { type: 'number', id: did, min: '0', max: '9999', step: '1', inputmode: 'numeric', value: current } );
					} else {
						control = h( 'select', { id: did }, [ h( 'option', { value: '' }, 'Choose…' ) ] );
						detail.options.forEach( function ( option ) {
							var o = h( 'option', { value: option }, option );
							o.selected = option === current;
							control.appendChild( o );
						} );
					}
					more.appendChild( h( 'p', { class: 'fsbo-feature-q' }, [ h( 'label', { for: did }, detail.label ), control ] ) );
					answers.push( { label: detail.label, get: function () { return control.value; } } );
				} );
				box.addEventListener( 'change', function () {
					more.hidden = ! box.checked;
					box.setAttribute( 'aria-expanded', box.checked ? 'true' : 'false' );
				} );
				li.appendChild( more );
			}
			entries.push( { name: item.name, box: box, answers: answers } );
			list.appendChild( li );
		} );
		fieldset.appendChild( list );
		var ticked = function () {
			return entries.filter( function ( e ) { return e.box.checked; } );
		};
		return {
			features: function () {
				return ticked().map( function ( e ) { return e.name; } );
			},
			details: function () {
				var rows = [];
				ticked().forEach( function ( e ) {
					e.answers.forEach( function ( answer ) {
						var value = answer.get();
						if ( Array.isArray( value ) ? value.length : '' !== String( value ).trim() ) {
							rows.push( { feature: e.name, label: answer.label, value: value } );
						}
					} );
				} );
				return rows;
			}
		};
	}

	/** Rows of start and end times. Returns a getter. */
	function renderOpenHouses( fieldset, rows ) {
		var list = h( 'div', { class: 'fsbo-oh-rows' } );
		var count = 0;
		function addRow( start, end ) {
			var n = ++count;
			var startInput = h( 'input', { type: 'datetime-local', id: 'fsbo-oh-start-' + n, value: start || '' } );
			var endInput = h( 'input', { type: 'datetime-local', id: 'fsbo-oh-end-' + n, value: end || '' } );
			var row = h( 'div', { class: 'fsbo-oh-row' }, [
				h( 'p', null, [ h( 'label', { for: 'fsbo-oh-start-' + n }, 'Starts' ), startInput ] ),
				h( 'p', null, [ h( 'label', { for: 'fsbo-oh-end-' + n }, 'Ends' ), endInput ] ),
				h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { list.removeChild( row ); } }, 'Remove' )
			] );
			row.fsboGet = function () {
				return { start: startInput.value, end: endInput.value };
			};
			list.appendChild( row );
		}
		rows.forEach( function ( row ) {
			addRow( row.start, row.end );
		} );
		fieldset.appendChild( list );
		fieldset.appendChild( h( 'p', null, h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { addRow( '', '' ); } }, 'Add an open house' ) ) );
		return function () {
			return Array.prototype.map.call( list.children, function ( row ) {
				return row.fsboGet();
			} );
		};
	}

	/* ---------- Photos ---------- */

	/** Shrink to maxEdge on the long side and re-encode as JPEG (0.85) before upload. Falls back to the original. */
	function prepareImage( file ) {
		return new Promise( function ( resolve ) {
			var url = URL.createObjectURL( file );
			var image = new Image();
			image.onload = function () {
				var scale = Math.min( 1, cfg.maxEdge / Math.max( image.naturalWidth, image.naturalHeight ) );
				var canvas = document.createElement( 'canvas' );
				canvas.width = Math.max( 1, Math.round( image.naturalWidth * scale ) );
				canvas.height = Math.max( 1, Math.round( image.naturalHeight * scale ) );
				var context = canvas.getContext( '2d' );
				context.fillStyle = '#ffffff';
				context.fillRect( 0, 0, canvas.width, canvas.height );
				context.drawImage( image, 0, 0, canvas.width, canvas.height );
				URL.revokeObjectURL( url );
				canvas.toBlob( function ( blob ) {
					resolve( blob || file );
				}, 'image/jpeg', 0.85 );
			};
			image.onerror = function () {
				URL.revokeObjectURL( url );
				resolve( file );
			};
			image.src = url;
		} );
	}

	function uploadOne( listing, file, onProgress ) {
		return prepareImage( file ).then( function ( blob ) {
			return new Promise( function ( resolve, reject ) {
				var data = new FormData();
				data.append( 'file', blob, ( file.name || 'photo' ).replace( /\.[^.]+$/, '' ) + '.jpg' );
				var xhr = new XMLHttpRequest();
				xhr.open( 'POST', cfg.root + 'my/listings/' + listing.id + '/photos' );
				xhr.setRequestHeader( 'X-WP-Nonce', cfg.nonce );
				xhr.withCredentials = true;
				xhr.upload.onprogress = function ( event ) {
					if ( event.lengthComputable ) {
						onProgress( event.loaded / event.total );
					}
				};
				xhr.onload = function () {
					var body = {};
					try {
						body = JSON.parse( xhr.responseText );
					} catch ( e ) {
						body = {};
					}
					if ( xhr.status >= 200 && xhr.status < 300 ) {
						resolve( body );
					} else {
						reject( new Error( body.message || 'The upload failed.' ) );
					}
				};
				xhr.onerror = function () {
					reject( new Error( 'The upload failed. Check your connection.' ) );
				};
				xhr.send( data );
			} );
		} );
	}

	function renderPhotos( listing ) {
		var box = h( 'div', { class: 'fsbo-box fsbo-photos' } );
		box.appendChild( h( 'h3', null, 'Photos' ) );
		box.appendChild( h( 'p', { class: 'fsbo-hint' }, 'The first photo is the cover. Drag to reorder, or use the arrows. Up to ' + cfg.maxPhotos + ' photos. Location data is removed from every photo.' ) );

		var status = h( 'p', { class: 'fsbo-form-status', role: 'status', 'aria-live': 'polite' } );
		var progress = h( 'progress', { max: '1', value: '0', hidden: true, 'aria-label': 'Upload progress' } );
		var grid = h( 'ul', { class: 'fsbo-photo-grid' } );

		function paint() {
			grid.textContent = '';
			listing.photos.forEach( function ( photo, index ) {
				var item = h( 'li', { class: 'fsbo-photo', draggable: 'true', 'data-id': String( photo.id ) }, [
					h( 'img', { src: photo.thumb, alt: photo.placeholder ? 'Photos coming soon' : 'Photo ' + ( index + 1 ) } ),
					0 === index ? h( 'span', { class: 'fsbo-cover-badge' }, 'Cover' ) : null,
					photo.placeholder ? h( 'span', { class: 'fsbo-cover-badge fsbo-placeholder-badge' }, 'Placeholder' ) : null,
					h( 'span', { class: 'fsbo-photo-tools' }, [
						h( 'button', { type: 'button', 'aria-label': 'Move photo ' + ( index + 1 ) + ' earlier', disabled: 0 === index, onclick: function () { move( index, -1 ); } }, '↑' ),
						h( 'button', { type: 'button', 'aria-label': 'Move photo ' + ( index + 1 ) + ' later', disabled: index === listing.photos.length - 1, onclick: function () { move( index, 1 ); } }, '↓' ),
						h( 'button', { type: 'button', 'aria-label': 'Delete photo ' + ( index + 1 ), onclick: function () { remove( photo ); } }, '✕' )
					] )
				] );
				item.addEventListener( 'dragstart', function ( event ) {
					event.dataTransfer.setData( 'text/plain', String( index ) );
					event.dataTransfer.effectAllowed = 'move';
				} );
				item.addEventListener( 'dragover', function ( event ) {
					event.preventDefault();
				} );
				item.addEventListener( 'drop', function ( event ) {
					event.preventDefault();
					var from = parseInt( event.dataTransfer.getData( 'text/plain' ), 10 );
					if ( ! isNaN( from ) && from !== index ) {
						reorder( from, index );
					}
				} );
				grid.appendChild( item );
			} );
			// The placeholder offer only shows while the listing has no photos at all.
			offer.hidden = listing.photos.length > 0;
		}

		// Update whichever object is current: a step save may have replaced this one meanwhile.
		function sync( photos ) {
			var current = findListing( listing.id ) || listing;
			current.photos = photos;
			listing = current;
			paint();
		}

		function reorder( from, to ) {
			var photos = listing.photos.slice();
			photos.splice( to, 0, photos.splice( from, 1 )[ 0 ] );
			var previous = listing.photos;
			sync( photos );
			api( 'PUT', 'my/listings/' + listing.id + '/photos/order', { order: photos.map( function ( p ) { return p.id; } ) } ).then( function ( data ) {
				sync( data.photos );
			} ).catch( function ( error ) {
				sync( previous );
				status.textContent = error.message;
			} );
		}

		function move( index, delta ) {
			reorder( index, index + delta );
		}

		function remove( photo ) {
			if ( ! window.confirm( 'Delete this photo?' ) ) {
				return;
			}
			api( 'DELETE', 'my/listings/' + listing.id + '/photos/' + photo.id ).then( function ( data ) {
				sync( data.photos );
			} ).catch( function ( error ) {
				status.textContent = error.message;
			} );
		}

		function addFiles( files ) {
			var queue = Array.prototype.slice.call( files ).filter( function ( file ) {
				return /^image\//.test( file.type );
			} );
			var room = cfg.maxPhotos - listing.photos.length;
			if ( queue.length > room ) {
				status.textContent = 'Only ' + Math.max( room, 0 ) + ' more photos fit; the rest were skipped.';
				queue = queue.slice( 0, Math.max( room, 0 ) );
			}
			var total = queue.length;
			var done = 0;
			progress.hidden = ! total;
			state.uploading = total > 0;
			function next() {
				var file = queue.shift();
				if ( ! file ) {
					state.uploading = false;
					progress.hidden = true;
					if ( total ) {
						status.textContent = done + ' of ' + total + ' photos uploaded.';
					}
					return;
				}
				status.textContent = 'Uploading ' + ( done + 1 ) + ' of ' + total + '…';
				uploadOne( listing, file, function ( fraction ) {
					progress.value = ( done + fraction ) / total;
				} ).then( function ( data ) {
					done++;
					sync( data.photos );
				} ).catch( function ( error ) {
					status.textContent = error.message;
				} ).then( next );
			}
			next();
		}

		function usePlaceholder() {
			offerButton.disabled = true;
			status.textContent = '';
			api( 'POST', 'my/listings/' + listing.id + '/photos/placeholder' ).then( function ( data ) {
				offerButton.disabled = false;
				sync( data.photos );
			} ).catch( function ( error ) {
				offerButton.disabled = false;
				status.textContent = error.message;
			} );
		}

		var offerButton = h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: usePlaceholder }, 'Use placeholder' );
		var offer = h( 'div', { class: 'fsbo-placeholder-offer' }, [
			cfg.placeholderUrl ? h( 'img', { src: cfg.placeholderUrl, alt: 'The Photos coming soon sign', width: 120, height: 80 } ) : null,
			h( 'div', { class: 'fsbo-placeholder-text' }, [
				h( 'b', null, 'No photos yet? Use a placeholder image.' ),
				h( 'span', { class: 'fsbo-hint' }, 'Buyers see a “Photos coming soon” sign until you add your own. Uploading a photo replaces it.' ),
				offerButton
			] )
		] );

		var picker = h( 'input', { type: 'file', id: 'fsbo-photo-input', accept: 'image/jpeg,image/png,image/webp', multiple: true, onchange: function () { addFiles( picker.files ); picker.value = ''; } } );
		var drop = h( 'div', { class: 'fsbo-drop' }, [ h( 'label', { for: 'fsbo-photo-input' }, 'Drop photos here or choose files' ), picker ] );
		drop.addEventListener( 'dragover', function ( event ) {
			if ( event.dataTransfer && Array.prototype.indexOf.call( event.dataTransfer.types, 'Files' ) >= 0 ) {
				event.preventDefault();
				drop.classList.add( 'is-over' );
			}
		} );
		drop.addEventListener( 'dragleave', function () {
			drop.classList.remove( 'is-over' );
		} );
		drop.addEventListener( 'drop', function ( event ) {
			if ( event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files.length ) {
				event.preventDefault();
				drop.classList.remove( 'is-over' );
				addFiles( event.dataTransfer.files );
			}
		} );

		box.appendChild( drop );
		box.appendChild( offer );
		box.appendChild( progress );
		box.appendChild( status );
		box.appendChild( grid );
		paint();
		return box;
	}

	/* ---------- Overview ---------- */

	var STAGES = [ { key: 'draft', label: 'Draft' }, { key: 'review', label: 'In review' }, { key: 'live', label: 'Live' }, { key: 'contract', label: 'Under contract' }, { key: 'sold', label: 'Sold' } ];

	/** Where a listing sits on the Draft to Sold path, plus a note when it is off the path. */
	function stageOf( listing ) {
		var reason = listing.reject_reason ? ': ' + listing.reject_reason : '.';
		var map = {
			draft: { idx: 0 },
			pending: { idx: 1 },
			publish: { idx: 2 },
			fsbo_under_contract: { idx: 3 },
			fsbo_sold: { idx: 4 },
			fsbo_awaiting_payment: { idx: 1, note: 'Waiting on payment before it goes to review.' },
			fsbo_rejected: { idx: 0, note: 'Needs changes' + reason },
			fsbo_paused: { idx: 2, note: 'Paused. Buyers can’t see it until you resume it.' },
			fsbo_expired: { idx: 2, note: 'Expired. Renew it to put it back in front of buyers.' }
		};
		return map[ listing.status ] || { idx: 0 };
	}

	function isLive( listing ) {
		return 'publish' === listing.status || 'fsbo_under_contract' === listing.status;
	}

	/** The listing to feature: live or under contract, then in review, draft, rejected, paused, anything else. */
	function featuredListing() {
		var rank = { publish: 0, fsbo_under_contract: 0, pending: 1, draft: 2, fsbo_rejected: 3, fsbo_paused: 4 };
		var best = null;
		var bestRank = 99;
		state.listings.forEach( function ( listing ) {
			var r = undefined === rank[ listing.status ] ? 5 : rank[ listing.status ];
			if ( r < bestRank ) {
				best = listing;
				bestRank = r;
			}
		} );
		return best;
	}

	function unreadFor( listing ) {
		return state.threads.reduce( function ( sum, thread ) {
			return sum + ( thread.listing_id === listing.id ? thread.unread : 0 );
		}, 0 );
	}

	function plural( n, one, many ) {
		return n + ' ' + ( 1 === n ? one : many );
	}

	function daysSince( ts ) {
		return Math.max( 0, Math.floor( ( Date.now() / 1000 - ts ) / 86400 ) );
	}

	function statusLine( listing ) {
		if ( ! listing ) {
			return 'Start your first listing whenever you are ready.';
		}
		var lines = {
			pending: 'Your listing is waiting for review.',
			draft: 'Finish your listing to send it for review.',
			fsbo_rejected: 'Your listing needs a few changes before it can go live.',
			fsbo_paused: 'Your listing is paused and hidden from buyers.',
			fsbo_expired: 'Your listing has expired. Renew it to put it back on the site.',
			fsbo_sold: 'Your home is marked sold. Congratulations.',
			fsbo_awaiting_payment: 'Your listing is waiting on payment.',
			fsbo_under_contract: 'Your home is under contract.'
		};
		if ( 'publish' === listing.status ) {
			var days = listing.live_since_ts ? daysSince( listing.live_since_ts ) : 0;
			return days < 1 ? 'Your home went live today.' : 'Your home has been live for ' + plural( days, 'day', 'days' ) + '.';
		}
		return lines[ listing.status ] || 'Here is where things stand.';
	}

	/** Open the builder on a given step ('photos', 'extras', ...). */
	function openStep( id, key ) {
		openEditor( id );
		for ( var i = 0; i < STEPS.length; i++ ) {
			if ( STEPS[ i ].key === key ) {
				state.step = i;
			}
		}
		render();
	}

	function openThreadFrom( id ) {
		state.view = 'inbox';
		state.editing = null;
		setHash( 'inbox' );
		openThread( id );
	}

	function pill( listing ) {
		return h( 'span', { class: 'fsbo-status fsbo-status-' + listing.status }, listing.status_label );
	}

	function actionButtons( listing, row ) {
		if ( listing.editable ) {
			row.appendChild( h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', onclick: function () { openEditor( listing.id ); } }, 'draft' === listing.status || 'fsbo_rejected' === listing.status ? 'Continue' : 'Edit listing' ) );
		}
		if ( listing.view_url ) {
			row.appendChild( h( 'a', { class: 'fsbo-button fsbo-button-secondary', href: listing.view_url }, 'View public page' ) );
		}
		listing.actions.forEach( function ( action ) {
			row.appendChild( h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { runAction( listing, action ); } }, cfg.actionLabel[ action ] || action ) );
		} );
	}

	function featuredCard( listing ) {
		var stage = stageOf( listing );
		var cover = listing.photos.length ? h( 'img', { src: listing.photos[ 0 ].thumb, alt: '' } ) : h( 'span', { class: 'fsbo-noimg', 'aria-hidden': 'true' } );
		var photo = h( 'div', { class: 'fsbo-feat-photo' }, [ cover, h( 'span', { class: 'fsbo-feat-count' }, plural( listing.photos.length, 'photo', 'photos' ) ) ] );

		var f = listing.fields;
		var facts = [];
		if ( f.beds ) {
			facts.push( f.beds + ' bd' );
		}
		if ( f.baths ) {
			facts.push( f.baths + ' ba' );
		}
		if ( f.sqft ) {
			facts.push( Number( f.sqft ).toLocaleString( 'en-US' ) + ' sq ft' );
		}
		if ( f.year_built ) {
			facts.push( 'built ' + f.year_built );
		}

		var steps = h( 'ol', { class: 'fsbo-stages', 'aria-label': 'Listing progress' } );
		STAGES.forEach( function ( item, i ) {
			steps.appendChild( h( 'li', { class: i < stage.idx ? 'is-done' : ( i === stage.idx ? 'is-now' : '' ), 'aria-current': i === stage.idx ? 'step' : null }, item.label ) );
		} );

		var buttons = h( 'div', { class: 'fsbo-feat-actions' } );
		actionButtons( listing, buttons );

		var info = h( 'div', { class: 'fsbo-feat-info' }, [
			h( 'div', { class: 'fsbo-feat-top' }, [ pill( listing ) ] ),
			h( 'h3', { class: 'fsbo-feat-title' }, listing.title || address( listing ) || 'Untitled listing' ),
			address( listing ) && listing.title ? h( 'p', { class: 'fsbo-feat-address' }, address( listing ) ) : null,
			f.price ? h( 'p', { class: 'fsbo-feat-price' }, money( f.price ) ) : null,
			facts.length ? h( 'p', { class: 'fsbo-feat-facts' }, facts.join( ' · ' ) ) : null,
			steps,
			stage.note ? h( 'p', { class: 'fsbo-feat-note' + ( 'fsbo_rejected' === listing.status ? ' fsbo-reject' : '' ) }, stage.note ) : null,
			buttons
		] );
		return h( 'div', { class: 'fsbo-card fsbo-feat' }, [ photo, info ] );
	}

	function statTiles( listing ) {
		var tiles = [];
		var unread = unreadFor( listing );
		tiles.push( h( 'div', { class: 'fsbo-card fsbo-stat' }, [
			h( 'b', null, String( listing.views || 0 ) ),
			h( 'small', null, 'Page views' ),
			listing.views_7d ? h( 'span', { class: 'fsbo-delta' }, '+' + listing.views_7d + ' this week' ) : null
		] ) );
		tiles.push( h( 'div', { class: 'fsbo-card fsbo-stat' }, [
			h( 'b', null, String( listing.inquiries || 0 ) ),
			h( 'small', null, 'Buyer messages' ),
			unread ? h( 'span', { class: 'fsbo-delta' }, unread + ' unread' ) : null
		] ) );
		if ( listing.live_since_ts ) {
			tiles.push( h( 'div', { class: 'fsbo-card fsbo-stat' }, [
				h( 'b', null, String( daysSince( listing.live_since_ts ) ) ),
				h( 'small', null, 'Days live' )
			] ) );
		}
		if ( listing.expires_ts && isLive( listing ) ) {
			var left = Math.ceil( ( listing.expires_ts - Date.now() / 1000 ) / 86400 );
			tiles.push( h( 'div', { class: 'fsbo-card fsbo-stat' + ( left <= 14 ? ' is-warn' : '' ) }, [
				h( 'b', null, left > 0 ? String( left ) : '0' ),
				h( 'small', null, left > 0 ? 'Days until it expires' : 'Expires today' ),
				left <= 14 ? h( 'span', { class: 'fsbo-delta' }, left > 0 ? 'Expiring soon' : 'Renew it after it expires' ) : null
			] ) );
		}
		// Showings and offers: this listing's numbers, or summed over every listing when there are several.
		var loggable = state.listings.filter( canLog );
		if ( loggable.length ) {
			var sum = A.sumActivity( loggable.length > 1 ? loggable : [ loggable[ 0 ] ] );
			tiles.push( h( 'div', { class: 'fsbo-card fsbo-stat', id: 'fsbo-tile-showings' }, [
				h( 'b', null, String( sum.showings ) ),
				h( 'small', null, 'Showings' ),
				sum.groups > sum.showings ? h( 'span', { class: 'fsbo-delta' }, plural( sum.groups, 'group', 'groups' ) ) : null
			] ) );
			tiles.push( h( 'div', { class: 'fsbo-card fsbo-stat', id: 'fsbo-tile-offers' }, [
				h( 'b', null, String( sum.offers ) ),
				h( 'small', null, 'Offers' ),
				null !== sum.highest_offer ? h( 'span', { class: 'fsbo-delta' }, 'Highest ' + money( sum.highest_offer ) ) : null
			] ) );
		}
		return h( 'div', { class: 'fsbo-stats' }, tiles );
	}

	/** What the seller should do next, from their data. Each item: title, why, and a button or link. */
	function todoItems() {
		var items = [];
		var many = state.listings.length > 1;
		var forListing = null;
		function add( title, why, label, fn, href ) {
			items.push( { title: title, why: why, label: label, fn: fn, href: href, where: many && forListing ? listingName( forListing ) : '' } );
		}
		if ( ! cfg.verified && ! cfg.moderator ) {
			add( 'Confirm your email address', 'We need it before a listing can go to review. We sent a link to ' + cfg.email + '.', 'Send the link again', function () { resendVerification(); } );
		}
		state.listings.forEach( function ( listing ) {
			forListing = listing;
			var name = listing.title || address( listing ) || 'your listing';
			if ( 'fsbo_rejected' === listing.status ) {
				add( 'Fix what the reviewer asked', listing.reject_reason ? listing.reject_reason : 'The reviewer asked for changes to ' + name + '.', 'Edit listing', function () { openEditor( listing.id ); } );
			} else if ( 'draft' === listing.status ) {
				var gaps = missingItems( listing );
				if ( gaps.length ) {
					add( 'Finish your listing: ' + plural( gaps.length, 'thing', 'things' ) + ' left', 'Still needed: ' + gaps.map( function ( gap ) { return LABELS[ gap.name ] || gap.name; } ).join( ', ' ) + '.', 'Continue', function () { openEditor( listing.id ); } );
				} else {
					add( 'Send your listing for review', 'Everything required is filled in. Review it and submit.', 'Review and submit', function () { openStep( listing.id, 'review' ); } );
				}
			} else if ( 'fsbo_expired' === listing.status ) {
				add( 'Renew your listing', name + ' has expired and is off the site.', 'Renew', function () { runAction( listing, 'renew' ); } );
			}
		} );
		forListing = null;
		paperworkAlerts().forEach( function ( alert ) {
			forListing = alert.listing;
			add( alert.item.title, alert.item.alert, 'Open Paperwork', function () {
				state.checkId = alert.listing.id;
				go( 'paperwork' );
			} );
		} );
		forListing = null;
		if ( state.unread ) {
			var buyers = state.threads.filter( function ( thread ) {
				return thread.unread > 0;
			} ).length;
			add( 'Reply to ' + plural( buyers || state.unread, 'buyer', 'buyers' ), 'A quick answer keeps a buyer interested.', 'Open inbox', function () { go( 'inbox' ); } );
		}
		state.listings.forEach( function ( listing ) {
			forListing = listing;
			var onlyPlaceholder = listing.photos.length > 0 && listing.photos.every( function ( photo ) {
				return photo.placeholder;
			} );
			if ( onlyPlaceholder && 'fsbo_sold' !== listing.status ) {
				add( 'Replace the placeholder with photos of your home (' + listingName( listing ) + ')', 'Buyers see a “Photos coming soon” sign until you add your own photos.', 'Manage photos', function () { openStep( listing.id, 'photos' ); } );
			} else if ( 'publish' === listing.status && listing.photos.length < 10 ) {
				add( 'Add more photos (you have ' + listing.photos.length + ')', 'Listings with plenty of photos get more attention from buyers.', 'Manage photos', function () { openStep( listing.id, 'photos' ); } );
			}
			if ( 'publish' === listing.status ) {
				var future = ( listing.fields.open_houses || [] ).some( function ( row ) {
					return row.start && new Date( row.start ).getTime() > Date.now();
				} );
				if ( ! future ) {
					add( 'Add an open house', 'An open house gives buyers a set time to see the home.', 'Add open house', function () { openStep( listing.id, 'extras' ); } );
				}
			}
			if ( A.checkinDue( listing, nowSec() ) ) {
				add( 'Any showings or offers this week? Log them for ' + listingName( listing ), 'Even a quiet week is worth a note. Your numbers stay honest and your next steps get clearer.', 'Open Activity', function () { openActivity( listing.id ); } );
			}
			if ( isLive( listing ) && listing.expires_ts ) {
				var left = Math.ceil( ( listing.expires_ts - Date.now() / 1000 ) / 86400 );
				if ( left <= 14 && left >= 0 ) {
					add( 'Your listing expires in ' + plural( left, 'day', 'days' ), 'After that it comes off the site. You can renew it from this dashboard once it expires.' );
				}
			}
		} );
		return items;
	}

	/**
	 * Paperwork items with an alert line that apply to a listing (its city, age, type...) and that the seller
	 * hasn't ticked yet. Only for the seller's own listings that aren't sold or expired. Unknown ("maybe") items wait.
	 */
	function paperworkAlerts() {
		var out = [];
		if ( ! hasPaperwork() ) {
			return out;
		}
		state.listings.forEach( function ( listing ) {
			if ( false === listing.own || 'fsbo_sold' === listing.status || 'fsbo_expired' === listing.status ) {
				return;
			}
			var done = listing.paperwork_done || [];
			cfg.paperwork.sections.forEach( function ( section ) {
				section.items.forEach( function ( item ) {
					if ( item.alert && done.indexOf( item.id ) < 0 && 'yes' === applies( item, listing ) ) {
						out.push( { listing: listing, item: item } );
					}
				} );
			} );
		} );
		return out;
	}

	/** Short name for a listing in the to-do list: street address, else title, else "Untitled listing". */
	function listingName( listing ) {
		var f = listing.fields || {};
		var street = [ f.street, f.unit ].filter( Boolean ).join( ' ' );
		return street || listing.title || 'Untitled listing';
	}

	function todoCard() {
		var items = todoItems().slice( 0, 6 );
		var card = h( 'div', { class: 'fsbo-card' }, h( 'h3', { class: 'fsbo-card-title' }, 'Your to-do list' ) );
		if ( ! items.length ) {
			card.appendChild( h( 'p', { class: 'fsbo-empty' }, 'You’re all caught up.' ) );
			return card;
		}
		var list = h( 'ul', { class: 'fsbo-todo' } );
		items.forEach( function ( item ) {
			var action = null;
			if ( item.fn ) {
				action = h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary fsbo-todo-go', onclick: item.fn }, item.label );
			} else if ( item.href ) {
				action = h( 'a', { class: 'fsbo-button fsbo-button-secondary fsbo-todo-go', href: item.href }, item.label );
			}
			list.appendChild( h( 'li', null, [
				h( 'span', { class: 'fsbo-todo-box', 'aria-hidden': 'true' } ),
				h( 'div', { class: 'fsbo-todo-text' }, [
					item.where ? h( 'span', { class: 'fsbo-todo-where' }, item.where ) : null,
					h( 'b', null, item.title ),
					h( 'span', { class: 'fsbo-todo-why' }, item.why )
				] ),
				action
			] ) );
		} );
		card.appendChild( list );
		return card;
	}

	function initials( name ) {
		return String( name || '?' ).trim().split( /\s+/ ).slice( 0, 2 ).map( function ( part ) {
			return part.charAt( 0 ).toUpperCase();
		} ).join( '' );
	}

	function messagesCard() {
		var card = h( 'div', { class: 'fsbo-card' }, h( 'h3', { class: 'fsbo-card-title' }, 'Latest messages' ) );
		if ( ! state.threads.length ) {
			card.appendChild( h( 'p', { class: 'fsbo-empty' }, 'No messages yet. Buyers write to you from your listing page.' ) );
			return card;
		}
		state.threads.slice( 0, 3 ).forEach( function ( thread ) {
			card.appendChild( h( 'button', { type: 'button', class: 'fsbo-msg' + ( thread.unread ? ' is-unread' : '' ), onclick: function () { openThreadFrom( thread.id ); } }, [
				h( 'span', { class: 'fsbo-av', 'aria-hidden': 'true' }, initials( thread.buyer_name ) ),
				h( 'span', { class: 'fsbo-msg-text' }, [
					h( 'span', { class: 'fsbo-msg-name' }, [ thread.unread ? h( 'span', { class: 'fsbo-dot', 'aria-label': 'Unread' } ) : null, thread.buyer_name ] ),
					h( 'span', { class: 'fsbo-msg-prev' }, thread.preview )
				] )
			] ) );
		} );
		card.appendChild( h( 'p', { class: 'fsbo-card-more' }, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { go( 'inbox' ); } }, 'Open inbox →' ) ) );
		return card;
	}

	function resourcesCard( listing ) {
		if ( ! cfg.resources || ! cfg.resources.length ) {
			return null;
		}
		var stage = listing ? STAGES[ stageOf( listing ).idx ] : null;
		var picks = stage ? cfg.resources.filter( function ( item ) {
			return ( item.stages || '' ).split( ',' ).map( function ( part ) {
				return part.trim();
			} ).indexOf( stage.key ) >= 0;
		} ) : [];
		var matched = picks.length > 0;
		if ( ! matched ) {
			picks = cfg.resources;
		}
		var card = h( 'div', { class: 'fsbo-card fsbo-for-you' }, h( 'h3', { class: 'fsbo-card-title' }, matched ? 'For where you are now: ' + stage.label.toLowerCase() : 'Seller guides' ) );
		var grid = h( 'div', { class: 'fsbo-guides' } );
		picks.slice( 0, 3 ).forEach( function ( item ) {
			grid.appendChild( guideLink( item ) );
		} );
		card.appendChild( grid );
		card.appendChild( h( 'p', { class: 'fsbo-card-more' }, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { go( 'resources' ); } }, 'All seller resources →' ) ) );
		return card;
	}

	function guideLink( item ) {
		return h( 'a', { class: 'fsbo-guide', href: item.url }, [
			item.topic ? h( 'span', { class: 'fsbo-guide-k' }, item.topic ) : null,
			h( 'span', { class: 'fsbo-guide-h' }, item.title ),
			item.excerpt ? h( 'span', { class: 'fsbo-guide-p' }, item.excerpt ) : null,
			h( 'span', { class: 'fsbo-guide-meta' }, item.minutes + ' min read' )
		] );
	}

	/* ---------- Seller quizzes: each opens on the public quizzes page ---------- */

	function hasQuizzes() {
		return !! ( cfg.quizzes && cfg.quizzes.length );
	}

	function quizCard() {
		return h( 'div', { class: 'fsbo-card fsbo-quiz-promo' }, [
			h( 'h3', { class: 'fsbo-card-title' }, 'Are you ready to sell?' ),
			h( 'p', null, 'Take a quick quiz on your price, your timing, your home or a buyer. You see your result right away.' ),
			h( 'p', { class: 'fsbo-card-more' }, h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { go( 'quizzes' ); } }, 'Pick a quiz' ) )
		] );
	}

	function renderQuizzes() {
		var wrap = h( 'div', { class: 'fsbo-dash-body' } );
		dashHead( wrap, 'quizzes', 'Seller quizzes', 'Pick the question on your mind. Each quiz takes a few minutes, and you see your result right away.' );
		wrap.appendChild( h( 'div', { class: 'fsbo-guides fsbo-guides-grid' }, cfg.quizzes.map( function ( quiz ) {
			return h( 'a', { class: 'fsbo-guide fsbo-card', href: quiz.url }, [
				h( 'span', { class: 'fsbo-guide-k' }, quiz.part ),
				h( 'span', { class: 'fsbo-guide-h' }, quiz.title ),
				h( 'span', { class: 'fsbo-guide-p' }, quiz.blurb ),
				h( 'span', { class: 'fsbo-guide-meta' }, quiz.questions + ' questions' )
			] );
		} ) ) );
		return wrap;
	}

	function newsCard() {
		// City stories only for the cities the seller follows; everything else is for everyone.
		var stories = ( cfg.news || [] ).filter( function ( item ) {
			return 'city' !== item.scope || storyCities( item ).length;
		} );
		if ( ! stories.length ) {
			return null;
		}
		var card = h( 'div', { class: 'fsbo-card fsbo-mini-news' }, h( 'h3', { class: 'fsbo-card-title' }, 'Real estate news' ) );
		stories.slice( 0, 3 ).forEach( function ( item ) {
			card.appendChild( h( 'a', { href: item.url }, [ item.title, h( 'span', null, item.date ) ] ) );
		} );
		card.appendChild( h( 'p', { class: 'fsbo-card-more' }, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { go( 'news' ); } }, 'All news →' ) ) );
		return card;
	}

	function renderOverview() {
		var wrap = h( 'div', { class: 'fsbo-dash-body fsbo-overview' } );
		var listing = featuredListing();
		dashHead( wrap, 'overview', cfg.firstName ? 'Hi, ' + cfg.firstName : 'Your dashboard', state.loaded ? statusLine( listing ) : 'Loading…',
			h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: newListing }, state.listings.length ? '+ List another home' : 'List a home' ) );
		if ( ! state.loaded ) {
			return wrap;
		}
		// Agent listing questions come first: they pause a listing when answered yes.
		state.listings.forEach( function ( item ) {
			agentAlertCards( item ).forEach( function ( card ) {
				wrap.appendChild( card );
			} );
		} );
		if ( listing ) {
			wrap.appendChild( featuredCard( listing ) );
			wrap.appendChild( statTiles( listing ) );
		}
		analysisCards().forEach( function ( card ) {
			wrap.appendChild( card );
		} );
		competitionCards().forEach( function ( card ) {
			wrap.appendChild( card );
		} );
		marketCards().forEach( function ( card ) {
			wrap.appendChild( card );
		} );
		wrap.appendChild( h( 'div', { class: 'fsbo-two' }, [ todoCard(), messagesCard() ] ) );
		agentCards().forEach( function ( card ) {
			wrap.appendChild( card );
		} );
		if ( hasQuizzes() ) {
			wrap.appendChild( quizCard() );
		}
		var resources = resourcesCard( listing );
		var news = newsCard();
		if ( resources && news ) {
			wrap.appendChild( h( 'div', { class: 'fsbo-two fsbo-two-wide' }, [ resources, news ] ) );
		} else if ( resources || news ) {
			// Alone, the card takes the full width, so the guides sit in one row of three (0.21.4).
			wrap.appendChild( resources || news );
		}
		return wrap;
	}

	/* ---------- Agent listing watch ---------- */

	/** One alert per open match ("Is your home also listed with an agent?"), plus the paused-for-agent note. */
	function agentAlertCards( listing ) {
		var cards = [];
		( listing.agentMatches || [] ).forEach( function ( m ) {
			var text = 'We found ' + m.address + ' for sale with an agent' + ( m.listed ? ', listed ' + m.listed : '' ) + ( null !== m.price ? ', at ' + money( m.price ) : '' ) + '.';
			cards.push( h( 'div', { class: 'fsbo-card fsbo-agent-alert', role: 'alert' }, [
				h( 'h3', { class: 'fsbo-card-title' }, 'Is your home also listed with a real estate agent?' ),
				h( 'p', null, text ),
				m.url ? h( 'p', null, h( 'a', { href: m.url, target: '_blank', rel: 'noopener nofollow' }, 'View it on Zillow ↗' ) ) : null,
				state.agentAsk[ m.id ]
					? h( 'div', { class: 'fsbo-agent-confirm', role: 'group' }, [
						h( 'p', null, 'This pauses your listing here. Only the site owner can bring it back. Continue?' ),
						h( 'div', { class: 'fsbo-row-actions' }, [
							h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', onclick: function () { state.agentAsk[ m.id ] = false; answerAgentMatch( listing, m, 'confirm' ); } }, 'Yes, pause it' ),
							h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { state.agentAsk[ m.id ] = false; render(); } }, 'Cancel' )
						] )
					] )
					: h( 'div', { class: 'fsbo-row-actions' }, [
						// "Yes" pauses the listing, so it asks once more, inline, before it does.
						h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-primary', onclick: function () { state.agentAsk[ m.id ] = true; render(); } }, 'Yes, that\u2019s my home' ),
						h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { answerAgentMatch( listing, m, 'deny' ); } }, 'No, that\u2019s not my home' )
					] )
			] ) );
		} );
		if ( listing.agentPaused ) {
			cards.push( h( 'div', { class: 'fsbo-card fsbo-agent-paused', role: 'status' }, [
				h( 'p', null, 'Your listing is paused because the home is listed with an agent. Contact us if that changes.' )
			] ) );
		}
		return cards;
	}

	function answerAgentMatch( listing, match, answer ) {
		api( 'POST', 'my/listings/' + listing.id + '/agent-match/' + match.id, { answer: answer } ).then( function ( data ) {
			replaceListing( data );
			say( 'ok', 'confirm' === answer ? 'Your listing is paused because the home is listed with an agent. Contact us if that changes.' : 'Thanks, we noted that it\u2019s not your home.' );
			render();
		} ).catch( fail );
	}

	/* ---------- Value analysis (from the free home value tool) ---------- */

	/** One card per listing that has a private value analysis: range, pill, date, and the full panel on demand. */
	function analysisCards() {
		return state.listings.filter( function ( listing ) {
			return listing.analysis;
		} ).map( analysisCard );
	}

	function analysisCard( listing ) {
		var a = listing.analysis;
		var open = !! state.an.open[ listing.id ];
		var pillText = { fast: 'Fast market', balanced: 'Balanced market', slow: 'Slow market' }[ a.speedLabel ];
		var head = [ h( 'h3', { class: 'fsbo-card-title' }, 'Your value analysis' ) ];
		if ( null !== a.low && null !== a.high ) {
			head.push( h( 'p', { class: 'fsbo-an-range' }, money( a.low ) + ' – ' + money( a.high ) ) );
		} else {
			head.push( h( 'p', { class: 'fsbo-an-range fsbo-an-none' }, 'No value range for this home' ) );
		}
		var meta = [];
		if ( a.confidence ) {
			meta.push( h( 'span', null, a.confidence + ' confidence' ) );
		}
		if ( pillText ) {
			meta.push( h( 'span', { class: 'fsbo-speed-pill fsbo-speed-pill--' + a.speedLabel }, pillText ) );
		}
		if ( a.computedAt ) {
			meta.push( h( 'span', null, 'As of ' + a.computedAt ) );
		}
		// The full panel repeats the range and the details, so once it is showing the card keeps only its title.
		var body = open && state.an.html[ listing.id ] ? [ head[ 0 ] ] : head.concat( [ h( 'p', { class: 'fsbo-an-meta' }, meta ) ] );
		if ( ! open ) {
			body.push( h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', onclick: function () { toggleAnalysis( listing.id ); } }, 'See the full analysis' ) );
		} else {
			if ( state.an.loading[ listing.id ] ) {
				body.push( h( 'p', null, 'Loading…' ) );
			} else if ( state.an.html[ listing.id ] ) {
				var panel = h( 'div', { class: 'fsbo-an-panel' } );
				panel.innerHTML = state.an.html[ listing.id ];
				body.push( panel );
			}
			body.push( h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { toggleAnalysis( listing.id ); } }, 'Hide the full analysis' ) );
		}
		return h( 'div', { class: 'fsbo-card fsbo-an-card' }, body );
	}

	function toggleAnalysis( id ) {
		state.an.open[ id ] = ! state.an.open[ id ];
		if ( state.an.open[ id ] && ! state.an.html[ id ] ) {
			state.an.loading[ id ] = true;
			api( 'GET', 'my/listings/' + id + '/analysis' ).then( function ( data ) {
				state.an.html[ id ] = data.html;
			} ).catch( function ( error ) {
				state.an.open[ id ] = false;
				say( 'error', error.message );
			} ).then( function () {
				state.an.loading[ id ] = false;
				render();
			} );
		}
		render();
	}

	/* ---------- Your competition (0.35.0) ---------- */

	/** One card per listing whose ZIP is checked each week. Loads its numbers the first time it shows. */
	function competitionCards() {
		return state.listings.filter( function ( listing ) {
			return listing.competition;
		} ).map( competitionCard );
	}

	function loadCompetition( id ) {
		state.comp.loading[ id ] = true;
		api( 'GET', 'my/listings/' + id + '/competition' ).then( function ( data ) {
			state.comp.data[ id ] = data;
		} ).catch( function () {
			state.comp.error[ id ] = true;
		} ).then( function () {
			state.comp.loading[ id ] = false;
			render();
		} );
	}

	function setCompetitionEmail( id, on ) {
		api( 'POST', 'my/listings/' + id + '/competition', { email: on } ).then( function ( data ) {
			state.comp.data[ id ] = data;
			say( 'ok', on ? 'We\u2019ll email you each week when there\u2019s something new.' : 'Weekly competition emails are off.' );
			render();
		} ).catch( fail );
	}

	function competitionTrend( trend ) {
		var max = 1;
		trend.forEach( function ( w ) {
			max = Math.max( max, w.homes );
		} );
		return h( 'div', { class: 'fsbo-cp-trend', role: 'img', 'aria-label': 'Homes for sale each week, oldest first: ' + trend.map( function ( w ) { return w.homes; } ).join( ', ' ) }, trend.map( function ( w ) {
			return h( 'span', { class: 'fsbo-cp-col', title: w.week + ': ' + w.homes + ' for sale' }, [
				h( 'span', { class: 'fsbo-cp-bar', style: 'height:' + Math.max( 4, Math.round( w.homes / max * 100 ) ) + '%' } )
			] );
		} ) );
	}

	function competitionCard( listing ) {
		var id = listing.id;
		var d = state.comp.data[ id ];
		var body = [ h( 'h3', { class: 'fsbo-card-title' }, 'Your competition' ) ];
		if ( ! d && ! state.comp.loading[ id ] && ! state.comp.error[ id ] ) {
			loadCompetition( id );
		}
		if ( ! d ) {
			body.push( h( 'p', null, state.comp.error[ id ] ? 'Couldn\u2019t load this right now.' : 'Loading…' ) );
			return h( 'div', { class: 'fsbo-card fsbo-cp-card' }, body );
		}
		if ( ! d.checked ) {
			body.push( h( 'p', null, 'Each week we look at the other homes for sale in ' + d.zip + '. Your first report comes after the next weekly check.' ) );
		} else {
			var like = 'similar' === d.basis ? 'homes like yours' : 'homes';
			var head = d.total + ' ' + like + ' for sale in ' + d.zip + ' (checked ' + d.checkedAt + ').';
			var notes = [];
			if ( d.newThisWeek ) {
				notes.push( d.newThisWeek + ' new this week' );
			}
			if ( d.cutsThisWeek ) {
				notes.push( d.cutsThisWeek + ' cut ' + ( 1 === d.cutsThisWeek ? 'its price' : 'their prices' ) );
			}
			body.push( h( 'p', null, head + ( notes.length ? ' ' + notes.join( ', ' ) + '.' : '' ) ) );
			var stats = [];
			if ( null !== d.medianPrice ) {
				stats.push( h( 'span', null, 'Median asking ' + money( d.medianPrice ) ) );
			}
			if ( null !== d.medianDays ) {
				stats.push( h( 'span', null, 'Median ' + Math.round( d.medianDays ) + ' days listed' ) );
			}
			if ( d.byOwner ) {
				stats.push( h( 'span', null, d.byOwner + ' by owner' ) );
			}
			if ( stats.length ) {
				body.push( h( 'p', { class: 'fsbo-an-meta' }, stats ) );
			}
			if ( d.trend && d.trend.length > 1 ) {
				body.push( h( 'p', { class: 'fsbo-cp-label' }, 'Homes for sale in ' + d.zip + ', last ' + d.trend.length + ' weeks' ) );
				body.push( competitionTrend( d.trend ) );
			}
			if ( d.homes && d.homes.length ) {
				body.push( h( 'div', { class: 'fsbo-table-wrap' }, h( 'table', { class: 'fsbo-rp-table' }, [
					h( 'thead', null, h( 'tr', null, [ 'Beds', 'Baths', 'Sq ft', 'Asking', '$/sq ft', 'Days listed', '' ].map( function ( t ) { return h( 'th', { scope: 'col' }, t ); } ) ) ),
					h( 'tbody', null, d.homes.map( function ( r ) {
						var tags = [];
						if ( r.isNew ) {
							tags.push( 'New' );
						}
						if ( null !== r.cutPct ) {
							tags.push( 'Cut ' + r.cutPct + '%' );
						}
						if ( r.byOwner ) {
							tags.push( 'By owner' );
						}
						return h( 'tr', null, [
							h( 'td', null, null === r.beds ? '–' : String( r.beds ) ),
							h( 'td', null, null === r.baths ? '–' : String( r.baths ) ),
							h( 'td', null, null === r.sqft ? '–' : r.sqft.toLocaleString() ),
							h( 'td', null, money( r.price ) ),
							h( 'td', null, null === r.ppsf ? '–' : '$' + r.ppsf.toLocaleString() ),
							h( 'td', null, String( r.daysListed ) ),
							h( 'td', null, tags.join( ' · ' ) )
						] );
					} ) )
				] ) ) );
			}
			if ( 'zip' === d.basis ) {
				body.push( h( 'p', { class: 'fsbo-hint' }, 'Fewer than 3 homes like yours are for sale, so this shows every home for sale in ' + d.zip + '.' ) );
			}
			body.push( h( 'p', { class: 'fsbo-hint' }, 'Homes for sale with an agent or by owner, from a weekly check. Facts only, not pricing advice.' ) );
		}
		var box = h( 'input', { type: 'checkbox', checked: d.email ? 'checked' : null, onchange: function ( e ) { setCompetitionEmail( id, e.target.checked ); } } );
		box.checked = !! d.email;
		body.push( h( 'label', { class: 'fsbo-cp-email' }, [ box, ' Email me each week about new homes like mine and price cuts' ] ) );
		return h( 'div', { class: 'fsbo-card fsbo-cp-card' }, body );
	}

	/* ---------- Seller resources and news ---------- */

	function renderResources() {
		var wrap = h( 'div', { class: 'fsbo-dash-body' } );
		dashHead( wrap, 'resources', 'Seller resources', 'Guides, checklists and a calculator for selling your own home, start to finish.',
			cfg.resourcesUrl ? h( 'a', { class: 'fsbo-button fsbo-button-secondary', href: cfg.resourcesUrl }, 'All guides' ) : null );
		var local = cityResources();
		if ( local ) {
			wrap.appendChild( local );
		}
		var checklists = checklistCards();
		if ( checklists ) {
			wrap.appendChild( resourcesHeading( 'Checklists', 'Track what your sale needs, for your own home.' ) );
			wrap.appendChild( checklists );
		}
		wrap.appendChild( resourcesHeading( 'Net proceeds calculator', 'Estimate what you\u2019ll take home after the loan payoff, closing costs and transfer taxes.' ) );
		wrap.appendChild( proceedsCalculator() );
		// Guides sit below the calculator, and show only once guide pages are published.
		if ( cfg.resources && cfg.resources.length ) {
			wrap.appendChild( resourcesHeading( 'Guides', 'Plain-English guides for each step of a sale by owner.' ) );
			renderGuides( wrap );
		}
		return wrap;
	}

	/**
	 * "For homes in [City]": the Paperwork items that name the listing's city (presale reports, retrofit rules...),
	 * with the same checkboxes as the Paperwork tab, plus the city page on this site. Null without a listing city.
	 */
	function cityResources() {
		var listing = checkListing();
		var f = listing ? listing.fields || {} : {};
		if ( ! listing || ! hasPaperwork() || ! known( f.city ) ) {
			return null;
		}
		var city = String( f.city ).trim();
		var cs = checkState( 'paperwork' );
		var ready = cs.loaded === listing.id;
		var box = h( 'div', { class: 'fsbo-res-city' } );
		box.appendChild( resourcesHeading( 'For homes in ' + city, 'What ' + city + ' asks of home sellers, on top of the county and state paperwork.' ) );
		var own = state.listings.filter( function ( item ) {
			return false !== item.own;
		} );
		if ( own.length > 1 ) {
			var select = h( 'select', { id: 'fsbo-city-listing' } );
			own.forEach( function ( item ) {
				select.appendChild( h( 'option', { value: String( item.id ), selected: item.id === listing.id }, item.title || address( item ) || 'Untitled listing' ) );
			} );
			select.addEventListener( 'change', function () {
				state.checkId = parseInt( select.value, 10 );
				Object.keys( state.checks || {} ).forEach( function ( k ) {
					state.checks[ k ].loaded = null;
					state.checks[ k ].states = {};
				} );
				loadChecklist( 'paperwork' );
			} );
			box.appendChild( h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: 'fsbo-city-listing' }, 'For listing' ), select ] ) );
		}
		var list = h( 'ul', { class: 'fsbo-paper-list' } );
		var first = null;
		cfg.paperwork.sections.forEach( function ( section, si ) {
			section.items.forEach( function ( item, ii ) {
				if ( ! item.when || ! item.when.cities ) {
					return;
				}
				var fit = applies( item, listing );
				if ( 'no' === fit ) {
					return;
				}
				first = first || { section: section, index: si };
				// Same numbers as the Paperwork tab, so "1.3" means the same item on both pages.
				list.appendChild( renderPaperItem( 'paperwork', item, ready ? listing : null, fit, ( si + 1 ) + '.' + ( ii + 1 ) ) );
			} );
		} );
		if ( first ) {
			box.appendChild( h( 'section', { class: 'fsbo-paper-section fsbo-paperwork', style: paperColors( first.section, first.index ) }, list ) );
		} else {
			box.appendChild( h( 'p', { class: 'fsbo-notice' }, 'We don\u2019t have a ' + city + ' requirement on file. Many cities have their own presale rules, so check with the city\u2019s building department before you list.' ) );
		}
		box.appendChild( h( 'p', { class: 'fsbo-res-city-more' }, [
			h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { state.checkId = listing.id; go( 'paperwork' ); } }, 'Full Paperwork checklist \u2192' ),
			listing.city_url ? h( 'a', { href: listing.city_url }, 'Homes for sale in ' + city + ' \u2192' ) : null
		] ) );
		return box;
	}

	function resourcesHeading( title, sub ) {
		return h( 'div', { class: 'fsbo-res-head' }, [ h( 'h3', { class: 'fsbo-res-title' }, title ), sub ? h( 'p', { class: 'fsbo-res-sub' }, sub ) : null ] );
	}

	/** Cards for the checklist pages that have a guide loaded. Null when none do. */
	function checklistCards() {
		var cards = [];
		[
			[ 'paperwork', '\u2611', 'Forms, disclosures and reports, who provides each one, and where to find it.' ],
			[ 'services', '\u2692', 'The pros a sale can need, when to book them, and how to check a license.' ]
		].forEach( function ( def ) {
			if ( ! hasGuide( def[ 0 ] ) ) {
				return;
			}
			var count = cfg[ def[ 0 ] ].sections.reduce( function ( n, section ) {
				return n + section.items.length;
			}, 0 );
			cards.push( h( 'button', { type: 'button', class: 'fsbo-card fsbo-res-card', onclick: function () { go( def[ 0 ] ); } }, [
				h( 'span', { class: 'fsbo-res-icon', 'aria-hidden': 'true' }, def[ 1 ] ),
				h( 'strong', null, CHECKLISTS[ def[ 0 ] ].title ),
				h( 'span', null, def[ 2 ] ),
				h( 'span', { class: 'fsbo-res-meta' }, count + ' items \u2192' )
			] ) );
		} );
		return cards.length ? h( 'div', { class: 'fsbo-res-cards' }, cards ) : null;
	}

	function renderGuides( wrap ) {
		var topics = [];
		cfg.resources.forEach( function ( item ) {
			if ( item.topic && topics.indexOf( item.topic ) < 0 ) {
				topics.push( item.topic );
			}
		} );
		if ( topics.length && topics.indexOf( state.topic ) < 0 ) {
			state.topic = '';
		}
		if ( topics.length ) {
			var chips = h( 'div', { class: 'fsbo-chips', role: 'group', 'aria-label': 'Topic' } );
			[ '' ].concat( topics ).forEach( function ( topic ) {
				chips.appendChild( h( 'button', { type: 'button', class: 'fsbo-chip', 'aria-pressed': state.topic === topic ? 'true' : 'false', onclick: function () { state.topic = topic; render(); } }, topic || 'All' ) );
			} );
			wrap.appendChild( chips );
		}
		var grid = h( 'div', { class: 'fsbo-guides fsbo-guides-grid' } );
		cfg.resources.forEach( function ( item ) {
			if ( ! state.topic || item.topic === state.topic ) {
				var link = guideLink( item );
				link.className += ' fsbo-card';
				grid.appendChild( link );
			}
		} );
		wrap.appendChild( grid );
	}

	/* The net-proceeds calculator, built by assets/proceeds.js from the same tax lines as the shortcode. */
	function proceedsCalculator() {
		// Ticks the city's tax box for the chosen listing (0.24.0). The same form is kept across re-renders
		// (ticking a city item re-renders the page), so a seller's numbers aren't wiped; a new city gets a new form.
		var listing = checkListing();
		var city = listing && listing.fields && known( listing.fields.city ) ? String( listing.fields.city ) : '';
		if ( state.proceeds && state.proceeds.city === city ) {
			return state.proceeds.host;
		}
		var host = h( 'div', { class: 'fsbo-proceeds fsbo-proceeds-dash' } );
		if ( window.FSBOProceeds ) {
			var asking = listing && listing.fields && Number( listing.fields.price ) > 0 ? Number( listing.fields.price ) : 0;
			window.FSBOProceeds.mount( host, cfg.proceeds || { taxes: [] }, {
				city: city,
				price: asking,
				priceNote: asking ? 'Your asking price. Change it to try others.' : '',
				payoffKey: listing && listing.id ? listing.id : ''
			} );
		}
		state.proceeds = { city: city, host: host };
		return host;
	}

	// News sections, widest first. Colors match the site palette; the state and county names come from the
	// plugin settings (service area), and the cities are the ones the seller follows.
	var NEWS_SECTIONS = [
		{ scope: 'national', color: '#1f4e79', tint: '#eaf1f8', badge: 'US' },
		{ scope: 'state', color: '#2f6b4f', tint: '#eaf3ee' },
		{ scope: 'county', color: '#c2541f', tint: '#fbefe8' },
		{ scope: 'city', color: '#8a6a12', tint: '#f7f1e1' }
	];

	function initials( name ) {
		return String( name || '' ).replace( /\bcounty\b/i, '' ).trim().split( /\s+/ ).slice( 0, 2 ).map( function ( word ) {
			return word.charAt( 0 ).toUpperCase();
		} ).join( '' ) || '\u2022';
	}

	/** The cities whose news the seller sees: their own picks, else the cities of their listings. */
	function newsCities() {
		if ( Array.isArray( cfg.newsCities ) ) {
			return cfg.newsCities;
		}
		var out = [];
		state.listings.forEach( function ( item ) {
			var city = false !== item.own && item.fields && known( item.fields.city ) ? String( item.fields.city ) : '';
			if ( city && out.map( cityKey ).indexOf( cityKey( city ) ) < 0 ) {
				out.push( city );
			}
		} );
		// Only the site's own cities can have stories, and only those can be saved.
		if ( cfg.cities && cfg.cities.length ) {
			var site = cfg.cities.map( cityKey );
			out = out.filter( function ( name ) {
				return site.indexOf( cityKey( name ) ) > -1;
			} );
		}
		return out.slice( 0, cfg.maxNewsCities || 10 );
	}

	/** The followed cities a story is about. */
	function storyCities( item ) {
		var tagged = ( item.cities || [] ).map( cityKey );
		return newsCities().filter( function ( name ) {
			return tagged.indexOf( cityKey( name ) ) > -1;
		} );
	}

	function saveNewsCities( list, controls ) {
		controls.forEach( function ( el ) {
			el.disabled = true;
		} );
		api( 'POST', 'my/news-cities', { cities: list } ).then( function ( data ) {
			cfg.newsCities = data.cities || [];
			say( null, null );
			render();
			var add = document.getElementById( 'fsbo-news-add' );
			if ( add && 'news' === state.view ) {
				add.focus();
			}
		} ).catch( fail );
	}

	/** "Your cities": a chip to remove each followed city, and a dropdown to add one (cities with stories first). */
	function newsCityPicker( followed ) {
		var controls = [];
		var max = cfg.maxNewsCities || 10;
		var keys = followed.map( cityKey );
		var counts = {};
		( cfg.news || [] ).forEach( function ( item ) {
			if ( 'city' === item.scope ) {
				( item.cities || [] ).forEach( function ( name ) {
					counts[ cityKey( name ) ] = ( counts[ cityKey( name ) ] || 0 ) + 1;
				} );
			}
		} );
		var chips = followed.map( function ( name ) {
			var chip = h( 'button', { type: 'button', class: 'fsbo-chip fsbo-news-city', 'aria-label': 'Remove ' + name, onclick: function () {
				saveNewsCities( followed.filter( function ( other ) {
					return other !== name;
				} ), controls );
			} }, [ name, h( 'span', { class: 'fsbo-news-x', 'aria-hidden': 'true' }, '\u00d7' ) ] );
			controls.push( chip );
			return chip;
		} );
		var full = followed.length >= max;
		var select = h( 'select', { id: 'fsbo-news-add', disabled: full }, h( 'option', { value: '' }, full ? 'Remove a city to add another' : 'Choose a city\u2026' ) );
		var withNews = h( 'optgroup', { label: 'With stories now' } );
		var others = h( 'optgroup', { label: 'No stories yet' } );
		cfg.cities.forEach( function ( name ) {
			if ( keys.indexOf( cityKey( name ) ) < 0 ) {
				( counts[ cityKey( name ) ] ? withNews : others ).appendChild( h( 'option', { value: name }, name ) );
			}
		} );
		[ withNews, others ].forEach( function ( group ) {
			if ( group.children.length ) {
				select.appendChild( group );
			}
		} );
		// A button, not the dropdown's change event: arrowing through the list with a keyboard must not add cities.
		var add = h( 'button', { type: 'button', class: 'fsbo-button fsbo-button-secondary', disabled: full, onclick: function () {
			if ( select.value ) {
				saveNewsCities( followed.concat( select.value ), controls );
			} else {
				select.focus();
			}
		} }, 'Add' );
		controls.push( select, add );
		return h( 'div', { class: 'fsbo-news-cities' }, [
			chips.length ? h( 'div', { class: 'fsbo-chips', role: 'group', 'aria-label': 'Cities you follow' }, chips ) : null,
			h( 'div', { class: 'fsbo-news-add' }, [ h( 'label', { for: 'fsbo-news-add' }, 'Add a city' ), select, add ] )
		] );
	}

	function newsStory( item, cities ) {
		return h( 'article', { class: 'fsbo-news' }, [
			h( 'span', { class: 'fsbo-news-date' }, item.date + ( cities && cities.length ? ' \u00b7 ' + cities.join( ', ' ) : '' ) ),
			h( 'h3', null, h( 'a', { href: item.url }, item.title ) ),
			item.excerpt ? h( 'p', { class: 'fsbo-news-excerpt' }, item.excerpt ) : null,
			item.sellerNote ? h( 'div', { class: 'fsbo-news-note' }, [ h( 'b', null, 'If you\u2019re selling: ' ), item.sellerNote ] ) : null
		] );
	}

	function renderNews() {
		var wrap = h( 'div', { class: 'fsbo-dash-body fsbo-paperwork fsbo-newspage' } );
		dashHead( wrap, 'news', 'Real estate news', 'What\u2019s happening in housing, from the national picture to the cities you choose, and what it means if you\u2019re selling.',
			cfg.newsUrl ? h( 'a', { class: 'fsbo-button fsbo-button-secondary', href: cfg.newsUrl }, 'All news' ) : null );

		var names = cfg.newsScopes || {};
		var items = cfg.news || [];
		var followed = newsCities();
		var canPick = !! ( cfg.cities && cfg.cities.length );
		var stages = [];

		NEWS_SECTIONS.forEach( function ( def, si ) {
			var isCity = 'city' === def.scope;
			var title = isCity ? ( canPick || ! followed.length ? 'Your cities' : followed[ 0 ] ) : ( names[ def.scope ] || def.scope );
			var perCity = {};
			var stories = items.filter( function ( item ) {
				if ( ( item.scope || 'county' ) !== def.scope ) {
					return false;
				}
				if ( ! isCity ) {
					return true;
				}
				// Up to five for each followed city; a story about two of them shows once.
				var mine = storyCities( item ).filter( function ( name ) {
					perCity[ name ] = ( perCity[ name ] || 0 ) + 1;
					return perCity[ name ] <= 5;
				} );
				return mine.length > 0;
			} );
			if ( ! isCity ) {
				stories = stories.slice( 0, 5 );
			}
			var body = h( 'div', { class: 'fsbo-news-list', id: 'fsbo-news-' + def.scope } );
			if ( isCity && canPick ) {
				body.appendChild( newsCityPicker( followed ) );
			}
			stories.forEach( function ( item ) {
				body.appendChild( newsStory( item, isCity && followed.length > 1 ? storyCities( item ) : null ) );
			} );
			if ( isCity ) {
				var quiet = followed.filter( function ( name ) {
					return ! perCity[ name ];
				} );
				if ( ! followed.length ) {
					body.appendChild( h( 'p', { class: 'fsbo-empty' }, canPick ? 'Add a city to see its news here.' : 'Add your home\u2019s city to your listing to see news for it here.' ) );
				} else if ( quiet.length ) {
					body.appendChild( h( 'p', { class: 'fsbo-empty' }, 'No stories yet for ' + quiet.join( ', ' ) + '. They\u2019ll appear here as they\u2019re published.' ) );
				}
			} else if ( ! stories.length ) {
				body.appendChild( h( 'p', { class: 'fsbo-empty' }, 'No ' + title + ' stories yet. They\u2019ll appear here as they\u2019re published.' ) );
			}
			// Empty sections start folded, except the one with the city picker; the seller's own toggles are remembered.
			var folded = isFolded( 'news', def.scope, ! stories.length && ! ( isCity && canPick ) );
			body.hidden = folded;
			var band = h( 'div', { class: 'fsbo-paper-band' + ( folded ? ' fsbo-paper-folded' : '' ) }, [
				h( 'span', { class: 'fsbo-paper-num fsbo-news-badge', 'aria-hidden': 'true' }, def.badge || ( 'state' === def.scope && cfg.area && cfg.area.state ? cfg.area.state : initials( title ) ) ),
				h( 'div', { class: 'fsbo-paper-band-text' }, [
					h( 'h3', null, h( 'button', { type: 'button', class: 'fsbo-paper-toggle', 'aria-expanded': folded ? 'false' : 'true', 'aria-controls': body.id }, title ) )
				] ),
				h( 'span', { class: 'fsbo-paper-band-count' }, stories.length ? stories.length + ( 1 === stories.length ? ' story' : ' stories' ) : 'No stories yet' ),
				h( 'span', { class: 'fsbo-paper-chevron', 'aria-hidden': 'true' } )
			] );
			band.addEventListener( 'click', function ( event ) {
				if ( event.target.closest( 'a' ) ) {
					return;
				}
				foldMap( 'news' )[ def.scope ] = ! folded;
				saveFold( 'news' );
				render();
			} );
			stages.push( { scope: def.scope, node: h( 'section', { class: 'fsbo-paper-section', style: paperColors( { color: def.color, tint: def.tint }, si ) }, [ band, body ] ) } );
		} );

		var setAll = function ( fold ) {
			var map = foldMap( 'news' );
			stages.forEach( function ( stage ) {
				map[ stage.scope ] = fold;
			} );
			saveFold( 'news' );
			render();
		};
		wrap.appendChild( h( 'p', { class: 'fsbo-paper-foldall' }, [
			h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { setAll( false ); } }, 'Unfold all' ),
			h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { setAll( true ); } }, 'Fold all' )
		] ) );
		stages.forEach( function ( stage ) {
			wrap.appendChild( stage.node );
		} );
		return wrap;
	}

	/* ---------- Checklists: Paperwork and Pros to line up (links only; nothing is hosted here) ---------- */

	// Page wording per guide. A guide's own who_label / links_label override the card labels.
	var CHECKLISTS = {
		paperwork: {
			title: 'Paperwork',
			sub: 'Where to find each form, disclosure and report. Links only: we don’t host any paperwork.',
			states: [ 'done' ],
			who: 'Who provides it',
			links: 'Where to find it'
		},
		services: {
			title: 'Pros to line up',
			sub: 'The people a sale can need, when to book them, and how to check they’re licensed. We don’t recommend specific companies.',
			states: [ 'booked', 'done' ],
			who: 'When to book',
			links: 'Check a license'
		}
	};

	function hasGuide( key ) {
		var guide = cfg[ key ];
		return !! ( guide && guide.sections && guide.sections.length );
	}

	function hasPaperwork() {
		return hasGuide( 'paperwork' );
	}

	function hasServices() {
		return hasGuide( 'services' );
	}

	/** Per-guide progress for the chosen listing, plus which stages the seller folded. */
	function checkState( key ) {
		state.checks = state.checks || {};
		if ( ! state.checks[ key ] ) {
			state.checks[ key ] = { loaded: null, states: {}, fold: null };
		}
		return state.checks[ key ];
	}

	/** The listing the checklists are for: the one picked in the dropdown, else the seller's first. Shared by both pages. */
	function checkListing() {
		var own = state.listings.filter( function ( item ) {
			return false !== item.own;
		} );
		var chosen = own.filter( function ( item ) {
			return item.id === state.checkId;
		} )[ 0 ];
		return chosen || own[ 0 ] || null;
	}

	function loadChecklist( key ) {
		var cs = checkState( key );
		var listing = checkListing();
		if ( ! listing || cs.loaded === listing.id ) {
			render();
			return;
		}
		state.checkId = listing.id;
		api( 'GET', 'my/listings/' + listing.id + '/checklist/' + key ).then( function ( data ) {
			cs.states = data.states || {};
			cs.loaded = listing.id;
			render();
		} ).catch( fail );
	}

	function loadPaperwork() {
		loadChecklist( 'paperwork' );
	}

	function setItemState( key, listing, item, value, controls ) {
		controls.forEach( function ( el ) {
			el.disabled = true;
		} );
		api( 'POST', 'my/listings/' + listing.id + '/checklist/' + key, { item: item.id, state: value } ).then( function ( data ) {
			checkState( key ).states = data.states || {};
			// The states are this listing's, whichever page sent them.
			checkState( key ).loaded = listing.id;
			if ( 'paperwork' === key ) {
				// Keep Overview's city alerts in step without reloading the listings.
				listing.paperwork_done = Object.keys( data.states || {} );
			}
			render();
		} ).catch( function ( error ) {
			fail( error );
		} );
	}

	/* Folding: remembered per browser, keyed by stage title. A stage nobody has toggled starts folded once it's complete. */

	function foldMap( key ) {
		var cs = checkState( key );
		if ( ! cs.fold ) {
			cs.fold = {};
			try {
				cs.fold = JSON.parse( window.localStorage.getItem( 'fsbo-fold-' + key ) || '{}' ) || {};
			} catch ( e ) {
				cs.fold = {};
			}
		}
		return cs.fold;
	}

	function saveFold( key ) {
		try {
			window.localStorage.setItem( 'fsbo-fold-' + key, JSON.stringify( checkState( key ).fold ) );
		} catch ( e ) {}
	}

	function isFolded( key, title, complete ) {
		var map = foldMap( key );
		return Object.prototype.hasOwnProperty.call( map, title ) ? !! map[ title ] : complete;
	}

	/** A listing field the seller has actually entered (empty ints come back as null, '' or 0). */
	function known( value ) {
		return null !== value && undefined !== value && 0 !== value && '0' !== value && filled( value );
	}

	function cityKey( name ) {
		return String( name || '' ).trim().replace( /\s+/g, ' ' ).toLowerCase();
	}

	function featureKeys( listing ) {
		var list = listing && listing.fields && Array.isArray( listing.fields.features ) ? listing.fields.features : [];
		return list.map( cityKey );
	}

	/** 'yes', 'no', or 'maybe' (the listing doesn't say enough yet). Every condition must hold. */
	function applies( item, listing ) {
		var when = item.when || {};
		var f = listing ? listing.fields : {};
		var result = 'yes';
		function check( isKnown, ok ) {
			if ( ! isKnown ) {
				if ( 'yes' === result ) {
					result = 'maybe';
				}
			} else if ( ! ok ) {
				result = 'no';
			}
		}
		if ( when.built_before ) {
			check( known( f.year_built ), parseInt( f.year_built, 10 ) < when.built_before );
		}
		if ( undefined !== when.hoa ) {
			// Blank HOA dues mean no HOA once the seller has filled in the home's facts.
			var hoaKnown = known( f.hoa_monthly ) || known( f.property_type );
			check( hoaKnown, ( parseInt( f.hoa_monthly, 10 ) > 0 ) === when.hoa );
		}
		if ( when.property_types ) {
			check( known( f.property_type ), when.property_types.indexOf( f.property_type ) > -1 );
		}
		if ( when.cities ) {
			check( known( f.city ), when.cities.indexOf( cityKey( f.city ) ) > -1 );
		}
		if ( when.features ) {
			// No features ticked yet means we can't tell, not that the home has none.
			var have = featureKeys( listing );
			check( have.length > 0, when.features.some( function ( name ) {
				return have.indexOf( name ) > -1;
			} ) );
		}
		return result;
	}

	function whyText( item, listing ) {
		var when = item.when || {};
		var f = listing ? listing.fields : {};
		var parts = [];
		if ( when.built_before ) {
			parts.push( known( f.year_built ) ? 'built in ' + f.year_built : 'homes built before ' + when.built_before );
		}
		if ( true === when.hoa ) {
			parts.push( 'homes in an HOA' );
		}
		if ( when.cities ) {
			parts.push( known( f.city ) ? 'in ' + f.city : 'some cities only' );
		}
		if ( when.features ) {
			parts.push( 'homes with ' + when.features.join( ' or ' ) );
		}
		return parts.join( ', ' );
	}

	/** A stage's colors: the guide's own, else a default palette by position. Set as CSS variables. */
	var PAPER_PALETTE = [ [ '#1f4e79', '#eaf1f8' ], [ '#c2541f', '#fbefe8' ], [ '#2f6b4f', '#eaf3ee' ], [ '#8a6a12', '#f7f1e1' ], [ '#6b4a8a', '#f1ecf6' ] ];

	function paperColors( section, index ) {
		var fallback = PAPER_PALETTE[ index % PAPER_PALETTE.length ];
		var color = section.color || fallback[ 0 ];
		var tint = section.tint || ( section.color ? 'color-mix(in srgb, ' + section.color + ' 10%, #fff)' : fallback[ 1 ] );
		return '--pc:' + color + ';--pt:' + tint;
	}

	/** Paperwork: one checkbox. Pros: Not yet / Booked / Done. */
	function stateControl( key, listing, item ) {
		var current = checkState( key ).states[ item.id ] || '';
		var id = 'fsbo-' + key + '-' + item.id;
		if ( 1 === CHECKLISTS[ key ].states.length ) {
			var box = h( 'input', { type: 'checkbox', id: id, checked: 'done' === current } );
			box.addEventListener( 'change', function () {
				setItemState( key, listing, item, box.checked ? 'done' : '', [ box ] );
			} );
			return { box: box, id: id };
		}
		var choices = [ [ '', 'Not yet' ], [ 'booked', 'Booked' ], [ 'done', 'Done' ] ];
		var buttons = [];
		var group = h( 'div', { class: 'fsbo-paper-states', role: 'group', 'aria-label': 'Status for ' + item.title } );
		choices.forEach( function ( choice ) {
			var button = h( 'button', { type: 'button', class: 'fsbo-paper-state fsbo-paper-state-' + ( choice[ 0 ] || 'none' ), 'aria-pressed': current === choice[ 0 ] ? 'true' : 'false' }, choice[ 1 ] );
			button.addEventListener( 'click', function () {
				if ( current !== choice[ 0 ] ) {
					setItemState( key, listing, item, choice[ 0 ], buttons );
				}
			} );
			buttons.push( button );
			group.appendChild( button );
		} );
		return { group: group };
	}

	function renderPaperItem( key, item, listing, fit, num ) {
		var current = checkState( key ).states[ item.id ] || '';
		var guide = cfg[ key ];
		var title = [ h( 'span', { class: 'fsbo-paper-idx' }, num ), h( 'span', { class: 'fsbo-paper-name' }, item.title ) ];
		var head;
		var group = null;
		if ( listing ) {
			var control = stateControl( key, listing, item );
			if ( control.box ) {
				head = h( 'label', { class: 'fsbo-paper-title', for: control.id }, [ control.box ].concat( title ) );
			} else {
				head = h( 'p', { class: 'fsbo-paper-title' }, title );
				group = control.group;
			}
		} else {
			head = h( 'p', { class: 'fsbo-paper-title' }, title );
		}
		var why = whyText( item, listing );
		var meta = [];
		if ( item.who ) {
			meta.push( h( 'div', null, [ h( 'p', { class: 'fsbo-paper-label' }, guide.who_label || CHECKLISTS[ key ].who ), h( 'p', null, item.who ) ] ) );
		}
		if ( item.links.length ) {
			meta.push( h( 'div', null, [
				h( 'p', { class: 'fsbo-paper-label' }, guide.links_label || CHECKLISTS[ key ].links ),
				h( 'ul', { class: 'fsbo-paper-links' }, item.links.map( function ( link ) {
					return h( 'li', null, [ h( 'a', { href: link.url, target: '_blank', rel: 'noopener noreferrer external' }, link.label ), h( 'span', { class: 'fsbo-sr' }, ' (opens a new tab)' ) ] );
				} ) )
			] ) );
		}
		return h( 'li', { class: 'fsbo-paper-item' + ( 'done' === current ? ' fsbo-paper-done' : '' ) + ( 'booked' === current ? ' fsbo-paper-booked' : '' ) }, [
			group ? h( 'div', { class: 'fsbo-paper-head' }, [ head, group ] ) : head,
			why ? h( 'p', { class: 'fsbo-paper-tag' }, ( 'maybe' === fit ? 'May apply: ' : 'Applies: ' ) + why ) : null,
			item.text ? h( 'p', { class: 'fsbo-paper-text' }, item.text ) : null,
			meta.length ? h( 'div', { class: 'fsbo-paper-meta' }, meta ) : null
		] );
	}

	function countText( done, booked, total, twoStates ) {
		if ( total && done === total ) {
			return 'All ' + total + ' done';
		}
		return done + ' of ' + total + ' done' + ( twoStates && booked ? ' · ' + booked + ' booked' : '' );
	}

	function renderPaperwork() {
		return renderChecklist( 'paperwork' );
	}

	function renderChecklist( key ) {
		var guide = cfg[ key ];
		var meta = CHECKLISTS[ key ];
		var twoStates = meta.states.length > 1;
		var cs = checkState( key );
		var wrap = h( 'div', { class: 'fsbo-dash-body fsbo-paperwork fsbo-checklist-' + key } );
		var own = state.listings.filter( function ( item ) {
			return false !== item.own;
		} );
		var listing = checkListing();
		var ready = listing && cs.loaded === listing.id;

		dashHead( wrap, key, meta.title, meta.sub );
		if ( guide.intro ) {
			wrap.appendChild( h( 'p', null, guide.intro ) );
		}
		if ( guide.article && guide.article.url ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-paper-article' }, h( 'a', { href: guide.article.url }, guide.article.label + ' →' ) ) );
		}

		if ( own.length > 1 ) {
			var select = h( 'select', { id: 'fsbo-' + key + '-listing' } );
			own.forEach( function ( item ) {
				select.appendChild( h( 'option', { value: String( item.id ), selected: listing && item.id === listing.id }, item.title || address( item ) || 'Untitled listing' ) );
			} );
			select.addEventListener( 'change', function () {
				state.checkId = parseInt( select.value, 10 );
				Object.keys( state.checks || {} ).forEach( function ( k ) {
					state.checks[ k ].loaded = null;
					state.checks[ k ].states = {};
				} );
				loadChecklist( key );
			} );
			wrap.appendChild( h( 'p', { class: 'fsbo-field' }, [ h( 'label', { for: 'fsbo-' + key + '-listing' }, 'Checklist for' ), select ] ) );
		} else if ( ! listing ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-notice' }, 'Start a listing to keep track and see which items apply to your home. Until then, here is the full list.' ) );
		}

		var total = 0;
		var doneCount = 0;
		var bookedCount = 0;
		var skipped = [];
		var stages = [];
		guide.sections.forEach( function ( section, si ) {
			var list = h( 'ul', { class: 'fsbo-paper-list', id: 'fsbo-' + key + '-stage-' + si } );
			var secTotal = 0;
			var secDone = 0;
			var secBooked = 0;
			section.items.forEach( function ( item, ii ) {
				var fit = applies( item, listing );
				if ( 'no' === fit ) {
					skipped.push( item );
					return;
				}
				var st = cs.states[ item.id ] || '';
				total++;
				secTotal++;
				if ( 'done' === st ) {
					doneCount++;
					secDone++;
				} else if ( 'booked' === st ) {
					bookedCount++;
					secBooked++;
				}
				// Numbers follow the guide (and the article), so a skipped item leaves a gap rather than renumbering.
				list.appendChild( renderPaperItem( key, item, ready ? listing : null, fit, ( si + 1 ) + '.' + ( ii + 1 ) ) );
			} );
			if ( ! list.children.length ) {
				return;
			}
			var complete = ready && secDone === secTotal;
			var folded = isFolded( key, section.title, complete );
			list.hidden = folded;
			var band = h( 'div', { class: 'fsbo-paper-band' + ( folded ? ' fsbo-paper-folded' : '' ) }, [
				h( 'span', { class: 'fsbo-paper-num', 'aria-hidden': 'true' }, String( si + 1 ) ),
				h( 'div', { class: 'fsbo-paper-band-text' }, [
					h( 'h3', null, h( 'button', { type: 'button', class: 'fsbo-paper-toggle', 'aria-expanded': folded ? 'false' : 'true', 'aria-controls': list.id }, section.title ) ),
					section.summary ? h( 'p', null, section.summary ) : null
				] ),
				ready ? h( 'div', { class: 'fsbo-paper-band-progress' + ( complete ? ' fsbo-paper-band-complete' : '' ) }, [
					h( 'span', null, countText( secDone, secBooked, secTotal, twoStates ) ),
					h( 'progress', { max: String( secTotal ), value: String( secDone ), 'aria-label': section.title + ': ' + secDone + ' of ' + secTotal + ' done' } )
				] ) : h( 'span', { class: 'fsbo-paper-band-count' }, secTotal + ( 1 === secTotal ? ' item' : ' items' ) ),
				h( 'span', { class: 'fsbo-paper-chevron', 'aria-hidden': 'true' } )
			] );
			// The whole band folds; the heading's button is the keyboard and screen-reader control (its click bubbles here).
			band.addEventListener( 'click', function ( event ) {
				if ( event.target.closest( 'a' ) ) {
					return;
				}
				foldMap( key )[ section.title ] = ! folded;
				saveFold( key );
				render();
			} );
			stages.push( { title: section.title, node: h( 'section', { class: 'fsbo-paper-section', style: paperColors( section, si ) }, [ band, list ] ) } );
		} );

		if ( ready ) {
			wrap.appendChild( h( 'div', { class: 'fsbo-paper-progress' }, [
				h( 'strong', null, countText( doneCount, bookedCount, total, twoStates ) ),
				h( 'progress', { max: String( total || 1 ), value: String( doneCount ), 'aria-label': doneCount + ' of ' + total + ' done' } ),
				h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { window.print(); } }, 'Print this checklist' )
			] ) );
		} else if ( listing ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-hint' }, 'Loading your checklist…' ) );
		}

		if ( stages.length > 1 ) {
			var setAll = function ( fold ) {
				var map = foldMap( key );
				stages.forEach( function ( stage ) {
					map[ stage.title ] = fold;
				} );
				saveFold( key );
				render();
			};
			wrap.appendChild( h( 'p', { class: 'fsbo-paper-foldall' }, [
				h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { setAll( false ); } }, 'Unfold all' ),
				h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { setAll( true ); } }, 'Fold all' )
			] ) );
		}

		stages.forEach( function ( stage ) {
			wrap.appendChild( stage.node );
		} );

		if ( skipped.length ) {
			wrap.appendChild( h( 'details', { class: 'fsbo-paper-skipped' }, [
				h( 'summary', null, 'Doesn’t apply to this home (' + skipped.length + ')' ),
				h( 'ul', null, skipped.map( function ( item ) {
					return h( 'li', null, item.title );
				} ) )
			] ) );
		}

		if ( guide.disclaimer ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-hint fsbo-paper-disclaimer' }, guide.disclaimer ) );
		}
		return wrap;
	}

	/* ---------- Inbox ---------- */

	function loadInbox() {
		return api( 'GET', 'my/messages' ).then( function ( data ) {
			state.threads = data.threads;
			state.unread = data.unread_total;
			if ( ! state.editing ) {
				render();
			}
		} ).catch( fail );
	}

	function renderInbox() {
		var wrap = h( 'div', { class: 'fsbo-dash-body' } );
		dashHead( wrap, 'inbox', 'Inbox', 'Buyers message you through the site. Your email and phone stay private.' );
		if ( ! state.threads.length ) {
			wrap.appendChild( h( 'p', { class: 'fsbo-empty' }, 'No messages yet. Buyers write to you from your listing page; replies arrive here and by email.' ) );
			wrap.appendChild( scamNote() );
			return wrap;
		}
		var list = h( 'ul', { class: 'fsbo-thread-list' } );
		state.threads.forEach( function ( thread ) {
			list.appendChild( h( 'li', null, h( 'button', { type: 'button', class: 'fsbo-thread-item' + ( thread.unread ? ' is-unread' : '' ), onclick: function () { openThread( thread.id ); } }, [
				h( 'strong', null, thread.buyer_name ),
				h( 'span', { class: 'fsbo-row-address' }, thread.listing_address ),
				h( 'span', { class: 'fsbo-preview' }, thread.preview ),
				thread.unread ? h( 'span', { class: 'fsbo-unread' }, String( thread.unread ) ) : null
			] ) ) );
		} );
		wrap.appendChild( list );
		wrap.appendChild( scamNote() );
		return wrap;
	}

	/* The safety note under the inbox. The link shows only when the scam guide page exists. */
	function scamNote() {
		return h( 'p', { class: 'fsbo-callout' }, [
			'Never send deposits, wire details or ID through messages. Money moves only through escrow.',
			cfg.scamGuideUrl ? ' ' : null,
			cfg.scamGuideUrl ? h( 'a', { href: cfg.scamGuideUrl }, 'How to spot a scam buyer' ) : null
		] );
	}

	function openThread( id ) {
		api( 'GET', 'my/messages/' + id ).then( function ( data ) {
			state.thread = data;
			state.threads = state.threads.map( function ( thread ) {
				if ( thread.id === id ) {
					thread.unread = 0;
				}
				return thread;
			} );
			state.unread = state.threads.reduce( function ( sum, thread ) {
				return sum + thread.unread;
			}, 0 );
			render();
		} ).catch( fail );
	}

	function renderThread() {
		var data = state.thread;
		var wrap = h( 'div', { class: 'fsbo-dash-body fsbo-thread' } );
		wrap.appendChild( h( 'p', null, h( 'button', { type: 'button', class: 'fsbo-linkbutton', onclick: function () { state.thread = null; loadInbox(); } }, '← Back to inbox' ) ) );
		wrap.appendChild( h( 'h2', { class: 'fsbo-box-title' }, data.thread.buyer_name + ' · ' + data.thread.listing_address ) );
		wrap.appendChild( h( 'p', { class: 'fsbo-hint' }, 'Contact details stay private. Reply here and the buyer gets your answer by email.' ) );

		var log = h( 'ol', { class: 'fsbo-messages' } );
		data.messages.forEach( function ( message ) {
			var when = new Date( message.created_ts * 1000 ).toLocaleString( 'en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' } );
			log.appendChild( h( 'li', { class: 'fsbo-message fsbo-message-' + message.sender }, [
				h( 'span', { class: 'fsbo-message-who' }, 'seller' === message.sender ? 'You' : data.thread.buyer_name ),
				' ',
				h( 'time', null, when ),
				h( 'div', { class: 'fsbo-message-body fsbo-pre' }, message.body )
			] ) );
		} );
		wrap.appendChild( log );

		var body = h( 'textarea', { id: 'fsbo-reply-body', rows: 4, maxlength: 2000, required: true } );
		var status = h( 'p', { class: 'fsbo-form-status', role: 'status', 'aria-live': 'polite' } );
		var form = h( 'form', { class: 'fsbo-form' }, [
			h( 'p', null, [ h( 'label', { for: 'fsbo-reply-body' }, 'Your reply' ), body ] ),
			h( 'p', null, h( 'button', { type: 'submit', class: 'fsbo-button' }, 'Send reply' ) ),
			status
		] );
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			api( 'POST', 'my/messages/' + data.thread.id + '/reply', { body: body.value } ).then( function ( updated ) {
				state.thread = updated;
				render();
			} ).catch( function ( error ) {
				status.textContent = error.message;
				status.className = 'fsbo-form-status fsbo-notice-error';
			} );
		} );
		wrap.appendChild( form );
		return wrap;
	}

	/* ---------- Start ---------- */

	render();
	// ?listing=ID opens that listing in the builder (sellers: their own; moderators: any).
	var wanted = parseInt( new URLSearchParams( window.location.search ).get( 'listing' ) || '', 10 );
	if ( wanted ) {
		state.started = true;
		api( 'GET', 'my/listings/' + wanted ).then( function ( listing ) {
			replaceListing( listing );
			openEditor( listing.id );
		} ).catch( fail );
	}
	loadListings().then( function () {
		openAgentFromLink();
		if ( 'paperwork' === state.view || 'services' === state.view ) {
			loadChecklist( state.view );
		} else if ( 'resources' === state.view && hasPaperwork() ) {
			loadChecklist( 'paperwork' );
		}
	} );
	api( 'GET', 'my/messages' ).then( function ( data ) {
		state.threads = data.threads;
		state.unread = data.unread_total;
		if ( ! state.editing ) {
			render();
		}
	} ).catch( function () {} );
}() );
