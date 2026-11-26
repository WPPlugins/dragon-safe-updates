/**
 * Dragon Safe Updates admin screen.
 *
 * Vanilla JS, no jQuery. Three jobs: drive the safe-update queue one tick at a
 * time, fetch a package's change-risk report on demand, and run the two
 * one-shot probe actions. Confirmation never uses window.confirm - every
 * destructive action on this screen is confirmed by an inline panel rendered
 * server-side.
 *
 * @package DragonSafeUpdates
 */

( function () {
	'use strict';

	var config = window.dragonSafeUpdates || {};
	var text = config.strings || {};
	var verdictLabels = config.verdicts || {};
	var riskCodes = config.riskCodes || {};
	var scrapes = config.scrapes || {};
	var probeErrors = config.probeErrors || {};
	var targetLabels = config.targets || {};

	/**
	 * A whole number in the page's locale, or plain digits when the browser
	 * does not recognise the locale tag.
	 *
	 * @param {number} value Number.
	 * @return {string} Formatted number.
	 */
	function formatNumber( value ) {
		var number = Math.round( Number( value ) || 0 );

		try {
			return number.toLocaleString( document.documentElement.lang || undefined );
		} catch ( error ) {
			return String( number );
		}
	}

	/**
	 * Fill a localized pattern's numbered placeholders (`%1$s`, `%2$s`).
	 *
	 * @param {string} pattern Pattern from the localized strings.
	 * @param {Array}  values  Values, in placeholder order.
	 * @return {string} The filled pattern.
	 */
	function fill( pattern, values ) {
		return String( pattern || '' ).replace( /%(\d+)\$s/g, function ( match, position ) {
			var value = values[ parseInt( position, 10 ) - 1 ];

			return undefined === value ? '' : String( value );
		} );
	}

	/**
	 * The human label for a verdict, falling back to the raw value.
	 *
	 * @param {string} verdict Verdict value.
	 * @return {string} Label.
	 */
	function verdictLabel( verdict ) {
		return verdictLabels[ verdict ] || verdict;
	}

	/**
	 * POST to admin-ajax and resolve with the parsed JSON envelope.
	 *
	 * @param {string} action Action name, without the plugin prefix.
	 * @param {Object} fields Extra fields.
	 * @return {Promise<Object>} The `{ success, data }` envelope.
	 */
	function post( action, fields ) {
		var body = new FormData();
		var key;

		body.append( 'action', 'dragonsafeupdates_' + action );
		body.append( 'nonce', config.nonce || '' );

		for ( key in fields ) {
			if ( Object.prototype.hasOwnProperty.call( fields, key ) ) {
				body.append( key, fields[ key ] );
			}
		}

		return fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json();
		} );
	}

	/**
	 * Create an element with a class and text.
	 *
	 * @param {string} tag       Tag name.
	 * @param {string} className Class attribute.
	 * @param {string} content   Text content.
	 * @return {HTMLElement} The element.
	 */
	function el( tag, className, content ) {
		var node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( undefined !== content && null !== content ) {
			node.textContent = String( content );
		}

		return node;
	}

	/**
	 * A kit pill.
	 *
	 * @param {string} variant Pill variant.
	 * @param {string} label   Pill label.
	 * @return {HTMLElement} The pill.
	 */
	function pill( variant, label ) {
		return el( 'span', 'dragon-pill dragon-pill--' + variant, label );
	}

	/**
	 * The pill variant for a verdict.
	 *
	 * @param {string} verdict Verdict value.
	 * @return {string} Variant name.
	 */
	function verdictVariant( verdict ) {
		if ( 'passed' === verdict ) {
			return 'ok';
		}

		if ( 'rollback_failed' === verdict || 'failed' === verdict ) {
			return 'broken';
		}

		if ( 'rolled_back' === verdict || 'passed_with_flags' === verdict ) {
			return 'warning';
		}

		return 'muted';
	}

	/**
	 * The severity pill variant for a risk signal.
	 *
	 * @param {string} severity Signal severity.
	 * @return {string} Variant name.
	 */
	function severityVariant( severity ) {
		if ( 'high' === severity ) {
			return 'broken';
		}

		if ( 'medium' === severity ) {
			return 'warning';
		}

		if ( 'low' === severity ) {
			return 'info';
		}

		return 'muted';
	}

	/**
	 * Empty a node.
	 *
	 * @param {HTMLElement} node The node.
	 */
	function empty( node ) {
		while ( node.firstChild ) {
			node.removeChild( node.firstChild );
		}
	}

	// ---------------------------------------------------------------- queue --

	var queue = {
		running: false,
		jobId: 0,
		packages: [],
		index: 0,
		cancelled: false,
		credentials: null,
		stages: {},
		form: null,
		panel: null,
		status: null,
		list: null,
		results: null,
		credentialsPanel: null
	};

	/**
	 * The packages the admin ticked.
	 *
	 * @return {Array<Object>} Picked packages.
	 */
	function pickedPackages() {
		var picks = [];

		Array.prototype.forEach.call(
			document.querySelectorAll( '.dragonsafeupdates-pick' ),
			function ( box ) {
				if ( box.checked ) {
					picks.push( {
						type: box.getAttribute( 'data-type' ),
						file: box.getAttribute( 'data-file' ),
						slug: box.getAttribute( 'data-slug' ),
						name: box.getAttribute( 'data-name' )
					} );
				}
			}
		);

		return picks;
	}

	/**
	 * Build the per-package progress rows.
	 */
	function renderPackages() {
		empty( queue.list );
		queue.stages = {};

		queue.packages.forEach( function ( pkg, index ) {
			var item = el( 'li', 'dragonsafeupdates-package-row' );
			var stages = el( 'span', 'dragonsafeupdates-stages' );
			var names = [ text.stageSnapshot, text.stageInstall, text.stageProbes, text.stageVerdict ];
			var cells = [];

			item.appendChild( el( 'strong', '', pkg.name || pkg.slug ) );

			names.forEach( function ( name ) {
				var cell = pill( 'muted', name );

				cells.push( cell );
				stages.appendChild( cell );
			} );

			item.appendChild( stages );
			queue.list.appendChild( item );
			queue.stages[ index ] = cells;
		} );
	}

	/**
	 * Set one package's stage pills.
	 *
	 * @param {number} index   Package index.
	 * @param {string} variant Pill variant for the first three stages.
	 * @param {string} label   Label appended to each stage name.
	 */
	function markStages( index, variant, label ) {
		var cells = queue.stages[ index ];
		var names = [ text.stageSnapshot, text.stageInstall, text.stageProbes ];

		if ( ! cells ) {
			return;
		}

		names.forEach( function ( name, position ) {
			cells[ position ].className = 'dragon-pill dragon-pill--' + variant;
			cells[ position ].textContent = label ? fill( text.stageState, [ name, label ] ) : name;
		} );
	}

	/**
	 * Show a package's verdict.
	 *
	 * @param {number} index  Package index.
	 * @param {Object} result The tick's result payload.
	 */
	function markVerdict( index, result ) {
		var cells = queue.stages[ index ];
		var verdict = result && result.verdict ? result.verdict : 'untested';

		if ( ! cells ) {
			return;
		}

		cells[ 3 ].className = 'dragon-pill dragon-pill--' + verdictVariant( verdict );
		cells[ 3 ].textContent = verdictLabel( verdict );
	}

	/**
	 * Add a finished package to the results list.
	 *
	 * @param {Object} pkg    The package.
	 * @param {Object} result The tick's result payload.
	 */
	function addResult( pkg, result ) {
		var row = el( 'div', 'dragonsafeupdates-result' );
		var verdict = result && result.verdict ? result.verdict : 'untested';
		var link;

		row.appendChild( pill( verdictVariant( verdict ), verdictLabel( verdict ) ) );
		row.appendChild( el( 'strong', '', pkg.name || pkg.slug ) );

		( ( result && result.messages ) || [] ).forEach( function ( message ) {
			row.appendChild( el( 'div', 'dragonsafeupdates-muted', message ) );
		} );

		( ( result && result.errors ) || [] ).forEach( function ( message ) {
			row.appendChild( el( 'div', 'dragonsafeupdates-error', message ) );
		} );

		if ( result && result.row_id ) {
			link = document.createElement( 'a' );
			link.href = config.historyUrl + '&values=' + encodeURIComponent( result.row_id );
			link.textContent = text.viewHistory;
			row.appendChild( link );
		}

		queue.results.appendChild( row );
	}

	/**
	 * Reveal the credentials panel and stop ticking until it is filled in.
	 */
	function askForCredentials() {
		if ( ! queue.credentialsPanel ) {
			queue.running = false;
			queue.status.textContent = text.requestFailed;

			return;
		}

		queue.credentialsPanel.classList.remove( 'dragonsafeupdates-hidden' );
		queue.status.textContent = text.credentials;
	}

	/**
	 * Read the credentials the admin typed. They live in this tab only.
	 *
	 * @return {Object} Field map, prefixed as the AJAX handler expects.
	 */
	function readCredentials() {
		var value = function ( id ) {
			var node = document.getElementById( id );

			return node ? node.value : '';
		};

		return {
			fs_hostname: value( 'dragonsafeupdates-fs-hostname' ),
			fs_username: value( 'dragonsafeupdates-fs-username' ),
			fs_password: value( 'dragonsafeupdates-fs-password' ),
			fs_connection_type: value( 'dragonsafeupdates-fs-connection' )
		};
	}

	/**
	 * Advance the queue by one package.
	 */
	function tick() {
		var index = queue.index;
		var fields = {
			job_id: queue.jobId
		};
		var key;

		if ( queue.credentials ) {
			for ( key in queue.credentials ) {
				if ( Object.prototype.hasOwnProperty.call( queue.credentials, key ) ) {
					fields[ key ] = queue.credentials[ key ];
				}
			}
		}

		markStages( index, 'info', text.running );
		queue.status.textContent = text.running;

		post( 'tick', fields ).then( function ( response ) {
			if ( ! response || ! response.success ) {
				if ( response && response.data && 'dragonsafeupdates_fs_credentials' === response.data.code ) {
					markStages( index, 'muted', text.waiting );
					askForCredentials();

					return;
				}

				queue.running = false;
				queue.status.textContent = ( response && response.data && response.data.message ) || text.requestFailed;

				return;
			}

			if ( response.data.result ) {
				markStages( index, 'ok', text.done );
				markVerdict( index, response.data.result );
				addResult( queue.packages[ index ] || {}, response.data.result );
				queue.index = index + 1;
			}

			if ( response.data.done ) {
				queue.running = false;
				queue.status.textContent = queue.cancelled ? text.cancelled : text.finished;

				return;
			}

			window.setTimeout( tick, config.tickInterval || 500 );
		} ).catch( function () {
			queue.running = false;
			queue.status.textContent = text.requestFailed;
		} );
	}

	/**
	 * Start the queue for the ticked packages.
	 *
	 * @param {Event} event The submit event.
	 */
	function startQueue( event ) {
		var picks = pickedPackages();
		var fields = {};

		event.preventDefault();

		// A second submit while a queue is in flight would start a second
		// tick loop against the same job, and the two would race each other
		// through the package list.
		if ( queue.running ) {
			return;
		}

		if ( ! picks.length ) {
			queue.status.textContent = text.selectSomething;
			queue.panel.classList.remove( 'dragonsafeupdates-hidden' );

			return;
		}

		queue.packages = picks;
		queue.index = 0;
		queue.cancelled = false;
		queue.running = true;

		queue.panel.classList.remove( 'dragonsafeupdates-hidden' );
		empty( queue.results );
		renderPackages();
		queue.status.textContent = text.starting;

		picks.forEach( function ( pkg, index ) {
			fields[ 'packages[' + index + '][type]' ] = pkg.type;
			fields[ 'packages[' + index + '][file]' ] = pkg.file;
		} );

		post( 'start_queue', fields ).then( function ( response ) {
			if ( ! response || ! response.success ) {
				queue.running = false;
				queue.status.textContent = ( response && response.data && response.data.message ) || text.requestFailed;

				return;
			}

			queue.jobId = response.data.job_id;

			tick();
		} ).catch( function () {
			queue.running = false;
			queue.status.textContent = text.requestFailed;
		} );
	}

	/**
	 * Ask the queue to stop after the current package.
	 */
	function cancelQueue() {
		if ( ! queue.jobId ) {
			return;
		}

		queue.cancelled = true;
		queue.status.textContent = text.cancelling;

		post( 'cancel', {
			job_id: queue.jobId
		} );
	}

	// --------------------------------------------------------------- preview --

	/**
	 * Fetch and render a package's change-risk report.
	 *
	 * @param {HTMLElement} button The Preview changes button.
	 */
	function previewRisk( button ) {
		var target = button.parentNode.querySelector( '[data-role="risk"]' );

		if ( ! target ) {
			return;
		}

		empty( target );
		target.appendChild( el( 'p', 'dragonsafeupdates-muted', text.previewing ) );

		post( 'preview_risk', {
			type: button.getAttribute( 'data-type' ),
			file: button.getAttribute( 'data-file' )
		} ).then( function ( response ) {
			empty( target );

			if ( ! response || ! response.success ) {
				target.appendChild( el( 'p', 'dragonsafeupdates-error', ( response && response.data && response.data.message ) || text.requestFailed ) );

				return;
			}

			renderSignals( target, response.data );
		} ).catch( function () {
			empty( target );
			target.appendChild( el( 'p', 'dragonsafeupdates-error', text.requestFailed ) );
		} );
	}

	/**
	 * Render a risk result into a container.
	 *
	 * @param {HTMLElement} target The container.
	 * @param {Object}      risk   The scanner result.
	 */
	function renderSignals( target, risk ) {
		var signals = ( risk && risk.signals ) || [];
		var list;

		if ( ! signals.length ) {
			target.appendChild( el( 'p', '', text.noSignals ) );
		} else {
			list = el( 'ul', 'dragonsafeupdates-signals' );

			signals.forEach( function ( signal ) {
				var item = el( 'li' );

				item.appendChild( pill( severityVariant( signal.severity ), riskCodes[ signal.code ] || signal.code ) );
				item.appendChild( el( 'code', '', signal.file || '' ) );
				item.appendChild( el( 'span', '', signal.detail || '' ) );
				list.appendChild( item );
			} );

			target.appendChild( list );
		}

		target.appendChild( el( 'p', 'dragonsafeupdates-muted', text.disclaimer ) );
	}

	// ---------------------------------------------------------------- probes --

	/**
	 * Probe every enabled target now.
	 *
	 * @param {HTMLElement} button The button.
	 */
	function runProbes( button ) {
		var target = document.querySelector( '[data-role="probe-results"]' );

		if ( ! target ) {
			return;
		}

		empty( target );
		target.appendChild( el( 'p', 'dragonsafeupdates-muted', text.probing ) );

		post( 'run_probes', {} ).then( function ( response ) {
			empty( target );

			if ( ! response || ! response.success ) {
				target.appendChild( el( 'p', 'dragonsafeupdates-error', ( response && response.data && response.data.message ) || text.requestFailed ) );

				return;
			}

			target.appendChild( renderProbeResults( response.data.results ) );
		} ).catch( function () {
			empty( target );
			target.appendChild( el( 'p', 'dragonsafeupdates-error', text.requestFailed ) );
		} );

		button.blur();
	}

	/**
	 * Render a probe result set.
	 *
	 * @param {Object} results Results keyed by target.
	 * @return {HTMLElement} The list.
	 */
	function renderProbeResults( results ) {
		var list = el( 'ul', 'dragonsafeupdates-signals' );
		var key;

		for ( key in results ) {
			if ( Object.prototype.hasOwnProperty.call( results, key ) ) {
				( function ( name, result ) {
					var item = el( 'li' );
					var ok = ! result.error && ( ! result.status || result.status < 400 );

					item.appendChild( pill( ok ? 'ok' : 'broken', result.status ? String( result.status ) : text.noResponse ) );
					item.appendChild( Object.prototype.hasOwnProperty.call( targetLabels, name ) ? el( 'span', '', targetLabels[ name ] ) : el( 'code', '', name ) );
					item.appendChild( el( 'span', '', fill( text.probeLine, [
						result.scrape ? ( scrapes[ result.scrape ] || result.scrape ) : '-',
						formatNumber( result.ms )
					] ) ) );

					if ( result.error ) {
						item.appendChild( el( 'span', 'dragonsafeupdates-error', probeErrors[ result.error ] || result.error ) );
					}

					list.appendChild( item );
				}( key, results[ key ] || {} ) );
			}
		}

		return list;
	}

	/**
	 * Re-probe now for one History row.
	 *
	 * @param {HTMLElement} button The Re-test button.
	 */
	function retest( button ) {
		var target = button.parentNode.querySelector( '[data-role="retest-result"]' );

		if ( ! target ) {
			return;
		}

		empty( target );
		target.appendChild( el( 'span', 'dragonsafeupdates-muted', text.retesting ) );

		post( 'retest', { id: button.getAttribute( 'data-id' ) } ).then( function ( response ) {
			empty( target );

			if ( ! response || ! response.success ) {
				target.appendChild( el( 'span', 'dragonsafeupdates-error', ( response && response.data && response.data.message ) || text.requestFailed ) );

				return;
			}

			target.appendChild( renderProbeResults( response.data.results ) );
		} ).catch( function () {
			empty( target );
			target.appendChild( el( 'span', 'dragonsafeupdates-error', text.requestFailed ) );
		} );
	}

	// ------------------------------------------------------------------ wire --

	document.addEventListener( 'DOMContentLoaded', function () {
		var checkAll = document.getElementById( 'dragonsafeupdates-check-all' );
		var probesButton = document.getElementById( 'dragonsafeupdates-run-probes' );

		queue.form = document.getElementById( 'dragonsafeupdates-queue-form' );
		queue.panel = document.getElementById( 'dragonsafeupdates-progress' );
		queue.credentialsPanel = document.getElementById( 'dragonsafeupdates-credentials' );

		if ( queue.panel ) {
			queue.status = queue.panel.querySelector( '[data-role="status"]' );
			queue.list = queue.panel.querySelector( '[data-role="packages"]' );
			queue.results = queue.panel.querySelector( '[data-role="results"]' );

			queue.panel.querySelector( '[data-role="cancel"]' ).addEventListener( 'click', cancelQueue );
		}

		if ( queue.form && queue.panel ) {
			queue.form.addEventListener( 'submit', startQueue );
		}

		if ( checkAll ) {
			checkAll.addEventListener( 'change', function () {
				Array.prototype.forEach.call(
					document.querySelectorAll( '.dragonsafeupdates-pick' ),
					function ( box ) {
						box.checked = checkAll.checked;
					}
				);
			} );
		}

		if ( queue.credentialsPanel ) {
			queue.credentialsPanel.querySelector( '[data-role="credentials-continue"]' ).addEventListener( 'click', function () {
				queue.credentials = readCredentials();
				queue.credentialsPanel.classList.add( 'dragonsafeupdates-hidden' );
				tick();
			} );
		}

		Array.prototype.forEach.call(
			document.querySelectorAll( '.dragonsafeupdates-preview' ),
			function ( button ) {
				button.addEventListener( 'click', function () {
					previewRisk( button );
				} );
			}
		);

		Array.prototype.forEach.call(
			document.querySelectorAll( '.dragonsafeupdates-retest' ),
			function ( button ) {
				button.addEventListener( 'click', function () {
					retest( button );
				} );
			}
		);

		if ( probesButton ) {
			probesButton.addEventListener( 'click', function () {
				runProbes( probesButton );
			} );
		}
	} );
}() );
