/* Symelo Backups and Migration admin. No dependencies. Everything works without JS too. */
( function () {
	'use strict';

	var config = window.symeloBackups || {};
	var i18n = config.i18n || {};

	document.documentElement.classList.add( 'symelo-js' );

	document.addEventListener( 'DOMContentLoaded', function () {
		tabs();
		copyButtons();
		confirmations();
		reveal();
		conditionalFields();
		destinationPicker();
		fillButtons();
		ranges();
		passwordMatch();
		menus();
		logViewer();
		jobProgress();
		importsScan();
		remoteSites();
		uploader();
		pullForm();
		getLink();
	} );

	/*
	 * Helpers
	 */

	// POST to admin-ajax.php; resolves with response.data, rejects with an Error.
	function post( action, data ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', config.nonce || '' );
		Object.keys( data || {} ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return null;
			} );
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( ( json && json.data && json.data.message ) || i18n.failed );
			}
			return json.data;
		} );
	}

	function modifiedClick( event ) {
		return event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey;
	}

	function size( bytes ) {
		var units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		var value = Number( bytes ) || 0;
		var unit = 0;
		while ( value >= 1024 && unit < units.length - 1 ) {
			value /= 1024;
			unit++;
		}
		return ( unit === 0 ? value : value.toFixed( value >= 100 ? 0 : 1 ) ) + ' ' + units[ unit ];
	}

	function element( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined ) {
			node.textContent = text;
		}
		return node;
	}

	// Whether a URL points to this site (the restorer lives in wp-content).
	function sameSite( url ) {
		try {
			var parsed = new URL( url, window.location.href );
			var origin = parsed.origin.toLowerCase();
			return ( parsed.protocol === 'https:' || parsed.protocol === 'http:' ) &&
				( origin === window.location.origin.toLowerCase() || ( config.origins || [] ).indexOf( origin ) !== -1 );
		} catch ( e ) {
			return false;
		}
	}

	function pageUrl( params, hash ) {
		var url = new URL( window.location.href );
		[ 'job', 'restore', 'import', 'log', 'schedule', 'destination' ].forEach( function ( key ) {
			url.searchParams.delete( key );
		} );
		Object.keys( params ).forEach( function ( key ) {
			url.searchParams.set( key, params[ key ] );
		} );
		url.hash = hash || '';
		return url.toString();
	}

	/*
	 * Tabs switch in place, without reloading the page.
	 */
	function tabs() {
		var panels = document.querySelectorAll( '.symelo-panel' );
		if ( ! panels.length ) {
			return;
		}

		function show( tab, url ) {
			var panel = document.querySelector( '.symelo-panel[data-panel="' + tab + '"]' );
			if ( ! panel ) {
				return false;
			}
			panels.forEach( function ( p ) {
				p.hidden = p !== panel;
			} );
			document.querySelectorAll( '.symelo-tabs a[data-tab]' ).forEach( function ( link ) {
				var active = link.getAttribute( 'data-tab' ) === tab;
				link.classList.toggle( 'nav-tab-active', active );
				if ( active ) {
					link.setAttribute( 'aria-current', 'page' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			} );
			if ( url && window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', url );
			}
			return true;
		}

		document.addEventListener( 'click', function ( event ) {
			if ( modifiedClick( event ) ) {
				return;
			}
			var link = event.target.closest( '.symelo-tabs a[data-tab], a[data-tab-link]' );
			if ( ! link ) {
				return;
			}
			var tab = link.getAttribute( 'data-tab' ) || link.getAttribute( 'data-tab-link' );
			if ( show( tab, link.href ) ) {
				event.preventDefault();
				var target = link.hash ? document.getElementById( link.hash.slice( 1 ) ) : null;
				if ( target ) {
					target.scrollIntoView( { block: 'start' } );
				} else {
					window.scrollTo( 0, 0 );
				}
			}
		} );
	}

	/*
	 * Copy buttons: data-copy="#input".
	 */
	function copyButtons() {
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-copy]' );
			if ( ! button ) {
				return;
			}
			var input = document.querySelector( button.getAttribute( 'data-copy' ) );
			if ( ! input ) {
				return;
			}
			input.focus();
			input.select();
			var label = button.getAttribute( 'data-label' ) || button.textContent;
			button.setAttribute( 'data-label', label );

			function done() {
				button.textContent = i18n.copied || 'Copied';
				window.setTimeout( function () {
					button.textContent = label;
				}, 1500 );
			}
			function fallback() {
				try {
					document.execCommand( 'copy' );
					done();
				} catch ( e ) {
					// The text stays selected for copying by hand.
				}
			}

			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( input.value ).then( done, fallback );
			} else {
				fallback();
			}
		} );
	}

	/*
	 * Ask before destructive actions (forms, buttons and links with
	 * data-confirm), and stop double submits.
	 */
	function confirmations() {
		document.addEventListener( 'click', function ( event ) {
			var item = event.target.closest( 'a[data-confirm], button[data-confirm]' );
			if ( item && ! window.confirm( item.getAttribute( 'data-confirm' ) || i18n.confirm ) ) {
				event.preventDefault();
			}
		} );

		document.addEventListener( 'submit', function ( event ) {
			var form = event.target;
			if ( ! form.closest || ! form.closest( '.symelo-wrap' ) ) {
				return;
			}
			if ( form.hasAttribute( 'data-confirm' ) && ! window.confirm( form.getAttribute( 'data-confirm' ) || i18n.confirm ) ) {
				event.preventDefault();
				return;
			}
			window.setTimeout( function () {
				if ( event.defaultPrevented ) {
					return;
				}
				form.querySelectorAll( 'button[type="submit"]' ).forEach( function ( button ) {
					button.disabled = true;
					button.classList.add( 'is-busy' );
					// A download keeps this page open: the button works again shortly.
					if ( form.classList.contains( 'symelo-download-form' ) ) {
						window.setTimeout( function () {
							button.disabled = false;
							button.classList.remove( 'is-busy' );
						}, 4000 );
					}
				} );
			}, 0 );
		} );

		// Coming back with the browser's back button: enable the buttons again.
		window.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted ) {
				document.querySelectorAll( '.symelo-wrap button.is-busy' ).forEach( function ( button ) {
					button.disabled = false;
					button.classList.remove( 'is-busy' );
				} );
			}
		} );
	}

	/*
	 * "Add schedule" / "Add destination": show the form in place.
	 */
	function reveal() {
		document.addEventListener( 'click', function ( event ) {
			if ( modifiedClick( event ) ) {
				return;
			}
			var link = event.target.closest( '[data-reveal]' );
			if ( ! link ) {
				return;
			}
			var target = document.querySelector( link.getAttribute( 'data-reveal' ) );
			if ( ! target ) {
				return;
			}
			event.preventDefault();
			target.hidden = false;
			( link.closest( 'p' ) || link ).hidden = true;
			target.scrollIntoView( { block: 'start', behavior: 'smooth' } );
		} );
	}

	/*
	 * Rows with data-show-if='{"key": value}' are shown only when every
	 * condition holds. Values come from the [data-key] holders in the same
	 * .symelo-show-scope; an array means "any of".
	 */
	function conditionalFields() {
		function value( scope, key ) {
			var holder = scope.querySelector( '[data-key="' + key + '"]' );
			if ( ! holder ) {
				return null;
			}
			var radios = holder.querySelectorAll( 'input[type="radio"]' );
			if ( radios.length ) {
				for ( var i = 0; i < radios.length; i++ ) {
					if ( radios[ i ].checked ) {
						return radios[ i ].value;
					}
				}
				return '';
			}
			var input = holder.querySelector( 'select, textarea, input:not([type="hidden"])' );
			if ( ! input ) {
				return null;
			}
			return input.type === 'checkbox' ? input.checked : input.value;
		}

		function matches( expected, actual ) {
			if ( Array.isArray( expected ) ) {
				return expected.some( function ( option ) {
					return matches( option, actual );
				} );
			}
			if ( typeof expected === 'boolean' ) {
				return typeof actual === 'boolean' ? actual === expected : ( actual === '1' ) === expected;
			}
			return String( actual ) === String( expected );
		}

		document.querySelectorAll( '.symelo-show-scope' ).forEach( function ( scope ) {
			var rows = scope.querySelectorAll( '[data-show-if]' );
			if ( ! rows.length ) {
				return;
			}

			function update() {
				rows.forEach( function ( row ) {
					var conditions;
					try {
						conditions = JSON.parse( row.getAttribute( 'data-show-if' ) ) || {};
					} catch ( e ) {
						return;
					}
					var visible = Object.keys( conditions ).every( function ( key ) {
						return matches( conditions[ key ], value( scope, key ) );
					} );
					row.classList.toggle( 'is-hidden', ! visible );
				} );
			}

			scope.addEventListener( 'change', update );
			update();
		} );
	}

	/*
	 * Destination picker: highlight the chosen tile and show only its
	 * settings. Fields of the other types are disabled, so only the chosen
	 * type's values are sent.
	 */
	function destinationPicker() {
		document.querySelectorAll( '.symelo-destination-form' ).forEach( function ( form ) {
			var radios = form.querySelectorAll( '.symelo-picker input[type="radio"]' );
			if ( ! radios.length ) {
				return;
			}

			function update( scroll ) {
				var selected = form.querySelector( '.symelo-picker input[type="radio"]:checked' );
				var type = selected ? selected.value : '';
				var activeCard = null;

				radios.forEach( function ( radio ) {
					radio.closest( '.symelo-tile' ).classList.toggle( 'is-selected', radio.checked );
				} );
				form.querySelectorAll( '.symelo-type-settings' ).forEach( function ( card ) {
					var active = card.getAttribute( 'data-type' ) === type;
					card.classList.toggle( 'is-active', active );
					card.querySelectorAll( 'input, select, textarea' ).forEach( function ( field ) {
						field.disabled = ! active;
					} );
					if ( active ) {
						activeCard = card;
					}
				} );
				form.classList.toggle( 'has-type', !! type );

				if ( scroll && activeCard ) {
					activeCard.scrollIntoView( { block: 'nearest', behavior: 'smooth' } );
				}
			}

			radios.forEach( function ( radio ) {
				radio.addEventListener( 'change', function () {
					update( true );
				} );
			} );
			update( false );
		} );
	}

	/*
	 * "Use the defaults" for the exclusions.
	 */
	function fillButtons() {
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-fill]' );
			if ( ! button ) {
				return;
			}
			var target = document.querySelector( button.getAttribute( 'data-fill' ) );
			if ( target ) {
				target.value = button.getAttribute( 'data-value' ) || '';
				target.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				target.focus();
			}
		} );
	}

	function ranges() {
		document.querySelectorAll( 'input[type="range"][data-output]' ).forEach( function ( range ) {
			var output = document.querySelector( range.getAttribute( 'data-output' ) );
			range.addEventListener( 'input', function () {
				if ( output ) {
					output.textContent = range.value;
				}
			} );
		} );
	}

	/*
	 * Encryption password and its repetition must match.
	 */
	function passwordMatch() {
		document.querySelectorAll( '.symelo-password-pair' ).forEach( function ( pair ) {
			var inputs = pair.querySelectorAll( 'input[type="password"]' );
			var message = pair.parentNode.querySelector( '.symelo-password-mismatch' );
			if ( inputs.length !== 2 ) {
				return;
			}
			function check() {
				var mismatch = inputs[ 0 ].value !== inputs[ 1 ].value && ( inputs[ 0 ].value !== '' || inputs[ 1 ].value !== '' );
				inputs[ 1 ].setCustomValidity( mismatch ? ( i18n.mismatch || 'Mismatch' ) : '' );
				if ( message ) {
					message.textContent = mismatch && inputs[ 1 ].value !== '' ? i18n.mismatch : '';
					message.hidden = ! message.textContent;
				}
			}
			inputs[ 0 ].addEventListener( 'input', check );
			inputs[ 1 ].addEventListener( 'input', check );
		} );
	}

	/*
	 * Row menus (Download, Delete): one open at a time; Escape or a click
	 * elsewhere closes them.
	 */
	function menus() {
		function closeAll( except ) {
			document.querySelectorAll( '.symelo-menu[open]' ).forEach( function ( menu ) {
				if ( menu !== except ) {
					menu.removeAttribute( 'open' );
				}
			} );
		}
		document.addEventListener( 'toggle', function ( event ) {
			if ( event.target.classList && event.target.classList.contains( 'symelo-menu' ) && event.target.open ) {
				closeAll( event.target );
			}
		}, true );
		document.addEventListener( 'click', function ( event ) {
			if ( ! event.target.closest( '.symelo-menu' ) ) {
				closeAll( null );
			}
		} );
		document.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' ) {
				closeAll( null );
			}
		} );
	}

	/*
	 * Logs open in place.
	 */
	function logViewer() {
		var box = document.getElementById( 'symelo-log' );
		if ( ! box ) {
			return;
		}
		var title = box.querySelector( '.symelo-log__title' );
		var text = box.querySelector( '.symelo-log__text' );
		var missing = box.querySelector( '.symelo-log__missing' );

		function open( id ) {
			box.hidden = false;
			if ( missing ) {
				missing.hidden = true;
			}
			text.hidden = false;
			text.textContent = i18n.loading;
			box.scrollIntoView( { block: 'start', behavior: 'smooth' } );

			post( 'symelo_backups_job_log', { job: id } ).then( function ( data ) {
				title.textContent = data.title;
				text.textContent = data.log || i18n.logEmpty;
				text.scrollTop = text.scrollHeight;
			} ).catch( function ( error ) {
				text.textContent = error.message;
			} );
		}

		document.addEventListener( 'click', function ( event ) {
			if ( modifiedClick( event ) ) {
				return;
			}
			var link = event.target.closest( 'a[data-log]' );
			if ( link ) {
				event.preventDefault();
				open( link.getAttribute( 'data-log' ) );
				return;
			}
			if ( event.target.closest( '.symelo-log__close' ) ) {
				event.preventDefault();
				box.hidden = true;
			}
		} );
	}

	/*
	 * Live progress of the current job. Each poll may also run a short work
	 * slice on the server, which keeps jobs moving where background requests
	 * are blocked. Polls back off when the site can't be reached. When a
	 * restore or import is ready, the browser continues to the restorer;
	 * other jobs reload the page once to show the result.
	 *
	 * A domain change ends this page's login when the site switches to its
	 * new address. The page asks for a status token on its first poll and,
	 * when polls stop working, reads the progress from the cookie-free
	 * status route with it. When the change is done (or the login ended
	 * after the switch began), it shows "The domain change is complete" with
	 * a button to the new admin, and never leaves this address by itself.
	 */
	function jobProgress() {
		// A restore that got ready before this page loaded continues at once.
		var ready = document.querySelector( '.symelo-job-result a[data-autostart]' );
		if ( ready && sameSite( ready.href ) ) {
			window.location.assign( ready.href );
			return;
		}

		var card = document.querySelector( '.symelo-job[data-job]' );
		if ( ! card ) {
			return;
		}

		var id = card.getAttribute( 'data-job' );
		var bar = card.querySelector( '.symelo-progress__bar' );
		var meter = card.querySelector( '.symelo-progress' );
		var percent = card.querySelector( '.symelo-job__percent' );
		var text = card.querySelector( '.symelo-job__text' );
		var status = card.querySelector( '.symelo-job__status' );
		var problem = card.querySelector( '.symelo-job__problem' );
		var failures = 0;
		var BADGES = { queued: 'muted', running: 'info', done: 'ok', failed: 'bad', cancelled: 'muted' };

		// Domain change only.
		var domain = card.getAttribute( 'data-domain-change' ) === '1';
		var statusUrl = card.getAttribute( 'data-status-url' ) || '';
		var donePanel = card.querySelector( '.symelo-domain-done' );
		var lostPanel = card.querySelector( '.symelo-domain-lost' );
		var tokenKey = 'symelo-backups-status-' + id;
		var token = domain ? stored( tokenKey ) : '';
		var switchBegan = card.getAttribute( 'data-step' ) === 'switch';
		var finished = false;

		function stored( key ) {
			try {
				return window.sessionStorage.getItem( key ) || '';
			} catch ( e ) {
				return '';
			}
		}

		function store( key, value ) {
			try {
				window.sessionStorage.setItem( key, value );
			} catch ( e ) {
				// Private mode: the token lives in this page only.
			}
		}

		function showProblem( message ) {
			problem.textContent = message || '';
			problem.hidden = ! message;
		}

		// A neutral line under the progress (the login ended, the job goes on).
		var note = null;
		function showNote( message ) {
			if ( ! note && message ) {
				note = element( 'p', 'description symelo-job__note' );
				problem.parentNode.insertBefore( note, problem );
			}
			if ( note ) {
				note.textContent = message || '';
				note.hidden = ! message;
			}
		}

		function setPercent( value ) {
			value = Math.max( 0, Math.min( 100, Number( value ) || 0 ) );
			bar.style.width = value + '%';
			meter.setAttribute( 'aria-valuenow', value );
			percent.textContent = value.toLocaleString() + '%';
		}

		function render( job ) {
			card.setAttribute( 'data-status', job.status );
			setPercent( job.percent );
			text.textContent = job.label;
			status.textContent = '';
			status.appendChild( element( 'span', 'symelo-badge symelo-badge--' + ( BADGES[ job.status ] || 'muted' ), job.statusLabel ) );
			if ( job.step === 'switch' ) {
				switchBegan = true;
			}
		}

		// Show one of the domain change's panels ('done', 'lost' or '').
		function panel( which ) {
			if ( lostPanel ) {
				lostPanel.hidden = which !== 'lost';
			}
			if ( ! donePanel ) {
				return;
			}
			var done = which === 'done';
			if ( done && donePanel.hidden ) {
				donePanel.hidden = false;
				card.classList.add( 'is-finished' );
				showProblem( '' );
				// The card's steps below belong to the old address.
				var steps = document.getElementById( 'symelo-domain' );
				if ( steps ) {
					steps.hidden = true;
				}
				donePanel.focus();
			} else if ( ! done && ! donePanel.hidden ) {
				donePanel.hidden = true;
				card.classList.remove( 'is-finished' );
				if ( document.getElementById( 'symelo-domain' ) ) {
					document.getElementById( 'symelo-domain' ).hidden = false;
				}
			}
		}

		// Navigate, or reload when only the #fragment would change (assigning
		// such a URL only scrolls, so "Updating the page…" would stay forever).
		function go( url ) {
			var target = new URL( url, window.location.href );
			var here = new URL( window.location.href );
			target.hash = '';
			here.hash = '';
			if ( target.href === here.href ) {
				window.history.replaceState( null, '', url );
				window.location.reload();
				return;
			}
			window.location.assign( url );
		}

		function finish( job ) {
			if ( job.status === 'done' && job.handsOff && job.restorerUrl && sameSite( job.restorerUrl ) ) {
				text.textContent = i18n.opening;
				window.location.assign( job.restorerUrl );
				return;
			}
			if ( domain && job.status === 'done' ) {
				finished = true;
				panel( 'done' );
				return;
			}
			text.textContent = i18n.finishing;
			if ( job.type === 'domain' ) {
				go( pageUrl( { tab: 'migration', job: job.id }, '#symelo-domain' ) );
			} else if ( job.isExport ) {
				go( pageUrl( { tab: 'migration', job: job.id }, '#symelo-export-result' ) );
			} else if ( job.type === 'pull' && job.status === 'done' ) {
				// The downloaded package waits at the top of the Migration tab.
				go( pageUrl( { tab: 'migration', job: job.id }, '#symelo-ready-import' ) );
			} else {
				go( pageUrl( { job: job.id } ) );
			}
		}

		// The progress request; a rejected promise has .session = true when
		// the site answered but this login isn't valid (any more), or the
		// address redirected.
		function progress() {
			var body = new URLSearchParams();
			body.append( 'action', 'symelo_backups_progress' );
			body.append( 'nonce', config.nonce || '' );
			body.append( 'job', id );
			if ( domain && ! token ) {
				body.append( 'status_token', '1' );
			}
			return fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				cache: 'no-store',
				redirect: 'manual',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			} ).then( function ( response ) {
				if ( response.type === 'opaqueredirect' ) {
					// admin-ajax.php never redirects by itself: this address sends
					// its visitors elsewhere now (a login page, or the new domain).
					var moved = new Error( i18n.offline );
					moved.session = true;
					throw moved;
				}
				return response.text().then( function ( raw ) {
					var json = null;
					try {
						json = JSON.parse( raw );
					} catch ( e ) {
						json = null;
					}
					if ( json && json.success && json.data ) {
						return json.data;
					}
					var error = new Error( i18n.offline );
					raw = String( raw ).trim();
					error.session = raw === '0' || raw === '-1' || response.status === 403 || ( response.redirected && /wp-login\.php/.test( response.url ) );
					throw error;
				} );
			} );
		}

		// The cookie-free status route: {status, percent, step, login_url}.
		function readStatus() {
			if ( ! token || ! statusUrl ) {
				return Promise.reject( new Error( 'no token' ) );
			}
			var body = new URLSearchParams();
			body.append( 'job', id );
			body.append( 'token', token );
			return fetch( statusUrl, {
				method: 'POST',
				credentials: 'omit',
				cache: 'no-store',
				redirect: 'error',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			} ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'status ' + response.status );
				}
				return response.json();
			} ).then( function ( json ) {
				if ( ! json || typeof json.status !== 'string' ) {
					throw new Error( 'no status' );
				}
				return json;
			} );
		}

		function later( delay ) {
			window.setTimeout( poll, document.hidden ? Math.max( delay, 10000 ) : delay );
		}

		function backoff() {
			return Math.min( 60000, 2000 * Math.pow( 2, Math.min( failures, 5 ) ) );
		}

		// Polls failed during a domain change: ask the status route.
		function domainFallback( error ) {
			readStatus().then( function ( state ) {
				failures = 0;
				if ( state.step === 'switch' ) {
					switchBegan = true;
				}
				showNote( '' );
				if ( state.status === 'done' ) {
					card.setAttribute( 'data-status', 'done' );
					setPercent( 100 );
					finished = true;
					panel( 'done' );
					return;
				}
				if ( state.status === 'failed' || state.status === 'cancelled' ) {
					panel( '' );
					card.setAttribute( 'data-status', state.status );
					showProblem( i18n.domainStopped );
					return;
				}
				// Still running: the server goes on without this page's login.
				setPercent( state.percent );
				if ( state.step === 'switch' ) {
					text.textContent = i18n.switching;
				}
				showProblem( '' );
				showNote( i18n.watching );
				panel( '' );
				later( 3000 );
			} ).catch( function () {
				failures++;
				showNote( '' );
				if ( switchBegan && ( error.session || failures >= 2 ) ) {
					// The site switched while this page watched: its login here
					// ended, and nothing at this address answers for it any more.
					finished = true;
					panel( 'done' );
				} else {
					showProblem( error.session ? '' : i18n.offline );
					panel( 'lost' );
				}
				later( backoff() );
			} );
		}

		function poll() {
			progress().then( function ( data ) {
				failures = 0;
				showNote( '' );
				if ( data.statusToken ) {
					token = data.statusToken;
					store( tokenKey, token );
				}
				showProblem( data.problem );
				if ( ! data.job ) {
					if ( ! finished ) {
						go( pageUrl( {} ) );
					}
					return;
				}
				render( data.job );
				if ( data.job.active ) {
					panel( '' );
					later( data.job.status === 'queued' ? 4000 : 1500 );
					return;
				}
				finish( data.job );
			} ).catch( function ( error ) {
				if ( domain ) {
					domainFallback( error );
					return;
				}
				failures++;
				showProblem( i18n.offline );
				later( backoff() );
			} );
		}

		window.setTimeout( poll, 800 );
	}

	/*
	 * "Look for packages": refresh the import list in place.
	 */
	function refreshImports( button ) {
		var list = document.querySelector( '.symelo-imports-list' );
		if ( ! list ) {
			return;
		}
		if ( button ) {
			button.classList.add( 'is-busy' );
		}
		post( 'symelo_backups_imports', {} ).then( function ( data ) {
			list.innerHTML = data.html; // Rendered and escaped by the server.
		} ).catch( function ( error ) {
			var notice = element( 'div', 'notice notice-error inline' );
			notice.appendChild( element( 'p', '', error.message ) );
			list.insertBefore( notice, list.firstChild );
		} ).then( function () {
			if ( button ) {
				button.classList.remove( 'is-busy' );
			}
		} );
	}

	function importsScan() {
		document.addEventListener( 'click', function ( event ) {
			if ( modifiedClick( event ) ) {
				return;
			}
			var button = event.target.closest( '[data-scan-imports]' );
			if ( button ) {
				event.preventDefault();
				refreshImports( button );
			}
		} );
	}

	/*
	 * "Pull from another site": clean up the pasted link (spaces, line
	 * breaks and invisible characters from copying, quotes or brackets around
	 * it) and catch what is clearly wrong before the form is sent. The server
	 * checks the link again (Migration\Pull::parse()) and asks the other site.
	 */
	var LINK_PREFIX = 'symelo-migrate:';

	function cleanLink( value ) {
		var link = String( value || '' ).replace( /[\s\u00a0\u1680\u180e\u2000-\u200d\u2028\u2029\u202f\u205f\u2060\u3000\ufeff]+/g, '' );
		link = link.replace( /^["'`<(\[{\u2018\u201c\u00ab\u2039]+/, '' ).replace( /["'`>)\]}.,;!?\u2019\u201d\u00bb\u203a]+$/, '' );
		if ( link.toLowerCase().indexOf( LINK_PREFIX ) === 0 ) {
			link = LINK_PREFIX + link.slice( LINK_PREFIX.length );
		}
		return link;
	}

	// '' when the link looks right, otherwise the problem.
	function linkProblem( link ) {
		var messages = i18n.link || {};
		var encoded;
		if ( link === '' ) {
			return messages.empty || i18n.failed;
		}
		if ( link.indexOf( LINK_PREFIX ) === 0 ) {
			encoded = link.slice( LINK_PREFIX.length );
		} else if ( /^[A-Za-z0-9_+\/-]{40,}={0,2}$/.test( link ) ) {
			encoded = link;
		} else if ( /^https?:\/\//i.test( link ) ) {
			return messages.url || i18n.failed;
		} else {
			return messages.notLink || i18n.failed;
		}

		var data = null;
		try {
			encoded = encoded.replace( /-/g, '+' ).replace( /_/g, '/' ).replace( /=+$/, '' );
			while ( encoded.length % 4 ) {
				encoded += '=';
			}
			data = JSON.parse( window.atob( encoded ) );
		} catch ( e ) {
			data = null;
		}
		if ( ! data || typeof data !== 'object' || ! data.url || ! data.id || ! /^[a-f0-9]{64}$/.test( String( data.sig || '' ) ) ) {
			return messages.damaged || i18n.failed;
		}
		var expires = Number( data.expires ) || 0;
		if ( expires * 1000 < Date.now() ) {
			return ( messages.expired || '%s' ).replace( '%s', new Date( expires * 1000 ).toLocaleString() );
		}
		return '';
	}

	function pullForm() {
		var form = document.querySelector( '.symelo-pull-form' );
		var input = document.getElementById( 'symelo-migration-pull' );
		var error = document.getElementById( 'symelo-migration-pull-error' );
		if ( ! form || ! input ) {
			return;
		}

		function show( message ) {
			if ( error ) {
				error.textContent = message;
				error.hidden = ! message;
			}
			input.setAttribute( 'aria-invalid', message ? 'true' : 'false' );
		}

		input.addEventListener( 'input', function () {
			show( '' );
		} );
		input.addEventListener( 'paste', function () {
			window.setTimeout( function () {
				input.value = cleanLink( input.value );
			}, 0 );
		} );
		form.addEventListener( 'submit', function ( event ) {
			input.value = cleanLink( input.value );
			var problem = linkProblem( input.value );
			if ( problem ) {
				event.preventDefault();
				event.stopImmediatePropagation();
				show( problem );
				input.focus();
			}
		}, true );
	}

	/*
	 * "Get link": make a migration link in place (the same form handler
	 * answers with JSON) and show it with a Copy button. Without JavaScript
	 * the form reloads the page, which shows the link in the same place.
	 */
	function getLink() {
		document.addEventListener( 'submit', function ( event ) {
			var form = event.target;
			if ( ! form.classList || ! form.classList.contains( 'symelo-get-link' ) || ! window.fetch || ! window.FormData ) {
				return;
			}
			event.preventDefault();
			var button = form.querySelector( 'button[type="submit"]' );
			var box = form.closest( '.symelo-package' );
			box = box ? box.querySelector( '.symelo-package__link' ) : form.closest( '.symelo-package__link' );
			if ( ! box || ( button && button.disabled ) ) {
				return;
			}
			if ( button ) {
				button.disabled = true;
				button.classList.add( 'is-busy' );
			}

			var body = new FormData( form );
			body.append( 'response', 'json' );
			fetch( form.getAttribute( 'action' ), {
				method: 'POST',
				credentials: 'same-origin',
				body: body
			} ).then( function ( response ) {
				return response.json().catch( function () {
					return null;
				} );
			} ).then( function ( json ) {
				if ( ! json || ! json.success || ! json.data || ! json.data.link ) {
					throw new Error( ( json && json.data && json.data.message ) || i18n.failed );
				}
				showLink( box, form, json.data );
			} ).catch( function ( error ) {
				var old = box.querySelector( '.symelo-inline-error' );
				if ( old ) {
					old.remove();
				}
				box.appendChild( element( 'p', 'symelo-inline-error', error.message ) );
			} ).then( function () {
				if ( button ) {
					button.disabled = false;
					button.classList.remove( 'is-busy' );
				}
			} );
		} );
	}

	function showLink( box, form, data ) {
		var id = 'symelo-link-' + Date.now();
		var field = element( 'div', 'symelo-copy-field' );
		var label = element( 'label', '', data.label || '' );
		label.setAttribute( 'for', id );
		var row = element( 'div', 'symelo-copy' );
		var input = element( 'input', 'large-text code' );
		input.type = 'text';
		input.readOnly = true;
		input.id = id;
		input.value = data.link;
		input.spellcheck = false;
		var copy = element( 'button', 'button', i18n.copy || 'Copy' );
		copy.type = 'button';
		copy.setAttribute( 'data-copy', '#' + id );
		row.appendChild( input );
		row.appendChild( copy );
		field.appendChild( label );
		field.appendChild( row );

		// Replace what was there (an older link, an error or a form inside the box).
		Array.prototype.slice.call( box.childNodes ).forEach( function ( node ) {
			if ( node !== form ) {
				box.removeChild( node );
			}
		} );
		if ( box.contains( form ) ) {
			box.removeChild( form );
		}
		box.appendChild( field );
		box.appendChild( element( 'p', 'description symelo-link-note', data.note || '' ) );
		input.focus();
		input.select();
	}

	/*
	 * "Show the folders at my destinations": asks each destination (one
	 * request each, so a slow one can't hold up the others) which site
	 * folders it has, and offers them as suggestions for the site folder.
	 */
	function remoteSites() {
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-remote-sites]' );
			if ( ! button || button.disabled ) {
				return;
			}
			event.preventDefault();

			var ids;
			try {
				ids = JSON.parse( button.getAttribute( 'data-remote-sites' ) ) || [];
			} catch ( e ) {
				ids = [];
			}
			var input = button.getAttribute( 'data-input' ) || '';
			var list = document.querySelector( button.getAttribute( 'data-list' ) );
			var chips = document.querySelector( button.getAttribute( 'data-chips' ) );
			var status = document.querySelector( button.getAttribute( 'data-status' ) );
			var current = button.getAttribute( 'data-current' ) || '';
			var found = [];
			var problems = [];

			button.disabled = true;
			button.classList.add( 'is-busy' );
			if ( status ) {
				status.textContent = i18n.searching || '';
			}

			ids.reduce( function ( chain, id ) {
				return chain.then( function () {
					return post( 'symelo_backups_remote_sites', { destination: id } ).then( function ( data ) {
						( data.sites || [] ).forEach( function ( site ) {
							if ( typeof site === 'string' && site !== current && found.indexOf( site ) === -1 ) {
								found.push( site );
							}
						} );
					} ).catch( function ( error ) {
						problems.push( error.message );
					} );
				} );
			}, Promise.resolve() ).then( function () {
				found.sort();
				if ( list ) {
					list.textContent = '';
				}
				if ( chips ) {
					chips.textContent = '';
					chips.hidden = ! found.length;
				}
				found.forEach( function ( site ) {
					if ( list ) {
						var option = document.createElement( 'option' );
						option.value = site;
						list.appendChild( option );
					}
					if ( chips ) {
						var chip = element( 'button', 'button button-small symelo-chip', site );
						chip.type = 'button';
						chip.setAttribute( 'data-fill', input );
						chip.setAttribute( 'data-value', site );
						chips.appendChild( chip );
					}
				} );
				if ( status ) {
					var message = found.length ? i18n.sitesFound : i18n.noSites;
					status.textContent = [ message ].concat( problems ).filter( Boolean ).join( ' ' );
				}
				button.disabled = false;
				button.classList.remove( 'is-busy' );
			} );
		} );
	}

	/*
	 * Chunked uploader for migration packages (protocol: docs/architecture.md
	 * §9.2). Files go one after another, in chunks of config.chunkSize. The
	 * server appends a chunk only at the offset it already has and answers
	 * with the bytes received, so uploads resume from the server's offset:
	 * after Pause, after network errors (retried with backoff), and even
	 * after a reload when the same files are chosen again.
	 */
	function uploader() {
		var box = document.querySelector( '.symelo-uploader' );
		if ( ! box || ! window.FormData || ! window.Blob || ! window.Blob.prototype.slice ) {
			return;
		}

		var input = box.querySelector( '.symelo-upload-input' );
		var list = box.querySelector( '.symelo-upload-list' );
		var startButton = box.querySelector( '.symelo-upload-start' );
		var pauseButton = box.querySelector( '.symelo-upload-pause' );
		var resumeButton = box.querySelector( '.symelo-upload-resume' );
		var summary = box.querySelector( '.symelo-upload-package' );
		var chunkSize = Math.max( 65536, parseInt( config.chunkSize, 10 ) || 1048576 );
		var ID = '\\d{8}-\\d{6}-[a-z][a-z-]{1,20}-[a-z0-9]{6}';
		var FILE = new RegExp( '^(' + ID + ')\\.(database\\.sql\\.gz|files\\.\\d+\\.tar\\.gz|index\\.gz)(\\.enc)?$' );
		var ONLY_ID = new RegExp( '^' + ID + '$' );
		var MAX_TRIES = 8;
		var items = [];
		var running = false;
		var paused = false;

		input.addEventListener( 'change', function () {
			Array.prototype.forEach.call( input.files || [], add );
			input.value = '';
			buttons();
		} );

		startButton.addEventListener( 'click', function () {
			paused = false;
			begin();
		} );

		pauseButton.addEventListener( 'click', function () {
			paused = true;
			pauseButton.disabled = true;
		} );

		resumeButton.addEventListener( 'click', function () {
			paused = false;
			items.forEach( function ( item ) {
				if ( item.status === 'paused' || ( item.status === 'error' && item.retryable ) ) {
					item.status = 'waiting';
					item.error = '';
					item.tries = 0;
					draw( item );
				}
			} );
			begin();
		} );

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( running ) {
				event.preventDefault();
				event.returnValue = i18n.leave;
				return i18n.leave;
			}
		} );

		function add( file ) {
			// Choosing a file again replaces its row (e.g. to resume after a reload).
			items = items.filter( function ( item ) {
				var same = item.file.name === file.name && item.file.size === file.size && item.status !== 'uploading';
				if ( same && item.row.parentNode ) {
					item.row.parentNode.removeChild( item.row );
				}
				return ! same;
			} );

			var item = { file: file, name: file.name, backupId: '', offset: 0, status: 'waiting', tries: 0, stalls: 0, error: '', note: '', retryable: false };
			var match = FILE.exec( file.name );
			item.row = row();
			items.push( item );

			if ( match ) {
				item.backupId = match[ 1 ];
			} else if ( /\.json$/i.test( file.name ) ) {
				item.name = 'manifest.json';
				item.status = 'reading';
				readManifest( item );
			} else {
				item.status = 'error';
				item.error = i18n.notPackage;
			}
			draw( item );
		}

		function readText( file ) {
			if ( file.text ) {
				return file.text();
			}
			return new Promise( function ( resolve, reject ) {
				var reader = new FileReader();
				reader.onload = function () {
					resolve( reader.result );
				};
				reader.onerror = reject;
				reader.readAsText( file );
			} );
		}

		// The manifest's folder is the backup ID inside it.
		function readManifest( item ) {
			if ( item.file.size > 20 * 1024 * 1024 ) {
				item.status = 'error';
				item.error = i18n.badManifest;
				return;
			}
			readText( item.file ).then( function ( textContent ) {
				var data = JSON.parse( textContent );
				if ( ! data || data.format !== 'symelo-backup' || typeof data.id !== 'string' || ! ONLY_ID.test( data.id ) ) {
					throw new Error( 'manifest' );
				}
				item.backupId = data.id;
				item.status = 'waiting';
			} ).catch( function () {
				item.status = 'error';
				item.error = i18n.badManifest;
			} ).then( function () {
				draw( item );
				buttons();
			} );
		}

		function row() {
			var li = element( 'li', 'symelo-upload' );
			var head = element( 'div', 'symelo-upload__head' );
			head.appendChild( element( 'span', 'symelo-upload__name' ) );
			head.appendChild( element( 'span', 'symelo-upload__state' ) );
			li.appendChild( head );
			var progress = element( 'div', 'symelo-progress' );
			progress.appendChild( element( 'span', 'symelo-progress__bar' ) );
			li.appendChild( progress );
			var error = element( 'p', 'symelo-upload__error symelo-inline-error' );
			error.hidden = true;
			li.appendChild( error );
			list.appendChild( li );
			return li;
		}

		function draw( item ) {
			var labels = { waiting: i18n.waiting, reading: i18n.reading, uploading: i18n.uploading, paused: i18n.paused, done: i18n.done, error: '' };
			var total = item.file.size;
			var value = total > 0 ? Math.floor( item.offset * 100 / total ) : ( item.status === 'done' ? 100 : 0 );
			var state = labels[ item.status ] || '';
			var amount = ( i18n.uploaded || '%1$s of %2$s' ).replace( '%1$s', size( item.offset ) ).replace( '%2$s', size( total ) );

			item.row.setAttribute( 'data-status', item.status );
			item.row.querySelector( '.symelo-upload__name' ).textContent = item.file.name;
			item.row.querySelector( '.symelo-upload__state' ).textContent = item.note || ( state ? state + ' · ' + amount : amount );
			item.row.querySelector( '.symelo-progress__bar' ).style.width = value + '%';
			var error = item.row.querySelector( '.symelo-upload__error' );
			error.textContent = item.error;
			error.hidden = ! item.error;
		}

		function buttons() {
			var waiting = items.some( function ( item ) {
				return item.status === 'waiting';
			} );
			var resumable = items.some( function ( item ) {
				return item.status === 'paused' || ( item.status === 'error' && item.retryable );
			} );
			startButton.hidden = running || ( resumable && ! waiting );
			startButton.disabled = running || ! waiting;
			pauseButton.hidden = ! running;
			pauseButton.disabled = false;
			resumeButton.hidden = running || ! resumable;
		}

		function begin() {
			if ( running ) {
				return;
			}
			running = true;
			buttons();
			next();
		}

		function stop() {
			running = false;
			items.forEach( function ( item ) {
				if ( item.status === 'uploading' ) {
					item.status = 'paused';
					draw( item );
				}
			} );
			buttons();
		}

		// Manifests first, so the server can report missing files as the rest arrives.
		function pick() {
			var waiting = items.filter( function ( item ) {
				return item.status === 'waiting' && item.backupId;
			} );
			var manifest = waiting.filter( function ( item ) {
				return item.name === 'manifest.json';
			} );
			return manifest[ 0 ] || waiting[ 0 ] || null;
		}

		function next() {
			if ( paused ) {
				stop();
				return;
			}
			var item = pick();
			if ( ! item ) {
				stop();
				return;
			}
			item.status = 'uploading';
			item.stalls = 0;
			item.last = -1;
			draw( item );
			send( item );
		}

		function send( item ) {
			if ( paused ) {
				item.status = 'paused';
				draw( item );
				stop();
				return;
			}

			var end = Math.min( item.file.size, item.offset + chunkSize );
			var body = new FormData();
			body.append( 'action', 'symelo_backups_upload_chunk' );
			body.append( '_wpnonce', config.uploadNonce || '' );
			body.append( 'name', item.name );
			body.append( 'backup_id', item.backupId );
			body.append( 'size', String( item.file.size ) );
			body.append( 'offset', String( item.offset ) );
			body.append( 'chunk', item.file.slice( item.offset, end ), item.name );

			fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
				return response.text().then( function ( raw ) {
					var json = null;
					try {
						json = JSON.parse( raw );
					} catch ( e ) {
						json = null;
					}
					return { status: response.status, json: json, raw: raw.trim() };
				} );
			} ).then( function ( result ) {
				if ( result.json && result.json.success && result.json.data ) {
					accept( item, result.json.data );
				} else if ( result.raw === '-1' || result.raw === '0' ) {
					// Nonce or login expired (admin-ajax answers -1 or 0).
					fail( item, i18n.sessionExpired, true, true );
				} else if ( result.status === 413 ) {
					fail( item, i18n.tooLarge, false, true );
				} else if ( result.status >= 500 || result.status === 408 || result.status === 429 ) {
					retry( item );
				} else {
					fail( item, ( result.json && result.json.data && result.json.data.message ) || i18n.failed, false, false );
				}
			} ).catch( function () {
				retry( item );
			} );
		}

		function accept( item, data ) {
			var received = parseInt( data.received, 10 );
			if ( isNaN( received ) || received < 0 || received > item.file.size ) {
				fail( item, i18n.failed, false, false );
				return;
			}

			// The server keeps answering without taking the data: back off.
			item.stalls = received <= item.last ? item.stalls + 1 : 0;
			item.last = received;
			item.offset = received;
			item.note = '';
			if ( data.package ) {
				showPackage( data.package );
			}

			if ( data.complete || received >= item.file.size ) {
				item.status = 'done';
				item.tries = 0;
				draw( item );
				next();
				return;
			}
			draw( item );
			if ( item.stalls >= 3 ) {
				item.stalls = 0;
				retry( item );
				return;
			}
			item.tries = 0;
			send( item );
		}

		function retry( item ) {
			item.tries++;
			if ( item.tries > MAX_TRIES ) {
				fail( item, i18n.uploadFailed, true, true );
				return;
			}
			var seconds = Math.min( 30, Math.pow( 2, item.tries - 1 ) );
			item.note = ( i18n.retrying || '%s' ).replace( '%s', seconds );
			draw( item );
			window.setTimeout( function () {
				item.note = '';
				send( item );
			}, seconds * 1000 );
		}

		// retryable: Resume tries this file again. stopAll: the problem affects every file.
		function fail( item, message, retryable, stopAll ) {
			item.status = 'error';
			item.error = message;
			item.note = '';
			item.retryable = retryable;
			draw( item );
			if ( stopAll ) {
				paused = true;
				stop();
			} else {
				next();
			}
		}

		function showPackage( pkg ) {
			if ( ! pkg || typeof pkg.id !== 'string' || ! ONLY_ID.test( pkg.id ) ) {
				return;
			}
			summary.textContent = '';
			summary.hidden = false;
			summary.classList.toggle( 'is-partial', ! pkg.complete );

			if ( pkg.complete ) {
				summary.appendChild( element( 'p', '', ( i18n.packageReady || '%s' ).replace( '%s', pkg.id ) ) );
				var link = element( 'a', 'button button-primary', i18n.importNow );
				link.href = pageUrl( { tab: 'migration', 'import': pkg.id }, '#symelo-import' );
				summary.appendChild( link );
				refreshImports( null );
			} else if ( pkg.missing && pkg.missing.length ) {
				summary.appendChild( element( 'p', '', ( i18n.packageMissing || '%s' ).replace( '%s', pkg.missing.slice( 0, 8 ).join( ', ' ) + ( pkg.missing.length > 8 ? ' …' : '' ) ) ) );
			} else {
				summary.hidden = true;
			}
		}
	}
}() );

