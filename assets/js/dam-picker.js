/**
 * The native `wp.media` "Brawnbase Library" picker tab (Phase 4 session
 * 4.10b). Patches `wp.media.view.MediaFrame.Select.prototype` directly —
 * the same native `createStates`/`browseRouter`/`content:render:`
 * extension points core itself uses to wire the built-in "Upload
 * Files"/"Media Library" tabs — rather than inventing a parallel modal,
 * matching `4.1b`'s "native wp.media convention, not invented" spec.
 * Prototype-patching (not subclassing `Select` and reassigning the
 * exported name) is deliberate: `wp.media.view.MediaFrame.Post` — the
 * frame behind the Classic Editor's/`wp_editor()`'s "Add Media" button —
 * is itself `Select.extend({...})`, captured at `media-views.js` load
 * time, so only mutating the shared prototype object reaches it too.
 *
 * This file never calls the Brawnbase cloud directly (`ADR-0011`/
 * `docs/TECHNICAL_FOUNDATION.md` §3: never expose the site's own bearer
 * credential to browser JS) — every read/write goes through this plugin's
 * own nonce-protected `admin-ajax.php` actions
 * (`Brawnbase_Dam_Picker::ajax_list_page()`/`ajax_library_context()`/
 * `ajax_mint_grant()`/`ajax_upload()`), which proxy to the cloud
 * server-side.
 *
 * Session `12.2c` rewrote the library read from one whole-library fetch to
 * server-driven paging behind a short-lived, human-initiated read grant
 * (`12.2b`'s cloud half) — see `loadInitial()`/`loadMore()`/`ensureGrant()`
 * below for the new lifecycle. `dam-picker.css`'s own file docblock still
 * describes the unrelated brand-layer concerns that carry over unchanged.
 */
