( function () {
	'use strict';

	var C = window.SandyWPCloner || {};
	var i18n = C.i18n || {};
	var poll = null;
	var ACTIVE = [ 'queued', 'building', 'creating', 'uploading', 'restoring' ];
	var queuedPollCount = 0;
	var preflight = null; // last-loaded pre-flight payload
	var lastError = null;  // last failure message, for the error card
	// Restore-phase freshness: remember the last restore signature (message + step) and the local
	// clock time it last changed, so we can show "last update Xs ago" without trusting server time.
	var restoreSig = '';
	var restoreChangedAt = 0;

	function $( id ) {
		return document.getElementById( id );
	}

	function show( id, visible ) {
		var node = $( id );
		if ( node ) {
			node.hidden = ! visible;
		}
	}

	function post( action, data ) {
		var body = new URLSearchParams( Object.assign( { action: action, _ajax_nonce: C.nonce }, data || {} ) );
		return fetch( C.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	// ── Size + time formatting ──────────────────────────────────────────────────

	function fmtSize( bytes ) {
		bytes = Number( bytes ) || 0;
		if ( bytes < 1024 ) {
			return bytes + ' B';
		}
		var units = [ 'KB', 'MB', 'GB', 'TB' ];
		var value = bytes / 1024;
		var i = 0;
		while ( value >= 1024 && i < units.length - 1 ) {
			value /= 1024;
			i++;
		}
		var rounded = value >= 100 ? Math.round( value ) : Math.round( value * 10 ) / 10;
		return rounded + ' ' + units[ i ];
	}

	// Split a size into { n, unit } so the manifest can render the unit smaller.
	function sizeParts( bytes ) {
		var s = fmtSize( bytes ).split( ' ' );
		return { n: s[ 0 ], unit: s[ 1 ] || '' };
	}

	function fmtDuration( seconds ) {
		seconds = Math.max( 0, Math.round( Number( seconds ) || 0 ) );
		if ( seconds < 60 ) {
			return seconds + ' s';
		}
		var m = Math.floor( seconds / 60 );
		var s = seconds % 60;
		if ( m < 60 ) {
			return s > 0 ? m + ' m ' + s + ' s' : m + ' min';
		}
		var h = Math.floor( m / 60 );
		return h + ' h ' + ( m % 60 ) + ' m';
	}

	// Short "~4 min" style estimate for buttons/manifest.
	function fmtEstimate( seconds ) {
		seconds = Math.max( 60, Math.round( Number( seconds ) || 0 ) );
		var m = Math.round( seconds / 60 );
		return m + ' min';
	}

	function fmtSpeed( bytesPerSec ) {
		return fmtSize( bytesPerSec ) + '/s';
	}

	function sprintf1( template, a ) {
		return String( template ).replace( '%s', a );
	}
	function sprintf2( template, a, b ) {
		return String( template ).replace( '%1$s', a ).replace( '%2$s', b );
	}

	// ── Macro state: which card is on screen ────────────────────────────────────

	// Show exactly one primary card for the given clone status while keeping the connection
	// strip / connect hero consistent with whether we're connected.
	function applyState( status ) {
		var connected = !! C.connected;
		var state = status && status.state ? status.state : 'idle';
		var active = -1 !== ACTIVE.indexOf( state );
		var ready = 'ready' === state;
		var failed = 'failed' === state;

		// Connection chrome.
		show( 'swp-conn-strip', connected );
		show( 'swp-connect-card', ! connected );

		// Primary cards (only meaningful when connected; connect hero owns the disconnected view).
		var showClone = connected && ! active && ! ready && ! failed;
		show( 'swp-clone-card', showClone );
		show( 'swp-progress-card', connected && active );
		show( 'swp-success-card', connected && ready );
		show( 'swp-error-card', connected && failed );

		// History shows under the idle clone hero only.
		show( 'swp-history', showClone && hasHistory() );

		$( 'swp-root' ).className = 'swp ' + ( connected ? 'is-connected' : 'is-firstrun' );

		if ( active ) {
			renderProgress( status );
		} else if ( ready ) {
			renderSuccess( status );
		} else if ( failed ) {
			renderError( status );
		}
	}

	// ── Pre-flight manifest + trim deltas ───────────────────────────────────────

	function loadPreflight( force ) {
		post( 'sandywp_cloner_preflight', force ? { force: '1' } : {} ).then( function ( res ) {
			if ( res && res.success && res.data ) {
				preflight = res.data;
				renderManifest();
				renderDeltas();
			} else {
				manifestError();
			}
		} ).catch( manifestError );
	}

	function manifestError() {
		var tilde = '';
		setManifestCell( 'swp-m-db', '—', '' );
		setManifestCell( 'swp-m-files', '—', '' );
		setManifestCell( 'swp-m-time', '—', '' );
		tilde = i18n.preflightFailed || 'Could not size this site.';
		$( 'swp-m-files' ).setAttribute( 'title', tilde );
	}

	function setManifestCell( id, n, unit ) {
		var node = $( id );
		if ( ! node ) {
			return;
		}
		while ( node.firstChild ) {
			node.removeChild( node.firstChild );
		}
		node.appendChild( document.createTextNode( n + ' ' ) );
		if ( unit ) {
			var small = document.createElement( 'small' );
			small.textContent = unit;
			node.appendChild( small );
		}
	}

	function renderManifest() {
		if ( ! preflight ) {
			return;
		}
		var approx = preflight.approximate ? '~' : '';
		var db = sizeParts( preflight.dbBytes );
		var files = sizeParts( preflight.filesBytes );
		setManifestCell( 'swp-m-db', db.n, db.unit );
		setManifestCell( 'swp-m-files', approx + files.n, files.unit );
		setManifestCell( 'swp-m-time', '~' + fmtEstimate( preflight.estimateSeconds ).split( ' ' )[ 0 ], 'min' );
	}

	// Sum the deltas of the currently-checked exclusions.
	function selectedSavings() {
		if ( ! preflight || ! preflight.deltas ) {
			return 0;
		}
		var total = 0;
		var boxes = document.querySelectorAll( '.swp-trim-row input[type=checkbox]' );
		for ( var i = 0; i < boxes.length; i++ ) {
			var key = boxes[ i ].getAttribute( 'data-delta' );
			if ( boxes[ i ].checked && key && preflight.deltas[ key ] ) {
				total += Number( preflight.deltas[ key ] ) || 0;
			}
		}
		return total;
	}

	// Fill each row's "−NN MB" delta, the summary hint, and the clone button text.
	function renderDeltas() {
		if ( ! preflight || ! preflight.deltas ) {
			return;
		}
		var map = {
			exclude_media: 'swp-d-media',
			exclude_revisions: 'swp-d-revisions',
			exclude_spam_comments: 'swp-d-spam',
			exclude_inactive_themes: 'swp-d-themes',
			exclude_inactive_plugins: 'swp-d-plugins'
		};
		var biggest = 0;
		var key;
		for ( key in map ) {
			if ( Object.prototype.hasOwnProperty.call( map, key ) ) {
				biggest = Math.max( biggest, Number( preflight.deltas[ key ] ) || 0 );
			}
		}
		for ( key in map ) {
			if ( Object.prototype.hasOwnProperty.call( map, key ) ) {
				var node = $( map[ key ] );
				if ( ! node ) {
					continue;
				}
				var bytes = Number( preflight.deltas[ key ] ) || 0;
				node.textContent = '−' + fmtSize( bytes );
				node.className = 'swp-delta' + ( bytes > 0 && bytes === biggest ? ' swp-big-save' : '' );
			}
		}
		updateSummary();
	}

	function updateSummary() {
		if ( ! preflight ) {
			return;
		}
		var savings = selectedSavings();
		var total = Number( preflight.totalBytes ) || 0;
		var trimmed = Math.max( 0, total - savings );

		// Rescale the time estimate proportionally to the trimmed size (rough labelled "~").
		var seconds = total > 0 ? ( preflight.estimateSeconds * ( trimmed / total ) ) : preflight.estimateSeconds;
		seconds = Math.max( 60, seconds );

		var hint = $( 'swp-trim-hint' );
		if ( hint ) {
			hint.textContent = savings > 0
				? 'saving ' + fmtSize( savings ) + ' · est. ~' + fmtEstimate( seconds )
				: '';
		}

		var btn = $( 'swp-start' );
		if ( btn && ! btn.disabled ) {
			btn.textContent = sprintf2( i18n.cloneBtnFull || 'Clone to SandyWP %1$s, ~%2$s', fmtSize( trimmed ), fmtEstimate( seconds ) );
		}
	}

	// ── Progress (staged) ───────────────────────────────────────────────────────

	function setStage( id, cls ) {
		var node = $( id );
		if ( node ) {
			node.className = 'swp-stage ' + cls;
		}
	}

	function stageMark( id, symbol ) {
		var node = $( id );
		if ( ! node ) {
			return;
		}
		var mark = node.querySelector( '.swp-mark' );
		if ( mark ) {
			mark.textContent = symbol || '';
		}
	}

	function renderProgress( status ) {
		var state = status.state;
		var pill = $( 'swp-progress-pill' );

		// Map lifecycle → three stages.
		// package: creating/building | upload: uploading | restore: restoring
		var phase = ( 'uploading' === state ) ? 'upload' : ( 'restoring' === state ? 'restore' : 'package' );

		if ( 'package' === phase ) {
			setStage( 'swp-stage-package', 'swp-active' );
			stageMark( 'swp-stage-package', '' );
			setStage( 'swp-stage-upload', 'swp-pending' );
			stageMark( 'swp-stage-upload', '2' );
			setStage( 'swp-stage-restore', 'swp-pending' );
			stageMark( 'swp-stage-restore', '3' );
			if ( pill ) {
				pill.textContent = ( 'queued' === state ) ? 'Queued' : 'Packaging';
			}
		} else if ( 'upload' === phase ) {
			setStage( 'swp-stage-package', 'swp-done' );
			stageMark( 'swp-stage-package', '✓' );
			setStage( 'swp-stage-upload', 'swp-active' );
			stageMark( 'swp-stage-upload', '' );
			setStage( 'swp-stage-restore', 'swp-pending' );
			stageMark( 'swp-stage-restore', '3' );
			if ( pill ) {
				pill.textContent = 'Uploading';
			}
		} else {
			setStage( 'swp-stage-package', 'swp-done' );
			stageMark( 'swp-stage-package', '✓' );
			setStage( 'swp-stage-upload', 'swp-done' );
			stageMark( 'swp-stage-upload', '✓' );
			setStage( 'swp-stage-restore', 'swp-active' );
			stageMark( 'swp-stage-restore', '' );
			if ( pill ) {
				pill.textContent = 'Restoring';
			}
		}

		// Live restore step + bar (only meaningful in the restore phase).
		renderRestore( 'restore' === phase ? status : null );

		// Upload transfer line + bar (only meaningful in the upload phase).
		var line = $( 'swp-upload-line' );
		var bar = $( 'swp-upload-bar' );
		if ( 'upload' === phase && status.bytesTotal ) {
			var parts = [ fmtSize( status.bytesSent || 0 ) + ' of ' + fmtSize( status.bytesTotal ) ];
			if ( status.speed ) {
				parts.push( fmtSpeed( status.speed ) );
			}
			if ( status.etaSeconds ) {
				parts.push( '~' + fmtDuration( status.etaSeconds ) + ' left' );
			}
			if ( line ) {
				line.textContent = parts.join( ' · ' );
			}
			if ( bar ) {
				bar.hidden = false;
			}
			$( 'swp-barfill' ).style.width = Math.max( 2, Math.min( 100, ( ( status.bytesSent || 0 ) / status.bytesTotal ) * 100 ) ) + '%';
		} else {
			if ( line ) {
				// In the restore phase the Upload stage is done, so show a static caption rather than
				// status.message by then that's the live restore step, which belongs only under the
				// Restore stage (set by renderRestore above). Other phases keep the prior behaviour.
				line.textContent = ( 'restore' === phase ) ? 'Upload complete' : ( status.message || '' );
			}
			if ( bar ) {
				bar.hidden = ( 'upload' !== phase );
			}
		}

		// Stuck-at-queued nudge immediate when cron is disabled, else after ~15s.
		if ( 'queued' === state ) {
			queuedPollCount++;
			show( 'swp-alt-clone', C.cronDisabled || queuedPollCount >= 6 );
		} else {
			queuedPollCount = 0;
			show( 'swp-alt-clone', false );
		}
	}

	// Live restore step under the Restore stage: the worker's current message, a real bar when
	// step/totalSteps are known (else an indeterminate sweep so it never looks frozen), and a
	// "last update Xs ago" heartbeat so the user can tell a running restore from a stuck one.
	// `status` is null outside the restore phase, which resets the widgets.
	function renderRestore( status ) {
		var line = $( 'swp-restore-line' );
		var bar = $( 'swp-restore-bar' );
		var fill = $( 'swp-restore-barfill' );
		var beat = $( 'swp-restore-heartbeat' );

		if ( ! status ) {
			restoreSig = '';
			restoreChangedAt = 0;
			if ( bar ) {
				bar.hidden = true;
			}
			if ( beat ) {
				beat.hidden = true;
			}
			return;
		}

		var step = Number( status.restoreStep ) || 0;
		var total = Number( status.restoreTotalSteps ) || 0;
		var known = step > 0 && total > 0;

		if ( line ) {
			line.textContent = status.message || 'Restoring your site on SandyWP…';
		}

		// Track when the displayed step last changed, off the local clock (server time may skew).
		var sig = ( status.message || '' ) + '|' + step + '/' + total;
		var now = Date.now();
		if ( sig !== restoreSig ) {
			restoreSig = sig;
			restoreChangedAt = now;
		}

		if ( bar && fill ) {
			bar.hidden = false;
			if ( known ) {
				fill.className = 'swp-bar-fill';
				fill.style.width = Math.max( 2, Math.min( 100, ( step / total ) * 100 ) ) + '%';
			} else {
				// No numbered step yet sweep an indeterminate segment instead of a frozen/empty bar.
				fill.className = 'swp-bar-fill swp-indeterminate';
				fill.style.width = '';
			}
		}

		if ( beat ) {
			var secs = restoreChangedAt ? Math.max( 0, Math.round( ( now - restoreChangedAt ) / 1000 ) ) : 0;
			var label = known ? ( 'Step ' + step + ' of ' + total + ' · ' ) : '';
			beat.textContent = label + 'last update ' + fmtDuration( secs ) + ' ago';
			beat.hidden = false;
		}
	}

	// ── Success ─────────────────────────────────────────────────────────────────

	function renderSuccess( status ) {
		var url = status.siteUrl || '';
		$( 'swp-success-url' ).textContent = url;
		var open = $( 'swp-open' );
		open.href = status.magicLoginUrl || url;
		$( 'swp-visit' ).href = url;

		var bits = [];
		if ( status.elapsedSeconds ) {
			bits.push( 'Cloned in ' + fmtDuration( status.elapsedSeconds ) );
		}
		if ( status.sizeBytes ) {
			bits.push( fmtSize( status.sizeBytes ) );
		}
		$( 'swp-success-sub' ).textContent = bits.join( ' · ' );

		// Expiry clause only if the server told us one (don't fake it).
		var note = $( 'swp-expiry-note' );
		if ( note ) {
			if ( status.expiresInDays ) {
				note.textContent = 'The one-click login link works once · sandbox expires in ' + status.expiresInDays + ' days';
			} else {
				note.textContent = 'The one-click login link works once.';
			}
		}
	}

	// ── Failure (error-code → hint mapping) ─────────────────────────────────────

	// Classify a raw server failure message into an actionable card.
	function classifyError( message ) {
		var text = String( message || '' ).toLowerCase();
		var mediaBytes = preflight && preflight.deltas ? ( Number( preflight.deltas.exclude_media ) || 0 ) : 0;
		var total = preflight ? ( Number( preflight.totalBytes ) || 0 ) : 0;
		var trimmed = Math.max( 0, total - mediaBytes );

		if ( /quota|storage|limit|exceed|too large|space/.test( text ) ) {
			var hint = 'Trim the clone skipping the media library drops this site by ' + fmtSize( mediaBytes ) + '. Or free up space by deleting an old sandbox.';
			return {
				kind: 'quota',
				message: message,
				hint: hint,
				retryMedia: mediaBytes > 0 ? trimmed : 0
			};
		}
		if ( /auth|token|unauthor|forbidden|401|403|insufficient_scope|invalid_grant/.test( text ) ) {
			return { kind: 'auth', message: message, hint: 'Your connection needs refreshing. Reconnect this site to SandyWP and try again.', reconnect: true };
		}
		if ( /network|timeout|timed out|temporar|econn|dns|unreachable|5\d\d/.test( text ) ) {
			return { kind: 'network', message: message, hint: 'A network hiccup interrupted the clone. Wait a moment and try again.', retry: true };
		}
		return { kind: 'unknown', message: message, hint: '', diagnostics: true };
	}

	function renderError( status ) {
		var info = classifyError( status.message );
		lastError = info;

		$( 'swp-err-message' ).textContent = info.message || ( i18n.failed || 'Could not finish the clone.' );

		var hintWrap = $( 'swp-err-hint' );
		if ( info.hint ) {
			$( 'swp-err-hint-text' ).textContent = info.hint;
			hintWrap.hidden = false;
		} else {
			hintWrap.hidden = true;
		}

		var retry = $( 'swp-err-retry' );
		var reconnect = $( 'swp-err-reconnect' );
		retry.hidden = true;
		reconnect.hidden = true;

		if ( info.retryMedia ) {
			retry.hidden = false;
			retry.textContent = sprintf1( i18n.retryNoMedia || 'Retry without media', '' ).trim() + ' ' + fmtSize( info.retryMedia );
			retry.setAttribute( 'data-retry', 'media' );
		} else if ( info.retry ) {
			retry.hidden = false;
			retry.textContent = 'Retry';
			retry.setAttribute( 'data-retry', 'plain' );
		}
		if ( info.reconnect ) {
			reconnect.hidden = false;
		}
	}

	// ── History ─────────────────────────────────────────────────────────────────

	function hasHistory() {
		return Array.isArray( C.history ) && C.history.length > 0;
	}

	function renderHistory() {
		var list = $( 'swp-history-list' );
		if ( ! list ) {
			return;
		}
		while ( list.firstChild ) {
			list.removeChild( list.firstChild );
		}
		var items = C.history || [];
		for ( var i = 0; i < items.length; i++ ) {
			var entry = items[ i ];
			var row = document.createElement( 'div' );
			row.className = 'swp-h-row';

			var date = document.createElement( 'span' );
			date.className = 'swp-h-date';
			date.textContent = entry.date || '';

			var host = document.createElement( 'span' );
			host.className = 'swp-h-url';
			host.textContent = entry.host || entry.url;

			var size = document.createElement( 'span' );
			size.className = 'swp-h-size';
			size.textContent = entry.size || '';

			var open = document.createElement( 'a' );
			open.className = 'swp-h-open';
			open.href = entry.url;
			open.target = '_blank';
			open.rel = 'noopener';
			open.textContent = 'Open →';

			row.appendChild( date );
			row.appendChild( host );
			row.appendChild( size );
			row.appendChild( open );
			list.appendChild( row );
		}
	}

	// ── Polling ─────────────────────────────────────────────────────────────────

	function tick() {
		post( 'sandywp_cloner_status' ).then( function ( res ) {
			if ( res && res.success ) {
				applyState( res.data );
				if ( -1 === ACTIVE.indexOf( res.data && res.data.state ) ) {
					stop();
				}
			}
		} ).catch( function () {} );
	}

	function start() {
		stop();
		poll = window.setInterval( tick, 2500 );
		tick();
	}

	function stop() {
		if ( poll ) {
			window.clearInterval( poll );
			poll = null;
		}
	}

	// ── Clone start ─────────────────────────────────────────────────────────────

	function checked( id ) {
		var node = $( id );
		return node && node.checked ? '1' : '0';
	}

	function exportOptions( overrides ) {
		var opts = {
			exclude_media: checked( 'swp-x-media' ),
			exclude_revisions: checked( 'swp-x-revisions' ),
			exclude_spam_comments: checked( 'swp-x-spam' ),
			exclude_inactive_themes: checked( 'swp-x-themes' ),
			exclude_inactive_plugins: checked( 'swp-x-plugins' )
		};
		return Object.assign( opts, overrides || {} );
	}

	function tokenValue() {
		var node = $( 'swp-token' );
		return node ? node.value.trim() : '';
	}

	function baseValue() {
		var node = $( 'swp-base' );
		return node ? node.value.trim() : '';
	}

	function onStart( overrides ) {
		$( 'swp-start' ).disabled = true;
		applyState( { state: 'queued', percent: 2, message: i18n.starting || 'Starting…' } );
		post( 'sandywp_cloner_start', Object.assign( { base_url: baseValue() }, exportOptions( overrides ) ) ).then( function ( res ) {
			if ( res && res.success ) {
				start();
			} else {
				window.alert( ( res && res.data && res.data.message ) || i18n.failed || 'Could not start the clone.' );
				$( 'swp-start' ).disabled = false;
				applyState( { state: 'idle' } );
			}
		} ).catch( function () {
			window.alert( i18n.failed || 'Could not start the clone.' );
			$( 'swp-start' ).disabled = false;
			applyState( { state: 'idle' } );
		} );
	}

	// ── Connect flow ────────────────────────────────────────────────────────────

	function onConnect() {
		var btn = $( 'swp-connect' );
		btn.disabled = true;
		btn.textContent = i18n.connecting || 'Connecting…';
		post( 'sandywp_cloner_connect_start' ).then( function ( res ) {
			if ( res && res.success && res.data && res.data.url ) {
				window.location.href = res.data.url;
			} else {
				btn.disabled = false;
				btn.textContent = 'Connect to SandyWP';
				window.alert( ( res && res.data && res.data.message ) || i18n.connectFailed );
			}
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = 'Connect to SandyWP';
			window.alert( i18n.connectFailed );
		} );
	}

	function onDisconnect() {
		if ( ! window.confirm( i18n.disconnectConfirm || 'Disconnect this site from SandyWP?' ) ) {
			return;
		}
		var btn = $( 'swp-disconnect' );
		btn.disabled = true;
		btn.textContent = i18n.disconnecting || 'Disconnecting…';
		post( 'sandywp_cloner_disconnect' ).then( function ( res ) {
			if ( res && res.success ) {
				C.connected = false;
				C.accountEmail = '';
				applyState( { state: 'idle' } );
			} else {
				btn.disabled = false;
				btn.textContent = 'Disconnect';
				window.alert( ( res && res.data && res.data.message ) || i18n.disconnectFailed );
			}
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = 'Disconnect';
			window.alert( i18n.disconnectFailed );
		} );
	}

	// ── Manual token fallback (paste + inline validation + save) ────────────────

	var validatedEmail = '';

	function onTokenToggle() {
		var wrap = $( 'swp-token-fallback' );
		if ( wrap ) {
			wrap.hidden = ! wrap.hidden;
		}
	}

	function onTokenBlur() {
		var token = tokenValue();
		var valid = $( 'swp-token-valid' );
		if ( ! token || ! valid ) {
			return;
		}
		valid.hidden = false;
		valid.className = 'swp-valid swp-valid-pending';
		valid.textContent = i18n.validating || 'Checking…';
		post( 'sandywp_cloner_validate_token', { token: token } ).then( function ( res ) {
			if ( res && res.success ) {
				validatedEmail = ( res.data && res.data.email ) || '';
				valid.className = 'swp-valid swp-valid-ok';
				valid.textContent = '✓ ' + sprintf1( i18n.validOk || 'Valid connected as %s', validatedEmail );
			} else {
				validatedEmail = '';
				valid.className = 'swp-valid swp-valid-bad';
				valid.textContent = ( res && res.data && res.data.message ) || i18n.validFail || 'That token was not accepted.';
			}
		} ).catch( function () {
			validatedEmail = '';
			valid.className = 'swp-valid swp-valid-bad';
			valid.textContent = i18n.validFail || 'That token was not accepted.';
		} );
	}

	function onSave() {
		var token = tokenValue();
		if ( ! token ) {
			window.alert( i18n.required || 'Paste your API token first.' );
			return;
		}
		var btn = $( 'swp-save' );
		btn.disabled = true;
		btn.textContent = i18n.saving || 'Saving…';
		post( 'sandywp_cloner_save', { base_url: baseValue(), token: token, email: validatedEmail } ).then( function ( res ) {
			btn.disabled = false;
			btn.textContent = 'Save & continue';
			if ( res && res.success ) {
				C.connected = true;
				C.accountEmail = validatedEmail;
				if ( validatedEmail ) {
					var emailNode = $( 'swp-conn-email' );
					if ( emailNode ) {
						emailNode.textContent = validatedEmail;
					}
				}
				applyState( { state: 'idle' } );
				loadPreflight( false );
			} else {
				window.alert( ( res && res.data && res.data.message ) || i18n.saveFailed || 'Could not save the token.' );
			}
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = 'Save & continue';
			window.alert( i18n.saveFailed || 'Could not save the token.' );
		} );
	}

	// ── Cancel / dismiss / retry ────────────────────────────────────────────────

	function onCancel() {
		if ( ! window.confirm( i18n.cancelConfirm || 'Cancel this clone?' ) ) {
			return;
		}
		$( 'swp-cancel' ).disabled = true;
		post( 'sandywp_cloner_cancel' ).then( function () {
			$( 'swp-cancel' ).disabled = false;
			stop();
			applyState( { state: 'idle' } );
		} ).catch( function () {
			$( 'swp-cancel' ).disabled = false;
			stop();
			applyState( { state: 'idle' } );
		} );
	}

	function onDismiss() {
		stop();
		applyState( { state: 'idle' } );
		post( 'sandywp_cloner_reset' ).catch( function () {} );
	}

	function onRetry() {
		var mode = $( 'swp-err-retry' ).getAttribute( 'data-retry' );
		post( 'sandywp_cloner_reset' ).catch( function () {} ).then( function () {
			if ( 'media' === mode ) {
				// Pre-check the media exclusion, then start.
				var media = $( 'swp-x-media' );
				if ( media ) {
					media.checked = true;
				}
				onStart( { exclude_media: '1' } );
			} else {
				onStart();
			}
		} );
	}

	function onCopy() {
		var text = $( 'swp-success-url' ).textContent;
		var btn = $( 'swp-copy' );
		var done = function () {
			btn.textContent = i18n.copied || 'Copied';
			window.setTimeout( function () {
				btn.textContent = i18n.copy || 'Copy';
			}, 1600 );
		};
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( done ).catch( done );
		} else {
			var ta = document.createElement( 'textarea' );
			ta.value = text;
			document.body.appendChild( ta );
			ta.select();
			try {
				document.execCommand( 'copy' );
			} catch ( e ) {}
			document.body.removeChild( ta );
			done();
		}
	}

	// ── Diagnostics (unchanged behaviour, restyled markup) ──────────────────────

	function onDiagnose() {
		var btn = $( 'swp-diag-run' );
		btn.disabled = true;
		btn.textContent = i18n.diagRunning || 'Running…';
		post( 'sandywp_cloner_diagnose' ).then( function ( res ) {
			btn.disabled = false;
			btn.textContent = i18n.diagRun || 'Run diagnostics';
			if ( res && res.success ) {
				renderDiagResults( res.data );
			} else {
				window.alert( ( res && res.data && res.data.message ) || i18n.diagFailed || 'Diagnostics request failed.' );
			}
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = i18n.diagRun || 'Run diagnostics';
			window.alert( i18n.diagFailed || 'Diagnostics request failed.' );
		} );
	}

	function renderDiagResults( data ) {
		var results = $( 'swp-diag-results' );
		while ( results.firstChild ) {
			results.removeChild( results.firstChild );
		}
		var checks = data.checks || [];
		var ul = document.createElement( 'ul' );
		ul.className = 'swp-diag-list';
		for ( var i = 0; i < checks.length; i++ ) {
			var check = checks[ i ];
			var cls = 'swp-diag-item ' + ( check.pass === true ? 'is-pass' : check.pass === false ? 'is-fail' : 'is-info' );
			var li = document.createElement( 'li' );
			li.className = cls;
			var icon = document.createElement( 'span' );
			icon.className = 'swp-diag-icon';
			icon.setAttribute( 'aria-hidden', 'true' );
			var body = document.createElement( 'span' );
			body.className = 'swp-diag-body';
			var label = document.createElement( 'span' );
			label.className = 'swp-diag-label';
			label.textContent = check.label;
			var detail = document.createElement( 'span' );
			detail.className = 'swp-diag-detail';
			detail.textContent = check.detail;
			body.appendChild( label );
			body.appendChild( detail );
			li.appendChild( icon );
			li.appendChild( body );
			ul.appendChild( li );
		}
		results.appendChild( ul );
		results.hidden = false;
		show( 'swp-diag-force', !! data.can_force );
		var log = $( 'swp-diag-log' );
		var pre = $( 'swp-diag-log-pre' );
		var lines = data.log || [];
		pre.textContent = lines.length > 0 ? lines.join( '\n' ) : ( i18n.logEmpty || 'No log entries yet.' );
		log.hidden = false;
	}

	function onForceRun( e ) {
		var btn = e.currentTarget;
		var origText = btn.textContent;
		btn.disabled = true;
		btn.textContent = i18n.forceRunning || 'Starting…';
		post( 'sandywp_cloner_force_run' ).then( function ( res ) {
			if ( res && res.success ) {
				show( 'swp-alt-clone', false );
				show( 'swp-diag-force', false );
				queuedPollCount = 0;
				var pill = $( 'swp-progress-pill' );
				if ( pill ) {
					pill.textContent = 'Packaging';
				}
				start();
			} else {
				btn.disabled = false;
				btn.textContent = origText;
				window.alert( ( res && res.data && res.data.message ) || i18n.forceRunFailed || 'Could not force-run the clone.' );
			}
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = origText;
			window.alert( i18n.forceRunFailed || 'Could not force-run the clone.' );
		} );
	}

	// Dismiss the connect-outcome notice and strip its query args from the URL so a reload doesn't
	// re-render it (the notice is server-rendered from ?sandywp_connect_done=…).
	function onNoticeDismiss() {
		var notice = $( 'swp-notice' ) || document.querySelector( '.swp-notice' );
		if ( notice && notice.parentNode ) {
			notice.parentNode.removeChild( notice );
		}
		try {
			var url = new URL( window.location.href );
			url.searchParams.delete( 'sandywp_connect_done' );
			url.searchParams.delete( 'sandywp_connect_msg' );
			window.history.replaceState( {}, document.title, url.pathname + url.search );
		} catch ( e ) {}
	}

	// ── Bindings ────────────────────────────────────────────────────────────────

	function on( id, event, handler ) {
		var node = $( id );
		if ( node ) {
			node.addEventListener( event, handler );
		}
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		on( 'swp-start', 'click', function () { onStart(); } );
		on( 'swp-connect', 'click', onConnect );
		on( 'swp-disconnect', 'click', onDisconnect );
		on( 'swp-token-toggle', 'click', onTokenToggle );
		on( 'swp-token', 'blur', onTokenBlur );
		on( 'swp-save', 'click', onSave );
		on( 'swp-cancel', 'click', onCancel );
		on( 'swp-dismiss', 'click', onDismiss );
		on( 'swp-err-dismiss', 'click', onDismiss );
		on( 'swp-err-retry', 'click', onRetry );
		on( 'swp-copy', 'click', onCopy );
		on( 'swp-clone-alt', 'click', onForceRun );
		on( 'swp-diag-run', 'click', onDiagnose );
		on( 'swp-force-run', 'click', onForceRun );
		on( 'swp-notice-dismiss', 'click', onNoticeDismiss );

		// Reconnect CTA on the error card starts the OAuth flow (or reveals the token field).
		on( 'swp-err-reconnect', 'click', function ( e ) {
			e.preventDefault();
			onConnect();
		} );

		// Live trim deltas: recompute summary + button on any exclusion toggle.
		var boxes = document.querySelectorAll( '.swp-trim-row input[type=checkbox]' );
		for ( var i = 0; i < boxes.length; i++ ) {
			boxes[ i ].addEventListener( 'change', updateSummary );
		}

		renderHistory();

		var init = C.initial || { state: 'idle' };
		applyState( init );

		// Load the pre-flight manifest when connected and idle (skeleton shows meanwhile).
		if ( C.connected && -1 === ACTIVE.indexOf( init.state ) && 'ready' !== init.state && 'failed' !== init.state ) {
			loadPreflight( false );
		}
		if ( -1 !== ACTIVE.indexOf( init.state ) ) {
			start();
		}
	} );
}() );
