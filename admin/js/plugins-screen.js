/**
 * Plugins and Themes screens: show the Safe Updates verdict on the row that
 * just updated.
 *
 * Core fires `wp-plugin-update-success` and its siblings as jQuery events on
 * `document` from `wp-admin/js/updates.js`, so those three listeners are the
 * one place this plugin touches jQuery. Everything else here is vanilla.
 *
 * @package DragonSafeUpdates
 */

( function ( $ ) {
	'use strict';

	var config = window.dragonSafeUpdatesRows || {};
	var text = config.strings || {};
	var verdictLabels = config.verdicts || {};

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
	 * Escape a value for use inside a CSS attribute selector.
	 *
	 * A theme stylesheet is a directory name and can legitimately contain a
	 * dot or a quote, either of which would break the selector - or, with a
	 * crafted directory name, reach past it.
	 *
	 * @param {string} value Raw value.
	 * @return {string} Escaped value.
	 */
	function cssEscape( value ) {
		value = String( value );

		if ( window.CSS && 'function' === typeof window.CSS.escape ) {
			return window.CSS.escape( value );
		}

		// Older browsers: escape every character that is not safe bare.
		return value.replace( /[^a-zA-Z0-9_-]/g, function ( character ) {
			return '\\' + character;
		} );
	}

	/**
	 * The row a package's update notice lives in.
	 *
	 * @param {string} type 'plugin' or 'theme'.
	 * @param {string} slug Package slug.
	 * @return {HTMLElement|null} The row, or null.
	 */
	function findRow( type, slug ) {
		var escaped = cssEscape( slug );
		var selector = 'plugin' === type
			? 'tr[data-slug=' + escaped + ']'
			: '[data-slug=' + escaped + ']';

		return document.querySelector( selector );
	}

	/**
	 * Inject one line with a verdict pill into the row.
	 *
	 * @param {string} type    'plugin' or 'theme'.
	 * @param {string} slug    Package slug.
	 * @param {Object} verdict The `dsu_updates` row, or null.
	 */
	function inject( type, slug, verdict ) {
		var row = findRow( type, slug );
		var host;
		var line;
		var pill;

		if ( ! row || ! verdict ) {
			return;
		}

		if ( row.querySelector( '.dragonsafeupdates-row-verdict' ) ) {
			return;
		}

		host = row.querySelector( '.update-message' ) || row.querySelector( '.notice' ) || row;

		line = document.createElement( 'div' );
		line.className = 'dragonsafeupdates-row-verdict';

		pill = document.createElement( 'span' );
		pill.className = 'dragon-pill dragon-pill--' + verdictVariant( verdict.verdict );
		pill.textContent = verdictLabels[ verdict.verdict ] || verdict.verdict || '';
		line.appendChild( pill );

		if ( verdict.skin_message ) {
			line.appendChild( document.createTextNode( ' ' + verdict.skin_message ) );
		} else {
			line.appendChild( document.createTextNode( ' ' + ( text.tested || '' ) ) );
		}

		host.appendChild( line );
	}

	/**
	 * Ask the server for a package's cached verdict and render it.
	 *
	 * @param {string} type      'plugin' or 'theme'.
	 * @param {string} slug      The slug the row on this screen is marked with.
	 * @param {string} directory The package's directory, which is what a verdict is stored under.
	 */
	function fetchVerdict( type, slug, directory ) {
		var body = new FormData();

		if ( ! slug || ! directory ) {
			return;
		}

		body.append( 'action', 'dragonsafeupdates_verdict' );
		body.append( 'nonce', config.nonce || '' );
		body.append( 'type', type );
		body.append( 'slug', directory );

		fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( response ) {
			if ( response && response.success ) {
				inject( type, slug, response.data.verdict );
			}
		} ).catch( function () {
			// A missing badge is not worth an error on the Plugins screen.
		} );
	}

	/**
	 * A core update event's slug.
	 *
	 * @param {Object} response The event payload.
	 * @return {string} Slug.
	 */
	function slugOf( response ) {
		return ( response && ( response.slug || response.theme ) ) || '';
	}

	/**
	 * A core update event's package directory.
	 *
	 * The row's slug is whatever the update API called the package; a verdict
	 * is stored under the directory it is installed in. For a plugin that is
	 * the first part of `response.plugin` (`folder/file.php`), and the two
	 * differ for any package the API names differently from its folder.
	 *
	 * @param {Object} response The event payload.
	 * @return {string} Directory name.
	 */
	function packageOf( response ) {
		var file = ( response && response.plugin ) || '';

		if ( file && -1 !== file.indexOf( '/' ) ) {
			return file.split( '/' )[ 0 ];
		}

		return slugOf( response );
	}

	if ( ! $ ) {
		return;
	}

	$( document ).on( 'wp-plugin-update-success wp-plugin-update-error', function ( event, response ) {
		// The verdict row is written while the update request is still in
		// flight, but the transient is set at the very end of it, so give
		// the engine a moment before asking for it.
		window.setTimeout( function () {
			fetchVerdict( 'plugin', slugOf( response ), packageOf( response ) );
		}, 1000 );
	} );

	$( document ).on( 'wp-theme-update-success wp-theme-update-error', function ( event, response ) {
		window.setTimeout( function () {
			fetchVerdict( 'theme', slugOf( response ), slugOf( response ) );
		}, 1000 );
	} );
}( window.jQuery ) );