( function ( window, document, wp, $ ) {
	'use strict';

	if ( typeof wp === 'undefined' || ! wp.media || ! wp.media.view || ! wp.media.view.MediaFrame ) {
		return;
	}

	var l10n = window.brawnbaseDamPicker || {};
	var STATE_ID = 'brawnbase-library';
	var KIND_LABEL_FALLBACK = {
		image: 'Images',
		video: 'Video',
		audio: 'Audio',
		document: 'Documents',
	};
	/**
	 * Marks an `Attachment` model this file constructed, so the teardown in
	 * `BrawnbaseLibraryView#remove` can withdraw OUR selection from the
	 * frame's shared `Selection` without disturbing anything the user picked
	 * in a native tab. Deliberately a model attribute rather than a
	 * module-level reference: the same `Selection` is shared across every
	 * router tab, and `wp.media` may hold more than one frame per page.
	 */
	var BRAWNBASE_ASSET_FLAG = 'brawnbaseAssetId';

	/**
	 * How long before a held grant's own reported expiry this file re-mints
	 * proactively rather than waiting for a 403 — a paging session that
	 * happens to fire its next request in the last few seconds of the TTL
	 * should not eat a round trip's worth of latency on a doomed request.
	 */
	var GRANT_EXPIRY_MARGIN_MS = 5000;

	// Verbatim from the dashboard's own `SORT_LABELS`
	// (`resources/js/features/dam/dam-library.tsx`) — the two surfaces browse
	// the same library, so the same action must not be named two ways. An
	// earlier draft wrote "Name (A–Z)" here while claiming parity in the
	// comment below (`/code-review high 209`).
	var SORT_ORDER_FALLBACK = {
		newest: 'Newest first',
		oldest: 'Oldest first',
		name: 'Name A–Z',
		largest: 'Largest first',
	};

	/**
	 * Substitutes `%s`/`%1$s`/`%2$s` placeholders in a translated string.
	 *
	 * Exists because `String.prototype.replace` with a STRING replacement
	 * treats `$` specially in the replacement text: an asset named
	 * `q4-price$&.png` makes `$&` expand to the matched placeholder, so
	 * "Select q4-price$&.png" rendered as "Select q4-price%s.png"
	 * (`/code-review high 209` finding). Filenames reach these strings
	 * directly and `UploadDamAssetRequest` does not strip `$` the way WP's
	 * own `sanitize_file_name()` would, so the value is genuinely
	 * user-controlled. A replacement FUNCTION receives the value verbatim
	 * with no `$` interpretation, which is why every substitution goes
	 * through here rather than through an inline `.replace()`.
	 */
	function format( template, values ) {
		var replacements = Array.isArray( values ) ? values : [ values ];

		return String( template ).replace( /%(?:(\d+)\$)?s/g, function ( match, position ) {
			var index = position ? parseInt( position, 10 ) - 1 : 0;

			return 'undefined' === typeof replacements[ index ] ? match : String( replacements[ index ] );
		} );
	}

	/**
	 * Counted in binary, to match `UsageApi`'s own `1024 ** 3` storage
	 * arithmetic and the dashboard's storage card, and labelled KB/MB/GB as
	 * both do — a picker reading "1.1 GB" beside a dashboard reading "1 GB"
	 * for the same bytes is the kind of drift `AGENTS.md`'s no-hardcoding rule
	 * exists to prevent, so the unit base is stated once here rather than
	 * assumed per call site. A whole size drops its ".0", as the dashboard's.
	 */
	function formatBytes( bytes ) {
		var units = l10n.byteUnits || [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		var value = Number( bytes ) || 0;
		var unitIndex = 0;

		while ( value >= 1024 && unitIndex < units.length - 1 ) {
			value /= 1024;
			unitIndex += 1;
		}

		// Whole bytes never need a decimal; everything else reads better with
		// at most one (`1.4 MB`, not `1.43871 MB`; `1 GB`, not `1.0 GB`).
		var rounded = 0 === unitIndex ? String( value ) : String( Number( value.toFixed( 1 ) ) );

		return rounded + ' ' + units[ unitIndex ];
	}

	/**
	 * Builds the picker's DOM node tree without any HTML-string
	 * concatenation — every dynamic value (filenames, folder names, site
	 * names) is set via `textContent`, never `innerHTML`, so nothing a
	 * workspace member has named an asset/folder can execute as markup.
	 */
	function el( tag, className, text ) {
		var node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( 'undefined' !== typeof text && null !== text ) {
			node.textContent = text;
		}

		return node;
	}

	/**
	 * The card a refused call carried (`26.3d`): the pause's, or the
	 * reconnect's after a lift. Null when it was refused for any other reason.
	 *
	 * @param {jqXHR} jqXHR A failed request.
	 * @return {Object|null}
	 */
	function containmentOf( jqXHR ) {
		var json = jqXHR && jqXHR.responseJSON;
		var data = json && json.data;

		return data ? data.reconnect || data.paused || null : null;
	}

	/**
	 * The picker's own two-pane library content view — folder list left,
	 * search/filter toolbar + asset grid center, `.media-sidebar` right for
	 * the selected asset's details (`4.1b`'s approved layout, translated
	 * from `resources/js/features/dam/dam-library.tsx`'s established shape
	 * — cross-site usage was part of that original layout too, dropped from
	 * the sidebar in `4.10c` part 2, see `renderSidebar()`'s own docblock).
	 *
	 * `12.2c`: the library is now fetched a page at a time, behind a
	 * short-lived read grant this view acquires on construction and re-mints
	 * on expiry — never falling back to a grant-free read (`ensureGrant()`/
	 * `requestWithGrant()`). Search/filter/sort moved server-side, so they no
	 * longer slice an already-loaded array; each change re-queries the first
	 * page (`reloadAssets()`).
	 */
	var BrawnbaseLibraryView = wp.media.View.extend( {
		className: 'brawnbase-dam-picker',

		events: {
			'click .brawnbase-dam-picker__upload-button': 'triggerUpload',
			'change .brawnbase-dam-picker__upload-input': 'handleUploadChange',
			'input .brawnbase-dam-picker__search': 'handleSearchInput',
			'change .brawnbase-dam-picker__type-filter': 'handleFilterChange',
			'change .brawnbase-dam-picker__sort': 'handleFilterChange',
		},

		initialize: function () {
			this.folders = [];
			this.assets = [];
			this.storage = null;
			this.activeFolderId = null;
			this.query = '';
			this.kindFilter = 'all';
			this.sortOrder = 'newest';
			this.selectedAsset = null;

			this.grantToken = null;
			this.grantExpiresAt = null;
			this.mintInFlight = null;

			// `bootstrapping`/`loadError` gate the WHOLE-view status message
			// (nothing has ever rendered yet — see `render()`); `gridBusy`/
			// `gridError` gate a scoped RELOAD (folders/toolbar/sidebar stay
			// put, only the grid area changes — see `renderGrid()`).
			// `loadingMore`/`loadMoreError` gate pagination continuation,
			// which never disturbs assets already on screen.
			this.bootstrapping = true;
			this.loadError = false;
			this.gridBusy = false;
			this.gridError = false;
			this.loadingMore = false;
			this.loadMoreError = false;

			this.nextCursor = null;
			this.hasMore = false;
			this.searchDebounceTimer = null;

			// Bumped by every `loadAssetsPage()` call and checked before that
			// call's response is allowed to mutate `assets`/`nextCursor`/
			// `hasMore` — the guard against a stale `loadMore()` continuation
			// resolving after a folder/search/sort change has already reset
			// the list out from under it (or the reverse), which would
			// otherwise silently mix two different queries' results together.
			this.requestGeneration = 0;

			// `12.10a`: a paused site's library is refused by the cloud, uploads
			// and the read grant alike, so a paused tab mints nothing and draws
			// the pause instead (`renderContainment()`). The words come from
			// `Brawnbase_Containment::paused_view_model()`, the same the
			// settings page shows. After a lift (`26.3d`) the credential is
			// gone, so the tab draws the reconnect card instead.
			this.containment = l10n.reconnect || l10n.paused || null;

			if ( ! this.containment ) {
				this.loadInitial();
				return;
			}

			this.bootstrapping = false;

			// A remembered pause may have been lifted since: ask once.
			if ( ! l10n.reconnect ) {
				this.recheckContainment();
			}
		},

		/**
		 * Withdraws this tab's own selection from the frame's shared
		 * `Selection` when the view is torn down — i.e. when the user
		 * switches to "Upload Files"/"Media Library", or the modal closes
		 * (session `4.10c`).
		 *
		 * Without this, picking a Brawnbase asset and then switching to the
		 * native "Media Library" tab left our synthetic, id-less
		 * `Attachment` sitting in that shared collection, so core rendered
		 * its own ATTACHMENT DETAILS panel for a post that does not exist:
		 * a broken thumbnail, an R2 URL in the "File URL" box, and editable
		 * Alt Text/Title/Caption/Description fields that write nowhere,
		 * beside a grid reading "No items found". Reported from a real
		 * install, reproduced from the shared-`Selection` design that
		 * `brawnbaseSelectAsset` deliberately relies on — the fix is to
		 * scope the selection's LIFETIME to this tab, not to stop sharing
		 * the collection (which is what makes the native toolbar work).
		 *
		 * Only models this file flagged are removed, so a native selection
		 * made in another tab is never disturbed. Insert/Set-featured-image
		 * are unaffected: core's toolbar handler reads the selection and
		 * performs the insert BEFORE the frame tears its views down.
		 */
		remove: function () {
			this.clearBrawnbaseSelection();
			window.clearTimeout( this.searchDebounceTimer );

			return wp.media.View.prototype.remove.apply( this, arguments );
		},

		clearBrawnbaseSelection: function () {
			var state = this.controller && this.controller.state && this.controller.state();
			var selection = state && state.get( 'selection' );

			if ( ! selection ) {
				return;
			}

			var ours = selection.filter( function ( model ) {
				return !! model.get( BRAWNBASE_ASSET_FLAG );
			} );

			if ( ours.length ) {
				selection.remove( ours );
			}
		},

		render: function () {
			this.$el.empty();

			if ( this.containment ) {
				this.$el.append( this.renderContainment( this.containment ) );

				return this;
			}

			// Nothing has successfully loaded yet — the same whole-view
			// status message `renderStatusOnly()` used to show, now folded
			// in here since it is only ever needed at this one moment.
			// `bootstrapping` STAYS true on a failed initial load (see
			// `loadInitial()`'s own `.fail()` handler) precisely so this
			// branch keeps rendering the error instead of falling through to
			// an empty folders/toolbar/grid layout with nothing loaded to
			// show — a bug review caught this reading as a false "no assets"
			// empty state when the real cause was a failed request.
			if ( this.bootstrapping ) {
				this.$el.append( el(
					'p',
					'brawnbase-dam-picker__status' + ( this.loadError ? ' is-error' : '' ),
					this.loadError
						? ( l10n.errorLabel || 'Could not load your Brawnbase library. Please try again.' )
						: ( l10n.loadingLabel || 'Loading…' )
				) );

				if ( this.loadError ) {
					this.$el.append( this.retryButton( this.loadInitial.bind( this ) ) );
				}

				return this;
			}

			this.$el.append( this.buildLayout() );
			this.renderFolders();
			this.renderToolbar();
			this.renderGrid();
			this.renderSidebar();

			return this;
		},

		/**
		 * Switches the tab to the pause, or to the reconnect after a lift,
		 * when a refused call says so (`Brawnbase_Dam_Picker::respond()`,
		 * `26.3d`), whichever call found out: the first grant, a page, an
		 * upload.
		 *
		 * @param {jqXHR} jqXHR The refused request.
		 * @return {boolean} Whether it was either.
		 */
		showContainmentFrom: function ( jqXHR ) {
			var containment = containmentOf( jqXHR );

			if ( ! containment ) {
				return false;
			}

			this.containment = containment;
			this.bootstrapping = false;
			this.render();

			return true;
		},

		/**
		 * Asks once whether a remembered pause still holds
		 * (`Brawnbase_Dam_Picker::ajax_containment()`, `26.3d`), since a
		 * paused tab sends nothing else and would otherwise go on drawing a
		 * pause that was lifted. Still paused: redraws it. Lifted: the
		 * reconnect card. Over: the library. A failed check leaves the tab as
		 * it is.
		 */
		recheckContainment: function () {
			var view = this;

			$.post( l10n.ajaxUrl, { action: 'brawnbase_dam_containment', nonce: l10n.nonce } ).done( function ( response ) {
				var data = response && response.success ? response.data : null;

				if ( ! data ) {
					return;
				}

				view.containment = data.reconnect || data.paused || null;

				if ( view.containment ) {
					view.render();
					return;
				}

				view.bootstrapping = true;
				view.render();
				view.loadInitial();
			} );
		},

		/**
		 * The paused card (`12.10a`): what is paused, what still works, and a
		 * link to review it in Brawnbase; or the reconnect card (`26.3d`),
		 * which has no lists and links to the settings page. Built with
		 * `el()` so every string is set as text, never parsed as markup.
		 *
		 * @param {Object} paused `Brawnbase_Containment::paused_view_model()` or `reconnect_view_model()`.
		 * @return {HTMLElement} The card.
		 */
		renderContainment: function ( paused ) {
			var card = el( 'div', 'brawnbase-dam-picker__paused' );
			var lists = el( 'div', 'brawnbase-dam-picker__paused-lists' );

			card.setAttribute( 'role', 'status' );
			card.appendChild( el( 'h2', 'brawnbase-dam-picker__paused-title', paused.title ) );
			card.appendChild( el( 'p', 'brawnbase-dam-picker__paused-body', paused.body ) );

			[
				[ paused.paused_label, paused.paused_items, 'is-paused' ],
				[ paused.working_label, paused.working_items, 'is-working' ],
			].forEach( function ( group ) {
				if ( ! group[ 1 ] || ! group[ 1 ].length ) {
					return;
				}

				var box = el( 'div', 'brawnbase-dam-picker__paused-list ' + group[ 2 ] );
				var list = el( 'ul' );

				box.appendChild( el( 'p', 'brawnbase-dam-picker__paused-label', group[ 0 ] ) );
				group[ 1 ].forEach( function ( item ) {
					list.appendChild( el( 'li', null, item ) );
				} );
				box.appendChild( list );
				lists.appendChild( box );
			} );

			if ( lists.childNodes.length ) {
				card.appendChild( lists );
			}

			if ( paused.review_url ) {
				var link = el( 'a', 'button button-primary', paused.review_label );

				link.href = paused.review_url;
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
				card.appendChild( link );
			}

			return card;
		},

		buildLayout: function () {
			var body = el( 'div', 'brawnbase-dam-picker__body' );

			this.$folders = $( el( 'div', 'brawnbase-dam-picker__folders' ) );
			this.$folderList = $( el( 'div', 'brawnbase-dam-picker__folder-list' ) );
			this.$railFooter = $( el( 'div', 'brawnbase-dam-picker__rail-footer' ) );
			this.$main = $( el( 'div', 'brawnbase-dam-picker__main' ) );
			this.$toolbar = $( el( 'div', 'brawnbase-dam-picker__toolbar' ) );
			this.$grid = $( el( 'div', 'brawnbase-dam-picker__grid' ) );
			this.$sidebar = $( el( 'div', 'media-sidebar brawnbase-dam-picker__sidebar' ) );

			this.$main.append( this.$toolbar, this.$grid );
			$( body ).append( this.$folders, this.$main, this.$sidebar );

			return body;
		},

		// --- grant lifecycle (session 12.2c) --------------------------------

		/**
		 * Mints a FRESH grant unconditionally, storing it for reuse until it is
		 * close to expiry. Always the mechanism a caller uses when it already
		 * knows a held grant is no good (mid-session expiry) — never call this
		 * just to "maybe" refresh; that is `ensureGrant()`'s job.
		 *
		 * Coalesced: a mint already in flight is shared rather than starting a
		 * second one. `loadInitial()` avoids ITS OWN two parallel calls
		 * racing to mint by awaiting a single `ensureGrant()` up front, but
		 * that guard does not reach the steady state — two grant-gated calls
		 * refused around the same time (a mid-session expiry, a revoked
		 * credential) would otherwise each independently re-mint, spending
		 * twice against the mint route's own tight rate limit for one
		 * recovery.
		 *
		 * @return {jQuery.Promise} Resolves with the fresh token.
		 */
		mintGrant: function () {
			if ( this.mintInFlight ) {
				return this.mintInFlight;
			}

			var self = this;

			var request = $.post( l10n.ajaxUrl, { action: 'brawnbase_dam_mint_grant', nonce: l10n.nonce } ).then(
				function ( response ) {
					if ( ! response || ! response.success || ! response.data || ! response.data.token ) {
						return $.Deferred().reject().promise();
					}

					// A missing/malformed `expiresAt` parses to `NaN`, which
					// `ensureGrant()`'s `!this.grantExpiresAt` check would
					// otherwise treat as falsy — i.e. "no expiry known,
					// stay fresh forever" — silently defeating the proactive
					// re-mint this margin exists for. Falling back to `null`
					// here keeps that same "no expiry known" meaning without
					// going through a NaN value nothing downstream expects.
					var parsedExpiry = response.data.expiresAt ? new Date( response.data.expiresAt ).getTime() : NaN;

					self.grantToken = response.data.token;
					self.grantExpiresAt = isNaN( parsedExpiry ) ? null : parsedExpiry;

					return self.grantToken;
				}
			);

			this.mintInFlight = request.always( function () {
				self.mintInFlight = null;
			} );

			return this.mintInFlight;
		},

		/**
		 * Resolves with a grant known to be usable right now — the currently
		 * held one if it is not close to expiring, otherwise a freshly minted
		 * one. Never resolves with a stale/expired token and never falls back
		 * to proceeding grant-free.
		 *
		 * @return {jQuery.Promise} Resolves with a usable token.
		 */
		ensureGrant: function () {
			var stillFresh = this.grantToken
				&& ( ! this.grantExpiresAt || this.grantExpiresAt - GRANT_EXPIRY_MARGIN_MS > Date.now() );

			if ( stillFresh ) {
				return $.Deferred().resolve( this.grantToken ).promise();
			}

			return this.mintGrant();
		},

		/**
		 * Issues a grant-gated ajax action, presenting the currently held grant
		 * and re-minting ONCE on a 403 (the grant was refused as expired,
		 * exhausted, or otherwise invalid) before retrying — never by falling
		 * back to a grant-free call, which would silently restore the standing
		 * read this whole mechanism exists to remove
		 * (`Modules\MediaLibrary\Services\DamReadGrantIssuer`'s own docblock).
		 *
		 * @param {string} action    The ajax action name.
		 * @param {Object} extraData Additional POST fields for this action.
		 * @return {jQuery.Promise}
		 */
		requestWithGrant: function ( action, extraData ) {
			var self = this;

			return this.ensureGrant().then( function ( grant ) {
				var data = $.extend( { action: action, nonce: l10n.nonce, grant: grant }, extraData || {} );

				return $.post( l10n.ajaxUrl, data ).then( null, function ( jqXHR ) {
					// A pause refusal is a 403 too, and a fresh grant would be
					// refused the same way (`26.3d`): pass it through.
					if ( 403 !== jqXHR.status || containmentOf( jqXHR ) ) {
						return $.Deferred().reject( jqXHR ).promise();
					}

					return self.mintGrant().then( function ( freshGrant ) {
						return $.post( l10n.ajaxUrl, $.extend( {}, data, { grant: freshGrant } ) );
					} );
				} );
			} );
		},

		// --- loading (session 12.2c) -----------------------------------------

		/**
		 * The folders + storage the modal needs once — fetched alongside the
		 * first page, never per-page (see `LibraryContextController`'s own
		 * docblock for why).
		 *
		 * @return {jQuery.Promise}
		 */
		loadLibraryContext: function () {
			var self = this;

			return this.requestWithGrant( 'brawnbase_dam_library_context' ).then( function ( response ) {
				if ( ! response || ! response.success || ! response.data ) {
					return $.Deferred().reject().promise();
				}

				self.folders = response.data.folders || [];
				self.storage = response.data.storage || null;
			} );
		},

		/**
		 * One page of the listing, matching the view's current folder/search/
		 * type/sort state. `reset` starts over from the first page (a fresh
		 * folder/search/filter/sort); otherwise this continues from
		 * `nextCursor`.
		 *
		 * Bumps `requestGeneration` before firing, and refuses to apply its
		 * own response once a LATER call has since bumped it again — the
		 * fix for a real race: `reloadAssets()` (folder/search/sort change)
		 * carries no re-entrancy guard against a `loadMore()` continuation
		 * already in flight for the query being replaced (or the reverse),
		 * so without this a stale response could concat old-query assets
		 * onto a freshly-reset list, or overwrite a fresh cursor with a
		 * stale one. A shared monotonic counter is what makes this safe
		 * under EVERY interleaving, not just the one a hand-picked flag
		 * check happens to cover.
		 *
		 * @param {boolean} reset
		 * @return {jQuery.Promise}
		 */
		loadAssetsPage: function ( reset ) {
			var self = this;
			var generation = ++this.requestGeneration;
			var query = {
				sort: this.sortOrder,
				kind: 'all' === this.kindFilter ? '' : this.kindFilter,
				folder_id: this.activeFolderId || '',
				search: this.query,
			};

			if ( ! reset && this.nextCursor ) {
				query.cursor = this.nextCursor;
			}

			return this.requestWithGrant( 'brawnbase_dam_list_page', query ).then( function ( response ) {
				if ( ! response || ! response.success || ! response.data ) {
					return $.Deferred().reject().promise();
				}

				if ( generation !== self.requestGeneration ) {
					// Superseded by a later call — apply nothing, so THAT
					// call's own result is what survives.
					return;
				}

				var page = response.data;

				self.assets = reset ? ( page.assets || [] ) : self.assets.concat( page.assets || [] );
				self.nextCursor = page.nextCursor || null;
				self.hasMore = !! page.hasMore;
			} );
		},

		/** The one-time bootstrap: acquire a grant, then load context + page 1. */
		loadInitial: function () {
			var self = this;

			this.bootstrapping = true;
			this.loadError = false;
			this.render();

			// Acquired ONCE, up front, rather than letting the two calls below
			// each independently mint — both would otherwise race to mint their
			// own grant on a cold start, spending twice against the mint
			// route's own tight rate limit for one modal open.
			this.ensureGrant()
				.then( function () {
					return $.when( self.loadLibraryContext(), self.loadAssetsPage( true ) );
				} )
				.done( function () {
					self.bootstrapping = false;
					self.render();
				} )
				.fail( function ( jqXHR ) {
					if ( self.showContainmentFrom( jqXHR ) ) {
						return;
					}

					// `bootstrapping` STAYS true here — deliberately, and it
					// is what `render()`'s own comment on the matching branch
					// explains. Clearing it on failure was the bug: `render()`
					// only shows the loading/error message while bootstrapping
					// is true, so setting it false before a failed initial
					// load had never built folders/toolbar/grid made the next
					// render fall through to an EMPTY grid — "No assets match
					// here" — indistinguishable from a genuinely empty
					// library, with no error and no way to retry.
					self.loadError = true;
					self.render();
				} );
		},

		/** A folder/search/type/sort change — re-queries page 1, scoped to the grid. */
		reloadAssets: function () {
			window.clearTimeout( this.searchDebounceTimer );

			var self = this;

			this.gridBusy = true;
			this.gridError = false;
			this.renderGrid();

			this.loadAssetsPage( true )
				.done( function () {
					self.gridBusy = false;
					self.renderGrid();
				} )
				.fail( function ( jqXHR ) {
					self.gridBusy = false;

					if ( self.showContainmentFrom( jqXHR ) ) {
						return;
					}

					self.gridError = true;
					self.renderGrid();
				} );
		},

		/**
		 * Continues the current listing onto the next page — `loadAssetsPage`'s
		 * own `self.assets.concat(...)` appends the new page onto the array in
		 * place. The DOM view is still a full `renderGrid()` rebuild rather
		 * than an incremental append; at this endpoint's own page-size ceiling
		 * (`assets_page_max_limit`, 200) that is a bounded, small amount of
		 * work per click, so the simpler always-rebuild render was kept
		 * deliberately rather than adding a second, append-only DOM path for
		 * marginal benefit.
		 */
		loadMore: function () {
			if ( this.gridBusy || this.loadingMore || ! this.hasMore ) {
				return;
			}

			var self = this;

			this.loadingMore = true;
			this.loadMoreError = false;
			this.renderGrid();

			this.loadAssetsPage( false )
				.done( function () {
					self.loadingMore = false;
					self.renderGrid();
				} )
				.fail( function ( jqXHR ) {
					self.loadingMore = false;

					if ( self.showContainmentFrom( jqXHR ) ) {
						return;
					}

					self.loadMoreError = true;
					self.renderGrid();
				} );
		},

		// --- folders/toolbar --------------------------------------------------

		renderFolders: function () {
			var self = this;

			this.$folders.empty();
			this.$folderList.empty();

			this.$folders.append( el( 'div', 'brawnbase-dam-picker__folders-heading', l10n.foldersLabel || 'Folders' ) );

			// "All assets" carries no count: the server's library-context read
			// is folders + storage only (no whole-library total — see
			// `LibraryContextController`'s own docblock), and summing the
			// per-folder counts below would UNDERCOUNT it, since a root-level
			// asset belongs to no folder. Omitting the number is the honest
			// choice; a wrong one would be worse than none.
			this.$folderList.append( this.folderRow( null, l10n.allAssetsLabel || 'All assets', null ) );

			this.folders.forEach( function ( folder ) {
				self.$folderList.append( self.folderRow( folder.id, folder.name, folder.assetCount ) );
			} );

			this.$folders.append( this.$folderList, this.renderRailFooter() );
		},

		/**
		 * The rail's footer: the account's shared storage position, then a
		 * standing link into the Brawnbase dashboard.
		 *
		 * The link answers a real discoverability problem rather than being
		 * decoration — folder create/rename/delete and asset deletion are
		 * deliberately NOT offered here (a connected WP site is semi-trusted,
		 * `AGENTS.md` §1, and both operations are workspace-wide), so without
		 * a signpost the picker would silently look like the whole library
		 * management surface.
		 */
		renderRailFooter: function () {
			this.$railFooter.empty();

			if ( this.storage ) {
				var storageBlock = el( 'div', 'brawnbase-dam-picker__storage' );
				var used = Number( this.storage.usedBytes ) || 0;
				var cap = null === this.storage.capBytes || 'undefined' === typeof this.storage.capBytes
					? null
					: Number( this.storage.capBytes );

				var label = null === cap
					? format( l10n.storageUncappedLabel || '%s used', formatBytes( used ) )
						: format(
							l10n.storageUsedLabel || '%1$s of %2$s used',
							[ formatBytes( used ), formatBytes( cap ) ]
						);

				storageBlock.appendChild( el( 'span', 'brawnbase-dam-picker__storage-label', label ) );

				// The track is meaningless without a cap to measure against —
				// an uncapped account gets the figure alone, not a bar
				// permanently pinned at 0% or 100%.
				if ( null !== cap && cap > 0 ) {
					var ratio = Math.min( used / cap, 1 );
					var track = el( 'div', 'brawnbase-dam-picker__storage-track' );
					var fill = el( 'span', 'brawnbase-dam-picker__storage-fill' + ( used > cap ? ' is-over' : '' ) );

					fill.style.width = ( ratio * 100 ).toFixed( 1 ) + '%';
					track.appendChild( fill );
					storageBlock.appendChild( track );
				}

				this.$railFooter.append( storageBlock );
			}

			if ( l10n.dashboardUrl ) {
				var link = el( 'a', 'brawnbase-dam-picker__manage-link', l10n.manageLibraryLabel || 'Manage library in Brawnbase →' );
				link.href = l10n.dashboardUrl;
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
				this.$railFooter.append( link );
			}

			return this.$railFooter;
		},

		folderRow: function ( folderId, name, count ) {
			var row = el( 'button', 'brawnbase-dam-picker__folder' );
			row.type = 'button';

			if ( folderId === this.activeFolderId ) {
				row.className += ' is-active';
			}

			row.appendChild( el( 'span', 'brawnbase-dam-picker__folder-name', name ) );

			if ( null !== count && 'undefined' !== typeof count ) {
				row.appendChild( el( 'span', 'brawnbase-dam-picker__folder-count', String( count ) ) );
			}

			row.addEventListener( 'click', this.goToFolder.bind( this, folderId ) );

			return row;
		},

		goToFolder: function ( folderId ) {
			this.activeFolderId = folderId;

			// The active-folder highlight updates immediately; the grid's
			// CONTENTS depend on the server now, so they go through the same
			// reload path a search/type/sort change uses.
			this.renderFolders();
			this.reloadAssets();
		},

		renderToolbar: function () {
			this.$toolbar.empty();

			var search = el( 'input', 'brawnbase-dam-picker__search' );
			search.type = 'search';
			search.placeholder = l10n.searchPlaceholder || 'Search';
			search.value = this.query;

			var typeSelect = el( 'select', 'brawnbase-dam-picker__type-filter' );
			var allOption = el( 'option', '', l10n.allTypesLabel || 'All types' );
			allOption.value = 'all';
			typeSelect.appendChild( allOption );

			var kindLabels = l10n.kindLabels || KIND_LABEL_FALLBACK;

			Object.keys( kindLabels ).forEach( function ( kind ) {
				var option = el( 'option', '', kindLabels[ kind ] );
				option.value = kind;
				typeSelect.appendChild( option );
			} );

			typeSelect.value = this.kindFilter;

			// Same four orders, same labels, as the Brawnbase dashboard's own
			// DAM library (`resources/js/features/dam/dam-library.tsx`'s
			// `SORT_LABELS`) — the two surfaces browse the same library, so
			// they must not offer different vocabularies for the same action.
			var sortSelect = el( 'select', 'brawnbase-dam-picker__sort' );
			var sortLabels = l10n.sortLabels || SORT_ORDER_FALLBACK;

			Object.keys( sortLabels ).forEach( function ( order ) {
				var option = el( 'option', '', sortLabels[ order ] );
				option.value = order;
				sortSelect.appendChild( option );
			} );

			sortSelect.value = this.sortOrder;

			var uploadButton = el( 'button', 'button brawnbase-dam-picker__upload-button', l10n.uploadLabel || 'Upload' );
			uploadButton.type = 'button';

			var uploadInput = el( 'input', 'brawnbase-dam-picker__upload-input' );
			uploadInput.type = 'file';
			uploadInput.style.display = 'none';

			this.$toolbar.append(
				search,
				typeSelect,
				sortSelect,
				el( 'div', 'brawnbase-dam-picker__toolbar-spacer' ),
				uploadButton,
				uploadInput
			);
		},

		/**
		 * Search is now a server round trip (`12.2c`), so it is debounced
		 * rather than re-querying on every keystroke — `reloadAssets()` itself
		 * clears this timer, so a type/sort change made mid-debounce cannot
		 * race a stale search request.
		 */
		handleSearchInput: function () {
			var self = this;

			this.query = this.$toolbar.find( '.brawnbase-dam-picker__search' ).val() || '';

			window.clearTimeout( this.searchDebounceTimer );
			this.searchDebounceTimer = window.setTimeout( function () {
				self.reloadAssets();
			}, 300 );
		},

		handleFilterChange: function () {
			this.kindFilter = this.$toolbar.find( '.brawnbase-dam-picker__type-filter' ).val() || 'all';
			this.sortOrder = this.$toolbar.find( '.brawnbase-dam-picker__sort' ).val() || 'newest';
			this.reloadAssets();
		},

		// --- grid ---------------------------------------------------------------

		renderGrid: function () {
			var self = this;

			this.$grid.empty();

			if ( this.gridBusy ) {
				this.renderResultCount();
				this.$grid.append( el( 'p', 'brawnbase-dam-picker__status', l10n.loadingLabel || 'Loading…' ) );

				return;
			}

			if ( this.gridError ) {
				this.$toolbar.find( '.brawnbase-dam-picker__result-count' ).remove();
				this.$grid.append( el( 'p', 'brawnbase-dam-picker__status is-error', l10n.errorLabel || 'Could not load your Brawnbase library.' ) );
				this.$grid.append( this.retryButton( this.reloadAssets.bind( this ) ) );

				return;
			}

			this.renderResultCount();

			if ( 0 === this.assets.length ) {
				this.$grid.append( el( 'p', 'brawnbase-dam-picker__status', l10n.emptyLabel || 'No assets match here.' ) );

				return;
			}

			this.assets.forEach( function ( asset ) {
				self.$grid.append( self.assetCard( asset ) );
			} );

			var footer = this.renderPagingFooter();

			if ( footer ) {
				this.$grid.append( footer );
			}
		},

		/**
		 * "12+ loaded · 48.2 MB" while more pages remain, "12 assets ·
		 * 48.2 MB" once the list is exhausted — the server no longer reports a
		 * total MATCH count (only the current page plus `hasMore`), so the
		 * exact wording is reserved for the one moment it is actually exact.
		 */
		renderResultCount: function () {
			this.$toolbar.find( '.brawnbase-dam-picker__result-count' ).remove();

			var count = this.assets.length;

			var bytes = this.assets.reduce( function ( total, asset ) {
				return total + ( Number( asset.sizeBytes ) || 0 );
			}, 0 );

			var label;

			if ( this.hasMore ) {
				label = format( l10n.resultCountPartialLabel || '%1$s+ loaded · %2$s', [ String( count ), formatBytes( bytes ) ] );
			} else {
				var template = 1 === count
					? ( l10n.resultCountSingularLabel || '%1$s asset · %2$s' )
					: ( l10n.resultCountLabel || '%1$s assets · %2$s' );

				label = format( template, [ String( count ), formatBytes( bytes ) ] );
			}

			this.$toolbar.append( el( 'div', 'brawnbase-dam-picker__result-count', label ) );
		},

		/**
		 * The row below the loaded cards: a spinner while paging, a retry
		 * button if the last page failed, a "Load more" button while more
		 * exist and nothing is in flight, or an end-of-results message once
		 * the list is exhausted. Returns `null` for an exhausted EMPTY result
		 * — `emptyLabel` above already said so, and does not also need
		 * "you've reached the end."
		 *
		 * A button rather than scroll-triggered infinite loading: `12.1b`'s
		 * approved artifact named this exact "load-more/infinite-scroll/
		 * numbered" choice as open (its own disposable HTML is gone by the
		 * time this session could reference it — see `docs/PHASED_EXECUTION_PROTOCOL.md`
		 * § *Design-first for user-facing surfaces*, "the artifact is disposed
		 * of"). A visible, native `<button class="button">` needs no
		 * `IntersectionObserver` feature-detection, is unambiguous to drive in
		 * the Playground e2e pass this session's own task list requires, and
		 * matches WP admin's own list-table "Load more" convention rather than
		 * inventing a scroll behaviour nothing else in wp-admin uses.
		 */
		renderPagingFooter: function () {
			if ( this.loadingMore ) {
				return el( 'p', 'brawnbase-dam-picker__status brawnbase-dam-picker__load-more-status', l10n.loadingMoreLabel || 'Loading more…' );
			}

			if ( this.loadMoreError ) {
				var wrap = el( 'div', 'brawnbase-dam-picker__load-more-status is-error' );
				wrap.appendChild( el( 'span', 'brawnbase-dam-picker__load-more-message', l10n.loadMoreErrorLabel || 'Could not load more assets.' ) );
				wrap.appendChild( this.retryButton( this.loadMore.bind( this ) ) );

				return wrap;
			}

			if ( this.hasMore ) {
				var loadMoreButton = el( 'button', 'button brawnbase-dam-picker__load-more', l10n.loadMoreLabel || 'Load more' );
				loadMoreButton.type = 'button';
				loadMoreButton.addEventListener( 'click', this.loadMore.bind( this ) );

				return loadMoreButton;
			}

			return this.assets.length
				? el( 'p', 'brawnbase-dam-picker__status brawnbase-dam-picker__end-of-results', l10n.endOfResultsLabel || "You've reached the end of your library." )
				: null;
		},

		retryButton: function ( handler ) {
			var button = el( 'button', 'button brawnbase-dam-picker__retry', l10n.retryLabel || 'Retry' );
			button.type = 'button';
			button.addEventListener( 'click', handler );

			return button;
		},

		assetCard: function ( asset ) {
			var card = el( 'button', 'brawnbase-dam-picker__asset' );
			card.type = 'button';

			if ( this.selectedAsset && this.selectedAsset.id === asset.id ) {
				card.className += ' is-selected';
			}

			var thumb = el( 'div', 'brawnbase-dam-picker__thumb' );

			if ( 'image' === asset.kind && asset.url ) {
				var img = document.createElement( 'img' );
				img.src = asset.url;
				img.alt = '';
				thumb.appendChild( img );
			} else {
				var kindLabels = l10n.kindLabels || KIND_LABEL_FALLBACK;
				thumb.appendChild( el( 'span', 'brawnbase-dam-picker__kind-label', kindLabels[ asset.kind ] || asset.kind ) );
			}

			card.appendChild( thumb );
			card.appendChild( el( 'span', 'brawnbase-dam-picker__filename', asset.filename ) );
			card.appendChild( el( 'span', 'brawnbase-dam-picker__meta-line', formatBytes( asset.sizeBytes ) ) );

			// The accessible name would otherwise be "hero.jpg 1.4 MB" with
			// no indication of what activating the card does.
			card.title = asset.filename;
			card.setAttribute(
				'aria-label',
				format( l10n.selectAssetLabel || 'Select %s', asset.filename )
			);

			card.addEventListener( 'click', this.selectAsset.bind( this, asset ) );

			return card;
		},

		selectAsset: function ( asset ) {
			this.selectedAsset = asset;
			this.renderGrid();
			this.renderSidebar();
			this.trigger( 'brawnbase:selection', asset );
		},

		/**
		 * The selected asset's detail panel (session `4.10c`). The pre-`4.10c`
		 * version showed only a filename and a relative date, even though
		 * type, size, folder, alt text, description and tags were already on
		 * the asset record. The listing endpoint (`PaginateAssetsController`
		 * since `12.2c`) publishes them; this renders them.
		 *
		 * Read-only, permanently — not a staging state (`4.10c` part 2's
		 * rescope). Metadata editing lives in the Brawnbase dashboard only,
		 * never here: every editor shipped in this plugin is GPL source
		 * published to WordPress.org, which is precisely what `docs/adr/0011`'s
		 * thin-client model exists to avoid, and two editors over the same
		 * fields drift (already demonstrated once — `4.10c` part 1's own sort
		 * label comment claimed dashboard parity while the string differed).
		 * `appendEditNote()` is what keeps that boundary visible rather than
		 * looking like an oversight.
		 *
		 * Cross-site usage is deliberately NOT shown here — it was, for one
		 * session, until a human review found the sidebar's "Used on:
		 * gardenandgrove.com, grovejournal.co" line let any connected site
		 * enumerate the names of every OTHER site sharing its workspace, a
		 * cross-tenant disclosure a merely semi-trusted WP site has no
		 * business seeing (`AGENTS.md` §1). The picker's listing endpoint no
		 * longer publishes `usages` at all — see `PaginateAssetsController`'s
		 * own docblock — so there is nothing here to reintroduce by accident.
		 */
		renderSidebar: function () {
			this.$sidebar.empty();

			if ( ! this.selectedAsset ) {
				this.$sidebar.append( el(
					'p',
					'brawnbase-dam-picker__status',
					l10n.noSelectionLabel || 'Select an asset to see its details.'
				) );

				return;
			}

			var asset = this.selectedAsset;

			if ( 'image' === asset.kind && asset.url ) {
				var preview = el( 'div', 'brawnbase-dam-picker__sidebar-preview' );
				var img = document.createElement( 'img' );

				// Dimensions are not stored on the asset record (no
				// width/height columns — session 4.4's schema), so rather
				// than omit the single most-asked-for image fact, read the
				// decoded intrinsic size off the preview that is loading
				// anyway and fill the row in when it arrives. `naturalWidth`
				// is 0 until decode completes, hence the load handler rather
				// than a synchronous read.
				img.addEventListener( 'load', this.fillDimensions.bind( this, img, asset.id ) );
				img.src = asset.url;
				img.alt = asset.altText || '';
				preview.appendChild( img );
				this.$sidebar.append( preview );
			}

			this.$sidebar.append( el( 'h3', 'brawnbase-dam-picker__sidebar-filename', asset.filename ) );

			var details = el( 'dl', 'brawnbase-dam-picker__details' );
			var kindLabels = l10n.kindLabels || KIND_LABEL_FALLBACK;

			this.appendDetail( details, l10n.typeLabel || 'Type', kindLabels[ asset.kind ] || asset.kind );
			this.appendDetail( details, l10n.sizeLabel || 'Size', formatBytes( asset.sizeBytes ) );

			if ( 'image' === asset.kind ) {
				var dimensionsRow = this.appendDetail( details, l10n.dimensionsLabel || 'Dimensions', '—' );
				dimensionsRow.className += ' brawnbase-dam-picker__dimensions';
			}

			this.appendDetail( details, l10n.folderLabel || 'Folder', this.folderNameFor( asset.folderId ) );
			this.appendDetail( details, l10n.uploadedLabel || 'Uploaded', asset.uploadedLabel || '—' );
			this.appendDetail(
				details,
				l10n.altTextLabel || 'Alt text',
				asset.altText,
				l10n.noAltTextLabel || 'Not set'
			);
			this.appendDetail(
				details,
				l10n.descriptionLabel || 'Caption',
				asset.description,
				l10n.noDescriptionLabel || 'Not set'
			);

			this.$sidebar.append( details );
			this.appendTags( details, asset.tags || [] );
			this.appendEditNote();
		},

		/**
		 * Appends one `<dt>`/`<dd>` pair, returning the `<dd>` so a caller can
		 * tag it for later mutation. An empty value renders the supplied
		 * placeholder in a muted italic style rather than a blank row, so
		 * "this asset has no alt text" is visibly different from "this field
		 * doesn't exist."
		 */
		appendDetail: function ( list, term, value, emptyPlaceholder ) {
			var hasValue = 'undefined' !== typeof value && null !== value && '' !== value;

			list.appendChild( el( 'dt', 'brawnbase-dam-picker__detail-term', term ) );

			var desc = el(
				'dd',
				'brawnbase-dam-picker__detail-desc' + ( hasValue ? '' : ' is-empty' ),
				hasValue ? value : ( emptyPlaceholder || '—' )
			);

			list.appendChild( desc );

			return desc;
		},

		fillDimensions: function ( img, assetId ) {
			// The user may have selected a different asset while this image
			// was still decoding — writing the old one's dimensions into the
			// now-current panel would be silently wrong.
			if ( ! this.selectedAsset || this.selectedAsset.id !== assetId ) {
				return;
			}

			if ( ! img.naturalWidth || ! img.naturalHeight ) {
				return;
			}

			this.$sidebar
				.find( '.brawnbase-dam-picker__dimensions' )
				.removeClass( 'is-empty' )
				.text( img.naturalWidth + ' × ' + img.naturalHeight );
		},

		folderNameFor: function ( folderId ) {
			if ( ! folderId ) {
				return l10n.allAssetsLabel || 'All assets';
			}

			var folder = _.findWhere( this.folders, { id: folderId } );

			return folder ? folder.name : ( l10n.allAssetsLabel || 'All assets' );
		},

		appendTags: function ( list, tags ) {
			if ( ! tags.length ) {
				return;
			}

			list.appendChild( el( 'dt', 'brawnbase-dam-picker__detail-term', l10n.tagsLabel || 'Tags' ) );

			var desc = el( 'dd', 'brawnbase-dam-picker__detail-desc' );
			var wrapper = el( 'span', 'brawnbase-dam-picker__tags' );

			tags.forEach( function ( tag ) {
				wrapper.appendChild( el( 'span', 'brawnbase-dam-picker__tag', tag ) );
			} );

			desc.appendChild( wrapper );
			list.appendChild( desc );
		},

		appendEditNote: function () {
			if ( ! l10n.dashboardUrl ) {
				return;
			}

			var note = el( 'p', 'brawnbase-dam-picker__sidebar-edit-note' );

			note.appendChild( document.createTextNode(
				( l10n.editInDashboardNote || 'Editing details, renaming folders and deleting assets happens in Brawnbase.' ) + ' '
			) );

			var link = el( 'a', '', l10n.openDashboardLabel || 'Open the library' );
			link.href = l10n.dashboardUrl;
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			note.appendChild( link );

			this.$sidebar.append( note );
		},

		triggerUpload: function () {
			this.$toolbar.find( '.brawnbase-dam-picker__upload-input' ).trigger( 'click' );
		},

		handleUploadChange: function ( event ) {
			var self = this;
			var input = event.target;
			var file = input.files && input.files[ 0 ];

			if ( ! file ) {
				return;
			}

			var formData = new window.FormData();
			formData.append( 'action', 'brawnbase_dam_upload' );
			formData.append( 'nonce', l10n.nonce );
			formData.append( 'file', file );

			if ( this.activeFolderId ) {
				formData.append( 'folder_id', this.activeFolderId );
			}

			input.disabled = true;

			$.ajax( {
				url: l10n.ajaxUrl,
				type: 'POST',
				data: formData,
				processData: false,
				contentType: false,
			} )
				.done( function ( response ) {
					if ( ! response || ! response.success || ! response.data || ! response.data.asset ) {
						window.alert( l10n.uploadErrorLabel || 'Could not upload that file.' );

						return;
					}

					self.addUploadedAsset( response.data.asset );
				} )
				.fail( function ( jqXHR ) {
					if ( self.showContainmentFrom( jqXHR ) ) {
						return;
					}

					window.alert( l10n.uploadErrorLabel || 'Could not upload that file.' );
				} )
				.always( function () {
					input.disabled = false;
					input.value = '';
				} );
		},

		/**
		 * `DamPickerUploadController::toResponse()` already returns the
		 * full new-asset shape — a second full listing round trip just to
		 * display the one item this response already carries would be pure
		 * waste (`/code-review high 207` finding). Prepending locally is
		 * still correct now that the grid is a partial page rather than the
		 * whole library: the new asset genuinely belongs at the front under
		 * every sort order the toolbar offers except "Oldest first"/
		 * "Largest first" going the other way — an acceptable, momentary
		 * inexactness a next `reloadAssets()` (any filter change) corrects,
		 * exactly as it did before pagination existed.
		 *
		 * The defaults below are belt-and-braces against an OLDER cloud
		 * responding to a NEWER plugin — the two version independently
		 * (a site updates its plugin on WordPress.org's cycle, not ours),
		 * so a field the server didn't send must degrade to something
		 * sortable rather than to `Invalid Date`. `4.10c` added date
		 * sorting, and `uploadedAt` was absent from this endpoint at the
		 * time: `new Date( undefined )` is `NaN`, `NaN` coerces to `+0` in
		 * the comparator, and the just-uploaded asset then sorted
		 * unpredictably instead of first under the default "Newest first"
		 * (`/code-review high 209` finding). The real fix was publishing
		 * the field server-side; this is the fallback for the version skew
		 * that fix cannot reach.
		 */
		addUploadedAsset: function ( asset ) {
			asset.tags = asset.tags || [];
			asset.uploadedAt = asset.uploadedAt || new Date().toISOString();
			asset.uploadedLabel = asset.uploadedLabel || ( l10n.justNowLabel || 'Just now' );

			this.assets.unshift( asset );

			if ( asset.folderId ) {
				var folder = _.findWhere( this.folders, { id: asset.folderId } );

				if ( folder ) {
					folder.assetCount += 1;
				}
			}

			// The rail's meter is the whole account's shared pool, and an
			// upload just consumed part of it. Without this the label and bar
			// stay at their page-load values until a full reload — most
			// misleading exactly where the meter earns its place, close to
			// the cap (`/code-review high 209` finding). Advanced locally
			// rather than re-fetched: the byte count is already known, and a
			// second round trip for one number is the waste the comment above
			// exists to avoid.
			if ( this.storage ) {
				this.storage.usedBytes = ( Number( this.storage.usedBytes ) || 0 ) + ( Number( asset.sizeBytes ) || 0 );
			}

			this.renderFolders();
			this.renderGrid();
		},
	} );

	/**
	 * Patches `wp.media.view.MediaFrame.Select.prototype` DIRECTLY — every
	 * method added/wrapped here lands on the one shared prototype object,
	 * rather than on a brand-new subclass swapped in under the same name.
	 * That distinction is load-bearing, not stylistic (`/code-review high
	 * 207` finding, confirmed against this site's own bundled
	 * `wp-includes/js/media-views.js`): `wp.media.view.MediaFrame.Post` —
	 * the frame behind the Classic Editor's/any `wp_editor()` "Add Media"
	 * button, not just Featured Image/the block editor's `MediaUpload` —
	 * is itself built as `Select.extend({...})`, evaluated once when
	 * `media-views.js` first runs. That capture happens before this file
	 * loads (`media-views` is a declared script dependency), so an EARLIER
	 * draft of this file that did `wp.media.view.MediaFrame.Select =
	 * Select.extend({...})` only ever reassigned the exported class
	 * reference — `Post`'s prototype chain was already permanently linked
	 * to the ORIGINAL `Select.prototype` object and never saw the new
	 * methods, so the picker tab silently never appeared from the single
	 * most common real-world "Add Media" entry point. Mutating the
	 * existing prototype object in place fixes this for every frame that
	 * inherits from it, present (`Post`) and future, with no per-subclass
	 * enumeration required.
	 */
	var selectProto = wp.media.view.MediaFrame.Select.prototype;
	var originalInitialize = selectProto.initialize;
	var originalBrowseRouter = selectProto.browseRouter;

	selectProto.initialize = function () {
		originalInitialize.apply( this, arguments );

		this.on( 'content:render:' + STATE_ID, this.brawnbaseRenderContent, this );
	};

	/*
	 * NO `createStates` override, and no `wp.media.controller.State` of our
	 * own — deliberately removed in session `4.10c` after live testing showed
	 * registering one actively broke the tab.
	 *
	 * The picker is a CONTENT MODE inside whichever state the frame is
	 * already in (`library`, `featured-image`, a block editor's own), not a
	 * state of its own. That distinction is what makes the whole insert path
	 * work: the frame's `selection` and its toolbar both belong to the STATE,
	 * so browsing our tab from within the existing state gets both for free —
	 * exactly what `4.10b` concluded when it deleted its hand-rolled toolbar.
	 *
	 * `4.10b` nevertheless ALSO registered a `State` carrying `menu:
	 * 'default'`, and that combination produced a second, broken way in:
	 * `menu: 'default'` puts "Brawnbase Library" in the modal's left-hand
	 * Actions menu, and a MENU item's click calls `setState()` (a ROUTER
	 * item's click only calls `content.mode()`). Activating that bare `State`
	 * swapped the frame onto a state with no `selection` and no toolbar, so
	 * `brawnbaseSelectAsset`'s own `if ( ! selection )` guard returned early
	 * and the primary button stayed permanently disabled — the asset could be
	 * highlighted but never inserted. Verified live in both directions before
	 * changing anything: via the router item the state stays `library`,
	 * `selection.length` becomes 1 and the button enables; via the menu item
	 * the state becomes `brawnbase-library` and `get('selection')` is
	 * `undefined`.
	 *
	 * Dropping the state registration removes the dead-end entry point
	 * entirely rather than hiding it with `menu: false`, which would have
	 * left an unreachable state that any future frame configuring its own
	 * menu could resurface. Nothing else needed it: `content:render:` is
	 * bound to the FRAME above, and the router item below is what selects
	 * this content mode.
	 */

	/**
	 * WordPress's own media states that keep a media library item's id and
	 * never its URL: a featured image (WooCommerce's "Product image" box is
	 * that box), and the gallery and playlist states. A Brawnbase asset has
	 * no id (see `brawnbaseSelectAsset`), so it is not offered there.
	 * Measured in a real browser (`plans/phase_87.md` `87.2k`): on the
	 * classic screen, "Set featured image" with a Brawnbase asset removed
	 * the post's existing image (`_thumbnail_id` became `-1`, saved as no
	 * image); the block editor ignored it. Each state's activation renders
	 * the router again (`wp.media.controller.State#_router`), so the tab
	 * follows the state the frame is in. Frames that open in a plain
	 * `library` state and keep only an id are told apart by the frame itself
	 * ({@see takesOnlyAMediaLibraryItem}).
	 */
	var STATES_THAT_NEED_A_MEDIA_LIBRARY_ITEM = [
		'featured-image',
		'gallery',
		'gallery-library',
		'playlist',
		'playlist-library',
		'video-playlist',
		'video-playlist-library',
	];

	function needsAMediaLibraryItem( frame ) {
		var state = frame.state && frame.state();

		return !! state && STATES_THAT_NEED_A_MEDIA_LIBRARY_ITEM.indexOf( state.id ) !== -1;
	}

	/**
	 * Whether the Customizer opened this frame for a control that saves the
	 * picked item's id. Each image control keeps its frame as `control.frame`;
	 * `wp.customize.UploadControl` (and the background image, built on it)
	 * saves `attachment.url`, while `MediaControl`, the cropped image (the
	 * site logo), the site icon and the header image save `attachment.id`
	 * (`wp-admin/js/customize-controls.js`), which a Brawnbase asset lacks
	 * (`plans/phase_105.md` `105.9ak`).
	 */
	function isACustomizerControlThatSavesAnId( frame ) {
		var customize = window.wp && window.wp.customize;
		var savesAnId = false;

		if ( ! customize || ! customize.control || ! customize.UploadControl ) {
			return false;
		}

		customize.control.each( function ( control ) {
			if ( control.frame === frame && ! ( control instanceof customize.UploadControl ) ) {
				savesAnId = true;
			}
		} );

		return savesAnId;
	}

	/**
	 * Whether WooCommerce opened this frame for a field that saves the picked
	 * item's id ({@see takesOnlyAMediaLibraryItem}).
	 */
	function isAWooCommerceFrameThatSavesAnId( frame, frames ) {
		if ( frames && (
			frames.product_gallery === frame
			|| frames.variable_image === frame
			|| ( frames.downloadable_file === frame && !! document.getElementById( 'product_cat_thumbnail_id' ) )
		) ) {
			return true;
		}

		return isAWooCommerceVariationGalleryFrame( frame );
	}

	/**
	 * Whether this is one of the variation gallery's two frames, *Manage* and
	 * *Replace* (`variation-gallery.js`, WooCommerce 10.9 onwards, read at
	 * 11.2.3 and trunk on 2026-12-11), which keep only `json.id`. It keeps
	 * them to itself rather than in `wp.media.frames`, so they are told apart
	 * by the titles it gives them, from the strings it is localized with
	 * (`wcVariationGalleryL10n`'s `manageTitle` and `replaceTitle`).
	 */
	function isAWooCommerceVariationGalleryFrame( frame ) {
		var strings = window.wcVariationGalleryL10n;
		var title = frame.options && frame.options.title;

		return !! strings && !! title
			&& ( strings.manageTitle === title || strings.replaceTitle === title );
	}

	/**
	 * Whether a pick in this frame must be a media library item, so the tab
	 * would offer what does nothing there:
	 *
	 * - a state that keeps only an id ({@see STATES_THAT_NEED_A_MEDIA_LIBRARY_ITEM});
	 * - a frame with a `cropper` state (`wp.media.controller.Cropper`, and the
	 *   Customizer's and Settings → General's site icon and header croppers
	 *   built on it), which crops a media library item by its id;
	 * - WooCommerce's frames that save the item's id, each known before
	 *   `open()` renders the router (woocommerce trunk, read 2026-12-11): the
	 *   product gallery, `wp.media.frames.product_gallery`, whose `select`
	 *   handler drops an item without an id
	 *   (`createProductGalleryImageItem()`); a variation's image,
	 *   `wp.media.frames.variable_image` (`meta-boxes-product-variation.js`),
	 *   and the variation gallery that replaces it, whose frames are told
	 *   apart by their titles ({@see isAWooCommerceVariationGalleryFrame});
	 *   and a product category's thumbnail, `wp.media.frames.downloadable_file`
	 *   on the category screens, which writes `#product_cat_thumbnail_id`
	 *   (`class-wc-admin-taxonomies.php`). On the product screen the same
	 *   frame name picks a downloadable file and saves its address, so the
	 *   tab stays there;
	 * - a popup of an Advanced Custom Fields image, file or gallery field,
	 *   which keeps only the item's id. ACF names each frame it builds
	 *   `frame.acf` before opening it (`acf.models.MediaPopup`, acf-input.js,
	 *   read at 6.8.13; `plans/phase_112.md` `112.8`);
	 * - a Customizer control that saves the item's id.
	 *
	 * The frame's states are all created in `initialize`, before the router
	 * first renders on `open()`.
	 */
	function takesOnlyAMediaLibraryItem( frame ) {
		var frames = window.wp && window.wp.media && window.wp.media.frames;

		return needsAMediaLibraryItem( frame )
			|| !! ( frame.states && frame.states.get( 'cropper' ) )
			|| !! frame.acf
			|| isAWooCommerceFrameThatSavesAnId( frame, frames )
			|| isACustomizerControlThatSavesAnId( frame );
	}

	selectProto.browseRouter = function ( routerView ) {
		originalBrowseRouter.apply( this, arguments );

		if ( takesOnlyAMediaLibraryItem( this ) ) {
			return;
		}

		// Router key derived from `STATE_ID`, not a second hand-typed
		// literal (`/code-review high 207` finding) — `.claude/skills/
		// wp-plugin-engineer/SKILL.md` documents this exact pattern as the
		// one to copy for a future wedge plugin's own tab; keeping the id
		// in one place is what makes that copy safe to vary.
		var routerConfig = {};
		routerConfig[ STATE_ID ] = {
			text: l10n.tabTitle || 'Brawnbase Library',
			priority: 60,
		};

		routerView.set( routerConfig );
	};

	/**
	 * Renders the picker's content view for the "Brawnbase Library"
	 * router tab. NO custom toolbar is registered here — confirmed live
	 * against a running frame (`frame.toolbar.get().items` on the
	 * Featured Image flow) that a `Select`-type frame's toolbar belongs
	 * to the overarching STATE (here e.g. `featured-image`), not to
	 * whichever router tab is currently browsed: "Upload Files"/"Media
	 * Library" share that SAME toolbar instance today, reacting to
	 * `state.get('selection')`. Populating that real, already-wired
	 * `Selection` (see `brawnbaseSelectAsset` below) is what enables the
	 * button and makes its click do the right thing — Insert-into-post
	 * content, Set-featured-image, or a block editor's `MediaUpload`
	 * `onSelect` — for free, via core's own existing mechanism, exactly
	 * the "native wp.media convention, not invented" `4.1b` calls for.
	 * A hand-rolled parallel toolbar was the first draft here and was
	 * removed once this was verified — see the session's plan note.
	 */
	selectProto.brawnbaseRenderContent = function () {
		var self = this;

		// A library state reopens in the content mode last used
		// (`wp.media.controller.Library#activate` reads the `libraryContent`
		// user setting), so an owner who last browsed this tab would land in
		// it from "Set featured image" too, with the tab hidden. Back to the
		// media library there (`87.2k` review).
		if ( takesOnlyAMediaLibraryItem( this ) ) {
			this.content.mode( 'browse' );

			return;
		}

		this.brawnbaseContentView = new BrawnbaseLibraryView( { controller: this } );
		this.brawnbaseContentView.on( 'brawnbase:selection', function ( asset ) {
			self.brawnbaseSelectAsset( asset );
		} );

		this.content.set( this.brawnbaseContentView );
	};

	/**
	 * Represents the picked Brawnbase asset as a real
	 * `wp.media.model.Attachment`-shaped model (never fetched from
	 * `wp_posts` — constructed locally with static attributes, no `id`
	 * — see below) and drops it into the CURRENT state's own
	 * `selection` — the same collection every stock browse tab already
	 * populates, so whatever this frame's own toolbar button does with
	 * a selection (insert into content, set as featured image, hand
	 * back to a block editor's `onSelect`) just works.
	 */
	selectProto.brawnbaseSelectAsset = function ( asset ) {
		var selection = this.state().get( 'selection' );

		if ( ! selection ) {
			return;
		}

		// Deliberately NO `id` attribute: the block editor's Image block
		// treats a numeric-looking id as a real WP attachment post id and
		// issues a follow-up `wp/v2/media/<id>` REST fetch to refresh
		// itself — which 404s for a Brawnbase asset (confirmed live
		// against a real Playground instance) since no such post exists.
		// Omitting `id` is the same shape a plain "Insert from URL"
		// selection already has, and the block editor already handles
		// an id-less external image correctly (it just keeps the
		// url/alt this selection provides, no refetch).
		var attachment = new wp.media.model.Attachment( {
			url: asset.url,
			link: asset.url,
			// The DAM's own alt text when the asset has one — this is the
			// whole point of storing it centrally (`4.10c`). Falling back to
			// the filename only when it's genuinely unset preserves the
			// previous behaviour for un-annotated assets without writing a
			// filename into the alt attribute of an asset whose real alt text
			// someone has already authored.
			//
			// Each as the server cleaned it for the editor (`forEditor`,
			// `Brawnbase_Dam_Picker::cleaned_asset()`): core's classic markup
			// writes these into the post unescaped.
			alt: asset.forEditor.alt || asset.forEditor.title,
			title: asset.forEditor.title,
			caption: asset.forEditor.caption,
			filename: asset.forEditor.title,
			mime: asset.mimeType,
			type: asset.kind,
			sizes: {},
		} );

		// Lets `BrawnbaseLibraryView#remove` withdraw exactly this model when
		// the user leaves our tab, so it never surfaces in a native tab's
		// ATTACHMENT DETAILS panel as a phantom, uneditable post.
		attachment.set( BRAWNBASE_ASSET_FLAG, asset.id );

		selection.reset( [ attachment ] );
	};
} )( window, document, window.wp, window.jQuery );