/* ==========================================================================
 * Guide tab (user guide inside the plugin). Self-contained block: runs after
 * the code above, so the tab switching is already in place.
 * ========================================================================== */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', guide );

	// Guide tab: contents sidebar with the current section highlighted,
	// "Find in this guide", and section links that scroll within the tab.
	function guide() {
		var root = document.querySelector( '.symelo-guide' );
		if ( ! root ) {
			return;
		}

		var body = root.querySelector( '.symelo-guide__body' );
		var toc = root.querySelector( '.symelo-guide__toc' );
		var find = root.querySelector( '.symelo-guide__find input' );
		var none = root.querySelector( '.symelo-guide__none' );
		var panel = root.closest( '.symelo-panel' );
		var sections = [];
		var byId = {};
		var current = null;
		var ticking = false;
		var timer = null;

		// The heading a "#symelo-guide-…" hash points to.
		function target( hash ) {
			var heading = null;
			if ( hash.indexOf( '#symelo-guide-' ) === 0 ) {
				try {
					heading = document.getElementById( decodeURIComponent( hash.slice( 1 ) ) );
				} catch ( e ) {
					heading = null;
				}
			}
			return heading && body.contains( heading ) ? heading : null;
		}

		// One entry per contents link, with the text up to the next one.
		toc.querySelectorAll( 'a' ).forEach( function ( link ) {
			var heading = target( link.hash );
			if ( ! heading ) {
				return;
			}
			var item = link.parentNode;
			var section = {
				link: link,
				heading: heading,
				item: item,
				top: item.parentNode.closest( 'li' ),
				text: heading.textContent,
				children: [],
				match: true
			};
			if ( section.top ) {
				sections.forEach( function ( parent ) {
					if ( parent.item === section.top ) {
						parent.children.push( section );
					}
				} );
			}
			sections.push( section );
			byId[ heading.id ] = section;
		} );
		if ( ! sections.length ) {
			return;
		}

		var owner = null;
		Array.prototype.forEach.call( body.children, function ( child ) {
			if ( byId[ child.id ] ) {
				owner = byId[ child.id ];
			} else if ( owner ) {
				owner.text += ' ' + child.textContent;
			}
		} );
		sections.forEach( function ( section ) {
			section.text = section.text.toLowerCase();
		} );

		function guideTab() {
			return document.querySelector( '.symelo-tabs a[data-tab="guide"]' );
		}

		function visible() {
			return ! panel || ! panel.hidden;
		}

		// Highlight a section in the contents and keep it in view there.
		function activate( section ) {
			if ( section === current ) {
				return;
			}
			if ( current ) {
				current.link.classList.remove( 'is-active' );
				current.link.removeAttribute( 'aria-current' );
				( current.top || current.item ).classList.remove( 'is-open' );
			}
			current = section;
			section.link.classList.add( 'is-active' );
			section.link.setAttribute( 'aria-current', 'location' );
			( section.top || section.item ).classList.add( 'is-open' );

			var box = toc.getBoundingClientRect();
			var link = section.link.getBoundingClientRect();
			if ( link.top < box.top || link.bottom > box.bottom ) {
				toc.scrollTop += link.top - box.top - box.height / 3;
			}
		}

		// The current section is the last heading above the top of the screen.
		function spy() {
			ticking = false;
			if ( ! visible() ) {
				return;
			}
			var active = sections[ 0 ];
			for ( var i = 0; i < sections.length; i++ ) {
				if ( sections[ i ].heading.getBoundingClientRect().top > 96 ) {
					break;
				}
				active = sections[ i ];
			}
			activate( active );
		}

		function go( heading ) {
			heading.scrollIntoView( { block: 'start' } );
			if ( ! heading.hasAttribute( 'tabindex' ) ) {
				heading.setAttribute( 'tabindex', '-1' );
			}
			heading.focus( { preventScroll: true } );
			if ( window.history && window.history.replaceState ) {
				var tab = guideTab();
				window.history.replaceState( null, '', ( tab ? tab.href : window.location.href ).split( '#' )[ 0 ] + '#' + heading.id );
			}
			spy();
		}

		// Show the sections that mention every word typed; a section stays
		// listed (dimmed) when only its subsections match.
		function filter() {
			var words = find.value.toLowerCase().split( /\s+/ ).filter( function ( word ) {
				return word !== '';
			} );
			var any = false;

			sections.forEach( function ( section ) {
				section.match = words.every( function ( word ) {
					return section.text.indexOf( word ) !== -1;
				} );
			} );
			sections.forEach( function ( section ) {
				var shown = ! words.length || section.match || section.children.some( function ( child ) {
					return child.match;
				} );
				section.item.hidden = ! shown;
				section.link.classList.toggle( 'is-context', words.length > 0 && ! section.match );
				any = any || shown;
			} );

			root.classList.toggle( 'is-filtering', words.length > 0 );
			none.hidden = ! words.length || any;
		}

		find.parentNode.hidden = false;
		find.addEventListener( 'input', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( filter, 120 );
		} );
		find.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' ) {
				event.preventDefault();
				filter();
				var first = sections.filter( function ( section ) {
					return section.match && ! section.item.hidden;
				} )[ 0 ];
				if ( first && find.value.trim() !== '' ) {
					go( first.heading );
				}
			} else if ( event.key === 'Escape' && find.value !== '' ) {
				event.preventDefault();
				find.value = '';
				filter();
			}
		} );

		// Section links scroll within the tab and leave the tab in the URL.
		root.addEventListener( 'click', function ( event ) {
			if ( event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
				return;
			}
			var link = event.target.closest( 'a[href^="#symelo-guide-"]' );
			var heading = link ? target( link.hash ) : null;
			if ( heading ) {
				event.preventDefault();
				go( heading );
			}
		} );

		window.addEventListener( 'scroll', function () {
			if ( ! ticking ) {
				ticking = true;
				window.requestAnimationFrame( spy );
			}
		}, { passive: true } );
		document.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( 'a[data-tab="guide"], a[data-tab-link="guide"]' ) ) {
				window.setTimeout( spy, 0 );
			}
		} );

		// A link to a section (#symelo-guide-…) opens the Guide tab there.
		var linked = target( window.location.hash );
		if ( linked ) {
			if ( ! visible() && guideTab() ) {
				guideTab().click();
			}
			go( linked );
		} else {
			spy();
		}
	}
}() );
/* End of the Guide tab block. */
