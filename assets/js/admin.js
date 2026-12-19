/**
 * The Direction B settings page's JS bundle (session `12.2`) — everything
 * this design needs beyond native form submission: tab switching, live
 * backup-progress polling, the exclusion-rule/notification-recipient chip
 * editors, and inline email validation.
 *
 * Every one of these is a progressive enhancement, not a requirement:
 * without JS, `?tab=` query args still navigate between screens (server-side
 * rendered), the chip editors are just an `<input>` per line inside a real
 * form field, and a running backup is discovered by refreshing the page.
 * Nothing here talks to the Brawnbase cloud directly — `brawnbaseAdmin.pollUrl`
 * is this plugin's own nonce-protected `admin-ajax.php` action, which calls
 * `Brawnbase_Cloud_Client::status()` server-side; the site's credential
 * never reaches the browser (`docs/adr/0011`).
 *
 * @package Brawnbase
 */

( function () {
	'use strict';

	/**
	 * Reads `window.brawnbaseAdmin`, localized by
	 * `Brawnbase_Settings_Page::enqueue_assets()` on every state of the
	 * plugin's page. An optimiser can still strip it, so every function
	 * below that reads it is guarded to no-op if it is missing.
	 */
	var settings = window.brawnbaseAdmin || null;

	// An optimiser can strip the localized object; adding a chip must still work.
	var chipText = ( settings && settings.i18n ) || {
		removeLabel: 'Remove',
		removeNamed: 'Remove %s',
		recipientLabel: 'Email address',
		ruleLabel: 'Exclusion rule',
	};

	// Replaced by the Settings screen's save bar. A reload the page makes by
	// itself waits while this answers true.
	var hasUnsavedSettings = function () {
		return false;
	};

	document.addEventListener( 'DOMContentLoaded', function () {
		initTabs();
		initMenuBubble();
		initChipFields();
		initSaveBar();
		initRestoreConfirm();
		initBackupHistory();
		initSecurityComponents();
		initRoadmap();
		initPopovers();
		if ( settings ) {
			initBackupPolling();
			initUnreachableRetry();
			initWorkListener();
			initImageCdn();
			initPluginUpdate();
			initAutoUpdateToggles();
			initUpdatePictures();
		}
	} );

	/**
	 * Places each opened description beside the button that opened it
	 * (`plans/phase_112.md` `112.8`). The browser's own popover opens and
	 * closes it, by click, tap, Enter or Space, and Escape or a click outside;
	 * this only moves it from the centre of the screen, where it opens
	 * without script. Below the button, or above it when the space below is
	 * short, and never past the window's edges; its start edge meets the
	 * button's, so in a right-to-left admin it hangs from the button's right.
	 * Scrolled until its button leaves the window, it closes, as an anchored
	 * popover does, rather than staying pinned to the edge. A capturing
	 * listener, since `toggle` does not bubble and polling draws the
	 * history's rows again.
	 */
	function initPopovers() {
		var gap = 6;
		var edge = 8;
		var open = null;

		var triggerOf = function ( popover ) {
			return document.querySelector( '[popovertarget="' + popover.id + '"]:not(.brawnbase-popover-close)' );
		};

		var place = function ( popover ) {
			var trigger = triggerOf( popover );

			if ( ! trigger ) {
				return;
			}

			var anchor = trigger.getBoundingClientRect();
			var box = popover.getBoundingClientRect();
			var top = anchor.bottom + gap;

			if ( top + box.height > window.innerHeight - edge && anchor.top - gap - box.height >= edge ) {
				top = anchor.top - gap - box.height;
			}

			var start = 'rtl' === getComputedStyle( popover ).direction ? anchor.right - box.width : anchor.left;
			var left = Math.min( Math.max( start, edge ), window.innerWidth - edge - box.width );

			// The browser centres a popover (`inset: 0`, `margin: auto`);
			// placed, it keeps only the corner set here.
			popover.style.inset = 'auto';
			popover.style.margin = '0';
			popover.style.top = Math.max( top, edge ) + 'px';
			popover.style.left = Math.max( left, edge ) + 'px';
		};

		// Hidden from the moment it opens until it is placed, so it never
		// shows a frame at the centre first.
		document.addEventListener(
			'beforetoggle',
			function ( event ) {
				if ( 'open' === event.newState && event.target.classList && event.target.classList.contains( 'brawnbase-popover' ) ) {
					event.target.classList.add( 'is-placing' );
				}
			},
			true
		);

		document.addEventListener(
			'toggle',
			function ( event ) {
				var popover = event.target;

				if ( ! popover.classList || ! popover.classList.contains( 'brawnbase-popover' ) ) {
					return;
				}

				open = 'open' === event.newState ? popover : null;

				if ( open ) {
					place( open );
				}

				popover.classList.remove( 'is-placing' );
			},
			true
		);

		var follow = function () {
			if ( ! open || ! open.isConnected ) {
				return;
			}

			var trigger = triggerOf( open );
			var anchor = trigger ? trigger.getBoundingClientRect() : null;

			if ( ! anchor || anchor.bottom < 0 || anchor.top > window.innerHeight || anchor.right < 0 || anchor.left > window.innerWidth ) {
				open.hidePopover();

				return;
			}

			place( open );
		};

		window.addEventListener( 'scroll', follow, { passive: true, capture: true } );
		window.addEventListener( 'resize', follow );
	}

	/**
	 * Follows an update's pictures still being taken (`plans/phase_105.md`
	 * `105.9cm3`): the server draws each waiting row's pictures again
	 * (`wp_ajax_brawnbase_update_pictures`), and only those are replaced, so
	 * the administrator keeps their place. The wait grows each time, a hidden
	 * tab asks nothing, and it stops once no picture waits, or after
	 * `maxAsks` asks or a few failures in a row: the row then still says
	 * *Taking it…*, and opening the tab again shows the result.
	 *
	 * A picture's link is signed for a while (its `X-Amz-Date` and
	 * `X-Amz-Expires`), so a tab left open redraws every row once, shortly
	 * before the first link lapses, or when it is shown again after that:
	 * a picture not yet loaded, or opened in full, never meets a dead link.
	 */
	function initUpdatePictures() {
		if ( ! settings.pollNonce || ! document.querySelector( '[data-brawnbase-update-pictures]' ) ) {
			return;
		}

		var waitMs = 5000;
		var maxWaitMs = 60000;
		var growth = 1.5;
		var maxAsks = 20;
		var maxFailures = 3;
		var asks = 0;
		var failures = 0;
		var renewAheadMs = 60000;
		var renewAtLeastMs = 60000;
		var renewTimer = null;
		var renewDue = false;

		// Draws these rows again; resolves false when the server could not.
		var redraw = function ( selector ) {
			var body = new window.URLSearchParams();
			body.set( 'action', 'brawnbase_update_pictures' );
			body.set( 'nonce', settings.pollNonce );
			document.querySelectorAll( selector ).forEach( function ( row ) {
				body.append( 'report_ids[]', row.getAttribute( 'data-brawnbase-update-pictures' ) || '' );
			} );

			return window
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
					if ( ! json || ! json.success || ! json.data || ! json.data.pictures ) {
						return false;
					}

					// Drawn and escaped by the server (`partial-update-pictures.php`).
					document.querySelectorAll( selector ).forEach( function ( row ) {
						var html = json.data.pictures[ row.getAttribute( 'data-brawnbase-update-pictures' ) || '' ];

						if ( 'string' === typeof html && '' !== html ) {
							row.outerHTML = html;
						}
					} );

					return true;
				} )
				.catch( function () {
					return false;
				} );
		};

		// When the first picture link drawn now lapses, or null for none.
		var firstLapse = function () {
			var first = null;

			document.querySelectorAll( '[data-brawnbase-update-pictures] img' ).forEach( function ( img ) {
				var params;

				try {
					params = new window.URL( img.getAttribute( 'src' ) || '', window.location.href ).searchParams;
				} catch ( e ) {
					return;
				}

				var signed = /^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/.exec( params.get( 'X-Amz-Date' ) || '' );
				var lifetime = parseInt( params.get( 'X-Amz-Expires' ) || '', 10 );

				if ( ! signed || isNaN( lifetime ) ) {
					return;
				}

				var lapse = Date.UTC( +signed[ 1 ], +signed[ 2 ] - 1, +signed[ 3 ], +signed[ 4 ], +signed[ 5 ], +signed[ 6 ] ) + lifetime * 1000;
				first = null === first ? lapse : Math.min( first, lapse );
			} );

			return first;
		};

		var renew = function () {
			renewTimer = null;

			if ( document.hidden ) {
				renewDue = true;

				return;
			}

			renewDue = false;
			redraw( '[data-brawnbase-update-pictures]' ).then( function ( drawn ) {
				if ( drawn ) {
					scheduleRenewal();
				}
			} );
		};

		var scheduleRenewal = function () {
			var lapse = firstLapse();

			if ( null !== renewTimer ) {
				window.clearTimeout( renewTimer );
				renewTimer = null;
			}

			if ( null !== lapse ) {
				renewTimer = window.setTimeout( renew, Math.max( lapse - renewAheadMs - Date.now(), renewAtLeastMs ) );
			}
		};

		document.addEventListener( 'visibilitychange', function () {
			if ( ! document.hidden && renewDue ) {
				renew();
			}
		} );

		var next = function () {
			if ( asks < maxAsks && failures < maxFailures && document.querySelector( '[data-brawnbase-pictures-pending]' ) ) {
				window.setTimeout( ask, waitMs );
				waitMs = Math.min( waitMs * growth, maxWaitMs );
			}
		};

		var ask = function () {
			if ( document.hidden ) {
				next();

				return;
			}

			asks += 1;

			redraw( '[data-brawnbase-pictures-pending]' ).then( function ( drawn ) {
				failures = drawn ? 0 : failures + 1;

				if ( drawn ) {
					scheduleRenewal();
				}

				next();
			} );
		};

		scheduleRenewal();
		next();
	}

	/**
	 * Core's own per-plugin auto-update toggle on a Security tab row
	 * (`plans/phase_105.md` `105.9cm2`). The link is core's own
	 * (`plugins.php?action=enable-auto-update`, nonce `updates`), which works
	 * without JavaScript; here it posts core's `toggle-auto-updates` action,
	 * as the Plugins screen's `updates.js` does, so the administrator stays
	 * on the row. Core decides and stores the setting; this only asks.
	 */
	function initAutoUpdateToggles() {
		var text = settings.i18n || {};

		document.querySelectorAll( '[data-brawnbase-auto-update]' ).forEach( function ( toggle ) {
			var status = toggle.parentNode.querySelector( '[data-brawnbase-auto-update-status]' );

			toggle.setAttribute( 'role', 'button' );

			toggle.addEventListener( 'click', function ( event ) {
				if ( ! settings.autoUpdateNonce ) {
					return;
				}

				event.preventDefault();

				if ( 'yes' === toggle.getAttribute( 'data-doing-ajax' ) ) {
					return;
				}

				var action = toggle.getAttribute( 'data-wp-action' );
				var body = new window.URLSearchParams();
				body.set( 'action', 'toggle-auto-updates' );
				body.set( '_ajax_nonce', settings.autoUpdateNonce );
				body.set( 'state', action );
				body.set( 'type', 'plugin' );
				body.set( 'asset', toggle.getAttribute( 'data-brawnbase-auto-update' ) || '' );

				toggle.setAttribute( 'data-doing-ajax', 'yes' );

				var say = function ( words ) {
					if ( status && words ) {
						status.textContent = words;
					}
				};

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
						if ( ! json || ! json.success ) {
							say( json && json.data && json.data.error ? json.data.error : text.autoUpdateFailed );

							return;
						}

						var enabled = 'enable' === action;
						var href = toggle.getAttribute( 'href' ) || '';

						toggle.setAttribute( 'data-wp-action', enabled ? 'disable' : 'enable' );
						toggle.setAttribute( 'href', enabled ? href.replace( 'action=enable-auto-update', 'action=disable-auto-update' ) : href.replace( 'action=disable-auto-update', 'action=enable-auto-update' ) );
						toggle.textContent = enabled ? text.autoUpdateTurnOff : text.autoUpdateTurnOn;
						say( enabled ? text.autoUpdateEnabled : text.autoUpdateDisabled );

						// Every row of the same plugin shows the same setting.
						document.querySelectorAll( '[data-brawnbase-auto-update]' ).forEach( function ( other ) {
							if ( other !== toggle && other.getAttribute( 'data-brawnbase-auto-update' ) === toggle.getAttribute( 'data-brawnbase-auto-update' ) ) {
								other.setAttribute( 'data-wp-action', toggle.getAttribute( 'data-wp-action' ) );
								other.setAttribute( 'href', toggle.getAttribute( 'href' ) );
								other.textContent = toggle.textContent;
							}
						} );
					} )
					.catch( function () {
						say( text.autoUpdateFailed );
					} )
					.then( function () {
						toggle.removeAttribute( 'data-doing-ajax' );
					} );
			} );
		} );
	}

	/**
	 * Sends a vulnerable plugin's waiting update (`plans/phase_105.md`
	 * `105.9cm`, D2): the Security tab draws the row with
	 * `data-brawnbase-plugin-update` once the backup its administrator's click
	 * started has landed, and this open tab, never the cloud, asks WordPress
	 * to update it. The server answers `waiting` (the backup is still
	 * running) or `busy` (another tab is updating) to look again later, and
	 * anything else once there is a result to draw, so the page reloads onto
	 * it. One update at a time; the next waiting row is sent after the reload.
	 */
	function initPluginUpdate() {
		var row = document.querySelector( '[data-brawnbase-plugin-update]' );

		if ( ! row || ! settings.updateNonce ) {
			return;
		}

		var retryMs = 10000;
		var maxFailures = 5;
		var failures = 0;

		// The result is drawn by reloading, which waits while settings are
		// unsaved; the update itself has already run, and the row says so.
		var reloadWhenSaved = function () {
			if ( hasUnsavedSettings() ) {
				var status = row.querySelector( '[data-brawnbase-plugin-update-status]' );

				if ( status && settings.i18n && settings.i18n.updateUnsaved ) {
					status.textContent = settings.i18n.updateUnsaved;
				}

				window.setTimeout( reloadWhenSaved, retryMs );

				return;
			}

			window.location.reload();
		};

		var fail = function () {
			failures += 1;

			if ( failures < maxFailures ) {
				window.setTimeout( send, retryMs );

				return;
			}

			var status = row.querySelector( '[data-brawnbase-plugin-update-status]' );

			if ( status && settings.i18n && settings.i18n.updateStalled ) {
				status.textContent = settings.i18n.updateStalled;
			}
		};

		var send = function () {
			var body = new window.URLSearchParams();
			body.set( 'action', 'brawnbase_update_plugin' );
			body.set( 'nonce', settings.updateNonce );
			body.set( 'plugin', row.getAttribute( 'data-brawnbase-plugin-update' ) || '' );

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
					var result = json && json.success && json.data ? json.data.result : null;

					if ( 'waiting' === result || 'busy' === result ) {
						// The server answered: only failures in a row stall it.
						failures = 0;
						window.setTimeout( send, retryMs );

						return;
					}

					if ( result ) {
						reloadWhenSaved();

						return;
					}

					fail();
				} )
				.catch( fail );
		};

		send();
	}

	/**
	 * The Image CDN card's switches (the CDN's, and hotlink protection's,
	 * `plans/phase_74.md` `74.3m`) and its "look again" button. The server
	 * answers with the card drawn again, so every state stays in one template,
	 * and the site's credential never reaches the browser.
	 */
	function initImageCdn() {
		var holder = document.querySelector( '[data-brawnbase-image-cdn]' );
		var cdnSwitch = 'input[name="brawnbase_image_cdn"]';
		var hotlinkSwitch = 'input[name="brawnbase_image_cdn_hotlink"]';
		// Each switch and the actions it sends. Only the CDN's own switch says
		// *Saving…* on the card's chip, which describes the CDN.
		var switches = [
			{ selector: cdnSwitch, on: 'on', off: 'off', chip: true },
			{ selector: hotlinkSwitch, on: 'hotlink_on', off: 'hotlink_off', chip: false },
		];
		var switchFor = function ( action ) {
			return (
				switches.filter( function ( each ) {
					return each.on === action || each.off === action;
				} )[ 0 ] || null
			);
		};
		var status = document.querySelector( '[data-brawnbase-image-cdn-status]' );
		var error = document.querySelector( '[data-brawnbase-image-cdn-error]' );

		if ( ! holder || ! window.fetch ) {
			return;
		}

		var send = function ( action, focusAfter ) {
			var body = new window.URLSearchParams();

			body.append( 'action', 'brawnbase_image_cdn' );
			body.append( 'nonce', settings.cdnNonce );
			body.append( 'cdn_action', action );

			var moved = switchFor( action );

			setBusy( true, ! moved || moved.chip );

			window
				.fetch( settings.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: body,
				} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					if ( ! json || ! json.success ) {
						throw new Error( 'refused' );
					}

					holder.innerHTML = json.data.html;
					setBadge( json.data.badge );
					setBusy( false, false );

					if ( focusAfter ) {
						focusIn( focusAfter );
					}
				} )
				.catch( function () {
					setBusy( false, false );
					setError( settings.i18n.cdnFailed );

					// The switch that moved goes back to where it was.
					var input = moved ? holder.querySelector( moved.selector ) : null;

					if ( input ) {
						input.checked = action === moved.off;
					}
				} );
		};

		// A site that never turned it on reads the card only when its tab opens.
		document.addEventListener( 'brawnbase:tab', function ( event ) {
			if ( 'media-library' === event.detail && holder.hasAttribute( 'data-brawnbase-image-cdn-unread' ) ) {
				holder.removeAttribute( 'data-brawnbase-image-cdn-unread' );
				send( 'retry', null );
			}
		} );

		// The card drawn again may not have the switch that moved (a refusal
		// can leave the CDN off or locked), so focus falls back to the CDN's
		// own switch, then to the card, never to the page.
		var focusIn = function ( selector ) {
			var target =
				holder.querySelector( selector + ':not(:disabled)' ) || holder.querySelector( cdnSwitch + ':not(:disabled)' );

			if ( ! target ) {
				holder.setAttribute( 'tabindex', '-1' );
				target = holder;
			}

			target.focus();
		};

		var setBusy = function ( busy, chip ) {
			holder.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
			setStatus( busy ? settings.i18n.cdnSaving : '' );

			if ( chip || ! busy ) {
				setChipSaving( busy );
			}

			if ( busy ) {
				setError( '' );
			}

			holder.querySelectorAll( cdnSwitch + ', ' + hotlinkSwitch + ', [data-brawnbase-image-cdn-retry]' ).forEach( function ( control ) {
				// A locked switch stays locked: the server drew it that way.
				if ( ! busy && control.hasAttribute( 'data-brawnbase-busy' ) ) {
					control.removeAttribute( 'data-brawnbase-busy' );
					control.disabled = false;
				} else if ( busy && ! control.disabled ) {
					control.setAttribute( 'data-brawnbase-busy', '' );
					control.disabled = true;
				}
			} );
		};

		// The card's badge says *Saving…* while the cloud answers, where a
		// sighted person looks (`plans/phase_105.md` `105.9p`): it went on
		// reading *Off* for seconds after the switch moved, and the status
		// line above is for screen readers only. A success draws the card
		// again; a failure puts the badge back as it was, its check icon
		// included (`plans/phase_113.md` `113.2`), so its nodes are kept, not
		// only its text.
		var chipWas = null;
		var setChipSaving = function ( busy ) {
			var chip = holder.querySelector( '[data-brawnbase-cdn-chip]' );

			if ( ! chip ) {
				chipWas = null;
				return;
			}

			if ( busy && ( ! chipWas || chipWas.chip !== chip ) ) {
				chipWas = { chip: chip, className: chip.className, nodes: Array.prototype.slice.call( chip.childNodes ) };
				chip.className = 'brawnbase-status-chip brawnbase-status-running';
				chip.textContent = settings.i18n.cdnSaving;
			} else if ( ! busy && chipWas && chipWas.chip === chip ) {
				chip.textContent = '';
				chipWas.nodes.forEach( function ( node ) {
					chip.appendChild( node );
				} );
				chip.className = chipWas.className;
				chipWas = null;
			} else if ( ! busy ) {
				chipWas = null;
			}
		};

		var setStatus = function ( message ) {
			if ( status ) {
				status.textContent = message;
			}
		};

		// The status line is for screen readers. A failure has to be seen too,
		// or the switch just moves back with no reason given.
		var setError = function ( message ) {
			if ( error ) {
				error.querySelector( 'p' ).textContent = message;
				error.hidden = '' === message;
			}
		};

		// `Brawnbase_Image_Cdn_Card::badge()`: a label, and a tone only when it warns.
		var setBadge = function ( next ) {
			var link = document.querySelector( '.brawnbase-nav-item[data-brawnbase-tab="media-library"]' );
			var badge = link ? link.querySelector( '.brawnbase-nav-badge' ) : null;
			var label = next && next.label ? next.label : '';

			if ( ! link ) {
				return;
			}

			if ( ! label ) {
				if ( badge ) {
					badge.remove();
				}

				return;
			}

			if ( ! badge ) {
				badge = document.createElement( 'span' );
				link.appendChild( badge );
			}

			badge.className = 'brawnbase-nav-badge' + ( next.tone ? ' brawnbase-nav-badge-' + next.tone : '' );
			badge.textContent = label;
		};

		holder.addEventListener( 'change', function ( event ) {
			switches.forEach( function ( each ) {
				if ( event.target.matches( each.selector ) ) {
					send( event.target.checked ? each.on : each.off, each.selector );
				}
			} );
		} );

		holder.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( '[data-brawnbase-image-cdn-retry]' ) ) {
				send( 'retry', cdnSwitch );
			}
		} );
	}

	/**
	 * Tab switching: clicking a rail nav item shows its screen without a
	 * full page reload, and keeps the URL's `tab` query arg in sync via
	 * `history.pushState` so the page is still bookmarkable/shareable and
	 * a real reload lands on the same tab (server-side `?tab=` handling
	 * in `Brawnbase_Settings_Page::render_connected()`). Back and Forward
	 * show the tab their address names, and WordPress's admin menu marks
	 * the open tab's item each time (`plans/phase_112.md` `112.12`).
	 */
	function initTabs() {
		var navItems = document.querySelectorAll( '.brawnbase-nav-item[data-brawnbase-tab]' );

		if ( 0 === navItems.length ) {
			return;
		}

		var defaultTab = navItems[ 0 ].getAttribute( 'data-brawnbase-tab' );

		var showTab = function ( tab ) {
			var screen = document.querySelector( '.brawnbase-screen[data-brawnbase-screen="' + tab + '"]' );

			if ( ! screen ) {
				return false;
			}

			document.querySelectorAll( '.brawnbase-screen.is-active' ).forEach( function ( active ) {
				active.classList.remove( 'is-active' );
			} );
			screen.classList.add( 'is-active' );

			navItems.forEach( function ( other ) {
				if ( other.getAttribute( 'data-brawnbase-tab' ) === tab ) {
					other.setAttribute( 'aria-current', 'page' );
				} else {
					other.removeAttribute( 'aria-current' );
				}
			} );

			markAdminMenuItem( tab, defaultTab );

			screen.setAttribute( 'tabindex', '-1' );
			screen.focus( { preventScroll: true } );

			document.dispatchEvent( new window.CustomEvent( 'brawnbase:tab', { detail: tab } ) );

			return true;
		};

		navItems.forEach( function ( item ) {
			item.addEventListener( 'click', function ( event ) {
				var tab = item.getAttribute( 'data-brawnbase-tab' );

				if ( ! showTab( tab ) ) {
					return; // Unknown tab — let the browser navigate normally.
				}

				event.preventDefault();

				if ( window.history && window.history.pushState ) {
					window.history.pushState( { brawnbaseTab: tab }, '', item.getAttribute( 'href' ) );
				}
			} );
		} );

		// The server shows the first tab for a missing or unknown `?tab=`
		// (`active_tab()`); Back and Forward do the same.
		// A Back that changes only the `#hash` leaves the tab, and focus, as they are.
		window.addEventListener( 'popstate', function () {
			var tab = new window.URLSearchParams( window.location.search ).get( 'tab' );

			if ( ! tab || ! document.querySelector( '.brawnbase-screen[data-brawnbase-screen="' + tab + '"]' ) ) {
				tab = defaultTab;
			}

			if ( ! document.querySelector( '.brawnbase-screen.is-active[data-brawnbase-screen="' + tab + '"]' ) ) {
				showTab( tab );
			}
		} );
	}

	/**
	 * Marks the open tab's item in WordPress's admin menu, as core marks it
	 * on a page load (`Brawnbase_Settings_Page::current_submenu_item()`):
	 * the `current` class on the item and its link, and `aria-current`.
	 * Each item's address names its tab; the first tab's has none.
	 *
	 * @param {string} tab        The tab now shown.
	 * @param {string} defaultTab The tab an address without `?tab=` opens.
	 */
	function markAdminMenuItem( tab, defaultTab ) {
		var menu = document.getElementById( 'toplevel_page_brawnbase' );

		if ( ! menu ) {
			return;
		}

		menu.querySelectorAll( '.wp-submenu li' ).forEach( function ( li ) {
			var link = li.querySelector( 'a' );
			var url;

			if ( ! link ) {
				return;
			}

			try {
				url = new window.URL( link.href );
			} catch ( error ) {
				return;
			}

			var here = url.origin === window.location.origin
				&& 'brawnbase' === url.searchParams.get( 'page' )
				&& ( url.searchParams.get( 'tab' ) || defaultTab ) === tab;

			li.classList.toggle( 'current', here );
			link.classList.toggle( 'current', here );

			if ( here ) {
				link.setAttribute( 'aria-current', 'page' );
			} else {
				link.removeAttribute( 'aria-current' );
			}
		} );
	}

	/**
	 * The admin menu's Security count, as this page just read it: the menu
	 * is built before the page asks the cloud, from the count the last visit
	 * stored, so it can be one visit behind. The rail's Security item carries
	 * the bubble's markup (`Brawnbase_Settings_Page::security_menu_bubble()`,
	 * empty for none); it goes where the server puts it: the Brawnbase entry,
	 * core's copy of the entry at the head of its flyout, and the Security
	 * item.
	 */
	function initMenuBubble() {
		var source = document.querySelector( '.brawnbase-nav-item[data-brawnbase-menu-bubble]' );
		var menu = document.getElementById( 'toplevel_page_brawnbase' );

		if ( ! source || ! menu ) {
			return;
		}

		var markup = source.getAttribute( 'data-brawnbase-menu-bubble' );

		[
			menu.querySelector( '.wp-menu-name' ),
			menu.querySelector( '.wp-submenu-head' ),
			menu.querySelector( '.wp-submenu a[href*="tab=security"]' ),
		].forEach( function ( holder ) {
			if ( ! holder ) {
				return;
			}

			holder.querySelectorAll( '.brawnbase-menu-count' ).forEach( function ( old ) {
				old.remove();
			} );

			holder.normalize();

			if ( holder.lastChild && 3 === holder.lastChild.nodeType ) {
				holder.lastChild.nodeValue = holder.lastChild.nodeValue.replace( /\s+$/, '' );
			}

			if ( markup ) {
				holder.insertAdjacentHTML( 'beforeend', markup );
			}
		} );
	}

	/**
	 * The Roadmap tab (`plans/phase_113.md` `113.4`). Its filter needs no
	 * script: `admin.css` shows the columns from the checked radio. Opening
	 * the tab tells this plugin's own
	 * `brawnbase_roadmap_seen` action the newest announcement drawn, so this
	 * person's rail drops *New* (`Brawnbase_Roadmap::ajax_mark_seen()`). The
	 * chip goes at once; a mark that fails to save shows it again on the next
	 * page load, never hides a later announcement.
	 */
	function initRoadmap() {
		var screen = document.querySelector( '[data-brawnbase-screen="roadmap"]' );

		if ( ! screen ) {
			return;
		}

		var newest = screen.getAttribute( 'data-brawnbase-roadmap-newest' ) || '0';
		var marked = false;

		var markSeen = function () {
			var badge = document.querySelector( '.brawnbase-nav-item[data-brawnbase-tab="roadmap"] .brawnbase-nav-badge' );

			if ( badge ) {
				badge.remove();
			}

			if ( marked || ! settings || ! settings.roadmapNonce || '0' === newest || ! window.fetch ) {
				return;
			}

			marked = true;

			var body = new window.FormData();
			body.append( 'action', 'brawnbase_roadmap_seen' );
			body.append( 'nonce', settings.roadmapNonce );
			body.append( 'published', newest );

			window.fetch( settings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).catch( function () {
				marked = false;
			} );
		};

		if ( screen.classList.contains( 'is-active' ) ) {
			markSeen();
		}

		document.addEventListener( 'brawnbase:tab', function ( event ) {
			if ( 'roadmap' === event.detail ) {
				markSeen();
			}
		} );
	}

	/**
	 * Confirms before submitting any `[data-brawnbase-confirm-restore]`
	 * form (each "Restore full site", the hero's and each history row's, and
	 * "Migrate from another site") — one delegated listener instead of the same inline `onsubmit="return
	 * confirm(...)"` string hand-typed at every call site.
	 *
	 * `docs/adr/0022`'s named mitigation (Phase 13 session `13.0`'s design
	 * pass): a plain
	 * `confirm()` can't render a styled banner, so the warning is a second
	 * paragraph appended to the SAME message rather than a second dialog —
	 * the OK button stays the one and only way through either way, which is
	 * the whole point (inform, never block). Reads
	 * `data-brawnbase-vulnerability-warning` off the SUBMITTED form, not a
	 * global — restore is offered per-backup, and only some backups will
	 * carry one. Phase 13 session `13.2` populates it (`class-brawnbase-
	 * settings-page.php::vulnerability_warning_message()`, output in
	 * `partial-full-site-restore-form.php`) from the archive-manifest match;
	 * a backup never checked, or checked and clean, still carries no
	 * attribute at all, which renders the unchanged, pre-`13.0` message.
	 */
	function initRestoreConfirm() {
		var dialog = document.getElementById( 'brawnbase-restore-dialog' );

		if ( dialog && 'function' === typeof dialog.showModal ) {
			initRestoreDialog( dialog );
		} else {
			dialog = null;
		}

		document.addEventListener( 'submit', function ( event ) {
			var form = event.target;

			// Where keeping members is offered, the dialog asks instead.
			if ( dialog && form.matches && form.matches( '[data-brawnbase-restore-dialog]' ) ) {
				event.preventDefault();
				openRestoreDialog( dialog, form );

				return;
			}

			if ( form.matches && form.matches( '[data-brawnbase-confirm-restore]' ) ) {
				// Fails safe, not open: if localization is somehow missing,
				// still confirm — with a generic message — rather than
				// silently skipping the guard on a destructive action.
				var message = settings && settings.i18n && settings.i18n.confirmRestore
					? settings.i18n.confirmRestore
					: 'Restore this backup? This replaces content on this site.';

				var warning = form.getAttribute( 'data-brawnbase-vulnerability-warning' );

				if ( warning ) {
					message += '\n\n' + warning;
				}

				// `plans/phase_105.md` `105.9az`: set only on "Restore full site"
				// for a backup whose files failed the cloud's chain check. It
				// informs; OK still restores (`docs/adr/0023` §B).
				var filesTitle = form.getAttribute( 'data-brawnbase-files-warning-title' );

				if ( filesTitle ) {
					message += '\n\n' + filesTitle + ' ' + ( form.getAttribute( 'data-brawnbase-files-warning-body' ) || '' );
				}

				// Set on every form that replaces the database: "Restore full
				// site" says when the backup was made and that everything
				// recorded since, people and their activity included, is
				// replaced (`plans/phase_87.md` `87.2l`), or, for a backup
				// missing a part, which part stays as it is (`87.2g`); "Migrate
				// from another site" says the same of the other site's backup.
				// The owner ruled this warning must ship: never gate or drop it.
				var note = form.getAttribute( 'data-brawnbase-restore-note' );

				if ( note ) {
					message += '\n\n' + note;
				}

				// `plans/phase_112.md` `112.1` (audit F11): what the restore keeps
				// from the live site, fixed when it starts.
				var kept = form.getAttribute( 'data-brawnbase-restore-kept' );

				if ( kept ) {
					message += '\n\n' + kept;
				}

				if ( ! window.confirm( message ) ) {
					event.preventDefault();
				}

				return;
			}

			// `113.1` (V7): deleting a copy a restore left names the folder,
			// since it may be the only copy of what the site had.
			if ( form.matches && form.matches( '[data-brawnbase-confirm-delete]' ) && ! window.confirm( form.getAttribute( 'data-brawnbase-confirm-delete' ) ) ) {
				event.preventDefault();
			}
		} );
	}

	/**
	 * The Security tab's component table (`plans/phase_113.md` `113.3`): every
	 * row is in the page, and the ones past the canvas's count fold behind
	 * *Show all*, which the server renders hidden, so without this script every
	 * component simply shows. The server folds only past every row that needs
	 * a look, so none of them is ever folded.
	 */
	function initSecurityComponents() {
		var card = document.querySelector( '[data-brawnbase-components]' );
		var button = card ? card.querySelector( '[data-brawnbase-components-show-all]' ) : null;

		if ( ! button ) {
			return;
		}

		var extra = Array.prototype.slice.call( card.querySelectorAll( '[data-brawnbase-component-extra]' ) );
		var count = card.querySelector( '[data-brawnbase-components-count]' );

		extra.forEach( function ( row ) {
			row.hidden = true;
		} );
		count.textContent = button.getAttribute( 'data-brawnbase-components-some' );
		button.hidden = false;

		button.addEventListener( 'click', function () {
			extra.forEach( function ( row ) {
				row.hidden = false;
			} );
			count.textContent = count.getAttribute( 'data-brawnbase-components-all' );
			button.hidden = true;
			// The button is gone, so focus moves to the first row it showed.
			if ( extra[ 0 ] ) {
				extra[ 0 ].setAttribute( 'tabindex', '-1' );
				extra[ 0 ].focus();
			}
		} );
	}

	/**
	 * The Backup history (`plans/phase_113.md` `113.1`): the All / Full /
	 * Incremental filter, and the details panel with previous and next. The
	 * panel reads what the backup captured from this plugin's own
	 * `admin-ajax.php` action once per backup, and draws it with
	 * `textContent` only. Without JS the rows still show, with every action.
	 */
	function initBackupHistory() {
		var card = document.querySelector( '[data-brawnbase-history]' );

		if ( ! card ) {
			return;
		}

		var rows = Array.prototype.slice.call( card.querySelectorAll( 'tr[data-brawnbase-row]' ) );
		var filter = card.querySelector( '[data-brawnbase-history-filter]' );
		var panel = card.querySelector( '[data-brawnbase-details-panel]' );
		var strings = card.querySelector( '[data-brawnbase-details-strings]' );
		var download = card.querySelector( '[data-brawnbase-report-download]' );
		var reports = {};
		var current = -1;

		var visibleRows = function () {
			return rows.filter( function ( row ) {
				return ! row.classList.contains( 'is-hidden' );
			} );
		};

		if ( filter ) {
			filter.addEventListener( 'change', function ( event ) {
				var choice = event.target.value;

				rows.forEach( function ( row ) {
					var chain = row.getAttribute( 'data-brawnbase-chain' );
					row.classList.toggle( 'is-hidden', 'all' !== choice && chain !== choice );
				} );

				// A row the filter hid closes its panel.
				if ( -1 !== current && rows[ current ].classList.contains( 'is-hidden' ) ) {
					closePanel( false );
				} else if ( -1 !== current ) {
					drawPanel( current );
				}
			} );
		}

		if ( ! panel || ! strings ) {
			return;
		}

		var field = function ( name ) {
			return panel.querySelector( '[data-brawnbase-details-field="' + name + '"]' );
		};

		var cellText = function ( row, selector ) {
			var cell = row.querySelector( selector );

			return cell ? cell.textContent.replace( /\s+/g, ' ' ).trim() : '';
		};

		var setExpanded = function ( index, expanded ) {
			var trigger = -1 === index ? null : rows[ index ].querySelector( '[data-brawnbase-details]' );

			if ( trigger ) {
				trigger.setAttribute( 'aria-expanded', expanded ? 'true' : 'false' );
			}

			if ( -1 !== index ) {
				rows[ index ].classList.toggle( 'is-selected', expanded );
			}
		};

		var drawReport = function ( index ) {
			var id = rows[ index ].getAttribute( 'data-brawnbase-row' );
			var state = panel.querySelector( '[data-brawnbase-details-report-state]' );
			var counts = panel.querySelector( '[data-brawnbase-details-counts]' );
			var notes = panel.querySelector( '[data-brawnbase-details-notes]' );
			var report = reports[ id ];

			var kind = rows[ index ].getAttribute( 'data-brawnbase-report' );

			counts.textContent = '';
			notes.textContent = '';

			// An unfinished run has no report; a full-site-only one has no
			// content export for a report to come from (`105.9cd`).
			if ( 'content' !== kind ) {
				state.textContent = strings.getAttribute( 'none' === kind ? 'data-no-content' : 'data-none' );

				return;
			}

			if ( undefined === report ) {
				state.textContent = strings.getAttribute( 'data-loading' );
				fetchReport( id, index );

				return;
			}

			if ( null === report ) {
				state.textContent = strings.getAttribute( 'data-failed' );
				// Forgotten, so coming back to this backup reads it again, as
				// "Try again in a moment" promises.
				delete reports[ id ];

				return;
			}

			state.textContent = '';

			report.counts.forEach( function ( item ) {
				var li = document.createElement( 'li' );
				var count = document.createElement( 'span' );
				var label = document.createElement( 'span' );

				li.className = 'brawnbase-portability-stat';
				count.className = 'brawnbase-stat-count';
				label.className = 'brawnbase-stat-label';
				count.textContent = String( item.count );
				label.textContent = item.label;
				li.appendChild( count );
				li.appendChild( label );
				counts.appendChild( li );
			} );

			report.notes.forEach( function ( item ) {
				var li = document.createElement( 'li' );
				var label = document.createElement( 'strong' );

				li.className = 'brawnbase-portability-gap';

				// As the "What's captured" card words it: a type left out is
				// headed "Not captured", one captured in part names itself.
				if ( item.notCaptured ) {
					label.textContent = strings.getAttribute( 'data-not-captured' ) + ' ';
					li.appendChild( label );
					li.appendChild( document.createTextNode( strings.getAttribute( 'data-gap' ).replace( '%1$s', item.label ).replace( '%2$s', item.reason ) ) );
				} else {
					label.textContent = item.label + ': ';
					li.appendChild( label );
					li.appendChild( document.createTextNode( item.reason ) );
				}

				notes.appendChild( li );
			} );
		};

		var fetchReport = function ( id, index ) {
			if ( ! settings || ! settings.reportNonce ) {
				reports[ id ] = null;
				drawReport( index );

				return;
			}

			var url = settings.ajaxUrl + '?action=brawnbase_backup_report&nonce=' + encodeURIComponent( settings.reportNonce ) + '&backup_id=' + encodeURIComponent( id );

			window.fetch( url, { credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.ok ? response.json() : null;
				} )
				.then( function ( body ) {
					reports[ id ] = body && body.success && body.data && Array.isArray( body.data.counts ) ? body.data : null;
				} )
				.catch( function () {
					reports[ id ] = null;
				} )
				.then( function () {
					// The person may have moved on to another backup meanwhile.
					if ( current === index ) {
						drawReport( index );
					}
				} );
		};

		var drawActions = function ( index ) {
			var actions = panel.querySelector( '[data-brawnbase-details-actions]' );
			var row = rows[ index ];
			var files = row.querySelector( 'a[href*="/files"]' );

			actions.textContent = '';

			if ( download && 'content' === row.getAttribute( 'data-brawnbase-report' ) ) {
				var save = document.createElement( 'button' );

				save.type = 'button';
				save.className = 'button';
				save.textContent = download.getAttribute( 'data-label' ) || 'Download report';
				save.addEventListener( 'click', function () {
					download.querySelector( 'input[name="backup_id"]' ).value = row.getAttribute( 'data-brawnbase-row' );
					download.submit();
				} );
				actions.appendChild( save );
			}

			if ( files ) {
				var open = document.createElement( 'a' );
				var note = document.createElement( 'span' );

				open.className = 'button';
				open.href = files.href;
				open.target = '_blank';
				open.rel = 'noopener noreferrer';
				open.textContent = files.getAttribute( 'data-brawnbase-tip' );
				open.appendChild( files.querySelector( 'svg' ).cloneNode( true ) );
				note.className = 'screen-reader-text';
				note.textContent = ' ' + strings.getAttribute( 'data-new-tab' );
				open.appendChild( note );
				actions.appendChild( open );
			}
		};

		var drawPanel = function ( index ) {
			var row = rows[ index ];
			var shown = visibleRows();
			var place = shown.indexOf( row );
			var steps = panel.querySelectorAll( '[data-brawnbase-details-step]' );

			field( 'date' ).textContent = cellText( row, '.brawnbase-row-date' );
			field( 'trigger' ).textContent = cellText( row, '.brawnbase-col-date .brawnbase-meta' );
			field( 'chain' ).textContent = cellText( row, '.brawnbase-chain-badge' );
			field( 'size' ).textContent = cellText( row, '.brawnbase-col-size' );
			field( 'status' ).textContent = cellText( row, '.brawnbase-status-chip' );
			field( 'holds' ).textContent = row.getAttribute( 'data-brawnbase-holds' ) || '';
			field( 'position' ).textContent = strings.getAttribute( 'data-position' ).replace( '%1$s', String( place + 1 ) ).replace( '%2$s', String( shown.length ) );

			steps[ 0 ].disabled = place <= 0;
			steps[ 1 ].disabled = place >= shown.length - 1;

			drawActions( index );
			drawReport( index );
		};

		var openPanel = function ( index ) {
			setExpanded( current, false );
			current = index;
			setExpanded( current, true );
			panel.hidden = false;
			card.classList.add( 'has-details' );
			drawPanel( index );
		};

		var closePanel = function ( returnFocus ) {
			var trigger = -1 === current ? null : rows[ current ].querySelector( '[data-brawnbase-details]' );

			setExpanded( current, false );
			current = -1;
			panel.hidden = true;
			card.classList.remove( 'has-details' );

			if ( returnFocus && trigger ) {
				trigger.focus();
			}
		};

		card.addEventListener( 'click', function ( event ) {
			var open = event.target.closest( '[data-brawnbase-details]' );

			if ( open ) {
				var index = rows.indexOf( open.closest( 'tr' ) );

				if ( index === current ) {
					closePanel( true );
				} else {
					openPanel( index );
					panel.focus();
				}

				return;
			}

			var step = event.target.closest( '[data-brawnbase-details-step]' );

			if ( step && -1 !== current ) {
				var shown = visibleRows();
				var next = shown[ shown.indexOf( rows[ current ] ) + Number( step.getAttribute( 'data-brawnbase-details-step' ) ) ];

				if ( next ) {
					openPanel( rows.indexOf( next ) );
				}

				return;
			}

			if ( event.target.closest( '[data-brawnbase-details-close]' ) ) {
				closePanel( true );
			}
		} );

		panel.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				closePanel( true );
			}
		} );
	}

	/**
	 * The full-site restore dialog (`docs/adr/0098` d1, d7; the design
	 * approved in `plans/phase_87.md` `87.2n`): two choices, the keep panel or
	 * the everything warning beneath them, and the button that says which.
	 * "Restore everything" is selected when the site is flagged, keeping
	 * members otherwise. A browser without `<dialog>` keeps the native
	 * confirmation, and its form posts no choice, which restores everything.
	 *
	 * @param {HTMLDialogElement} dialog The dialog.
	 */
	function initRestoreDialog( dialog ) {
		dialog.addEventListener( 'change', function ( event ) {
			if ( event.target && 'restore_mode' === event.target.name ) {
				showRestoreMode( dialog, event.target.value );
			}
		} );

		var cancel = dialog.querySelector( '[data-brawnbase-restore-cancel]' );

		if ( cancel ) {
			cancel.addEventListener( 'click', function () {
				dialog.close();
			} );
		}
	}

	/**
	 * Fills the dialog from the row's form and opens it.
	 *
	 * @param {HTMLDialogElement} dialog The dialog.
	 * @param {HTMLFormElement}   form   The row's "Restore full site" form.
	 */
	function openRestoreDialog( dialog, form ) {
		var backupId = form.querySelector( 'input[name="backup_id"]' );
		var field = function ( name ) {
			return dialog.querySelector( '[data-brawnbase-restore-field="' + name + '"]' );
		};
		var warning = form.getAttribute( 'data-brawnbase-vulnerability-warning' ) || '';
		var noFiles = form.hasAttribute( 'data-brawnbase-restore-no-files' );
		var mode = '1' === dialog.getAttribute( 'data-brawnbase-restore-flagged' ) ? 'everything' : 'keep';

		field( 'backup_id' ).value = backupId ? backupId.value : '';
		field( 'made' ).textContent = form.getAttribute( 'data-brawnbase-restore-made' ) || '';
		field( 'note' ).textContent = form.getAttribute( 'data-brawnbase-restore-replaces' ) || '';
		field( 'vulnerability' ).textContent = warning;
		field( 'vulnerability' ).hidden = '' === warning;
		// `105.9az`: the backup's files failed the cloud's chain check.
		field( 'files-title' ).textContent = form.getAttribute( 'data-brawnbase-files-warning-title' ) || '';
		field( 'files-body' ).textContent = form.getAttribute( 'data-brawnbase-files-warning-body' ) || '';
		field( 'files' ).hidden = ! form.hasAttribute( 'data-brawnbase-files-warning-title' );
		field( 'no-files' ).hidden = ! noFiles;
		field( 'versions' ).hidden = noFiles;

		dialog.querySelectorAll( 'input[name="restore_mode"]' ).forEach( function ( radio ) {
			radio.checked = radio.value === mode;
		} );
		showRestoreMode( dialog, mode );

		dialog.showModal();

		var checked = dialog.querySelector( 'input[name="restore_mode"]:checked' );

		if ( checked ) {
			checked.focus();
		}
	}

	/**
	 * Shows the panel and the submit button for one choice.
	 *
	 * @param {HTMLDialogElement} dialog The dialog.
	 * @param {string}            mode   `keep` or `everything`.
	 */
	function showRestoreMode( dialog, mode ) {
		dialog.querySelectorAll( '[data-brawnbase-restore-panel]' ).forEach( function ( panel ) {
			panel.hidden = panel.getAttribute( 'data-brawnbase-restore-panel' ) !== mode;
		} );
		dialog.querySelectorAll( '[data-brawnbase-restore-submit]' ).forEach( function ( button ) {
			button.hidden = button.getAttribute( 'data-brawnbase-restore-submit' ) !== mode;
		} );
	}

	/**
	 * Wires every `.brawnbase-chip-field` (exclusion rules, notification
	 * recipients). A field with its own add input (recipients) turns what is
	 * typed there into a chip, on *Add* or Enter; one without (exclusion
	 * rules) appends an empty chip to type into. The remove button on each
	 * chip deletes it. Email fields also get inline validation on blur.
	 */
	function initChipFields() {
		document.querySelectorAll( '.brawnbase-chip-field' ).forEach( function ( field ) {
			var addButton = field.querySelector( '.brawnbase-chip-add, [data-brawnbase-add]' );
			var entry = field.querySelector( '.brawnbase-settings-add input' );
			var name = deriveInputName( field );
			var type = field.getAttribute( 'data-brawnbase-chip-type' ) === 'email' ? 'email' : 'text';
			var placeholder = field.getAttribute( 'data-brawnbase-placeholder' ) || '';

			var addTyped = function () {
				var value = entry.value.trim();

				if ( '' === value ) {
					entry.focus();

					return;
				}

				entry.value = value;

				if ( ! entry.checkValidity() ) {
					entry.reportValidity();

					return;
				}

				var held = Array.prototype.some.call( field.querySelectorAll( '.brawnbase-chip-input' ), function ( input ) {
					return input.value === value;
				} );

				if ( ! held ) {
					field.insertBefore( buildChip( name, type, '', value ), entry.parentNode );
				}

				entry.value = '';
				entry.focus();
				entry.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
			};

			if ( addButton && name && entry ) {
				addButton.addEventListener( 'click', addTyped );
				entry.addEventListener( 'keydown', function ( event ) {
					// Enter adds the address, rather than saving the whole form.
					if ( 'Enter' === event.key ) {
						event.preventDefault();
						addTyped();
					}
				} );
			} else if ( addButton && name ) {
				addButton.addEventListener( 'click', function () {
					var chip = buildChip( name, type, placeholder, '' );
					field.insertBefore( chip, addButton );
					chip.querySelector( '.brawnbase-chip-input' ).focus();
				} );
			}

			field.addEventListener( 'click', function ( event ) {
				var removeButton = event.target.closest( '.brawnbase-chip-remove' );

				if ( ! removeButton ) {
					return;
				}

				var chip = removeButton.closest( '.brawnbase-chip' );
				var next = chip.nextElementSibling;

				chip.remove();

				// The focused button is gone: on to the next chip's, else the way
				// to add one, so the keyboard is never dropped at the page's top.
				var target = next && next.querySelector( '.brawnbase-chip-remove' );

				( target || entry || addButton ).focus();
			} );

			field.addEventListener( 'input', function ( event ) {
				if ( event.target.classList.contains( 'brawnbase-chip-input' ) ) {
					sizeChip( event.target );
					nameRemoveButton( event.target.parentNode.querySelector( '.brawnbase-chip-remove' ), event.target.value );
				}
			} );

			if ( 'email' === type ) {
				field.addEventListener(
					'blur',
					function ( event ) {
						if ( event.target.classList && event.target.classList.contains( 'brawnbase-chip-input' ) ) {
							validateEmailChip( event.target );
						}
					},
					true
				);
			}
		} );
	}

	/**
	 * Derives the `name="..."` a new chip's input should carry, from an
	 * existing chip in the same field — a field with no chips yet falls back
	 * to `data-brawnbase-chip-field`, matching the
	 * `name="brawnbase_<field>[]"` convention `screen-settings.php` uses.
	 *
	 * @param {HTMLElement} field The `.brawnbase-chip-field` container.
	 * @return {string} The input name to use for a newly added chip.
	 */
	function deriveInputName( field ) {
		var existing = field.querySelector( '.brawnbase-chip-input' );

		if ( existing ) {
			return existing.getAttribute( 'name' );
		}

		var key = field.getAttribute( 'data-brawnbase-chip-field' );

		return key ? 'brawnbase_' + key + '[]' : '';
	}

	/**
	 * Builds one chip: an editable input plus a remove button, matching the
	 * server-rendered chip markup exactly so CSS/behaviour is identical for
	 * both.
	 *
	 * @param {string} name The `name` attribute for the chip's input.
	 * @param {string} type Either `'text'` or `'email'`.
	 * @param {string} placeholder The field's `data-brawnbase-placeholder`, or `''`.
	 * @param {string} value The chip's value, `''` for one still to be typed.
	 * @return {HTMLElement} The new chip element.
	 */
	function buildChip( name, type, placeholder, value ) {
		var chip = document.createElement( 'span' );
		chip.className = 'brawnbase-chip';

		var input = document.createElement( 'input' );
		input.type = type;
		input.name = name;
		input.className = 'brawnbase-chip-input';
		input.value = value;
		input.setAttribute( 'aria-label', 'email' === type ? chipText.recipientLabel : chipText.ruleLabel );
		if ( placeholder ) {
			input.placeholder = placeholder;
		}
		sizeChip( input );

		var removeButton = document.createElement( 'button' );
		removeButton.type = 'button';
		removeButton.className = 'brawnbase-chip-remove';
		nameRemoveButton( removeButton, value );
		removeButton.textContent = '×';

		chip.appendChild( input );
		chip.appendChild( removeButton );

		return chip;
	}

	/**
	 * Names a chip's remove button after what the chip holds now.
	 *
	 * @param {HTMLElement} button The chip's remove button.
	 * @param {string} value The chip's value.
	 */
	function nameRemoveButton( button, value ) {
		button.setAttribute( 'aria-label', value ? chipText.removeNamed.replace( '%s', value ) : chipText.removeLabel );
	}

	/**
	 * Keeps a chip as wide as what it holds. An email input takes no `size`
	 * from its value by itself.
	 *
	 * @param {HTMLInputElement} input The chip's input element.
	 */
	function sizeChip( input ) {
		input.size = Math.max( input.value.length, input.placeholder.length, 6 );
	}

	/**
	 * Flags an email chip's input as invalid (a red border via
	 * `.is-invalid`, using the browser's own `checkValidity()` rather than
	 * a hand-rolled regex) so a typo is caught before the form is submitted
	 * — real client-side validation, the server's `sanitize_email()` +
	 * `is_email()` pass in `Brawnbase_Settings_Page::sanitize_notification_recipients()`
	 * is still the actual authority.
	 *
	 * @param {HTMLInputElement} input The chip's input element.
	 */
	function validateEmailChip( input ) {
		var chip = input.closest( '.brawnbase-chip' );
		var invalid = '' !== input.value && ! input.checkValidity();

		input.classList.toggle( 'is-invalid', invalid );

		if ( chip ) {
			chip.classList.toggle( 'has-invalid-input', invalid );
		}
	}

	/**
	 * The Settings screen's save bar (`plans/phase_113.md` `113.5`): says
	 * whether the form holds changes not yet saved, and has the browser ask
	 * before the page is left with some, as WordPress's own editors do. This
	 * form's submit and *Discard* leave on purpose, so neither asks; another
	 * form's submit would lose the changes, so it does.
	 */
	function initSaveBar() {
		var form = document.querySelector( '[data-brawnbase-settings-form]' );

		if ( ! form ) {
			return;
		}

		var status = form.querySelector( '.brawnbase-savebar-status' );
		var read = function () {
			return new window.URLSearchParams( new window.FormData( form ) ).toString();
		};
		var saved = read();
		var leaving = false;
		var update = function () {
			var text = status.getAttribute( read() === saved ? 'data-brawnbase-clean' : 'data-brawnbase-dirty' );

			// Written only when it changes, so a screen reader hears it once.
			if ( status.textContent !== text ) {
				status.textContent = text;
			}
		};

		status.hidden = false;
		update();

		[ 'input', 'change', 'click' ].forEach( function ( type ) {
			form.addEventListener( type, update );
		} );

		form.querySelector( '.brawnbase-savebar-discard' ).addEventListener( 'click', function ( event ) {
			// A modified click opens another tab and leaves this page open.
			if ( ! ( event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) ) {
				leaving = true;
			}
		} );

		hasUnsavedSettings = function () {
			return read() !== saved;
		};

		// On the window, after every handler that may still cancel the submit.
		window.addEventListener( 'submit', function ( event ) {
			if ( event.target === form && ! event.defaultPrevented ) {
				leaving = true;
			}
		} );

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( ! leaving && read() !== saved ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	}

	/**
	 * `plans/phase_105.md` `105.9q`: a Backup screen opened before a run
	 * started elsewhere (the dashboard, the schedule, another tab) learns of it
	 * through WordPress's Heartbeat, the request wp-admin already sends, as
	 * UpdraftPlus's jobs list does. The plugin answers from its own state
	 * (`Brawnbase_Settings_Page::heartbeat_received()`), with no call to the
	 * cloud. The page reloads onto the running card only while the Backup
	 * screen is the one shown and no setting is unsaved, so a half-typed
	 * setting on another screen is never lost, and once for each stretch of work: should the reload find no
	 * card (a run the cloud has already closed), the page waits for an idle
	 * answer before it reloads again.
	 */
	function initWorkListener() {
		if ( ! window.jQuery || ! document.querySelector( '[data-brawnbase-screen="backup"]' ) || document.querySelector( '[data-brawnbase-backup-running]' ) ) {
			return;
		}

		var reloadedKey = 'brawnbase-work-reload';

		window.jQuery( document ).on( 'heartbeat-send', function ( event, data ) {
			data.brawnbase_work = 1;
		} );

		window.jQuery( document ).on( 'heartbeat-tick', function ( event, data ) {
			var work = data && data.brawnbase_work;

			if ( ! work ) {
				return;
			}

			if ( 'idle' === work ) {
				try {
					window.sessionStorage.removeItem( reloadedKey );
				} catch ( e ) {}

				return;
			}

			if ( ! document.querySelector( '.brawnbase-screen.is-active[data-brawnbase-screen="backup"]' ) || hasUnsavedSettings() ) {
				return;
			}

			try {
				if ( window.sessionStorage.getItem( reloadedKey ) === work ) {
					return;
				}

				window.sessionStorage.setItem( reloadedKey, work );
			} catch ( e ) {
				// Without storage, reload anyway: the card shows the work.
			}

			window.location.reload();
		} );
	}

	/**
	 * How the page waits on the cloud, from `Brawnbase_Settings_Page`'s
	 * `STATUS_POLL_*` and `CORE_MAINTENANCE_SECONDS`, which say why: how
	 * often it reads the status again, how many failed reads in a row end
	 * the waiting, and how many of WordPress's maintenance pages it waits
	 * out. The Backup screen's poll and the *Unreachable* card's retry share
	 * them (`plans/phase_105.md` `105.9de`), so the card asks the cloud no
	 * more than the screen it stands in for. Read only where `settings` is
	 * set (`DOMContentLoaded` above).
	 */
	var statusPoll = ( settings && settings.statusPoll ) || {};
	var statusPollIntervalMs = statusPoll.intervalMs;
	var statusPollMaxFailures = statusPoll.maxFailures;
	var statusPollMaxMaintenanceReads = statusPoll.maxMaintenanceReads;

	/**
	 * One read of this plugin's own `brawnbase_poll_status` ajax action,
	 * sorted by what came back:
	 *
	 * - `{ maintenance: true }`: WordPress's maintenance page, a 503 in HTML,
	 *   while a full-site restore switches over (`112.5c`). The poll's own
	 *   JSON 503 passes the cloud's failure on, and is not this.
	 * - `{ sessionEnded: true }`: `admin-ajax.php`'s answer to a signed-out
	 *   request (`400` with the body `0`: no `wp_ajax_nopriv_` handler) or a
	 *   stale nonce (`check_ajax_referer()`'s `403` with `-1`).
	 * - otherwise `{ httpStatus, json }`, `json` the parsed reply or null.
	 *
	 * Rejects only when the request itself failed.
	 *
	 * @return {Promise<Object>} What came back.
	 */
	function readStatus() {
		var body = new window.URLSearchParams();
		body.set( 'action', 'brawnbase_poll_status' );
		body.set( 'nonce', settings.pollNonce );

		return window
			.fetch( settings.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString(),
			} )
			.then( function ( response ) {
				if ( 503 === response.status && -1 === ( response.headers.get( 'Content-Type' ) || '' ).indexOf( 'json' ) ) {
					return { maintenance: true };
				}

				return response.text().then( function ( text ) {
					var reply = text.trim();
					var json = null;

					if ( ( 400 === response.status || 403 === response.status ) && ( '0' === reply || '-1' === reply ) ) {
						return { sessionEnded: true };
					}

					try {
						json = JSON.parse( reply );
					} catch ( e ) {
						// Not JSON (a host's error page): no answer.
					}

					return { httpStatus: response.status, json: json };
				} );
			} );
	}

	/**
	 * While the Backup/Restore screen's hero shows a run in progress,
	 * reads the status (`readStatus()`) every few seconds; once the cloud
	 * reports the run is no longer `running`, the page reloads to show the
	 * finished (or failed) result. A full reload here, rather than patching
	 * the hero/history DOM in place, is a deliberate simplicity choice: this
	 * fires at most a few times per backup, never in a tight loop, so the
	 * extra round trip costs nothing a user would notice.
	 *
	 * A reply saying this page's session is over also reloads it, and never
	 * counts as a transient failure. A full-site restore ends exactly that
	 * way, since importing the backup's database signs everyone out, so
	 * without this the card retried, gave up and stayed on "Restoring…" until
	 * a manual reload (measured on a shared host, `plans/phase_105.md`
	 * `105.9p`). The reload goes to the login screen, which returns here with
	 * the result. WordPress's maintenance page while the restore switches
	 * over keeps it polling without counting a failure: counted, enough of
	 * them stopped polling before the restore's sign-out could ever be seen.
	 * The poll's own JSON `503` passes the cloud's failure on, and counts, so
	 * a cloud outage still stops the polling.
	 *
	 * Neither waits for ever (`105.9de`, review): the maintenance page is
	 * waited out up to core's own limit on `.maintenance`, past which a `503`
	 * page is a host's and counts; and a reload for a session that ended is
	 * counted across the reload, so a page that lands polling again each time
	 * (a proxy answering `0` while the person is signed in) stops reloading
	 * after as many as the failures that end the polling.
	 */
	function initBackupPolling() {
		var sessionEndsKey = 'brawnbase-status-session-ends';
		var carried = null;

		// Read and cleared on every load, so only the load this poll's own
		// reload makes (through the login screen or not) finds it.
		try {
			carried = window.sessionStorage.getItem( sessionEndsKey );
			window.sessionStorage.removeItem( sessionEndsKey );
		} catch ( e ) {
			// Without storage, each load starts its own count.
		}

		if ( ! statusPollIntervalMs || ! document.querySelector( '[data-brawnbase-backup-running]' ) ) {
			return;
		}

		var consecutiveFailures = 0;
		var maintenanceReads = 0;
		var sessionEnds = null === carried ? 0 : ( parseInt( carried, 10 ) || 0 ) + 1;

		var poll = function () {
			readStatus()
				.then( function ( reply ) {
					var json = reply.json;
					var ended = reply.sessionEnded || ( json && json.success && json.data && false === json.data.running );

					// A session that keeps "ending" on a page that keeps polling
					// is no sign-out (a proxy answering `0`): past the cap, a
					// failed read, so the reloads end.
					if ( reply.sessionEnded && sessionEnds >= statusPollMaxFailures ) {
						handleFailure();

						return;
					}

					if ( ended ) {
						// With settings unsaved, look again later instead.
						if ( hasUnsavedSettings() ) {
							window.setTimeout( poll, statusPollIntervalMs );
						} else {
							if ( reply.sessionEnded ) {
								try {
									window.sessionStorage.setItem( sessionEndsKey, String( sessionEnds ) );
								} catch ( e ) {
									// Reload anyway: the login screen is what it needs.
								}
							}

							window.location.reload();
						}

						return;
					}

					// Waited out up to core's own limit on `.maintenance`; past it
					// a `503` page is a host's, and counts.
					if ( reply.maintenance && maintenanceReads < statusPollMaxMaintenanceReads ) {
						maintenanceReads += 1;
						consecutiveFailures = 0;
						window.setTimeout( poll, statusPollIntervalMs );

						return;
					}

					if ( ! json || ! json.success ) {
						handleFailure();

						return;
					}

					// `105.9q`: the steps, drawn again by the server, so the card
					// follows the work without reloading until it ends. Escaped
					// there (`partial-work-progress.php`), as every card it draws.
					var progress = document.querySelector( '[data-brawnbase-work-progress]' );

					if ( progress && 'string' === typeof json.data.progress && '' !== json.data.progress ) {
						progress.innerHTML = json.data.progress;

						// Only a new step is announced. The whole card in a live
						// region read every step and the clock out at every poll.
						var now = progress.querySelector( '[data-brawnbase-step-now]' );
						var announce = document.querySelector( '[data-brawnbase-work-announce]' );
						var step = now ? now.getAttribute( 'data-brawnbase-step-now' ) : '';

						if ( announce && step && step !== announce.getAttribute( 'data-brawnbase-step' ) ) {
							announce.setAttribute( 'data-brawnbase-step', step );
							announce.textContent = step;
						}
					}

					consecutiveFailures = 0;
					maintenanceReads = 0;
					sessionEnds = 0;
					window.setTimeout( poll, statusPollIntervalMs );
				} )
				.catch( handleFailure );
		};

		var handleFailure = function () {
			consecutiveFailures += 1;

			// A transient hiccup isn't worth surfacing — but past the cap this
			// stops retrying rather than polling forever; the user's own
			// reload (or the page's existing error/notice banners on the next
			// real request) is what recovers from there.
			if ( consecutiveFailures < statusPollMaxFailures ) {
				window.setTimeout( poll, statusPollIntervalMs );
			}
		};

		window.setTimeout( poll, statusPollIntervalMs );
	}

	/**
	 * `plans/phase_105.md` `105.9de`: the *Unreachable* card a failed read
	 * draws (`screen-unreachable.php`) reads the status again by itself, at
	 * the Backup screen's interval and under its give-up rule, and reloads
	 * onto the screen the first answer draws, without the person pressing
	 * anything. Right after *Back up now* or *Restore*, one read that met a
	 * stalled route to the cloud otherwise left this card up while the work
	 * went on, until the person reloaded.
	 *
	 * An answer is a status (the Backup screen), the cloud refusing the
	 * credential (a `401` or `403`: the reload draws that card, which never
	 * retries), or the session ending (the login screen). WordPress's
	 * maintenance page while a restore switches over is waited out, as the
	 * Backup screen's poll waits it out. Every other reply is a failed read.
	 *
	 * The page reads the cloud twice before it draws (the credential, then
	 * the status) and this reads only the status, so the reload can land on
	 * this card again. That landing is one more failed read, its count
	 * carried across the reload, so the two can never reload each other for
	 * long; a reply saying the session ended reloads the same way, so a
	 * proxy answering `0` while the person is signed in cannot either.
	 * *Retry now* is the person's own load, and starts the count again. The
	 * maintenance page is waited out up to core's own limit on
	 * `.maintenance`, neither counting nor clearing the failures; past it a
	 * `503` page is a host's, and counts.
	 *
	 * The reload carries `retryArg` with this person's nonce for it, so the
	 * page it draws shows what the card showed (*Backup started*, or why a
	 * restore did not start: `Brawnbase_Settings_Page::
	 * take_flash_the_card_kept()`), and no other load does. Replaced rather
	 * than pushed, so *Back* does not step through the card's loads.
	 */
	function initUnreachableRetry() {
		var failuresKey = 'brawnbase-status-retry-failures';
		var carried = null;

		// Read and cleared on every load, so only the load this card's own
		// reload makes finds it.
		try {
			carried = window.sessionStorage.getItem( failuresKey );
			window.sessionStorage.removeItem( failuresKey );
		} catch ( e ) {
			// Without storage, each load starts its own count.
		}

		if ( ! statusPollIntervalMs || ! document.querySelector( '[data-brawnbase-status-retry]' ) ) {
			return;
		}

		var failures = null === carried ? 0 : ( parseInt( carried, 10 ) || 0 ) + 1;
		var maintenanceReads = 0;

		var reloadOntoTheAnswer = function () {
			var url = new window.URL( window.location.href );

			try {
				window.sessionStorage.setItem( failuresKey, String( failures ) );
			} catch ( e ) {
				// Reload anyway: the answer is what the person waits for.
			}

			url.searchParams.set( statusPoll.retryArg, statusPoll.retryNonce );
			window.location.replace( url.toString() );
		};

		var next = function () {
			if ( failures < statusPollMaxFailures ) {
				window.setTimeout( read, statusPollIntervalMs );
			}
		};

		var failed = function () {
			failures += 1;
			next();
		};

		var read = function () {
			readStatus()
				.then( function ( reply ) {
					if ( reply.maintenance && maintenanceReads < statusPollMaxMaintenanceReads ) {
						maintenanceReads += 1;
						next();

						return;
					}

					if ( reply.sessionEnded || ( reply.json && reply.json.success ) || 401 === reply.httpStatus || 403 === reply.httpStatus ) {
						reloadOntoTheAnswer();

						return;
					}

					failed();
				} )
				.catch( failed );
		};

		next();
	}
} )();
