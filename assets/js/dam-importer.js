/**
 * Copy-mode WP→DAM import — the per-attachment button's click handler
 * (Phase 12 session `12.6b`). The bulk-action surface needs no JS of its own
 * (a native list-table submit, handled entirely server-side); this file only
 * exists for the second approved surface, `attachment_fields_to_edit`'s
 * button, and for the list-view badge staying correct without a reload.
 *
 * Event delegation on `document` (not a direct listener on the button) is
 * deliberate: the button this file targets is rendered by WP core's own
 * Backbone `AttachmentCompat` view inside the `wp.media` grid modal, which
 * re-renders the whole compat form every time a different attachment is
 * selected — a direct listener attached once at page load would be looking
 * at DOM nodes WP has since thrown away.
 *
 * @package Brawnbase
 */

( function () {
	'use strict';

	/**
	 * Reads `window.brawnbaseDamImporter`, localized by
	 * `Brawnbase_Dam_Importer::enqueue_assets()`. Absent whenever this
	 * script wasn't enqueued at all (the same connected/can-upload gate that
	 * script lives behind), so every function below no-ops without it.
	 */
	var settings = window.brawnbaseDamImporter || null;

	document.addEventListener( 'DOMContentLoaded', function () {
		if ( ! settings ) {
			return;
		}

		document.addEventListener( 'click', handleClick );
	} );

	function handleClick( event ) {
		var button = event.target.closest( '.brawnbase-dam-import-button' );

		if ( ! button || button.disabled ) {
			return;
		}

		event.preventDefault();
		importAttachment( button );
	}

	function importAttachment( button ) {
		var attachmentId = button.getAttribute( 'data-attachment-id' );
		var wrapper = button.closest( '.brawnbase-dam-import-field' );
		var statusEl = wrapper ? wrapper.querySelector( '.brawnbase-dam-import-status' ) : null;

		button.disabled = true;
		setStatus( statusEl, settings.importingLabel, '' );

		var body = new window.URLSearchParams();
		body.set( 'action', 'brawnbase_dam_import_attachment' );
		body.set( 'nonce', settings.nonce );
		body.set( 'attachment_id', attachmentId || '' );

		window
			.fetch( settings.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString(),
			} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( json && json.success ) {
					onImported( wrapper, json.data );
					updateListRow( attachmentId );

					return;
				}

				button.disabled = false;
				setStatus( statusEl, ( json && json.data && json.data.message ) || settings.errorLabel, 'is-error' );
			} )
			.catch( function () {
				button.disabled = false;
				setStatus( statusEl, settings.errorLabel, 'is-error' );
			} );
	}

	function onImported( wrapper, data ) {
		if ( ! wrapper ) {
			return;
		}

		var label = data && data.alreadyImported ? settings.alreadyImportedLabel : settings.importedLabel;

		wrapper.outerHTML =
			'<span class="brawnbase-dam-import-status is-done">' + escapeHtml( label ) + '</span>';
	}

	/**
	 * The List-view column ({@see Brawnbase_Dam_Importer::render_list_column()})
	 * is a plain server-rendered cell with no reactive binding to the modal
	 * above it — importing from the details pane wouldn't otherwise update
	 * that row's badge until the next full page load. Best-effort: if the
	 * row isn't on screen (Grid mode, or a different page of the list), this
	 * is simply a no-op.
	 */
	function updateListRow( attachmentId ) {
		if ( ! attachmentId ) {
			return;
		}

		var row = document.getElementById( 'post-' + attachmentId );
		var cell = row ? row.querySelector( '.column-brawnbase_dam' ) : null;

		if ( ! cell ) {
			return;
		}

		// Built via DOM APIs rather than string-concatenated HTML —
		// `escapeHtml()` below is only safe for TEXT content (it round-trips
		// through `textContent`), not for interpolating into an attribute
		// value like `title="..."`; `setAttribute()` sidesteps that
		// distinction entirely rather than needing a second, attribute-aware
		// escaper (`/code-review high` finding).
		var badge = document.createElement( 'span' );
		badge.className = 'brawnbase-dam-import-badge is-done';
		badge.setAttribute( 'title', settings.alreadyImportedLabel );
		badge.innerHTML = '&#10003;';

		cell.innerHTML = '';
		cell.appendChild( badge );
	}

	function setStatus( statusEl, message, className ) {
		if ( ! statusEl ) {
			return;
		}

		statusEl.textContent = message;
		statusEl.className = 'brawnbase-dam-import-status' + ( className ? ' ' + className : '' );
	}

	function escapeHtml( value ) {
		var div = document.createElement( 'div' );
		div.textContent = String( value );

		return div.innerHTML;
	}
} )();
