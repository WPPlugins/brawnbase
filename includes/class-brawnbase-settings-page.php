<?php
/**
 * The `brawnbase` WP-admin settings page.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Connection;
use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-image-cdn-card.php';

require_once __DIR__ . '/class-brawnbase-backup-time.php';
require_once __DIR__ . '/class-brawnbase-byte-size.php';
require_once __DIR__ . '/class-brawnbase-cloud-client.php';
require_once __DIR__ . '/class-brawnbase-cloud-read-identity.php';
require_once __DIR__ . '/class-brawnbase-dam-delivery.php';

/**
 * Renders the settings page (`plans/phase_12.md` `12.1`/`12.1b`, rebuilt as
 * real templates in `12.2`, restyled onto `docs/adr/0088` in `12.10a`): a
 * header carrying the brand and the plan, then a navigation rail over five
 * screens (Backup/Restore, Media Library, Security, Roadmap, Settings),
 * replacing the flat `<h2>`-stack page shipped in Phase 4/`4.10`.
 *
 * This class computes plain-data view-models only; every echo lives in
 * `templates/*.php`, which is the provable single escaping boundary `12.2`'s
 * own task list calls for — nothing here builds HTML by hand.
 *
 * Disconnected/unreachable states reuse `brawnbase-connect`'s own
 * `Brawnbase\Connection\Connection` facade and settings-page pattern
 * verbatim (ADR-0010: one shared connection, one handshake UX regardless of
 * which plugin renders it).
 */
final class Brawnbase_Settings_Page {

	public const PAGE_SLUG = 'brawnbase';

	/**
	 * The dashboard's Connected sites page, where an owner confirms that a
	 * paused site moved (`plans/phase_112.md` `112.9`; the cloud's
	 * `wp-connect.sites` route).
	 */
	private const CONNECTED_SITES_PATH = '/wp-connect/sites';

	/**
	 * How often a page waiting on the cloud reads the status again, and how
	 * many failed reads in a row end the waiting: the Backup screen's poll
	 * and the *Unreachable* card's retry (`admin.js`'s `initBackupPolling()`
	 * and `initUnreachableRetry()`, which read both from `brawnbaseAdmin`).
	 * A handful of failures absorbs a transient blip (a dropped request, a
	 * momentary 5xx); past that something is wrong (the site disconnected,
	 * the cloud down), and an unbounded loop would poll forever with no way
	 * for the admin to know it gave up. Five seconds, as the leaders poll
	 * (UpdraftPlus 5.5 s, Jetpack VaultPress Backup 5 s); eight until the
	 * owner matched them on 2026-12-17 (`plans/phase_105.md` `105.9de`).
	 */
	public const STATUS_POLL_INTERVAL_SECONDS = 5;

	public const STATUS_POLL_MAX_FAILURES = 10;

	/**
	 * How long a page waits out WordPress's maintenance page: core's own
	 * limit on `.maintenance`, which `wp_is_maintenance_mode()` ignores once
	 * *"( time() - $upgrading ) >= 10 * MINUTE_IN_SECONDS"* (`load.php`).
	 * A restore's switch shows that page (`Brawnbase_Restore_Switch`); past
	 * core's limit a `503` page is not core's (a host's or a CDN's), and
	 * each further one counts as a failed read, so the waiting still ends.
	 */
	public const CORE_MAINTENANCE_SECONDS = 10 * MINUTE_IN_SECONDS;

	/**
	 * The query argument the *Unreachable* card's own reload carries, its
	 * value a nonce of this action (`admin.js`'s `initUnreachableRetry()`
	 * and the card's *Retry now*): only a load carrying it shows the messages
	 * the card kept (`take_flash_the_card_kept()`). Core takes it out of the
	 * address bar once the page loads (`removable_query_args()`), as it does
	 * its own `updated`, so a reload by hand never carries it.
	 */
	public const STATUS_RETRY_ARG = 'brawnbase_status_retry';

	/**
	 * How long the *Unreachable* card keeps its messages for the load its
	 * own reload makes (`keep_flash_for_the_next_load()`): the longest the
	 * card can stand, waiting out core's maintenance limit and ten failed
	 * reads, each the interval and the read's own timeout (the cloud client
	 * gives up at `DEFAULT_TIMEOUT_SECONDS`), then the reload itself, whose
	 * page reads the cloud twice (the credential, then the status).
	 */
	private const FLASH_KEPT_BY_THE_CARD_SECONDS = self::CORE_MAINTENANCE_SECONDS
		+ self::STATUS_POLL_MAX_FAILURES * ( self::STATUS_POLL_INTERVAL_SECONDS + Brawnbase_Cloud_Client::DEFAULT_TIMEOUT_SECONDS )
		+ 2 * Brawnbase_Cloud_Client::DEFAULT_TIMEOUT_SECONDS;

	/**
	 * The dashboard's storage billing: Billing's Storage section, where an
	 * account turns on storage billed by usage and sets its monthly cap, or
	 * upgrades to a plan that offers it (`plans/phase_85.md` `85.4p`). The
	 * Backup screen's storage action and the import refusal both link here.
	 */
	public const STORAGE_BILLING_PATH = '/billing#billing-storage';

	/**
	 * Billing's Image traffic section (`plans/phase_74.md` `74.3m`): this
	 * month's traffic, and the other sites hotlink protection allows.
	 */
	public const IMAGE_TRAFFIC_PATH = '/billing#billing-image-traffic';

	/**
	 * The dashboard's Asset Library, which the Asset Library tab opens
	 * (`plans/phase_113.md` `113.2`). The workspace's, not this site's, so it
	 * names no site. The picker's own link is the same path
	 * (`Brawnbase_Dam_Picker`'s `dashboardUrl`).
	 */
	private const ASSET_LIBRARY_PATH = '/assets';

	/**
	 * Nonce action for the connect handshake's return leg (session `12.0b`) —
	 * distinct from `brawnbase_exchange` (the paste-form's POST nonce) since
	 * this one is minted at page render and verified from a GET landing, not
	 * from a same-page form submit.
	 */
	private const RETURN_NONCE_ACTION = 'brawnbase_connect_return';

	/**
	 * Nonce action for `ajax_poll_status()` — a read-only status re-check
	 * `assets/js/admin.js` calls while a backup is running, never a mutation,
	 * so it gets its own lightweight action rather than reusing `brawnbase_run`.
	 */
	private const POLL_NONCE_ACTION = 'brawnbase_poll_status';

	/**
	 * The details panel's report read (`ajax_backup_report()`).
	 */
	private const REPORT_NONCE_ACTION = 'brawnbase_backup_report';

	/**
	 * The Security tab's *Back up and update* (`plans/phase_105.md`
	 * `105.9cm`): the click's form, and the update step its open tab sends
	 * once the backup has landed (`ajax_update_plugin()`).
	 */
	public const BACK_UP_AND_UPDATE_ACTION = 'brawnbase_back_up_and_update';

	/** The update step's nonce action ({@see self::ajax_update_plugin()}). */
	private const PLUGIN_UPDATE_NONCE_ACTION = 'brawnbase_update_plugin';

	/**
	 * The *Show all* link's nonce (`shows_all_history()`).
	 */
	private const SHOW_ALL_NONCE_ACTION = 'brawnbase_show_all_history';

	/**
	 * The Security tab's *View changes* (`plans/phase_113.md` `113.3`): the
	 * nonce action, and the address argument naming the file, as a key of one
	 * the cloud reported, never a path the address carries.
	 */
	public const VIEW_CHANGES_ACTION = 'brawnbase_view_changes';

	/** The address argument naming the file *View changes* shows. */
	public const VIEW_CHANGES_ARG = 'brawnbase_changes';

	/**
	 * How many components the Security tab's table lists before *Show all*:
	 * the canvas's count, a layout figure, and a floor: every component with a
	 * finding, a changed file or no source is listed first, and the table
	 * lists all of them however many there are, so none is ever hidden.
	 */
	private const SECURITY_COMPONENTS_SHOWN = 8;

	/**
	 * How long the confirmation for an archive this site has no record of
	 * waits for the administrator who asked (`112.1`, audit F5): long enough
	 * to read it, short enough that a stale one is not shown days later.
	 */
	private const UNVERIFIED_RESTORE_TTL_SECONDS = 15 * MINUTE_IN_SECONDS;

	/** The nonce action the Image CDN card's calls carry. */
	private const IMAGE_CDN_NONCE_ACTION = 'brawnbase_image_cdn';

	/**
	 * Replaces the pre-`12.2` single `brawnbase_notification_email` option —
	 * `12.1b` designed multiple recipients as chips, and this is pre-launch
	 * (no installed base to migrate), so the option is renamed outright
	 * rather than carrying a back-compat shim for a value nobody has set yet.
	 */
	private const OPTION_NOTIFICATION_RECIPIENTS = 'brawnbase_notification_recipients';

	/** Site-owned per `12.1b`'s decision — see `screen-settings.php`. */
	private const OPTION_EXCLUSION_RULES = 'brawnbase_exclusion_rules';

	/** Site-owned per `12.1b`'s decision — see `screen-settings.php`. */
	private const OPTION_CAPTURE_COMPONENTS = 'brawnbase_capture_components';

	/** Site-owned per `12.1b`'s decision — see `screen-settings.php`. */
	private const OPTION_STORAGE_THRESHOLD = 'brawnbase_storage_threshold';

	/**
	 * Defensive input bound on `OPTION_EXCLUSION_RULES`/`OPTION_NOTIFICATION_RECIPIENTS`
	 * — not a business/pricing value (`AGENTS.md`'s no-hardcoding rule targets
	 * those), just a sane cap so this options-table row can't be grown
	 * unbounded by a malformed or abusive POST.
	 */
	private const MAX_LIST_OPTION_ENTRIES = 50;

	private const MAX_EXCLUSION_RULE_LENGTH = 200;

	/**
	 * The components a full-site run can leave out, each one a switch the
	 * archiver honours: the three `wp-content` folders the walker skips
	 * ({@see Brawnbase_Archive_Walker}) and the database phase the
	 * orchestrator skips ({@see Brawnbase_Archive_Orchestrator}).
	 *
	 * *Comments* and *Menus & widgets* were removed (owner, 2026-11-09,
	 * `plans/phase_105.md` `105.9g`): both are rows in the database dump, so
	 * switching either off changed nothing. A stored value from an earlier
	 * build may still carry their keys; {@see self::known_components()} drops
	 * them on every read, so nothing acts on them and nothing renders them.
	 *
	 * @var list<string>
	 */
	private const CAPTURE_COMPONENT_KEYS = array( 'plugins', 'themes', 'uploads', 'database' );

	/**
	 * The offered storage-warning percentages, in the order shown in
	 * `screen-settings.php`'s `<select>` — index 0 is this option's default.
	 * Extracted after `/code-review high` flagged `75`/`90` repeated as bare
	 * literals in four places (`register_setting()`'s default, the
	 * `get_option()` fallback, the sanitize whitelist, and twice in the
	 * template's `<option>` markup).
	 *
	 * @var list<int>
	 */
	private const STORAGE_THRESHOLD_OPTIONS = array( 90, 75 );

	/** The stored threshold for *Don't warn*, which the cloud accepts beside the offered percentages. */
	private const STORAGE_WARNING_OFF = 0;

	/**
	 * The five Direction B tabs, in nav order. Also the whitelist
	 * `active_tab()` validates `?tab=` against.
	 *
	 * @var list<string>
	 */
	private const TABS = array( 'backup', 'media-library', 'security', 'roadmap', 'settings' );

	/**
	 * The dashboard's Support page, which opens its new-ticket dialog from
	 * `support_url()`'s query (`docs/adr/0107` amendment 34).
	 */
	private const SUPPORT_PATH = '/support';

	/**
	 * Where a ticket opened through `support_url()` says it started: the
	 * cloud's `TicketChannel::WordpressPlugin`. A label for staff, never a
	 * trust decision (`docs/adr/0107` amendment 34).
	 */
	private const SUPPORT_SOURCE = 'wordpress_plugin';

	/**
	 * The admin-menu icon: the Brawnbase mark master (`docs/brand/brawnbase-mark.svg`)
	 * as a base64 SVG data URI, which `add_menu_page()` accepts and WordPress
	 * recolours to the admin colour scheme. That repaint happens only on DOM
	 * ready and only with JavaScript, so the icon is filled in the Default
	 * scheme's own icon grey, legible before (or without) it.
	 *
	 * GENERATED — DO NOT EDIT BY HAND. `docs/brand/export-rasters.mjs` rewrites
	 * it from the master, and `app-logo-icon.test.tsx` fails if it drifts
	 * (`docs/brand/README.md`).
	 */
	private const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9Ii0wLjMgMCAyNCAyNCIgd2lkdGg9IjUxMiIgaGVpZ2h0PSI1MTIiPgo8dGl0bGU+QnJhd25iYXNlPC90aXRsZT4KPGRlc2M+YnVpbGQtbWFyay5tanMgwrcgbGVhbiAwLjMgwrcgZ2FwIDEuMyDCtyBmYXZpY29uIGdhcCAxLjY8L2Rlc2M+CjxwYXRoIGZpbGw9IiNhN2FhYWQiIGQ9Ik01LjYzOCA1LjIwN0w3LjIgMEwxOS4yIDBMMjMuNCA2TDE1LjYgMTJMMTUuNiAxMS4zNUw5LjkzOCAxMS4zNVpNMC4zMiAyMi45MzRMNS4xNjIgNi43OTNMOS4yNjIgMTIuNjVMMTMuNjg5IDEyLjY1Wk0xLjA2NiAyNEwxNS45NzMgMTIuNTMzTDE5LjggMThMMTIgMjRaIi8+Cjwvc3ZnPgo=';

	/**
	 * The Security tab's open issues as this page last counted them, for the
	 * admin menu's bubble (`plans/phase_112.md` `112.12`). Autoloaded: the
	 * menu reads it on every admin request, and a small integer among the
	 * autoloaded options costs no query, where a cloud call there would cost
	 * one per request. Written only by the page's own render, so it can be a
	 * visit behind the dashboard. Removed on uninstall.
	 */
	public const SECURITY_COUNT_OPTION = 'brawnbase_security_issue_count';

	/**
	 * The admin menu's *Get help* icon: the sprite's `brawnbase-icon-external`
	 * (`templates/partial-icon-sprite.php`), the arrow leaving a box that every
	 * link out of the plugin carries, drawn as the page's links draw it (12px,
	 * stroke 1.5). The menu is on every admin page and the sprite and the
	 * plugin's stylesheet only on this one, so its size and stroke are the
	 * SVG's own attributes, and the viewBox starts 2 units up to set it on the
	 * menu text's line as the page's flex row does. `SettingsPageAdminMenuTest`
	 * holds its paths to the sprite's.
	 * The paths are Lucide's `external-link`, ISC-licensed: the licence is
	 * carried in full in `templates/partial-icon-sprite.php`.
	 */
	private const MENU_EXTERNAL_ICON = '<svg width="12" height="12" viewBox="0 -2 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M14 4h6v6"/><path d="M10 14 20 4"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>';

	/**
	 * The admin menu's items under the Brawnbase entry (`plans/phase_112.md`
	 * `112.12`): one per tab, in the rail's order and with its labels, then
	 * *Get help*. Only on a connected site, as only that page has tabs:
	 * decided from what the site stores, never the cloud, since the menu is
	 * built on every admin request.
	 *
	 * The first item reuses the page's slug, so WordPress adds no copy of the
	 * parent. The others are the tabs' addresses with no callback, as core
	 * registers a post type under a plugin's menu
	 * (`_add_post_type_submenus()`: `"edit.php?post_type=$ptype"`), so every
	 * item opens the one page and its hook stays `toplevel_page_brawnbase`.
	 * Its first item's page title stays *Brawnbase*, which core shows in the
	 * browser's title bar for every tab.
	 *
	 * @param string $bubble The Security count's bubble, empty for none.
	 */
	private static function register_submenu( string $bubble ): void {
		foreach ( self::tab_labels() as $tab => $label ) {
			add_submenu_page(
				self::PAGE_SLUG,
				self::TABS[0] === $tab ? __( 'Brawnbase', 'brawnbase' ) : $label,
				esc_html( $label ) . ( 'security' === $tab ? $bubble : '' ),
				'manage_options',
				self::tab_menu_slug( $tab )
			);
		}

		$support_url = self::support_url();

		if ( '' !== $support_url ) {
			// Core prints an address item's slug into its link as given, so it
			// is escaped here; it opens in the same tab, as every admin menu
			// link does, and says where it goes.
			add_submenu_page(
				self::PAGE_SLUG,
				__( 'Get help', 'brawnbase' ),
				esc_html__( 'Get help', 'brawnbase' ) . ' ' . self::MENU_EXTERNAL_ICON . '<span class="screen-reader-text">' . esc_html__( '(opens your Brawnbase dashboard)', 'brawnbase' ) . '</span>',
				'manage_options',
				esc_url( $support_url )
			);
		}

		add_filter( 'submenu_file', array( __CLASS__, 'current_submenu_item' ), 10, 2 );
	}

	/**
	 * Whether the page shows its tabs, read from local state only: not a
	 * network, a credential this site can still read (a changed salt leaves
	 * one it cannot), and no address pause. One option read, already in this
	 * request's cache, and one decryption; no query to the cloud. A credential
	 * the cloud has revoked still lists the tabs until the page next asks the
	 * cloud, which forgets it; the cloud can also be unreachable, and the page
	 * says so when an item is opened.
	 */
	private static function menu_has_tabs(): bool {
		self::require_multisite_guard();

		return ! Brawnbase_Multisite_Guard::applies()
			&& null !== Store::get()
			&& null === Brawnbase_Address_Pause::current();
	}

	/**
	 * The tabs' labels, keyed by tab in the rail's order: the rail and the
	 * admin menu both read them.
	 *
	 * @return array<string, string>
	 */
	private static function tab_labels(): array {
		return array(
			'backup'        => __( 'Backup/Restore', 'brawnbase' ),
			'media-library' => __( 'Asset Library', 'brawnbase' ),
			'security'      => __( 'Security', 'brawnbase' ),
			'roadmap'       => __( 'Roadmap', 'brawnbase' ),
			'settings'      => __( 'Settings', 'brawnbase' ),
		);
	}

	/**
	 * A tab's admin menu item: the page's own slug for the first tab, which
	 * opens without `?tab=`, and the tab's address for the others.
	 *
	 * @param string $tab One of `TABS`.
	 */
	public static function tab_menu_slug( string $tab ): string {
		return self::TABS[0] === $tab ? self::PAGE_SLUG : 'admin.php?page=' . self::PAGE_SLUG . '&tab=' . $tab;
	}

	/**
	 * `submenu_file`: the open tab's item is the current one. The five share
	 * one page, so WordPress alone would mark the first on every tab.
	 *
	 * @param mixed $submenu_file The current item, as core found it (a string or null, unless another filter changed it).
	 * @param mixed $parent_file  The current item's parent.
	 * @return mixed
	 */
	public static function current_submenu_item( mixed $submenu_file, mixed $parent_file ): mixed {
		global $plugin_page;

		if ( self::PAGE_SLUG !== $plugin_page || self::PAGE_SLUG !== $parent_file ) {
			return $submenu_file;
		}

		return self::tab_menu_slug( self::active_tab() );
	}

	/**
	 * WordPress's own count bubble, as Comments draws its pending count: the
	 * number for the eye and a sentence for screen readers. None at zero.
	 *
	 * @param int $count Open security issues.
	 */
	public static function security_menu_bubble( int $count ): string {
		if ( $count < 1 ) {
			return '';
		}

		return sprintf(
			' <span class="awaiting-mod count-%1$d brawnbase-menu-count"><span aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			$count,
			esc_html( number_format_i18n( $count ) ),
			esc_html(
				sprintf(
					/* translators: %s: number of open security issues. */
					_n( '%s open security issue', '%s open security issues', $count, 'brawnbase' ),
					number_format_i18n( $count )
				)
			)
		);
	}

	/**
	 * Registers the top-level "Brawnbase" admin menu page and this plugin's
	 * Settings API fields.
	 */
	public static function register_menu(): void {
		$has_tabs = self::menu_has_tabs();
		$bubble   = $has_tabs ? self::security_menu_bubble( (int) get_option( self::SECURITY_COUNT_OPTION, 0 ) ) : '';

		add_menu_page(
			__( 'Brawnbase', 'brawnbase' ),
			__( 'Brawnbase', 'brawnbase' ) . $bubble,
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' ),
			self::MENU_ICON,
			80
		);

		if ( $has_tabs ) {
			self::register_submenu( $bubble );
		}

		// `load-{$page_hook}` — NOT inside `render()` (session `12.0b`).
		// `wp-admin/admin.php` fires this hook, THEN requires
		// `admin-header.php` (which sends HTML — headers are no longer
		// mutable after that), and only THEN calls the `add_menu_page()`
		// callback via `do_action( $page_hook )`. A `wp_safe_redirect()` from
		// inside `render()` would fire after output has already started and
		// silently fail. This is the standard WP pattern for a GET handler
		// that needs to conditionally redirect before the page renders.
		add_action( 'load-toplevel_page_' . self::PAGE_SLUG, array( __CLASS__, 'maybe_handle_return_leg' ) );
		add_action( 'load-toplevel_page_' . self::PAGE_SLUG, array( __CLASS__, 'maybe_push_settings' ) );

		register_setting(
			'brawnbase_settings',
			self::OPTION_NOTIFICATION_RECIPIENTS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_notification_recipients' ),
				'default'           => array( get_option( 'admin_email' ) ),
			)
		);

		/*
		 * Both cloud-owned options STAY registered, and the ownership check
		 * lives in their sanitize callbacks instead (session 12.8).
		 *
		 * An earlier version of this session removed both registrations,
		 * reasoning that `options.php` only writes options registered in the
		 * group it is saving, so omitting them is what really makes a POST a
		 * no-op. That is true and it caused a silent data-loss bug: a site
		 * that has never synced is genuinely still the source of truth for
		 * these keys, the template correctly renders them as editable, and
		 * `options.php` then discarded the save while reporting "Settings
		 * saved." — losing the change with no error anywhere. A site whose
		 * credential predates the `settings:sync` scope never leaves that
		 * branch, because rotation carries existing scopes forward, so for
		 * those sites the loss was permanent.
		 *
		 * Registering them and refusing the write in `sanitize_*` fixes that
		 * precisely: the write is accepted while this site is authoritative
		 * and refused once the cloud is. It costs nothing security-wise — the
		 * property `docs/adr/0024` decision 3 buys is that the CLOUD's copy
		 * cannot be changed from here, and a local option write never could;
		 * `exclusion_rules_option()` prefers the mirror regardless.
		 *
		 * The stored options are NOT deleted. They remain this site's last
		 * locally-configured values, which `Brawnbase_Settings_Sync` reports
		 * as observed state so the dashboard can show an owner that their box
		 * diverges from the authoritative copy. Deleting them would destroy
		 * exactly the evidence that makes that divergence visible.
		 */
		register_setting(
			'brawnbase_settings',
			self::OPTION_EXCLUSION_RULES,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_exclusion_rules' ),
				'default'           => array(),
			)
		);

		register_setting(
			'brawnbase_settings',
			self::OPTION_CAPTURE_COMPONENTS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_capture_components' ),
				'default'           => self::all_capture_components_enabled(),
			)
		);

		register_setting(
			'brawnbase_settings',
			self::OPTION_STORAGE_THRESHOLD,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( __CLASS__, 'sanitize_storage_threshold' ),
				'default'           => self::STORAGE_THRESHOLD_OPTIONS[0],
			)
		);
	}

	/**
	 * Enqueues the brand-layer stylesheet and the Direction B JS bundle,
	 * only on this plugin's own settings page.
	 *
	 * @param string $hook The current admin page's hook suffix, as passed by `admin_enqueue_scripts`.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}

		wp_register_style(
			'brawnbase-brand-tokens',
			BRAWNBASE_URL . 'assets/css/brand-tokens.css',
			array(),
			BRAWNBASE_VERSION
		);

		wp_enqueue_style(
			'brawnbase-admin',
			BRAWNBASE_URL . 'assets/css/admin.css',
			array( 'brawnbase-brand-tokens' ),
			BRAWNBASE_VERSION
		);

		// Heartbeat carries the Backup screen's question whether a run started
		// elsewhere (`105.9q`, `heartbeat_received()`).
		wp_enqueue_script(
			'brawnbase-admin',
			BRAWNBASE_URL . 'assets/js/admin.js',
			array( 'jquery', 'heartbeat' ),
			BRAWNBASE_VERSION,
			true
		);

		wp_localize_script(
			'brawnbase-admin',
			'brawnbaseAdmin',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'pollNonce'       => wp_create_nonce( self::POLL_NONCE_ACTION ),
				// `105.9de`: how the Backup screen's poll and the Unreachable
				// card's retry pace themselves, and the card's own reload.
				'statusPoll'      => array(
					'intervalMs'          => self::STATUS_POLL_INTERVAL_SECONDS * 1000,
					'maxFailures'         => self::STATUS_POLL_MAX_FAILURES,
					'maxMaintenanceReads' => (int) ceil( self::CORE_MAINTENANCE_SECONDS / self::STATUS_POLL_INTERVAL_SECONDS ),
					'retryArg'            => self::STATUS_RETRY_ARG,
					'retryNonce'          => wp_create_nonce( self::STATUS_RETRY_ARG ),
				),
				'cdnNonce'        => wp_create_nonce( self::IMAGE_CDN_NONCE_ACTION ),
				// `113.1`: the history's details panel reads a backup's report.
				'reportNonce'     => wp_create_nonce( self::REPORT_NONCE_ACTION ),
				// `113.4`: the Roadmap tab marks what this person has seen.
				'roadmapNonce'    => wp_create_nonce( Brawnbase_Roadmap::SEEN_NONCE_ACTION ),
				// `105.9cm`: the Security tab's open tab sends a waiting update.
				'updateNonce'     => wp_create_nonce( self::PLUGIN_UPDATE_NONCE_ACTION ),
				// `105.9cm2`: core's own `toggle-auto-updates` checks core's nonce.
				'autoUpdateNonce' => current_user_can( 'update_plugins' ) ? wp_create_nonce( 'updates' ) : '',
				'i18n'            => array(
					'removeLabel'        => __( 'Remove', 'brawnbase' ),
					/* translators: %s: what is removed, e.g. an email address. */
					'removeNamed'        => __( 'Remove %s', 'brawnbase' ),
					'recipientLabel'     => __( 'Recipient email', 'brawnbase' ),
					'ruleLabel'          => __( 'Exclusion rule', 'brawnbase' ),
					'confirmRestore'     => __( 'Restore this backup? This replaces content on this site.', 'brawnbase' ),
					'cdnSaving'          => __( 'Saving…', 'brawnbase' ),
					'cdnFailed'          => __( 'That didn’t work. Check your connection and try again.', 'brawnbase' ),
					'updateStalled'      => __( 'This page could not reach WordPress to run the update. Reload it to try again; nothing changes on your site until the update runs.', 'brawnbase' ),
					'updateUnsaved'      => __( 'The update has run. Save or discard your changes to the settings to see how it went.', 'brawnbase' ),
					'autoUpdateTurnOn'   => __( 'Turn on auto-updates', 'brawnbase' ),
					'autoUpdateTurnOff'  => __( 'Turn off auto-updates', 'brawnbase' ),
					'autoUpdateEnabled'  => __( 'Auto-updates are on.', 'brawnbase' ),
					'autoUpdateDisabled' => __( 'Auto-updates are off.', 'brawnbase' ),
					'autoUpdateFailed'   => __( 'WordPress could not change auto-updates. Reload the page to try again.', 'brawnbase' ),
				),
			)
		);
	}

	/**
	 * Renders the settings page for the current connection state.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$error  = self::consume_flash_error();
		$notice = self::consume_flash_notice();
		$kept   = self::take_flash_the_card_kept();
		$error  = $error ?? $kept['error'];
		$notice = $notice ?? $kept['notice'];

		// `plans/phase_94.md` `94.1`: on a network, this screen in place of
		// every other, whatever the connection's state. Whether a credential
		// is stored is all it needs, so it asks the cloud nothing.
		self::require_multisite_guard();

		if ( Brawnbase_Multisite_Guard::applies() ) {
			self::render_multisite( Store::exists(), $error, $notice );

			return;
		}

		$status = self::connection()->status();

		// `plans/phase_112.md` `112.9` (`docs/adr/0127` d3): the status read
		// above is the one call a paused site makes, and its answer keeps or
		// lifts the pause (`Brawnbase_Address_Pause::read_answer()`). While it
		// holds, every screen behind it would only ask for what is held back.
		$address_pause = Brawnbase_Address_Pause::current();

		if ( 'connected' === $status['state'] && null !== $address_pause ) {
			self::render_template(
				'screen-address-paused',
				array_merge(
					Brawnbase_Address_Pause::view_model( $address_pause, self::dashboard_url( self::CONNECTED_SITES_PATH ) ),
					array(
						'disconnect_nonce_field' => self::nonce_field_markup( 'brawnbase_disconnect' ),
						'keep_nonce_field'       => self::nonce_field_markup( Brawnbase_Address_Pause::KEEP_PAUSED_ACTION ),
						'support_url'            => self::support_url(),
						'notice'                 => $notice,
						'error'                  => $error,
					)
				)
			);

			return;
		}

		switch ( $status['state'] ) {
			case 'connected':
				self::render_connected( $error, $notice );
				break;

			case 'unreachable':
				// The credential read's own failure, sorted as the status
				// read's is (`plans/phase_105.md` `105.9de`, review): a 403 is
				// a refusal no retry fixes, so it draws the status-error card,
				// which never reads again, and not the *Unreachable* card,
				// which does. An older copy of the connection library carries
				// no `error`, and draws the *Unreachable* card as it did.
				self::render_status_error( $status['error'] ?? new WP_Error( 'brawnbase_unreachable' ), $error, $notice, self::support_url() );
				break;

			default:
				// `12.10a`: after a lift the old credential is revoked
				// (`plans/phase_26.md` ruling 6), so the site reconnects. The
				// cloud cannot say so to a revoked token: a status read forgot
				// it after a 401, this one or an earlier one (the reason is kept,
				// `Store::forget_because()`), and a 401 while the last read said
				// paused is that lift (`Brawnbase_Containment::credential_refused()`,
				// `26.3d`). Asking on every render is safe: only a read holding a
				// credential stores `paused`, so the stage cannot change while
				// the reason stands. Its card replaces the generic "expired" one
				// so the owner knows why. Only here: a site that has already
				// reconnected renders as connected whatever was remembered.
				if ( 'expired' === ( $status['reason'] ?? null ) ) {
					Brawnbase_Containment::credential_refused();
				}

				self::render_connect_state(
					is_string( $status['reason'] ?? null ) ? $status['reason'] : null,
					$error,
					$notice,
					Brawnbase_Containment::reconnect_card()
				);
				break;
		}
	}

	/**
	 * The full dashboard: shell + five screens. Fetches
	 * `Brawnbase_Cloud_Client::status()` live on every render — same
	 * "fetch on render, never cache stale state" posture `Connection::status()`
	 * already takes for the connection banner itself.
	 *
	 * @param string|null $error  A stashed error message to show, if any.
	 * @param string|null $notice A stashed success message to show, if any.
	 */
	private static function render_connected( ?string $error, ?string $notice ): void {
		// Every run only when the person clicked *Show all* (`113.1`); the
		// poll (`ajax_poll_status()`) always reads the newest ten.
		$status = Brawnbase_Cloud_Client::status( self::shows_all_history() );

		// Read once: it decrypts the stored connection to learn the site id.
		$support_url = self::support_url();

		if ( is_wp_error( $status ) ) {
			self::render_status_error( $status, $error, $notice, $support_url );

			return;
		}

		// Session 12.8 — refresh the settings document before rendering it, the
		// same "fetch on render, never cache stale state" posture this method
		// already takes for status() directly above.
		//
		// The archiver's cron tick also pulls, but WP-Cron fires on TRAFFIC:
		// a low-traffic site could otherwise sit for days showing settings that
		// no longer match what Brawnbase actually holds — and since exclusion
		// rules and capture components are now cloud-authoritative
		// (`docs/adr/0024` decision 3), a stale screen would be showing the
		// wrong answer to "what is protected", which is the one question this
		// plugin exists to answer honestly. A failure is silent by design: the
		// mirror stays as it was and the screen renders from it.
		Brawnbase_Settings_Sync::pull();

		$active_tab = self::active_tab();

		// Read once per render, so the header chip and every screen agree.
		$paused = Brawnbase_Containment::paused_view_model();

		// Read once: the Security tab draws it, and the Backup tab's restore
		// dialog reads whether the integrity check flagged the site
		// (`docs/adr/0098` d7).
		$security = Brawnbase_Cloud_Client::security_status();
		self::remember_security_count( $security );

		// Its own read, as the Security tab's is: a credential or a cloud that
		// cannot answer this degrades one card, never the page. A site that has
		// never had it on needs only the card, so that waits for its tab.
		$image_cdn = 'media-library' === $active_tab || null !== Brawnbase_Image_Cdn::state() ? Brawnbase_Image_Cdn::refresh() : null;

		// Read once: the screen draws it, and the rail's *New* chip asks
		// whether anything in it was published since this person last opened
		// the tab (`plans/phase_113.md` `113.4`).
		$roadmap = self::roadmap_view_model( Brawnbase_Cloud_Client::product_updates_feed(), 'roadmap' === $active_tab, $support_url, Brawnbase_Roadmap::changelog() );

		Brawnbase_Roadmap::start_mark( $roadmap['published'] );
		self::render_template( 'shell-start', self::shell_view_model( $status, $active_tab, $error, $notice, $paused, $support_url, null === $image_cdn ? null : Brawnbase_Image_Cdn_Card::badge( $image_cdn, null !== $paused ), $security, Brawnbase_Roadmap::unseen_count( $roadmap['published'] ) ) );
		self::render_template( 'screen-backup', self::backup_view_model( $status, 'backup' === $active_tab, $paused, $security, $support_url ) );
		self::render_template(
			'screen-media-library',
			array(
				'active'    => 'media-library' === $active_tab,
				'paused'    => $paused,
				'image_cdn' => null === $image_cdn ? null : self::image_cdn_view_model( $image_cdn, $paused ),
				'library'   => self::asset_library_view_model( $status ),
			)
		);
		// Its OWN fetch, not more keys on status() above — the two reads sit
		// behind different credential scopes (`docs/adr/0025` decision 7), so a
		// site whose credential predates `scan:access` degrades ONLY this tab
		// instead of failing the whole page. `security_view_model()` takes the
		// WP_Error directly and renders an honest "unavailable" hero; a caller
		// that bailed here (as render_connected() does for status()) would take
		// down four working tabs to report one broken one.
		self::render_template(
			'screen-security',
			self::security_view_model( $security, 'security' === $active_tab, $status )
		);
		self::render_template( 'screen-roadmap', $roadmap );
		self::render_template( 'screen-settings', self::settings_view_model( $status, 'settings' === $active_tab ) );
		self::render_template( 'shell-end', array( 'support_url' => $support_url ) );
	}

	/**
	 * The `?tab=` query arg, validated against `TABS` — a read-only view
	 * selector, not a mutation, so it needs no nonce (matches the same
	 * convention WooCommerce's own settings tabs use).
	 */
	private static function active_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selector, mutates nothing; validated against a strict whitelist below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return in_array( $tab, self::TABS, true ) ? $tab : 'backup';
	}

	/**
	 * Includes a `templates/*.php` partial, with `$vm` in its local scope.
	 * This method — never the class body itself — is where this plugin's
	 * settings page produces HTML; every value it passes is plain data, and
	 * every echo of it happens inside the included template, escaped there.
	 *
	 * Public — `templates/partial-state-card.php`'s three callers
	 * (`screen-connect.php`, `screen-status-error.php`, `screen-unreachable.php`)
	 * each include it from inside their own template rather than the class
	 * body, composing one partial from another the same way this method
	 * composes a screen from `render_connected()`.
	 *
	 * @param string               $name The template file's basename, without `.php`.
	 * @param array<string, mixed> $vm   The view-model the template expects.
	 */
	public static function render_template( string $name, array $vm ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $vm is read by the included template's own local scope below, not by this method's body directly.
		include BRAWNBASE_DIR . 'templates/' . $name . '.php';
	}

	/**
	 * The canonical copy for every connection/account state card
	 * (`templates/partial-state-card.php`) — one source of truth shared by
	 * `screen-connect.php` (expired/undecryptable), `screen-unreachable.php`
	 * (a real network-level failure), and `screen-status-error.php`
	 * (`invalid_credential`, a live 401/403 while otherwise connected).
	 * Extracted after `/code-review high` found the credential-rejected case
	 * hand-rolling its own copy of this markup while its own docblock
	 * claimed to "reuse" the expired case's treatment — a claim the code
	 * never actually enforced, so the two had already drifted (a different
	 * icon) before this fix. `expired` and `invalid_credential` are
	 * deliberately DISTINCT entries, not aliases: one is a credential this
	 * site already knows is dead (cleared locally, no live check involved),
	 * the other is a live cloud rejection while everything local still
	 * thinks it's connected — different enough situations that sharing the
	 * literal copy would be the wrong fix, even though they share this same
	 * rendering partial.
	 *
	 * @return array<string, array{tag: string, icon: string, class: string, title: string, desc: string}>
	 */
	private static function state_card_definitions(): array {
		return array(
			'expired'            => array(
				'tag'   => __( 'Expired', 'brawnbase' ),
				'icon'  => 'clock',
				'class' => 'expired',
				'title' => __( 'Your connection needs renewing', 'brawnbase' ),
				'desc'  => __( 'Your previous connection is no longer valid. Reconnect below to resume backups.', 'brawnbase' ),
			),
			'undecryptable'      => array(
				'tag'   => __( 'Undecryptable', 'brawnbase' ),
				'icon'  => 'key-off',
				'class' => 'undecryptable',
				'title' => __( 'Stored connection unreadable', 'brawnbase' ),
				'desc'  => __( "This can happen after a server migration or a security-key change. It's been cleared — reconnect below.", 'brawnbase' ),
			),
			'unreachable'        => array(
				'tag'   => __( 'Unreachable', 'brawnbase' ),
				'icon'  => 'wifi-off',
				'class' => 'unreachable',
				'title' => __( "Can't reach your site's connection", 'brawnbase' ),
				'desc'  => __( 'Brawnbase could not be reached just now to confirm status. This is usually temporary — try refreshing this page in a moment.', 'brawnbase' ),
			),
			'invalid_credential' => array(
				'tag'   => __( 'Expired', 'brawnbase' ),
				'icon'  => 'key-off',
				'class' => 'expired',
				'title' => __( "This site's connection is no longer valid", 'brawnbase' ),
				'desc'  => __( 'It may have been revoked, or it may not have permission for this feature. Reconnect the site to restore it.', 'brawnbase' ),
			),
		);
	}

	/**
	 * The header's version chip (`plans/phase_113.md` `113.1`): the running
	 * version, and the newer one WordPress's own update check found, with
	 * the way to update for someone allowed to. WordPress says only that a
	 * newer version exists, never why, so the chip never calls one a
	 * security update.
	 *
	 * @return array{version: string, update_version: string, update_url: string}
	 */
	public static function version_chip(): array {
		$updates  = get_site_transient( 'update_plugins' );
		$response = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();
		$entry    = $response[ plugin_basename( BRAWNBASE_FILE ) ] ?? null;
		$newer    = is_object( $entry ) && isset( $entry->new_version ) && is_string( $entry->new_version ) && version_compare( $entry->new_version, BRAWNBASE_VERSION, '>' ) ? $entry->new_version : '';

		return array(
			'version'        => BRAWNBASE_VERSION,
			'update_version' => $newer,
			'update_url'     => '' !== $newer && current_user_can( 'update_plugins' ) ? self_admin_url( 'plugins.php?plugin_status=upgrade' ) : '',
		);
	}

	/**
	 * Builds `shell-start.php`'s view-model.
	 *
	 * @param array<string, mixed>                    $status     The combined status payload from Brawnbase_Cloud_Client::status().
	 * @param string                                  $active_tab The currently active tab key.
	 * @param string|null                             $error      A stashed error message to show, if any.
	 * @param string|null                             $notice     A stashed success message to show, if any.
	 * @param array<string, mixed>|null               $paused     `Brawnbase_Containment::paused_view_model()`, read once per render.
	 * @param string                                  $support_url `support_url()`, read once per render.
	 * @param array{label: string, tone: string}|null $asset_badge The Asset Library item's badge (`Brawnbase_Image_Cdn_Card::badge()`), or null when the card was not read.
	 * @param array<string, mixed>|WP_Error|null      $security The Security tab's report, for the rail's issue count (`113.3`).
	 * @param int                                     $roadmap_new How many roadmap announcements were published since this person last opened the tab (`113.4`).
	 * @return array<string, mixed>
	 */
	private static function shell_view_model( array $status, string $active_tab, ?string $error, ?string $notice, ?array $paused, string $support_url, ?array $asset_badge = null, $security = null, int $roadmap_new = 0 ): array {
		$security_badge  = self::security_badge( $security );
		$security_issues = self::security_issue_count( $security );
		$tab_labels      = self::tab_labels();

		$current_tier = self::current_tier( $status );
		$hero         = self::restore_in_progress() ? 'restoring' : self::hero_state( $status );
		// `113.1`: the rail says the Backup tab's state, as the canvas draws it.
		$backup_badge = array(
			'ok'          => array( __( 'Protected', 'brawnbase' ), 'ok' ),
			'warn'        => array( __( 'Protected', 'brawnbase' ), 'ok' ),
			'partial'     => array( __( 'Partly', 'brawnbase' ), 'warn' ),
			'unprotected' => array( __( 'Not yet', 'brawnbase' ), 'warn' ),
			'running'     => array( __( 'Backing up', 'brawnbase' ), '' ),
			'restoring'   => array( __( 'Restoring', 'brawnbase' ), '' ),
		)[ $hero ];
		// A pause stops backups whatever the last one left, so the rail says so
		// as the Backup tab's paused card does (`/code-review high`). A
		// restore still runs while paused (restore is never gated), so it
		// keeps its own badge.
		if ( null !== $paused && 'restoring' !== $hero ) {
			$backup_badge = array( is_string( $paused['chip'] ?? null ) ? $paused['chip'] : __( 'Paused', 'brawnbase' ), 'warn' );
		}
		$storage = is_array( $status['storage'] ?? null ) ? $status['storage'] : null;
		$used    = (int) ( $storage['usedBytes'] ?? 0 );
		$cap     = $storage['capBytes'] ?? null;
		$pct     = self::storage_percent( $used, $cap );

		return array(
			'active_tab'   => $active_tab,
			'storage_pool' => null === $storage ? null : array(
				'used'          => Brawnbase_Byte_Size::label( $used ),
				'of'            => is_int( $cap )
					? sprintf(
						/* translators: %s: the account's storage cap, e.g. "25 GB". */
						__( 'of %s', 'brawnbase' ),
						Brawnbase_Byte_Size::label( $cap )
					)
					: __( 'used, with no cap', 'brawnbase' ),
				'pct'           => $pct,
				'uncapped'      => ! is_int( $cap ),
				'near_limit'    => self::storage_near_limit( $cap, $pct ),
				// Storage past the allowance is billed by usage (`85.4p`).
				'billing_label' => self::storage_billing_label( $cap, ( $storage['billedByUsage'] ?? false ) === true ),
				'billing_url'   => self::dashboard_url( self::STORAGE_BILLING_PATH ),
			),
			'header'       => array(
				'tier_name'       => $current_tier['name'] ?? '',
				'manage_plan_url' => self::plans_url(),
				'dashboard_url'   => self::site_backup_url( '/site-backup' ),
				'paused_chip'     => is_string( $paused['chip'] ?? null ) ? $paused['chip'] : '',
				'site_address'    => (string) preg_replace( '#^https?://#', '', untrailingslashit( home_url() ) ),
				// A cloud from before `113.5b` sends none, and the header then
				// names Brawnbase alone.
				'workspace_name'  => is_array( $status['workspace'] ?? null ) && is_string( $status['workspace']['name'] ?? null ) ? $status['workspace']['name'] : '',
			),
			'support_url'  => $support_url,
			'nav'          => array(
				array(
					'tab'        => 'backup',
					'label'      => $tab_labels['backup'],
					'icon'       => 'archive',
					'badge'      => $backup_badge[0],
					'badge_tone' => $backup_badge[1],
				),
				array(
					'tab'        => 'media-library',
					'label'      => $tab_labels['media-library'],
					'icon'       => 'image',
					'badge'      => $asset_badge['label'] ?? '',
					'badge_tone' => $asset_badge['tone'] ?? '',
				),
				array(
					'tab'         => 'security',
					'label'       => $tab_labels['security'],
					'icon'        => 'shield',
					'badge'       => $security_badge[0],
					'badge_tone'  => $security_badge[1],
					// The admin menu was built before this report was read, so
					// `admin.js` puts this count in it; null leaves it as stored.
					'menu_bubble' => null === $security_issues ? null : self::security_menu_bubble( $security_issues ),
				),
				array(
					'tab'        => 'roadmap',
					'label'      => $tab_labels['roadmap'],
					'icon'       => 'map',
					// Only while something is new to this person, counted past
					// one (`113.4`); it was drawn on every page load, read or not.
					'badge'      => self::roadmap_badge( $roadmap_new ),
					'badge_tone' => 0 < $roadmap_new ? 'accent' : '',
				),
				array(
					'tab'   => 'settings',
					'label' => $tab_labels['settings'],
					'icon'  => 'settings',
				),
			),
			'notice'       => $notice,
			'error'        => $error,
		);
	}

	/**
	 * Builds `screen-backup.php`'s view-model.
	 *
	 * @param array<string, mixed>               $status The combined status payload from Brawnbase_Cloud_Client::status().
	 * @param bool                               $active Whether this is the currently active tab.
	 * @param array<string, mixed>|null          $paused     `Brawnbase_Containment::paused_view_model()`, read once per render.
	 * @param array<string, mixed>|WP_Error|null $security `Brawnbase_Cloud_Client::security_status()`, read once per render.
	 * @param string                             $support_url `support_url()`, read once per render; empty draws no "Get help" link.
	 * @return array<string, mixed>
	 */
	private static function backup_view_model( array $status, bool $active, ?array $paused, $security = null, string $support_url = '' ): array {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-site-health.php';

		$backups      = is_array( $status['backups'] ?? null ) ? $status['backups'] : array();
		$last_backup  = is_array( $status['lastBackup'] ?? null ) ? $status['lastBackup'] : null;
		$last_failure = is_array( $status['lastFailure'] ?? null ) ? $status['lastFailure'] : null;
		// `plans/phase_87.md` `87.2g`: the latest run completed without its
		// database or files, and the newest such run while none is complete.
		$last_incomplete = is_array( $status['lastIncomplete'] ?? null ) ? $status['lastIncomplete'] : null;
		$partial_backup  = is_array( $status['partialBackup'] ?? null ) ? $status['partialBackup'] : null;
		$storage         = is_array( $status['storage'] ?? null ) ? $status['storage'] : array();
		$current_tier    = self::current_tier( $status );
		$portability     = is_array( $status['portability'] ?? null ) ? $status['portability'] : array();

		$used = (int) ( $storage['usedBytes'] ?? 0 );
		$cap  = $storage['capBytes'] ?? null;
		$pct  = self::storage_percent( $used, $cap );

		// Hoisted out of the loop below: the nonce action name never varies per
		// row, so generating it once and reusing the same string avoids an
		// identical wp_create_nonce()/hash_hmac() call per history row
		// (`/code-review high` finding).
		$download_nonce_field = self::nonce_field_markup( 'brawnbase_download_report' );
		// Session 12.6 — shared across every "Restore full site" button, the
		// hero's included, AND the "Migrate from another site" form below,
		// same hoisted-once reasoning as the nonce above.
		$full_site_restore_nonce_field = self::nonce_field_markup( 'brawnbase_full_site_restore' );

		$backup_rows           = array();
		$keep_offered_anywhere = false;
		// Read once: it checks the *Show all* link's nonce.
		$showing_all   = self::shows_all_history();
		$history_query = $showing_all ? array( 'history' => Brawnbase_Cloud_Client::ALL_HISTORY ) : array();
		// Where a person locks or unlocks a row's backup: its row in the
		// dashboard's history, which scrolls to the anchor and lists every
		// backup when this page does (`113.1`).
		$history_url = self::site_backup_url( '/site-backup', $history_query );

		foreach ( $backups as $backup ) {
			if ( ! is_array( $backup ) ) {
				continue;
			}

			$backup_status = is_string( $backup['status'] ?? null ) ? $backup['status'] : '';
			$incomplete    = is_array( $backup['incomplete'] ?? null ) ? $backup['incomplete'] : null;
			$missing       = null !== $incomplete && is_string( $incomplete['missing'] ?? null ) ? $incomplete['missing'] : '';
			$reasons       = array();

			if ( is_string( $backup['failureReason'] ?? null ) && '' !== $backup['failureReason'] ) {
				$reasons[] = $backup['failureReason'];
			}

			foreach ( null !== $incomplete && is_array( $incomplete['reasons'] ?? null ) ? $incomplete['reasons'] : array() as $reason ) {
				if ( is_string( $reason ) && '' !== $reason ) {
					$reasons[] = $reason;
				}
			}

			// `docs/adr/0098` d1, d10: keeping members is offered for this
			// site's own backup holding a database, on a single site.
			// A finished run only (`105.9p`): the cloud now says so itself, and
			// this keeps a cloud older than that from offering a run still
			// writing its parts.
			$has_full_site_archive = (bool) ( $backup['hasFullSiteArchive'] ?? false ) && in_array( $backup_status, array( 'completed', 'completed_over_cap' ), true );
			$keep_offered          = $has_full_site_archive && ! in_array( $missing, array( 'database', 'database_and_files' ), true ) && ! is_multisite();
			$keep_offered_anywhere = $keep_offered_anywhere || $keep_offered;

			$started_at    = self::started_at( $backup );
			$backup_rows[] = array(
				'keep_offered'                  => $keep_offered,
				'made_words'                    => self::made_words( $started_at, $missing, $backup['holdings'] ?? null ),
				'keep_no_files'                 => 'files' === $missing,
				'replaces_words'                => self::restore_note( $missing, $started_at, false ),
				'id'                            => (string) ( $backup['id'] ?? '' ),
				'date_label'                    => Brawnbase_Backup_Time::label( $started_at, $backup['dateLabel'] ?? '' ),
				// What started it: *Automatic* (the schedule) or *Manual*.
				'type_label'                    => ucfirst( (string) ( $backup['type'] ?? '' ) ),
				'chain_label'                   => self::chain_label( $backup['holdings'] ?? null ),
				'chain'                         => self::chain_kind( $backup['holdings'] ?? null ),
				// `plans/phase_113.md` `113.1`: the plugin cannot download a
				// backup, since the site's credential is no person to confirm
				// a password, audit or email (`105.9i`); the row opens the
				// backup's own Files page in Brawnbase, which does.
				'files_url'                     => self::dashboard_url( '/site-backup/backups/' . rawurlencode( (string) ( $backup['id'] ?? '' ) ) . '/files' ),
				// `plans/phase_113.md` `113.1` (owner, 2026-11-28): a backup locked
				// so retention keeps it. Only a person locks or unlocks one, in
				// Brawnbase, since a lock holds storage the account pays for; the
				// row links to the backup there.
				'kept'                          => true === ( $backup['kept'] ?? false ),
				'lock_url'                      => $history_url . '#backup-' . rawurlencode( (string) ( $backup['id'] ?? '' ) ),
				'size_label'                    => null === ( $backup['sizeBytes'] ?? null ) ? '—' : Brawnbase_Byte_Size::label( (int) $backup['sizeBytes'] ),
				// A run missing a part shows as Incomplete, whatever its
				// own status (`87.2g`); `has_report` below still reads that.
				'status'                        => '' !== $missing && 'failed' !== $backup_status && 'running' !== $backup_status ? 'incomplete' : $backup_status,
				'status_label'                  => '' !== $missing && 'failed' !== $backup_status && 'running' !== $backup_status ? __( 'Incomplete', 'brawnbase' ) : ucfirst( str_replace( '_', ' ', $backup_status ) ),
				// The cloud's own sentences: the run's failure reason, or each
				// missing part's.
				'reasons'                       => $reasons,
				// The row's one line beside them (`plans/phase_112.md`
				// `112.8`): which part an incomplete run lacks, from the
				// cloud's `missing` word. A failed run's chip says it.
				'reason_short'                  => 'failed' !== $backup_status && 'running' !== $backup_status ? self::missing_short( $missing ) : '',
				'restore_note'                  => self::restore_note( $missing, $started_at ),
				// A finished run's files are in Brawnbase, and it can be locked.
				'finished'                      => in_array( $backup_status, array( 'completed', 'completed_over_cap' ), true ),
				// Its content report comes from its content export, which a
				// full-site-only run (`105.9cd`) does not hold: the cloud has
				// no report to read for it (`/code-review high`).
				'has_report'                    => in_array( $backup_status, array( 'completed', 'completed_over_cap' ), true ) && 'content' !== $missing,
				// Session 12.6 — whether this row has a restorable
				// full_site_files/full_site_database artifact, per
				// WpSiteBackupStatusController's own `hasFullSiteArchive`.
				// Narrower than `has_report` above: a backup taken with every
				// part switched off has a report and nothing to restore.
				'has_full_site_archive'         => $has_full_site_archive,
				'download_nonce_field'          => $download_nonce_field,
				'full_site_restore_nonce_field' => $full_site_restore_nonce_field,
				// Phase 13 session 13.2 — `''` for both "never checked" and
				// "checked, clean" (screen-backup.php omits the attribute
				// entirely for either), a real sentence only for an actual
				// finding. The two upstream states collapse to the same
				// rendering here on purpose: this form has nothing useful to
				// say about "not yet checked" vs. "checked, nothing found" —
				// both mean "nothing to warn about right now".
				'vulnerability_warning'         => self::vulnerability_warning_message( $backup['vulnerabilityWarning'] ?? null ),
				// `plans/phase_105.md` `105.9az`: the cloud's chain check found
				// this backup's files do not match what this site listed when
				// it was taken. Shown under its chip and before a full-site
				// restore, never blocking it (`docs/adr/0023` §B).
				'files_unconfirmed'             => 'failed' === ( $backup['filesCheck'] ?? null ),
			);
		}

		$hero_backup_id = (string) ( ( $last_backup ?? $partial_backup ?? array() )['id'] ?? '' );

		return array(
			'active'                        => $active,
			// A full-site restore in progress outranks every backup state
			// (`105.9p`): it showed nothing for its 18 minutes on brawnbase.site.
			'hero_state'                    => self::restore_in_progress() ? 'restoring' : self::hero_state( $status ),
			// `105.9q`: each step of the work in progress, its numbers and the time so far.
			'progress'                      => self::work_progress( $status ),
			'last_backup_label'             => null !== $last_backup ? Brawnbase_Backup_Time::label( self::started_at( $last_backup ), $last_backup['dateLabel'] ?? '' ) : '',
			'last_backup_size'              => null !== $last_backup ? Brawnbase_Byte_Size::label( (int) ( $last_backup['sizeBytes'] ?? 0 ) ) : '',
			'last_failure_label'            => null !== $last_failure ? Brawnbase_Backup_Time::label( self::started_at( $last_failure ), $last_failure['dateLabel'] ?? '' ) : '',
			'support_url'                   => $support_url,
			'last_incomplete_label'         => null !== $last_incomplete ? Brawnbase_Backup_Time::label( self::started_at( $last_incomplete ), $last_incomplete['dateLabel'] ?? '' ) : '',
			'last_incomplete_missing'       => null !== $last_incomplete ? self::missing_words( (string) ( $last_incomplete['missing'] ?? '' ) ) : '',
			'partial_words'                 => null !== $partial_backup ? self::partly_protected_words( (string) ( $partial_backup['missing'] ?? '' ) ) : '',
			'run_nonce_field'               => self::nonce_field_markup( 'brawnbase_run' ),
			// The hero restores the backup it names, never another one.
			'hero_restore'                  => self::hero_restore_row( $backup_rows, $hero_backup_id ),
			// Said only of a backup on the page: an older one may hold either.
			'nothing_to_restore'            => null !== $last_backup && in_array( $hero_backup_id, array_column( $backup_rows, 'id' ), true ) && null === self::hero_restore_row( $backup_rows, $hero_backup_id ),
			// The used figure and the cap are separate so the screen can set
			// the figure at the title size and the cap beside it (`12.10a`).
			'storage_used_figure'           => Brawnbase_Byte_Size::label( $used ),
			'storage_of_label'              => is_int( $cap )
				? sprintf(
					/* translators: %s: the account's storage cap, e.g. "25 GB". */
					__( 'of %s used', 'brawnbase' ),
					Brawnbase_Byte_Size::label( $cap )
				)
				: __( 'used, with no cap', 'brawnbase' ),
			'storage_pct'                   => $pct,
			// The plan's name, its link and the storage billing action are the
			// header's and the rail's (`113.1`); the strip shows these two.
			'tier_frequency'                => $current_tier['frequencyLabel'] ?? '—',
			'tier_retention'                => $current_tier['retentionLabel'] ?? '—',
			'portability_stats'             => is_array( $portability['stats'] ?? null ) ? $portability['stats'] : array(),
			'portability_gaps'              => is_array( $portability['gaps'] ?? null ) ? $portability['gaps'] : array(),
			'portability_gaps_summary'      => self::capture_notes_summary( is_array( $portability['gaps'] ?? null ) ? $portability['gaps'] : array() ),
			'backups'                       => $backup_rows,
			// `plans/phase_113.md` `113.1`: how many runs the site has, from
			// the cloud's `backupsTotal` (every run, failed ones too, so the
			// page says "backups", never "restore points"), and *Show all*.
			'backups_total'                 => max( count( $backup_rows ), is_int( $status['backupsTotal'] ?? null ) ? $status['backupsTotal'] : 0 ),
			'backups_showing_all'           => $showing_all,
			// Whether the plan locks backups: the row offers *Lock in
			// Brawnbase* only then (WordPress.org's guideline 5).
			'can_keep_backups'              => true === ( $status['canKeepBackups'] ?? false ),
			'show_all_url'                  => wp_nonce_url(
				add_query_arg(
					array(
						'tab'     => 'backup',
						'history' => Brawnbase_Cloud_Client::ALL_HISTORY,
					),
					self::page_url()
				),
				self::SHOW_ALL_NONCE_ACTION
			) . '#brawnbase-backup-history',
			'last_backup_chain'             => self::row_chain_label( $backup_rows, null !== $last_backup ? (string) ( $last_backup['id'] ?? '' ) : '' ),
			'all_rows_healthy'              => array() !== $backup_rows && array() === array_filter(
				$backup_rows,
				static function ( array $row ): bool {
					return in_array( $row['status'], array( 'failed', 'incomplete' ), true );
				}
			),
			'last_restore'                  => self::last_restore_stat(),
			// The person's own warning point (Settings → Notifications).
			'storage_near_limit'            => self::storage_near_limit( $cap, $pct ),
			// `105.9v`: deleting backups is the dashboard's, behind a password.
			'deletion_url'                  => $history_url,
			// V7: copies a restore left, each named by a key, never by its path,
			// so the delete request can only name a copy this list holds.
			'leftover_copies'               => array_map(
				static function ( string $path ): array {
					return array(
						'path'     => $path,
						'key'      => Brawnbase_Restore_Site_Health::copy_key( $path ),
						'removing' => in_array( Brawnbase_Restore_Site_Health::copy_key( $path ), Brawnbase_Restore_Site_Health::removing_keys(), true ),
						'failed'   => in_array( Brawnbase_Restore_Site_Health::copy_key( $path ), Brawnbase_Restore_Site_Health::failed_keys(), true ),
					);
				},
				Brawnbase_Restore_Site_Health::copies()
			),
			'leftover_nonce_field'          => self::nonce_field_markup( 'brawnbase_remove_leftover_copy' ),
			// Session 12.6 — "Migrate from another site" only needs the
			// nonce; the source backup id is a plain text field the admin
			// fills in, since no dashboard UI to PICK one exists yet
			// (`plans/phase_12.md` 12.6 is backend/plugin mechanism only —
			// a future session owns that surface).
			'full_site_restore_nonce_field' => $full_site_restore_nonce_field,
			'migrate_note'                  => self::migrate_note(),
			'last_full_site_restore_result' => self::last_full_site_restore_result(),
			// `12.10a`: a paused site's card replaces the status card. Restores
			// stay available; backups are refused by the cloud (`26.3`).
			'paused'                        => $paused,
			// `docs/adr/0098` d1, d6, d7: the restore dialog, when any backup
			// on the page offers keeping members.
			// `105.9az`: what a full-site restore of a backup whose files
			// failed the cloud's chain check says first.
			'files_warning'                 => self::files_warning(),
			'restore_dialog'                => $keep_offered_anywhere ? self::restore_dialog_view_model( $full_site_restore_nonce_field, $paused, $security ) : null,
			// `plans/phase_112.md` `112.1`: what every full-site restore keeps
			// from the live site, shown before it starts (audit F11), and the
			// confirmation an unrecorded archive waits on (audit F5).
			'restore_kept'                  => self::restore_kept_rules(),
			'unverified_restore'            => self::unverified_restore_view_model(),
		);
	}

	/**
	 * Whether a full-site restore is in progress on this site (`105.9p`), read
	 * from its own local state, so it needs no cloud call and holds while the
	 * cloud is down. Its card's steps are `work_progress()`'s (`105.9q`).
	 */
	private static function restore_in_progress(): bool {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';

		return null !== Brawnbase_Restore_Run_State::get();
	}

	/**
	 * The history row the hero's "Restore full site" restores: the backup the
	 * hero names, or null when it is not on the page or holds neither a database
	 * nor files. Every other backup has its own restore in the history.
	 *
	 * @param list<array<string, mixed>> $rows     The history rows, newest first.
	 * @param string                     $named_id The backup the hero names, or `''`.
	 * @return array<string, mixed>|null
	 */
	private static function hero_restore_row( array $rows, string $named_id ): ?array {
		$restorable = array_column( array_filter( $rows, static fn ( array $row ): bool => $row['has_full_site_archive'] ), null, 'id' );

		return $restorable[ $named_id ] ?? null;
	}

	/**
	 * Whether a history row's backup holds every file or only what changed
	 * since the one before it, from the cloud's record of what it holds
	 * (`BackupHoldings`' `incremental`, `105.9p`). A dash when that record is
	 * missing, as a run older than it has none.
	 *
	 * @param mixed $holdings The row's `holdings`.
	 */
	private static function chain_label( $holdings ): string {
		$kind = self::chain_kind( $holdings );

		if ( '' === $kind ) {
			return '—';
		}

		return 'incremental' === $kind ? __( 'Incremental', 'brawnbase' ) : __( 'Full', 'brawnbase' );
	}

	/**
	 * The same answer as `chain_label()`, as the key the history's
	 * All / Full / Incremental filter reads: `''` when the cloud kept no
	 * record, which only *All* lists.
	 *
	 * @param mixed $holdings The row's `holdings`.
	 * @return ''|'full'|'incremental'
	 */
	private static function chain_kind( $holdings ): string {
		if ( ! is_array( $holdings ) || true !== ( $holdings['recorded'] ?? null ) ) {
			return '';
		}

		return true === ( $holdings['incremental'] ?? null ) ? 'incremental' : 'full';
	}

	/**
	 * The card's *Full* or *Incremental* for the last complete backup, read
	 * from its history row, since `lastBackup` carries no holdings. Empty
	 * when the row is not in the list or the cloud kept no record.
	 *
	 * @param list<array<string, mixed>> $rows      The history rows.
	 * @param string                     $backup_id The last complete backup's id.
	 */
	private static function row_chain_label( array $rows, string $backup_id ): string {
		foreach ( $rows as $row ) {
			if ( '' !== $backup_id && $row['id'] === $backup_id && '' !== $row['chain'] ) {
				return $row['chain_label'];
			}
		}

		return '';
	}

	/**
	 * Whether the history asks for every run (`?history=all`, the *Show all*
	 * link), from that link's own nonce: the read of every run is the
	 * person's click, never a URL someone else hands them.
	 */
	private static function shows_all_history(): bool {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::SHOW_ALL_NONCE_ACTION ) ) {
			return false;
		}

		return isset( $_GET['history'] ) && Brawnbase_Cloud_Client::ALL_HISTORY === sanitize_key( wp_unslash( $_GET['history'] ) );
	}

	/**
	 * The stats strip's *Last restore*: this site's last full-site restore,
	 * read from its own record, so it needs no cloud call. Null when none has
	 * run. The date and the time are separate, so neither breaks mid-line.
	 *
	 * A restore that is running says so: starting one deletes the last one's
	 * result, so the strip read *None yet* while it ran, after a failed one
	 * (`112.8`'s live run on brawnbase.site, 2026-12-13).
	 *
	 * @return array{label: string, time: string, state: 'running'|'completed'|'failed'}|null
	 */
	private static function last_restore_stat(): ?array {
		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-orchestrator.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';

		$running = Brawnbase_Restore_Run_State::get();

		if ( null !== $running ) {
			$started = is_int( $running['started_at'] ?? null ) ? $running['started_at'] : 0;
			$time    = 0 < $started ? (string) wp_date( (string) get_option( 'time_format' ), $started ) : '';

			// One that began on an earlier day, still running or waiting, says which day.
			if ( 0 < $started && wp_date( 'Y-m-d', $started ) !== wp_date( 'Y-m-d' ) ) {
				/* translators: 1: The date the restore started, 2: The time it started. */
				$time = sprintf( __( '%1$s at %2$s', 'brawnbase' ), (string) wp_date( (string) get_option( 'date_format' ), $started ), $time );
			}

			return array(
				'label' => __( 'In progress', 'brawnbase' ),
				'time'  => $time,
				'state' => 'running',
			);
		}

		$result = Brawnbase_Restore_Orchestrator::last_result();

		if ( null === $result || 0 >= $result['completed_at'] ) {
			return null;
		}

		return array(
			'label' => (string) wp_date( (string) get_option( 'date_format' ), $result['completed_at'] ),
			'time'  => (string) wp_date( (string) get_option( 'time_format' ), $result['completed_at'] ),
			'state' => $result['success'] ? 'completed' : 'failed',
		);
	}

	/**
	 * The restore dialog's facts (`docs/adr/0098` d6, d7): whether the site
	 * is flagged, what keeping members keeps on this site, and the tables no
	 * measured plugin owns.
	 *
	 * Flagged means paused, or an integrity check that found a file counting
	 * toward a pause. Both facts come from the cloud and only set the default
	 * (d7); the account rule the restore enforces itself is what stops an
	 * attacker's account being kept.
	 *
	 * @param string                             $nonce_field The full-site restore's nonce field.
	 * @param array<string, mixed>|null          $paused      `Brawnbase_Containment::paused_view_model()`.
	 * @param array<string, mixed>|WP_Error|null $security `Brawnbase_Cloud_Client::security_status()`.
	 * @return array{flagged: bool, kept_now: list<string>, unknown_tables: list<string>, security_url: string, nonce_field: string, site_closes: string}
	 */
	private static function restore_dialog_view_model( string $nonce_field, ?array $paused, $security ): array {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-keep-map.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-scratch-tables.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-activity-keeper.php';

		$integrity = is_array( $security ) && is_array( $security['integrity'] ?? null ) ? $security['integrity'] : array();

		return array(
			'flagged'        => null !== $paused || true === ( $integrity['countsTowardPause'] ?? null ),
			'kept_now'       => self::kept_now_words(),
			'unknown_tables' => self::unknown_tables(),
			'security_url'   => add_query_arg( 'tab', 'security', self::page_url() ),
			'nonce_field'    => $nonce_field,
			// `112.5c`: the same words the browser's confirmation adds.
			'site_closes'    => self::site_closes_words(),
		);
	}

	/**
	 * What keeping members keeps on this site, by the plugins it runs
	 * (`docs/adr/0098` d6): WordPress's own first, then each kept group whose
	 * plugin is active, or, for a group no plugin owns, whose tables exist.
	 *
	 * @return list<string>
	 */
	private static function kept_now_words(): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// Installed, active or not, as the restore's plan reads them (d9).
		$folders = array_keys( Brawnbase_Restore_Activity_Keeper::installed_plugin_files() );
		$words   = array();

		foreach ( Brawnbase_Restore_Keep_Map::groups() as $key => $group ) {
			if ( 'core' === $key ) {
				array_unshift( $words, $group['keeps'] );

				continue;
			}

			if ( array() !== $group['plugin_folders'] ) {
				if ( array() !== array_intersect( $group['plugin_folders'], $folders ) ) {
					$words[] = $group['keeps'];
				}

				continue;
			}

			$first = str_replace( '{prefix}', $wpdb->prefix, $group['tables'][0] ?? '' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- whether one table exists, read when the dialog renders.
			if ( '' !== $first && $first === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $first ) ) ) ) {
				$words[] = $group['keeps'];
			}
		}

		return $words;
	}

	/**
	 * This site's tables no measured plugin and not WordPress owns: the
	 * confirmation names each, since they come back from the backup
	 * (`docs/adr/0098` d2, d6).
	 *
	 * @return list<string>
	 */
	private static function unknown_tables(): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the site's own table list, read when the dialog renders.
		$tables = array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) );
		$known  = array_merge( array_values( $wpdb->tables( 'all' ) ), Brawnbase_Restore_Scratch_Tables::all() );
		$names  = array_map(
			static function ( string $name ) use ( $wpdb ): string {
				return str_replace( '{prefix}', $wpdb->prefix, $name );
			},
			Brawnbase_Restore_Keep_Map::known_tables()
		);

		$unknown = array();

		foreach ( $tables as $table ) {
			if ( in_array( $table, $known, true ) ) {
				continue;
			}

			foreach ( $names as $name ) {
				if ( $table === $name || ( str_contains( $name, '*' ) && fnmatch( $name, $table ) ) ) {
					continue 2;
				}
			}

			$unknown[] = $table;
		}

		return $unknown;
	}

	/**
	 * The restore dialog's line under its title: when the backup was made,
	 * in the site's own formats, and what it holds.
	 *
	 * What it holds comes from the cloud's record of the backup
	 * (`holdings`, `plans/phase_105.md` `105.9g`), the one the dashboard and
	 * the report read, never this site's current settings: a backup with
	 * Uploads switched off said "Full site: … and uploads".
	 *
	 * @param int|null $made_at  When the backup started, or null when the cloud did not say.
	 * @param string   $missing  The cloud's `missing` value, `''` for a whole backup.
	 * @param mixed    $holdings The row's `holdings`, or null from a cloud that predates it.
	 */
	private static function made_words( ?int $made_at, string $missing, $holdings = null ): string {
		$made_on      = null === $made_at ? false : wp_date( (string) get_option( 'date_format' ), $made_at );
		$made_at_time = null === $made_at ? false : wp_date( (string) get_option( 'time_format' ), $made_at );
		$words        = array();

		if ( is_string( $made_on ) && '' !== $made_on && is_string( $made_at_time ) && '' !== $made_at_time ) {
			$words[] = sprintf(
				/* translators: 1: the date the backup was made, in the site's date format, 2: the time, in its time format. */
				__( 'Made on %1$s at %2$s.', 'brawnbase' ),
				$made_on,
				$made_at_time
			);
		}

		$words[] = is_array( $holdings ) ? self::holds_words( $holdings ) : self::holds_words_without_record( $missing );

		return implode( ' ', array_filter( $words ) );
	}

	/**
	 * What a backup holds, in a sentence or two, from the cloud's record
	 * (`BackupHoldings`): the parts it has, then each part it does not and
	 * why, so it never claims a part the backup lacks.
	 *
	 * @param array<string, mixed> $holdings The row's `holdings`.
	 */
	private static function holds_words( array $holdings ): string {
		$scope = is_string( $holdings['scope'] ?? null ) ? $holdings['scope'] : '';

		// First, whatever else is known: a run still going holds nothing yet
		// (`/code-review high` on `105.9g`: an unrecorded one read as done).
		if ( 'in_progress' === $scope ) {
			return __( 'This backup is still running.', 'brawnbase' );
		}

		if ( 'not_recorded' === $scope ) {
			return __( 'Database and files. This backup was made before Brawnbase recorded which parts it holds.', 'brawnbase' );
		}

		// A backup made before the record lists no parts, so only what its
		// scope says for certain is named (`/code-review high` on `105.9g`:
		// a files-only one said nothing at all). One that holds neither reads
		// as content only, below, with each part's failure.
		if ( false === ( $holdings['recorded'] ?? true ) && 'content_only' !== $scope ) {
			if ( 'files_only' === $scope ) {
				return __( 'Files only: this backup has no copy of your database.', 'brawnbase' );
			}

			return self::holds_words_without_record( 'database_only' === $scope ? 'files' : '' );
		}

		if ( 'full' === $scope ) {
			return __( 'Full site: database, plugins, themes, uploads and other wp-content folders.', 'brawnbase' );
		}

		$names        = self::part_names();
		$held         = array();
		$switched_off = array();
		$failures     = array();
		$database     = is_array( $holdings['database'] ?? null ) ? $holdings['database'] : array();

		self::sort_part( $names['database'], $database, $held, $switched_off, $failures, __( 'The database is not in this backup.', 'brawnbase' ) );

		foreach ( is_array( $holdings['parts'] ?? null ) ? $holdings['parts'] : array() as $part ) {
			if ( is_array( $part ) && isset( $names[ (string) ( $part['key'] ?? '' ) ] ) ) {
				self::sort_part( $names[ (string) $part['key'] ], $part, $held, $switched_off, $failures, __( 'The files are not in this backup.', 'brawnbase' ) );
			}
		}

		$words = array();

		if ( 'content_only' === $scope ) {
			$words[] = __( 'Content only: this backup has no copy of your database or site files.', 'brawnbase' );
		} elseif ( array( $names['database'] ) === $held ) {
			$words[] = __( 'Database only.', 'brawnbase' );
		} elseif ( array() !== $held ) {
			$words[] = ucfirst( self::list_words( $held ) ) . '.';
		}

		if ( array( $names['database'] ) === $switched_off ) {
			$words[] = __( 'The database was switched off for this backup.', 'brawnbase' );
		} elseif ( array() !== $switched_off ) {
			$words[] = sprintf(
				/* translators: %s: the parts left out, e.g. "Uploads" or "Plugins and uploads"; every part's name is plural. */
				__( '%s were switched off for this backup.', 'brawnbase' ),
				ucfirst( self::list_words( $switched_off ) )
			);
		}

		return implode( ' ', array_merge( $words, array_values( array_unique( $failures ) ) ) );
	}

	/**
	 * Files one part of a backup under what it holds, what was switched off
	 * or what failed, with the cloud's own sentence for a failure.
	 *
	 * @param string               $name         The part's name, lower case, for a list.
	 * @param array<string, mixed> $part         The part's record: `state` and, when it failed, `reason`.
	 * @param array<int, string>   $held         Names of the parts the backup holds.
	 * @param array<int, string>   $switched_off Names of the parts switched off for it.
	 * @param array<int, string>   $failures     Sentences for the parts that failed.
	 * @param string               $lead         The sentence that opens a failure, before the cloud's reason.
	 */
	private static function sort_part( string $name, array $part, array &$held, array &$switched_off, array &$failures, string $lead ): void {
		$state = (string) ( $part['state'] ?? '' );

		if ( 'included' === $state ) {
			$held[] = $name;
		} elseif ( 'switched_off' === $state ) {
			$switched_off[] = $name;
		} elseif ( 'failed' === $state ) {
			$reason     = is_string( $part['reason'] ?? null ) ? trim( $part['reason'] ) : '';
			$failures[] = trim( $lead . ' ' . $reason );
		}
	}

	/**
	 * `a`, `a and b`, `a, b and c`: the plugin's own list style, as its other
	 * backup sentences write one.
	 *
	 * @param array<int, string> $items The names, in order.
	 */
	private static function list_words( array $items ): string {
		$last = array_pop( $items );

		if ( null === $last ) {
			return '';
		}

		return array() === $items
			? $last
			: sprintf(
				/* translators: 1: every item but the last, comma-separated, 2: the last item. */
				__( '%1$s and %2$s', 'brawnbase' ),
				implode( __( ', ', 'brawnbase' ), $items ),
				$last
			);
	}

	/**
	 * Each part's name as the backup line lists it, in lower case so it
	 * reads mid-sentence; `ucfirst()` capitalises whichever comes first.
	 *
	 * @return array<string, string>
	 */
	private static function part_names(): array {
		return array(
			'database' => __( 'database', 'brawnbase' ),
			'plugins'  => __( 'plugins', 'brawnbase' ),
			'themes'   => __( 'themes', 'brawnbase' ),
			'uploads'  => __( 'uploads', 'brawnbase' ),
			'others'   => __( 'other wp-content folders', 'brawnbase' ),
		);
	}

	/**
	 * The line for a row from a cloud that sends no `holdings`: only what the
	 * cloud's `missing` says for certain, never a list of parts it cannot
	 * vouch for.
	 *
	 * @param string $missing The cloud's `missing` value, `''` for a whole backup.
	 */
	private static function holds_words_without_record( string $missing ): string {
		return 'files' === $missing
			? __( 'Database only: this backup has no copy of your plugins, themes or uploads.', 'brawnbase' )
			: __( 'Database and files.', 'brawnbase' );
	}

	/**
	 * What a full-site restore of a backup that failed the cloud's chain
	 * check says before it starts (`plans/phase_105.md` `105.9az`, the
	 * approved pitch), carried as `data-brawnbase-files-warning` on its
	 * form and shown by `admin.js` in the restore dialog or the native
	 * confirmation, as the vulnerability warning is.
	 *
	 * @return array{title: string, body: string}
	 */
	public static function files_warning(): array {
		return array(
			'title' => __( 'Some files may be missing from this backup.', 'brawnbase' ),
			'body'  => __( 'When Brawnbase checked this backup, its files didn’t match the list this site had when it was taken. Restoring it may leave some files out or bring back older copies. The database restores as captured. The first backup after this check copies every file, so a newer backup without this note holds them all. You can back up now, choose another backup, or restore this one anyway.', 'brawnbase' ),
		);
	}

	/**
	 * Formats one backup's `vulnerabilityWarning` (from
	 * `WpSiteBackupStatusController`'s JSON, via
	 * `SiteBackupStatusPresenter::vulnerabilityWarningProp()`) into the flat
	 * sentence `screen-backup.php`'s restore forms carry as
	 * `data-brawnbase-vulnerability-warning`, which `admin.js`'s
	 * `initRestoreConfirm()` appends as one extra paragraph to the native
	 * `confirm()` dialog — a plain string, never structured data, since that
	 * is the only shape a native `confirm()` can show (`docs/adr/0022`'s
	 * named mitigation: warn, never block).
	 *
	 * `''` covers BOTH upstream states this key can be missing/empty for —
	 * the key absent (never checked) and an explicit `null` (checked,
	 * clean) both collapse to "nothing to warn about" here, since neither
	 * has a sentence worth showing on a restore confirmation.
	 *
	 * @param mixed $warning The raw `vulnerabilityWarning` value — absent (not passed), `null`, or `{componentLabel, title, severityLabel}`.
	 */
	private static function vulnerability_warning_message( $warning ): string {
		if ( ! is_array( $warning ) ) {
			return '';
		}

		$component_label = (string) ( $warning['componentLabel'] ?? '' );
		$title           = (string) ( $warning['title'] ?? '' );
		$severity_label  = $warning['severityLabel'] ?? null;

		if ( '' === $component_label || '' === $title ) {
			return '';
		}

		if ( is_string( $severity_label ) && '' !== $severity_label ) {
			return sprintf(
				/* translators: 1: component name and version, 2: severity label, 3: vulnerability title. */
				__( 'Heads up — this backup includes a known vulnerability: %1$s has a published vulnerability (%2$s) — %3$s.', 'brawnbase' ),
				$component_label,
				$severity_label,
				$title
			);
		}

		return sprintf(
			/* translators: 1: component name and version, 2: vulnerability title. */
			__( 'Heads up — this backup includes a known vulnerability: %1$s has a published vulnerability — %2$s.', 'brawnbase' ),
			$component_label,
			$title
		);
	}

	/**
	 * The last full-site restore/migration's outcome, for the Backup
	 * screen's own banner — mirrors `consume_flash_error()`/
	 * `consume_flash_notice()`'s role for the ordinary admin-post flow, but
	 * reads {@see Brawnbase_Restore_Orchestrator::last_result()} instead: a
	 * full-site restore finishes over WP-Cron, long after the admin-post
	 * request that STARTED it has already redirected and rendered its own
	 * "started" notice, so there is no request-scoped flash message to
	 * consume for the actual outcome.
	 *
	 * None while a restore's run state stands: a concluding tick stores the
	 * result before it clears that state (`plans/phase_105.md` `105.10`), and
	 * until then the screen says the restore is running.
	 *
	 * @return array{success: bool, message: string, completed_label: string, signed_out: bool, kept: array<string, mixed>|null, divi_cache: string|null}|null
	 */
	private static function last_full_site_restore_result(): ?array {
		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-orchestrator.php';

		if ( self::restore_in_progress() ) {
			return null;
		}

		$result = Brawnbase_Restore_Orchestrator::last_result();

		return null === $result ? null : array(
			'success'         => $result['success'],
			'message'         => $result['message'],
			'completed_label' => 0 < $result['completed_at']
				? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $result['completed_at'] )
				: '',
			// Every session ends in either mode (`docs/adr/0098` d4.6).
			'signed_out'      => true === ( $result['report']['sessions_ended'] ?? null ),
			'kept'            => $result['keep_activity'] && null !== $result['report'] ? self::kept_result_view_model( $result['report'] ) : null,
			'replaced'        => array() === $result['replaced'] ? null : self::replaced_view_model( $result['replaced'] ),
			'files'           => array() === $result['files'] ? null : self::restored_files_view_model( $result['files'], $result['backup_id'] ),
			'divi_cache'      => $result['divi_cache'],
			// V6: the plugin's own version, which no restore replaces.
			'kept_version'    => '' !== $result['kept_version']
				? sprintf(
					/* translators: %s: a version number, e.g. "1.3.1". */
					__( 'Brawnbase stayed at version %s: a restore never replaces the plugin running it, whatever version the backup had.', 'brawnbase' ),
					$result['kept_version']
				)
				: '',
		);
	}

	/**
	 * What a full-site restore did with each entry of `wp-content`
	 * (`docs/adr/0129` and its 2026-12-15 amendment, `plans/phase_112.md`
	 * `112.14`): plugins and themes restored from the backup's own files,
	 * with their versions; every other entry it restored; what it moved
	 * aside, added since the backup; and what it left, with why. Code
	 * WordPress loads by itself that the restore left running (`mu-plugins/`,
	 * drop-ins the backup does not have) is named first.
	 *
	 * @param list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}> $rows      The stored result's rows.
	 * @param string                                                                                           $backup_id The backup restored.
	 * @return array{loads: list<string>, restored: list<string>, replaced: list<string>, set_aside: list<string>, refused: list<string>, kept: list<string>, added: list<string>, left: list<string>, plugins_url: string, themes_url: string, backup_files_url: string}
	 */
	private static function restored_files_view_model( array $rows, string $backup_id ): array {
		$model = array(
			'loads'            => array(),
			'restored'         => array(),
			'replaced'         => array(),
			'set_aside'        => array(),
			'refused'          => array(),
			'kept'             => array(),
			'added'            => array(),
			'left'             => array(),
			'plugins_url'      => admin_url( 'plugins.php' ),
			'themes_url'       => admin_url( 'themes.php' ),
			'backup_files_url' => self::dashboard_url( '/site-backup/backups/' . rawurlencode( $backup_id ) . '/files' ),
		);

		foreach ( $rows as $row ) {
			$path = $row['path'];

			if ( $row['loads'] && Brawnbase_Restore_Swap::REPORT_ADDED === $row['status'] ) {
				$model['loads'][] = sprintf(
					/* translators: %s: a file's path, such as wp-content/mu-plugins/example.php. */
					__( '%s is not in the backup', 'brawnbase' ),
					$path
				);
			} elseif ( $row['loads'] && Brawnbase_Restore_Swap::REPORT_LEFT === $row['status'] ) {
				$model['loads'][] = '' === $row['reason'] ? sprintf(
					/* translators: %s: a file's path, such as wp-content/mu-plugins/example.php. */
					__( '%s differs from the backup\'s copy, or is missing', 'brawnbase' ),
					$path
				) : $path . ': ' . $row['reason'];
			}

			// Named once, in the warning above the lists.
			if ( $row['loads'] && in_array( $row['status'], array( Brawnbase_Restore_Swap::REPORT_ADDED, Brawnbase_Restore_Swap::REPORT_LEFT ), true ) ) {
				continue;
			}

			switch ( $row['status'] ) {
				case Brawnbase_Restore_Swap::REPORT_RESTORED:
					$model['restored'][] = '' === $row['from'] || $row['from'] === $row['to']
						? sprintf(
							/* translators: 1: a folder's path, 2: a version number. */
							__( '%1$s: version %2$s', 'brawnbase' ),
							$path,
							'' === $row['to'] ? __( 'not stated', 'brawnbase' ) : $row['to']
						)
						: sprintf(
							/* translators: 1: a folder's path, 2: the version the site had, 3: the backup's version. */
							__( '%1$s: version %2$s back to %3$s', 'brawnbase' ),
							$path,
							$row['from'],
							'' === $row['to'] ? __( 'not stated', 'brawnbase' ) : $row['to']
						);
					break;
				case Brawnbase_Restore_Swap::REPORT_REFUSED:
					$model['refused'][] = '' === $row['reason'] ? $path : $path . ': ' . $row['reason'];
					break;
				case Brawnbase_Restore_Swap::REPORT_KEPT:
					$model['kept'][] = $path;
					break;
				case Brawnbase_Restore_Swap::REPORT_ADDED:
					$model['added'][] = $path;
					break;
				case Brawnbase_Restore_Swap::REPORT_REPLACED:
					$model['replaced'][] = $path;
					break;
				case Brawnbase_Restore_Swap::REPORT_SET_ASIDE:
					$model['set_aside'][] = $path;
					break;
				default:
					$model['left'][] = '' === $row['reason'] ? $path : $path . ': ' . $row['reason'];
			}
		}

		return $model;
	}

	/**
	 * What visitors added while the restore prepared, which the switch
	 * replaced (`plans/phase_112.md` `112.5c`): the confirmation said so, and
	 * the result counts it, by table, largest first.
	 *
	 * @param array<string, int> $replaced The stored result's, by table.
	 * @return array{title: string, tables: list<string>}
	 */
	private static function replaced_view_model( array $replaced ): array {
		arsort( $replaced );

		$tables = array();

		foreach ( $replaced as $table => $count ) {
			$tables[] = sprintf(
				/* translators: 1: a database table's name, 2: how many rows. */
				_n( '%1$s: %2$s row', '%1$s: %2$s rows', $count, 'brawnbase' ),
				$table,
				number_format_i18n( $count )
			);
		}

		return array(
			'title'  => sprintf(
				/* translators: %s: how many rows. */
				_n(
					'%s row visitors added while the backup was prepared was replaced when the site switched over.',
					'%s rows visitors added while the backup was prepared were replaced when the site switched over.',
					array_sum( $replaced ),
					'brawnbase'
				),
				number_format_i18n( array_sum( $replaced ) )
			),
			'tables' => $tables,
		);
	}

	/**
	 * What a restore that kept members did (`docs/adr/0098` d6), in words: what
	 * was kept, what came from the backup and why, the accounts not kept
	 * (d4.4), kept rows set aside (d5.3), and kept activity pointing at
	 * content the backup lacks (d8). The report is the plugin's own option;
	 * every value is still checked, as anything read back from storage is.
	 *
	 * @param array<string, mixed> $report `Brawnbase_Restore_Activity_Keeper::report()`, as stored.
	 * @return array{kept: list<string>, from_backup: list<string>, dropped: list<array{login: string, email: string, roles: string}>, set_aside: string, orphans: list<string>}
	 */
	private static function kept_result_view_model( array $report ): array {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-keep-map.php';

		$groups = Brawnbase_Restore_Keep_Map::groups();
		$kept   = array();

		if ( is_int( $report['accounts_kept'] ?? null ) ) {
			$kept[] = sprintf(
				/* translators: %s: how many member accounts. */
				_n( '%s member account', '%s member accounts', $report['accounts_kept'], 'brawnbase' ),
				number_format_i18n( $report['accounts_kept'] )
			);
		}

		if ( is_int( $report['comments_kept'] ?? null ) ) {
			$kept[] = sprintf(
				/* translators: %s: how many comments. */
				_n( '%s comment', '%s comments', $report['comments_kept'], 'brawnbase' ),
				number_format_i18n( $report['comments_kept'] )
			);
		}

		foreach ( is_array( $report['kept'] ?? null ) ? $report['kept'] : array() as $key => $count ) {
			if ( ! isset( $groups[ $key ] ) || ! is_int( $count ) || 0 === $count ) {
				continue;
			}

			$kept[] = sprintf(
				/* translators: 1: what a plugin's kept rows are, e.g. "Tutor LMS enrolments, progress, quiz attempts and orders". 2: how many records. */
				_n( '%1$s (%2$s record)', '%1$s (%2$s records)', $count, 'brawnbase' ),
				$groups[ $key ]['keeps'],
				number_format_i18n( $count )
			);
		}

		$from_backup = array(
			__( 'Pages, posts and their content', 'brawnbase' ),
			__( 'Design and settings', 'brawnbase' ),
			__( 'The uploads, plugins and themes in the backup', 'brawnbase' ),
		);

		foreach ( is_array( $report['held_back'] ?? null ) ? $report['held_back'] : array() as $held ) {
			$group = is_array( $held ) && is_string( $held['group'] ?? null ) ? ( $groups[ $held['group'] ] ?? null ) : null;

			if ( null === $group ) {
				continue;
			}

			$from    = is_string( $held['from'] ?? null ) ? $held['from'] : '';
			$to      = is_string( $held['to'] ?? null ) ? $held['to'] : '';
			$no_copy = 'no_files' === ( $held['reason'] ?? null );

			if ( $no_copy ) {
				/* translators: 1: what a plugin's kept rows are. */
				$from_backup[] = sprintf( __( '%1$s, because this backup has no copy of your plugins', 'brawnbase' ), $group['keeps'] );
			} elseif ( '' === $from ) {
				/* translators: 1: what a plugin's kept rows are. 2: the plugin's name. */
				$from_backup[] = sprintf( __( '%1$s, because %2$s was installed after this backup', 'brawnbase' ), $group['keeps'], $group['label'] );
			} else {
				/* translators: 1: what a plugin's kept rows are. 2: the plugin's name. 3: its version in the backup. 4: its version before the restore. */
				$from_backup[] = sprintf( __( '%1$s, because %2$s changed version since the backup (%3$s → %4$s)', 'brawnbase' ), $group['keeps'], $group['label'], $from, $to );
			}
		}

		$dropped = array();

		foreach ( is_array( $report['accounts_dropped'] ?? null ) ? $report['accounts_dropped'] : array() as $account ) {
			if ( ! is_array( $account ) || ! is_string( $account['login'] ?? null ) ) {
				continue;
			}

			$dropped[] = array(
				'login' => $account['login'],
				'email' => is_string( $account['email'] ?? null ) ? $account['email'] : '',
				'roles' => self::role_names( is_array( $account['roles'] ?? null ) ? $account['roles'] : array() ),
			);
		}

		$set_aside       = is_array( $report['set_aside'] ?? null ) ? $report['set_aside'] : array();
		$set_aside_count = is_int( $set_aside['count'] ?? null ) ? $set_aside['count'] : 0;
		$set_aside_rows  = array();

		foreach ( is_array( $set_aside['rows'] ?? null ) ? $set_aside['rows'] : array() as $row ) {
			if ( is_array( $row ) && is_string( $row['table'] ?? null ) && is_int( $row['id'] ?? null ) ) {
				$set_aside_rows[] = $row['table'] . ' #' . $row['id'];
			}
		}

		$orphans = array();

		foreach ( is_array( $report['orphans'] ?? null ) ? $report['orphans'] : array() as $orphan ) {
			if ( ! is_array( $orphan ) || ! is_int( $orphan['count'] ?? null ) ) {
				continue;
			}

			if ( 'comment' === ( $orphan['type'] ?? null ) ) {
				$orphans[] = sprintf(
					/* translators: %s: how many comments. */
					_n( '%s comment is on content this backup does not have. It is kept.', '%s comments are on content this backup does not have. They are kept.', $orphan['count'], 'brawnbase' ),
					number_format_i18n( $orphan['count'] )
				);

				continue;
			}

			$label     = $groups[ (string) ( $orphan['group'] ?? '' ) ]['label'] ?? '';
			$orphans[] = sprintf(
				/* translators: 1: how many records. 2: the plugin's name. */
				_n( '%1$s %2$s record names content this backup does not have. It is kept; recreate that content and it applies again.', '%1$s %2$s records name content this backup does not have. They are kept; recreate that content and they apply again.', $orphan['count'], 'brawnbase' ),
				number_format_i18n( $orphan['count'] ),
				$label
			);
		}

		return array(
			'kept'        => $kept,
			'from_backup' => $from_backup,
			'dropped'     => $dropped,
			// d5.3: the backup's record stays and the live one is named, not
			// kept anywhere, so the words never promise a copy.
			'set_aside'   => 0 === $set_aside_count ? '' : sprintf(
				/* translators: 1: how many records. 2: the first few, e.g. "wp_posts #812, wp_users #44". */
				_n( '%1$s record from before the restore was not kept, because the backup has another record in its place (the same number, or for an account the same login or email): %2$s.', '%1$s records from before the restore were not kept, because the backup has other records in their place (the same number, or for an account the same login or email): %2$s.', $set_aside_count, 'brawnbase' ),
				number_format_i18n( $set_aside_count ),
				implode( ', ', $set_aside_rows )
			),
			'orphans'     => $orphans,
		);
	}

	/**
	 * Role keys as the site names them, translated; a key the site no longer
	 * defines is shown as it is.
	 *
	 * @param array<int|string, mixed> $keys Role keys.
	 */
	private static function role_names( array $keys ): string {
		$names = wp_roles()->role_names;
		$shown = array();

		foreach ( $keys as $key ) {
			if ( is_string( $key ) && '' !== $key ) {
				$shown[] = isset( $names[ $key ] ) ? translate_user_role( $names[ $key ] ) : $key;
			}
		}

		return implode( ', ', $shown );
	}

	/**
	 * Builds `screen-settings.php`'s view-model.
	 *
	 * @param array<string, mixed> $status The combined status payload from Brawnbase_Cloud_Client::status().
	 * @param bool                 $active Whether this is the currently active tab.
	 * @return array<string, mixed>
	 */
	private static function settings_view_model( array $status, bool $active ): array {
		$current_tier = self::current_tier( $status );
		$components   = self::capture_components_option();
		$labels       = self::capture_component_labels();
		$rows         = array();

		// The component SET comes from the cloud when this site has synced —
		// `docs/adr/0024` decision 4, one declaration rather than two. The
		// local constant is the fallback for a site that has not synced yet,
		// not a second source of truth. Only keys this build's archiver acts
		// on render: a switch it ignores is the defect `105.9g` removed
		// (*Comments* and *Menus & widgets*, which changed nothing), so a key
		// the cloud declares that this release cannot honour stays off this
		// screen until a release that honours it.
		$component_keys = array_values(
			array_intersect(
				Brawnbase_Settings_Sync::capture_component_keys() ?? self::CAPTURE_COMPONENT_KEYS,
				self::CAPTURE_COMPONENT_KEYS
			)
		);

		foreach ( $component_keys as $key ) {
			$rows[ $key ] = array(
				'label'   => $labels[ $key ] ?? $key,
				'checked' => (bool) ( $components[ $key ] ?? false ),
			);
		}

		// Read and clear together: the banner's job is to tell the person who
		// just pressed Save that their change did not land. A flag that
		// survived the render would keep warning about a conflict they have
		// already seen. Every screen's markup is emitted on every page load
		// (tabs are CSS-toggled, not separate requests), so this runs exactly
		// once per render regardless of which tab is active.
		$conflict = Brawnbase_Settings_Sync::has_conflict();
		Brawnbase_Settings_Sync::acknowledge_conflict();

		$threshold         = self::storage_threshold_option();
		$threshold_options = array();

		foreach ( self::STORAGE_THRESHOLD_OPTIONS as $pct ) {
			$threshold_options[] = array(
				'value' => (string) $pct,
				'label' => sprintf(
					/* translators: %d: the storage percentage, e.g. 90. */
					__( 'At %d%% of allowance', 'brawnbase' ),
					$pct
				),
			);
		}

		$threshold_options[] = array(
			'value' => (string) self::STORAGE_WARNING_OFF,
			'label' => __( "Don't warn", 'brawnbase' ),
		);

		return array(
			'active'                      => $active,
			'settings_url'                => add_query_arg( 'tab', 'settings', self::page_url() ),
			'tier_frequency'              => $current_tier['frequencyLabel'] ?? '—',
			'tier_retention'              => $current_tier['retentionLabel'] ?? '—',
			'manage_plan_url'             => self::plans_url(),
			'settings_fields_markup'      => self::settings_fields_markup(),
			'exclusion_rules'             => self::exclusion_rules_option(),
			'capture_components'          => $rows,
			'notification_recipients'     => self::notification_recipients_option(),
			'storage_threshold'           => (string) $threshold,
			'storage_threshold_options'   => $threshold_options,
			'disconnect_nonce_field'      => self::nonce_field_markup( 'brawnbase_disconnect' ),

			// Session 12.8 / `docs/adr/0024`. Ownership is rendered from what
			// the cloud declared, so a key whose owner changes server-side
			// changes how this screen renders it with no plugin release.
			// `null` (never synced) reads as site-owned, which is what this
			// site was actually running before it ever synced.
			'exclusion_rules_readonly'    => Brawnbase_Settings_Sync::is_cloud_owned( Brawnbase_Settings_Sync::KEY_EXCLUSION_RULES ),
			'capture_components_readonly' => Brawnbase_Settings_Sync::is_cloud_owned( Brawnbase_Settings_Sync::KEY_CAPTURE_COMPONENTS ),
			// Session `12.8d`: points at the real dashboard settings editor
			// now that one exists, rather than the general `/site-backup`
			// dashboard this link fell back to while `12.8d` was unbuilt.
			'cloud_settings_url'          => self::site_backup_url( '/site-backup/settings' ),
			'sync_conflict'               => $conflict,
		);
	}

	/**
	 * Builds `screen-security.php`'s view-model from the cloud's own report
	 * (Phase 12 session `12.8c`), replacing the same session's design-pass
	 * fixture.
	 *
	 * **Mapping only — every judgement here was already made server-side.**
	 * `isVerifiedClean` arrives as a resolved boolean rather than being
	 * re-derived from an empty findings list, because a never-scanned site has
	 * no findings for exactly the same reason a safe one does and only the
	 * cloud holds the `evaluatedAt`/`corpusStale` facts that tell them apart
	 * (`Modules\SiteScan\Public\Data\SiteScanReport`). Re-deriving it here would
	 * be this plugin inventing a security claim, which is precisely what the
	 * thin-client rule exists to prevent.
	 *
	 * @param array<string, mixed>|WP_Error $security The payload from Brawnbase_Cloud_Client::security_status().
	 * @param bool                          $active   Whether the Security tab is the currently-active one.
	 * @param array<string, mixed>          $status   The cloud's status payload, for an update's backup (`105.9cm`).
	 * @return array<string, mixed>
	 */
	private static function security_view_model( $security, bool $active, array $status = array() ): array {
		// Degraded, and SAID SO — never a fabricated "no known issues". This is
		// an expected state, not only a transport failure: a credential issued
		// before `scan:access` existed (`docs/adr/0025` decision 7) is refused
		// by the endpoint until the site reconnects, and telling that site it
		// is clean would be the single most damaging thing this screen could
		// say. The cards below are suppressed rather than rendered empty, since
		// "every reported component has a source of truth" is a claim, not a
		// blank.
		if ( is_wp_error( $security ) ) {
			return array(
				'active'               => $active,
				'hero_state'           => 'unavailable',
				'hero_heading'         => __( 'Security status unavailable', 'brawnbase' ),
				'hero_body'            => __( 'Brawnbase could not be reached for this site’s security report. Nothing about the site has changed — reconnect it from the Settings tab if this persists.', 'brawnbase' ),
				'findings'             => array(),
				'findings_count'       => 0,
				'corpus_stale'         => false,
				'integrity_status'     => null,
				'integrity_findings'   => array(),
				'hero_chip'            => null,
				'stats'                => null,
				'components'           => array(),
				'components_shown'     => self::SECURITY_COMPONENTS_SHOWN,
				'components_integrity' => false,
				'cadence_long_label'   => null,
				'cadence_phrase'       => null,
				'review_url'           => self::site_backup_url( '/site-security' ),
				'changes'              => self::changes_view_model( array() ),
			);
		}

		$findings = self::security_findings( is_array( $security['findings'] ?? null ) ? $security['findings'] : array() );
		// `105.9cm`: what each row offers for its plugin's update, once an
		// update whose backup failed is recorded as such.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-plugin-update.php';
		Brawnbase_Plugin_Update::settle( $status );
		// `105.9cm2`: an automatic update core began and never reported.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-plugin-update-automatic.php';
		Brawnbase_Plugin_Update_Automatic::settle();
		$findings  = Brawnbase_Plugin_Update::with_pictures( Brawnbase_Plugin_Update::annotate( $findings, $status ), $security );
		$uncovered = array_filter( is_array( $security['uncovered'] ?? null ) ? $security['uncovered'] : array(), 'is_array' );
		$cadence   = is_array( $security['cadence'] ?? null ) ? $security['cadence'] : array();
		$upgrade   = is_array( $cadence['upgrade'] ?? null ) ? $cadence['upgrade'] : null;
		$integrity = is_array( $security['integrity'] ?? null ) ? $security['integrity'] : null;

		$hero = self::security_hero( $security, $findings, self::changed_file_count( $security ) );
		// What the report says of vulnerabilities alone, for the chip and the
		// tile that count only those: a changed file is neither's.
		$advisories = self::security_hero( $security, $findings );
		$components = self::security_components( is_array( $security['components'] ?? null ) ? $security['components'] : self::components_from_report( $security ) );
		// Every row that needs a look is listed before *Show all*, however
		// many there are: the canvas's count is the floor, never a cut.
		$shown = max( self::SECURITY_COMPONENTS_SHOWN, count( array_filter( array_column( $components, 'needs_look' ) ) ) );

		return array(
			'active'               => $active,
			'hero_state'           => $hero['state'],
			'hero_heading'         => $hero['heading'],
			'hero_body'            => $hero['body'],
			'findings'             => $findings,
			'findings_count'       => count( $findings ),
			// Finding-level staleness disclosure. `docs/adr/0025` decision 5
			// requires staleness be a stated fact rather than silence, and the
			// Inertia twin renders exactly this note — a disclosure that
			// appears on one surface and not the other is a disclosure the
			// customer may never see.
			// With nothing checked there are no results for it to be behind.
			'corpus_stale'         => (bool) ( $security['corpusStale'] ?? false ) && self::security_has_results( $security ),
			// Session `13.0` — mirrors `IntegrityGate` exactly (`locked` when
			// the account isn't entitled to `file_integrity`, `active` when
			// it is — `SiteScanReportPresenter::integrityGate()`'s own
			// docblock). `null` only when the cloud omitted the key entirely
			// (a config defect there, or an older cloud build), never
			// fabricated. `13.1` populates real findings rows below, once the
			// checker itself exists.
			'integrity_status'     => is_array( $integrity ) ? ( $integrity['status'] ?? null ) : null,
			'integrity_findings'   => self::security_integrity_findings(
				( is_array( $integrity ) && is_array( $integrity['findings'] ?? null ) ) ? $integrity['findings'] : array()
			),
			// `plans/phase_113.md` `113.3`: the canvas's hero chip, tiles and
			// every-component table, each from the same report.
			'hero_chip'            => self::security_hero_chip( $advisories['state'], count( $findings ) ),
			'stats'                => self::security_stats( $security, $advisories, count( $findings ), count( $uncovered ), $integrity, self::changed_file_count( $security ), $cadence, $upgrade ),
			'components'           => $components,
			'components_shown'     => $shown,
			'components_integrity' => array() !== array_filter( array_column( $components, 'integrity' ) ),
			'cadence_long_label'   => isset( $cadence['currentLabel'] ) ? (string) $cadence['currentLabel'] : null,
			'cadence_phrase'       => isset( $cadence['currentPhrase'] ) ? (string) $cadence['currentPhrase'] : null,
			// *This change is mine* stays a person's, in Brawnbase (owner,
			// 2026-11-29): a site credential never records one.
			'review_url'           => self::site_backup_url( '/site-security' ),
			// `105.9cm`: where each update state points. The form posts to this
			// plugin's own `admin-post.php` action; the rest are core's screens.
			'update_links'         => array(
				'action_url'  => admin_url( 'admin-post.php' ),
				'action'      => self::BACK_UP_AND_UPDATE_ACTION,
				'nonce_field' => self::nonce_field_markup( self::BACK_UP_AND_UPDATE_ACTION ),
				'backup_url'  => add_query_arg( 'tab', 'backup', self::page_url() ),
				'plugins_url' => self_admin_url( 'plugins.php' ),
				'check_url'   => self_admin_url( 'update-core.php?force-check=1' ),
			),
			'changes'              => self::changes_view_model( $security ),
		);
	}

	/**
	 * The Security tab's open issues: its findings and the changed files that
	 * count as issues. Null when the cloud sent no report.
	 *
	 * @param array<string, mixed>|WP_Error|null $security The cloud payload, or the error or null `security_status()` gives.
	 */
	private static function security_issue_count( array|WP_Error|null $security ): ?int {
		if ( ! is_array( $security ) ) {
			return null;
		}

		return count( is_array( $security['findings'] ?? null ) ? $security['findings'] : array() ) + self::changed_file_count( $security );
	}

	/**
	 * Keeps the count the rail shows for the admin menu's bubble
	 * (`SECURITY_COUNT_OPTION`), written only when it changes. A report the
	 * cloud could not send leaves the last count.
	 *
	 * @param array<string, mixed>|WP_Error|null $security The cloud payload, or the error or null `security_status()` gives.
	 */
	private static function remember_security_count( array|WP_Error|null $security ): void {
		$count = self::security_issue_count( $security );

		if ( null === $count || (int) get_option( self::SECURITY_COUNT_OPTION, 0 ) === $count ) {
			return;
		}

		update_option( self::SECURITY_COUNT_OPTION, $count, true );
	}

	/**
	 * The rail's count beside *Security* (`113.3`, the canvas's *0 issues*):
	 * the report's advisories and changed files, once the report has answered.
	 * A count of none only when the hero says *No known issues*: while it says
	 * *Still checking* or *Results may be out of date*, or the site has not
	 * been checked, or the report is unavailable, a none would read as clean,
	 * so the rail says nothing (`/code-review high`). A count above none is
	 * shown whenever the report has answered: it is never a false clean.
	 *
	 * @param array<string, mixed>|WP_Error|null $security The cloud payload.
	 * @return array{0: string, 1: string}
	 */
	private static function security_badge( $security ): array {
		$issues = self::security_issue_count( $security );

		if ( null === $issues || ! is_array( $security ) ) {
			return array( '', '' );
		}

		if ( 0 === $issues && 'ok' !== self::security_hero( $security, array() )['state'] ) {
			return array( '', '' );
		}

		return array(
			sprintf(
				/* translators: %s: number of security issues found. */
				_n( '%s issue', '%s issues', $issues, 'brawnbase' ),
				number_format_i18n( $issues )
			),
			0 === $issues ? 'ok' : 'warn',
		);
	}

	/**
	 * How many changed files count as issues; none where the plan has no
	 * check. The rail's count and the hero's read this one, so the tab never
	 * says two numbers, or *No known issues* over a changed file (`113.5b`).
	 *
	 * The cloud decides which count: one the owner marked as theirs, or a
	 * harmless leftover, is listed and is not an issue. A cloud that predates
	 * `openCount` sends only the list.
	 *
	 * @param array<string, mixed> $security The cloud payload.
	 */
	private static function changed_file_count( array $security ): int {
		$integrity = is_array( $security['integrity'] ?? null ) ? $security['integrity'] : array();

		if ( 'active' !== ( $integrity['status'] ?? null ) ) {
			return 0;
		}

		if ( is_int( $integrity['openCount'] ?? null ) ) {
			return max( 0, $integrity['openCount'] );
		}

		return is_array( $integrity['findings'] ?? null ) ? count( $integrity['findings'] ) : 0;
	}

	/**
	 * Whether any vulnerability result is in. A site that has just connected
	 * is told what is already known of its software, up to an hour before its
	 * first full check stamps a time (`113.5b`).
	 *
	 * @param array<string, mixed> $security The cloud payload.
	 */
	private static function security_has_results( array $security ): bool {
		return is_string( $security['evaluatedAtLabel'] ?? null )
			|| array() !== ( $security['findings'] ?? array() );
	}

	/**
	 * The hero's count chip, as the canvas draws it beside *No known issues*:
	 * only once the report has answered, clean or not (`113.3`).
	 *
	 * @param string $state         The hero's state.
	 * @param int    $finding_count How many advisories the report holds.
	 * @return array{label: string, tone: string}|null
	 */
	private static function security_hero_chip( string $state, int $finding_count ): ?array {
		if ( ! in_array( $state, array( 'ok', 'warn' ), true ) ) {
			return null;
		}

		return array(
			'label' => sprintf(
				/* translators: %s: number of known vulnerabilities. */
				_n( '%s vulnerability', '%s vulnerabilities', $finding_count, 'brawnbase' ),
				number_format_i18n( $finding_count )
			),
			'tone'  => 0 === $finding_count ? 'ok' : 'warn',
		);
	}

	/**
	 * The canvas's four tiles (`113.3`), each from the report the hero reads:
	 * vulnerabilities, file integrity, coverage and the plan's cadence. They
	 * follow the hero's three states (`/code-review high`): a report not
	 * checked yet claims nothing in them, and no tile says *0 known* or full
	 * coverage in the ok tone unless the hero says *No known issues*; while it
	 * says *Still checking* or *Results may be out of date*, the tile says so.
	 *
	 * @param array<string, mixed>                                $security The cloud payload.
	 * @param array{state: string, heading: string, body: string} $hero     `security_hero()`'s answer.
	 * @param int                                                 $finding_count   Advisories in the report.
	 * @param int                                                 $uncovered_count Components no source answers for.
	 * @param array<string, mixed>|null                           $integrity       The payload's `integrity`.
	 * @param int                                                 $changed         How many changed files count as issues ({@see self::changed_file_count()}).
	 * @param array<string, mixed>                                $cadence         The payload's `cadence`.
	 * @param array<string, mixed>|null                           $upgrade         The cadence's faster plan, if any.
	 * @return list<array{label: string, icon: string, tone: string, value: string, meta: string, note: array{label: string, tier: string}|null}>
	 */
	private static function security_stats( array $security, array $hero, int $finding_count, int $uncovered_count, ?array $integrity, int $changed, array $cadence, ?array $upgrade ): array {
		$scanned = self::security_has_results( $security );
		// Only a hero that says *No known issues* lets a tile claim a count
		// of none; a count above none is a claim of its own.
		$answered = 'ok' === $hero['state'];
		$checked  = (int) ( $security['componentsCheckedCount'] ?? 0 );
		$reported = (int) ( $security['componentsReportedCount'] ?? 0 );
		$verified = (int) ( $security['cleanCount'] ?? 0 );

		$tiles = array(
			array(
				'label' => __( 'Vulnerabilities', 'brawnbase' ),
				'icon'  => 0 === $finding_count ? 'shield-check' : 'shield-alert',
				'tone'  => $finding_count > 0 ? 'warn' : ( $answered ? 'ok' : 'neutral' ),
				'value' => $finding_count > 0 || $answered
					? sprintf(
						/* translators: %s: number of known vulnerabilities. */
						_n( '%s known', '%s known', $finding_count, 'brawnbase' ),
						number_format_i18n( $finding_count )
					)
					: $hero['heading'],
				'meta'  => $scanned
					? sprintf(
						/* translators: %s: number of components checked. */
						_n( 'Across %s component', 'Across all %s components', $checked, 'brawnbase' ),
						number_format_i18n( $checked )
					)
					: __( 'Results appear after the first check', 'brawnbase' ),
				'note'  => null,
			),
		);

		$status = is_array( $integrity ) ? ( $integrity['status'] ?? null ) : null;

		if ( 'active' === $status ) {
			$listed = count( is_array( $integrity['findings'] ?? null ) ? $integrity['findings'] : array() );
			$count  = (int) ( $integrity['checkedCount'] ?? 0 );

			if ( $changed > 0 ) {
				$files = sprintf(
					/* translators: %s: number of files that differ from their official release. */
					_n( '%s file differs from its release', '%s files differ from their release', $changed, 'brawnbase' ),
					number_format_i18n( $changed )
				);
			} elseif ( $listed > 0 ) {
				$files = sprintf(
					/* translators: %s: number of changed files listed that are not issues, such as ones the owner made. */
					_n( '%s changed file listed, not an issue', '%s changed files listed, none an issue', $listed, 'brawnbase' ),
					number_format_i18n( $listed )
				);
			} else {
				$files = $count > 0 ? __( 'Every checked file matches its official release', 'brawnbase' ) : __( 'Results appear after the first check', 'brawnbase' );
			}

			$tiles[] = array(
				'label' => __( 'File integrity', 'brawnbase' ),
				'icon'  => 'filetext',
				'tone'  => $changed > 0 ? 'warn' : ( $count > 0 ? 'ok' : 'neutral' ),
				'value' => sprintf(
					/* translators: %s: number of components whose files were compared. */
					_n( '%s checked', '%s checked', $count, 'brawnbase' ),
					number_format_i18n( $count )
				),
				'meta'  => $files,
				'note'  => null,
			);
		} elseif ( 'locked' === $status ) {
			$tiles[] = array(
				'label' => __( 'File integrity', 'brawnbase' ),
				'icon'  => 'lock',
				'tone'  => 'neutral',
				'value' => __( 'Not on this plan', 'brawnbase' ),
				'meta'  => __( 'Compares your WordPress and WordPress.org plugin files with their official release, and shows where to restore WordPress\'s own copy.', 'brawnbase' ),
				'note'  => array(
					'label' => __( 'File-integrity checking', 'brawnbase' ),
					'tier'  => (string) ( $integrity['tierName'] ?? '' ),
				),
			);
		}

		$tiles[] = array(
			'label' => __( 'Coverage', 'brawnbase' ),
			'icon'  => 'layers',
			'tone'  => 0 === $uncovered_count && $answered ? 'ok' : 'neutral',
			'value' => sprintf(
				/* translators: 1: components checked, 2: components the site reported. */
				__( '%1$s of %2$s', 'brawnbase' ),
				number_format_i18n( $checked ),
				number_format_i18n( $reported )
			),
			// Plain __() rather than _n(): two independent numbers, so no one
			// of them can select a plural form (as the coverage line always did).
			'meta'  => ! $scanned
				? __( 'Results appear after the first check', 'brawnbase' )
				: ( 0 === $uncovered_count
				? sprintf(
					/* translators: %d: verified component count. */
					__( '%d verified · 0 uncovered: every component has a source of truth', 'brawnbase' ),
					$verified
				)
				: sprintf(
					/* translators: 1: verified component count, 2: uncovered component count. */
					__( '%1$d verified · %2$d uncovered', 'brawnbase' ),
					$verified,
					$uncovered_count
				) ),
			'note'  => null,
		);

		if ( isset( $cadence['currentLabel'] ) ) {
			$tiles[] = array(
				'label' => __( 'Scan cadence', 'brawnbase' ),
				'icon'  => 'clock',
				'tone'  => 'neutral',
				// An older cloud sent only the long label.
				'value' => (string) ( $cadence['currentShortLabel'] ?? $cadence['currentLabel'] ),
				// The canvas's *Vulnerability checks run every day*; an older cloud sent no phrase.
				'meta'  => isset( $cadence['currentPhrase'] )
					? sprintf(
						/* translators: %s: how often checks run, from the cloud, such as "every day". */
						__( 'Vulnerability checks run %s', 'brawnbase' ),
						(string) $cadence['currentPhrase']
					)
					: __( 'Vulnerability checks, on your plan', 'brawnbase' ),
				'note'  => null === $upgrade ? null : array(
					'label' => (string) ( $upgrade['label'] ?? '' ),
					'tier'  => (string) ( $upgrade['tierName'] ?? '' ),
				),
			);
		}

		return $tiles;
	}

	/**
	 * The canvas's every-component table (`113.3`), from the report's own
	 * `components`, each state resolved in the cloud: this only words them.
	 * Anything that needs a look comes first (advisories, changed files, no
	 * source), so *Show all* never hides one.
	 *
	 * @param array<int|string, mixed> $components The payload's `components`.
	 * @return list<array{name: string, type_label: string, version: string, vulnerability: array{label: string, tone: string, detail: string}, integrity: array{label: string, tone: string, detail: string}|null, needs_look: bool}>
	 */
	private static function security_components( array $components ): array {
		$type_labels = array(
			'core'   => __( 'Core', 'brawnbase' ),
			'plugin' => __( 'Plugin', 'brawnbase' ),
			'theme'  => __( 'Theme', 'brawnbase' ),
		);
		$rows        = array();

		foreach ( $components as $index => $component ) {
			if ( ! is_array( $component ) ) {
				continue;
			}

			$state = (string) ( $component['state'] ?? '' );
			$count = (int) ( $component['findingsCount'] ?? 0 );

			if ( 'vulnerable' === $state ) {
				$vulnerability = array(
					'label'  => sprintf(
						/* translators: %s: number of known vulnerabilities in this component. */
						_n( '%s known', '%s known', $count, 'brawnbase' ),
						number_format_i18n( $count )
					),
					'tone'   => 'warn',
					'detail' => '',
				);
				$rank          = 0;
			} elseif ( 'clean' === $state ) {
				$vulnerability = array(
					'label'  => __( 'None known', 'brawnbase' ),
					'tone'   => 'ok',
					'detail' => '',
				);
				$rank          = 3;
			} else {
				// Never "none known": no source answered for it (`docs/adr/0025`).
				$vulnerability = array(
					'label'  => __( 'Not checked', 'brawnbase' ),
					'tone'   => 'neutral',
					'detail' => self::uncovered_reason_label( (string) ( $component['uncoveredReason'] ?? '' ) ),
				);
				$rank          = 2;
			}

			$integrity = null;
			$raw       = is_array( $component['integrity'] ?? null ) ? $component['integrity'] : null;

			if ( null !== $raw ) {
				$changed = (int) ( $raw['changedCount'] ?? 0 );

				switch ( $raw['state'] ?? '' ) {
					case 'matches':
						$integrity = array(
							'label'  => __( 'Matches release', 'brawnbase' ),
							'tone'   => 'ok',
							'detail' => '',
						);
						break;
					case 'changed':
						$integrity = array(
							'label'  => sprintf(
								/* translators: %s: number of this component's files that differ from its release. */
								_n( '%s file changed', '%s files changed', $changed, 'brawnbase' ),
								number_format_i18n( $changed )
							),
							'tone'   => 'warn',
							'detail' => '',
						);
						$rank      = min( $rank, 1 );
						break;
					default:
						// The canvas draws *Not checked* with no reason under it (`113.3`).
						$integrity = array(
							'label'  => __( 'Not checked', 'brawnbase' ),
							'tone'   => 'neutral',
							'detail' => '',
						);
				}
			}

			$version = is_string( $component['installedVersion'] ?? null ) ? $component['installedVersion'] : '';

			$rows[] = array(
				'rank'          => $rank,
				'order'         => (int) $index,
				'name'          => self::component_label( $component ),
				'type_label'    => $type_labels[ (string) ( $component['componentType'] ?? '' ) ] ?? ucfirst( (string) ( $component['componentType'] ?? '' ) ),
				'version'       => '' !== $version ? $version : '—',
				'vulnerability' => $vulnerability,
				'integrity'     => $integrity,
			);
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $a['rank'], $a['order'] ) <=> array( $b['rank'], $b['order'] );
			}
		);

		return array_map(
			static function ( array $row ): array {
				// Ranks 0 to 2 need a look: advisories, changed files, no source.
				$row['needs_look'] = $row['rank'] < 3;
				unset( $row['rank'], $row['order'] );

				return $row;
			},
			$rows
		);
	}

	/**
	 * The table's rows from a cloud that sends no `components` (one older
	 * than `113.3`): its advisories' components and its uncovered ones, each
	 * named with its reason, so a component no source answers for is still
	 * listed by name (`docs/adr/0025`), never only counted (`/code-review
	 * high`). It has no clean list to add, so the clean ones are left out.
	 *
	 * @param array<string, mixed> $security The cloud payload.
	 * @return list<array<string, mixed>>
	 */
	private static function components_from_report( array $security ): array {
		$rows = array();

		foreach ( is_array( $security['findings'] ?? null ) ? $security['findings'] : array() as $finding ) {
			if ( ! is_array( $finding ) ) {
				continue;
			}

			$key = (string) ( $finding['componentType'] ?? '' ) . "\0" . (string) ( $finding['componentSlug'] ?? '' );

			$rows[ $key ] ??= array(
				'componentType'    => $finding['componentType'] ?? '',
				'componentSlug'    => $finding['componentSlug'] ?? '',
				'componentName'    => $finding['componentName'] ?? null,
				'installedVersion' => $finding['installedVersion'] ?? null,
				'state'            => 'vulnerable',
				'findingsCount'    => 0,
			);
			++$rows[ $key ]['findingsCount'];
		}

		foreach ( is_array( $security['uncovered'] ?? null ) ? $security['uncovered'] : array() as $component ) {
			if ( is_array( $component ) ) {
				$rows[] = array(
					'componentType'    => $component['componentType'] ?? '',
					'componentSlug'    => $component['componentSlug'] ?? '',
					'componentName'    => $component['componentName'] ?? null,
					'installedVersion' => $component['installedVersion'] ?? null,
					'state'            => 'uncovered',
					'uncoveredReason'  => $component['reason'] ?? '',
				);
			}
		}

		return array_values( $rows );
	}

	/**
	 * Names one changed file the cloud reported, for *View changes*'s
	 * address: a key, never the path, so a forged address can only ask for a
	 * file the report already lists (`113.3`).
	 *
	 * @param string $component_type `core` or `plugin`.
	 * @param string $component_slug The plugin's folder name (empty for core).
	 * @param string $file_path      Relative to `ABSPATH` (core) or the plugin's folder.
	 */
	private static function changes_key( string $component_type, string $component_slug, string $file_path ): string {
		return substr( hash( 'sha256', $component_type . "\0" . $component_slug . "\0" . $file_path ), 0, 20 );
	}

	/**
	 * *View changes*'s address for one file: the Security tab, with the
	 * file's key and a nonce for this administrator.
	 *
	 * @param string $component_type `core` or `plugin`.
	 * @param string $component_slug The plugin's folder name (empty for core).
	 * @param string $file_path      Relative to `ABSPATH` (core) or the plugin's folder.
	 */
	private static function changes_url( string $component_type, string $component_slug, string $file_path ): string {
		return add_query_arg(
			array(
				'tab'                  => 'security',
				self::VIEW_CHANGES_ARG => self::changes_key( $component_type, $component_slug, $file_path ),
				'_wpnonce'             => wp_create_nonce( self::VIEW_CHANGES_ACTION ),
			),
			self::page_url()
		) . '#brawnbase-changes';
	}

	/**
	 * Every changed file *View changes* may show: the integrity report's
	 * modified core and plugin files with a clean source. Keyed by
	 * {@see self::changes_key()}.
	 *
	 * @param array<string, mixed>|WP_Error $security The cloud payload.
	 * @return array<string, array{type: string, slug: string, path: string, label: string}>
	 */
	private static function changeable_files( $security ): array {
		$files = array();
		$add   = static function ( string $type, string $slug, string $path, string $label ) use ( &$files ): void {
			if ( in_array( $type, array( 'core', 'plugin' ), true ) && '' !== $path ) {
				$files[ self::changes_key( $type, $slug, $path ) ] = array(
					'type'  => $type,
					'slug'  => $slug,
					'path'  => $path,
					'label' => $label,
				);
			}
		};

		$integrity = is_array( $security ) && is_array( $security['integrity'] ?? null ) ? $security['integrity'] : array();

		foreach ( is_array( $integrity['findings'] ?? null ) ? $integrity['findings'] : array() as $finding ) {
			if ( is_array( $finding ) && self::has_changes_to_show( $finding ) ) {
				$add( (string) ( $finding['componentType'] ?? '' ), (string) ( $finding['componentSlug'] ?? '' ), (string) ( $finding['path'] ?? '' ), self::component_label( $finding ) );
			}
		}

		return $files;
	}

	/**
	 * *View changes* (`plans/phase_113.md` `113.3`, the owner's ruling:
	 * Wordfence's *View differences*): when the address names a file and this
	 * administrator's nonce, the official copy beside the site's, through
	 * WordPress's own `wp_text_diff()`. One file per click, never on a page
	 * load without one.
	 *
	 * @param array<string, mixed>|WP_Error $security The cloud payload.
	 * @return array{path: string, component_label: string, diff_html: string, error: string, close_url: string}|null
	 */
	private static function changes_view_model( $security ): ?array {
		if ( ! isset( $_GET[ self::VIEW_CHANGES_ARG ], $_GET['_wpnonce'] ) ) {
			return null;
		}

		$close_url = add_query_arg( 'tab', 'security', self::page_url() );
		$model     = array(
			'path'            => '',
			'component_label' => '',
			'diff_html'       => '',
			'error'           => '',
			'close_url'       => $close_url,
		);

		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), self::VIEW_CHANGES_ACTION ) || ! current_user_can( 'manage_options' ) ) {
			$model['error'] = __( 'This link has expired. Open the file’s changes again from the list below.', 'brawnbase' );

			return $model;
		}

		$key   = sanitize_key( wp_unslash( $_GET[ self::VIEW_CHANGES_ARG ] ) );
		$files = self::changeable_files( $security );

		if ( ! isset( $files[ $key ] ) ) {
			$model['error'] = __( 'This file is no longer listed as changed.', 'brawnbase' );

			return $model;
		}

		$file                     = $files[ $key ];
		$model['path']            = $file['path'];
		$model['component_label'] = $file['label'];

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-file-changes.php';

		$sides = Brawnbase_File_Changes::between( $file['type'], $file['slug'], $file['path'] );

		if ( is_wp_error( $sides ) ) {
			$model['error'] = $sides->get_error_message();

			return $model;
		}

		$diff = wp_text_diff(
			$sides['official'],
			$sides['local'],
			array(
				'title_left'      => __( 'Official release', 'brawnbase' ),
				'title_right'     => __( 'This site', 'brawnbase' ),
				'show_split_view' => true,
			)
		);

		if ( '' === $diff ) {
			$model['error'] = __( 'This file now matches its official release.', 'brawnbase' );

			return $model;
		}

		$model['diff_html'] = $diff;

		return $model;
	}

	/**
	 * Whether *View changes* has two sides to show for a finding: a core or
	 * plugin file that differs from a release whose copy WordPress.org holds.
	 *
	 * @param array<string, mixed> $finding One `integrity.findings` row from the cloud payload.
	 */
	private static function has_changes_to_show( array $finding ): bool {
		return 'modified' === ( $finding['change'] ?? null )
			&& is_array( $finding['cleanSource'] ?? null )
			&& in_array( $finding['componentType'] ?? null, array( 'core', 'plugin' ), true );
	}

	/**
	 * Maps `IntegrityFinding[]` onto the template's per-file row shape
	 * (Phase 13 session `13.1`) — the same defensive-cast convention
	 * {@see self::security_findings()} applies to the vulnerability list.
	 *
	 * @param array<int, mixed> $findings Raw `integrity.findings` from the cloud payload.
	 * `change_label` names the cloud's `change` (`plans/phase_87.md` `87.2e`
	 * added `added` and `leftover`); the chip read the tone until then, so a
	 * left-over file, `caution` like a missing one, would have read "Missing".
	 * `fix` is the core screen that puts WordPress.org's copy back
	 * (`plans/phase_112.md` `112.6`, {@see Brawnbase_File_Fix_Links}), for
	 * every flagged file whatever the plan: this plugin works the links out
	 * itself, and Guideline 5 reads *"Plugins may not contain functionality
	 * that is restricted or locked, only to be made available by payment or
	 * upgrade."* The cloud's `integrity.guidedRepair` gates only its own
	 * dashboard's links, which the service builds.
	 *
	 * @return list<array{path: string, component_label: string, tone: string, change_label: string, explanation: string, changes_url: string|null, fix: array{kind: string, update_url: string|null, download_url: string|null, upload_url: string|null, version: string|null}}>
	 */
	private static function security_integrity_findings( array $findings ): array {
		$change_labels = array(
			'modified' => __( 'Modified', 'brawnbase' ),
			'missing'  => __( 'Missing', 'brawnbase' ),
			'added'    => __( 'Added', 'brawnbase' ),
			'leftover' => __( 'Left over', 'brawnbase' ),
		);

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-file-fix-links.php';

		$rows = array();

		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) ) {
				continue;
			}

			$rows[] = array(
				'path'            => (string) ( $finding['path'] ?? '' ),
				'component_label' => self::component_label( $finding ),
				// Defaults to the LESS alarming tone on anything but a
				// recognised 'critical' — an unrecognised future value (a
				// version-skewed plugin build talking to a newer cloud that
				// introduced a third tone) should under-alarm, never
				// silently escalate to a false "critical" reading.
				'tone'            => 'critical' === ( $finding['tone'] ?? null ) ? 'critical' : 'caution',
				// A value this build does not know (a newer cloud) reads as
				// changed, never as one of the specific kinds above.
				'change_label'    => $change_labels[ (string) ( $finding['change'] ?? '' ) ] ?? __( 'Changed', 'brawnbase' ),
				'explanation'     => (string) ( $finding['explanation'] ?? '' ),
				'fix'             => Brawnbase_File_Fix_Links::for_finding( $finding ),
				// `113.3`: a modified core or plugin file with an official copy
				// shows its changes; an added or missing file has no second side.
				'changes_url'     => self::has_changes_to_show( $finding )
					? self::changes_url( (string) $finding['componentType'], (string) ( $finding['componentSlug'] ?? '' ), (string) ( $finding['path'] ?? '' ) )
					: null,
			);
		}

		return $rows;
	}

	/**
	 * The rail's word for `$count` roadmap announcements new to this person:
	 * none, *New* for one, *N new* past one (`plans/phase_113.md` `113.4`).
	 *
	 * @param int $count How many are new.
	 */
	private static function roadmap_badge( int $count ): string {
		if ( $count <= 0 ) {
			return '';
		}

		if ( 1 === $count ) {
			return __( 'New', 'brawnbase' );
		}

		/* translators: %s: how many roadmap announcements are new, more than one. */
		return sprintf( _n( '%s new', '%s new', $count, 'brawnbase' ), number_format_i18n( $count ) );
	}

	/**
	 * The Roadmap tab's `$vm` (session 12.9, redrawn to the owner's canvas by
	 * `plans/phase_113.md` `113.4`): the cloud's announcements as three
	 * columns, *Shipped*, *In progress* and *Planned* (the feed's `coming`),
	 * each card with its area chip and, once shipped, its date; and this
	 * plugin's own changelog. The feed's camelCase JSON is cast field by
	 * field, as {@see self::security_view_model()} casts its payload: the
	 * response is untrusted even though the server is our own.
	 *
	 * An in-progress or planned card carries no date, by the owner's ruling: a
	 * target that slips is a broken promise on a list that calls itself
	 * honest. An unknown kind is skipped, never drawn unlabelled; an unknown
	 * area draws no chip.
	 *
	 * Degrades to an EMPTY list on failure, never a fabricated one — a
	 * transient feed outage must not take down four working tabs to report
	 * one informational one. **`unavailable` is carried SEPARATELY from an
	 * empty list**, because a feed that answered with nothing published is
	 * not a transport failure, and saying Brawnbase "couldn't be reached"
	 * when it answered is its own dishonesty (`/code-review high` finding).
	 *
	 * @param array<string, mixed>|WP_Error $feed        The payload from Brawnbase_Cloud_Client::product_updates_feed().
	 * @param bool                          $active      Whether the Roadmap tab is the currently-active one.
	 * @param string                        $support_url `support_url()`, where *Suggest a feature* goes; empty draws no button.
	 * @param array<int, mixed>|null        $changelog   `Brawnbase_Roadmap::changelog()`, null when this host could not read it.
	 * @return array{
	 *     active: bool,
	 *     unavailable: bool,
	 *     total: int,
	 *     newest: int,
	 *     published: list<int>,
	 *     columns: list<array{kind: string, title: string, empty: string, items: list<array{area: string, title: string, body: string, link: string|null, date: string}>}>,
	 *     suggest_url: string,
	 *     changelog: array<int, mixed>|null,
	 *     version: array{version: string, update_version: string, update_url: string},
	 * }
	 */
	private static function roadmap_view_model( $feed, bool $active, string $support_url = '', ?array $changelog = null ): array {
		$columns = array(
			'shipped'     => array(
				'kind'  => 'shipped',
				'title' => __( 'Shipped', 'brawnbase' ),
				'empty' => __( 'Nothing shipped to list yet.', 'brawnbase' ),
				'items' => array(),
			),
			'in_progress' => array(
				'kind'  => 'in_progress',
				'title' => __( 'In progress', 'brawnbase' ),
				'empty' => __( 'Nothing in progress right now.', 'brawnbase' ),
				'items' => array(),
			),
			'coming'      => array(
				'kind'  => 'coming',
				'title' => __( 'Planned', 'brawnbase' ),
				'empty' => __( 'Nothing planned to list yet.', 'brawnbase' ),
				'items' => array(),
			),
		);

		$areas = array(
			'backups'       => __( 'Backups', 'brawnbase' ),
			'asset_library' => __( 'Asset Library', 'brawnbase' ),
			'security'      => __( 'Security', 'brawnbase' ),
			'account'       => __( 'Account', 'brawnbase' ),
		);

		$data        = ! is_wp_error( $feed ) && is_array( $feed['data'] ?? null ) ? $feed['data'] : null;
		$unavailable = null === $data;
		$total       = 0;
		$newest      = 0;
		$times       = array();

		foreach ( $data ?? array() as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['kind'], $item['title'], $item['body'] ) || ! is_string( $item['kind'] ) || ! isset( $columns[ $item['kind'] ] ) ) {
				continue;
			}

			$published = is_string( $item['publishedAt'] ?? null ) ? strtotime( $item['publishedAt'] ) : false;
			$published = false === $published ? 0 : $published;
			$area      = is_string( $item['area'] ?? null ) ? ( $areas[ $item['area'] ] ?? '' ) : '';

			$columns[ $item['kind'] ]['items'][] = array(
				'area'  => $area,
				'title' => (string) $item['title'],
				'body'  => (string) $item['body'],
				'link'  => isset( $item['link'] ) && is_string( $item['link'] ) && '' !== $item['link'] ? $item['link'] : null,
				'date'  => 'shipped' === $item['kind'] && $published > 0 ? (string) wp_date( (string) get_option( 'date_format' ), $published ) : '',
			);

			++$total;
			$newest  = max( $newest, $published );
			$times[] = $published;
		}

		return array(
			'active'      => $active,
			'unavailable' => $unavailable,
			'total'       => $total,
			'newest'      => $newest,
			'published'   => $times,
			'columns'     => array_values( $columns ),
			'suggest_url' => $support_url,
			'changelog'   => $changelog,
			'version'     => self::version_chip(),
		);
	}

	/**
	 * Findings, normalised for rendering and sorted most urgent first.
	 *
	 * `reference_links` is WordPress.org's notice for the fix (core's release
	 * notes, a plugin's changelog), never a vulnerability vendor's advisory,
	 * and `cve_ids` are shown as plain text (`docs/adr/0025` Amendment
	 * 2026-10-31). The cloud decides both; this only reads them. A CVE id
	 * that is not shaped like one is dropped rather than rendered.
	 *
	 * @param array<int|string, mixed> $findings The `findings` array from the cloud payload.
	 * @return list<array<string, mixed>>
	 */
	private static function security_findings( array $findings ): array {
		$rows = array();

		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) ) {
				continue;
			}

			// A null severity is COMMON and real — most Wordfence/WPScan-sourced
			// records carry no CVSS at all — so it renders as its own "Unscored"
			// tier rather than being hidden or guessed at.
			$severity = is_string( $finding['severity'] ?? null ) ? $finding['severity'] : 'none';

			$links = array();

			foreach ( is_array( $finding['referenceLinks'] ?? null ) ? $finding['referenceLinks'] : array() as $link ) {
				if ( is_array( $link ) && isset( $link['label'], $link['url'] ) ) {
					$links[] = array(
						'label' => (string) $link['label'],
						'url'   => (string) $link['url'],
					);
				}
			}

			$rows[] = array(
				'severity'          => $severity,
				'severity_label'    => self::severity_label( $severity ),
				'title'             => (string) ( $finding['title'] ?? '' ),
				'component_label'   => self::component_label( $finding ),
				'installed_version' => (string) ( $finding['installedVersion'] ?? '' ),
				'component_type'    => (string) ( $finding['componentType'] ?? '' ),
				'component_slug'    => (string) ( $finding['componentSlug'] ?? '' ),
				// Null for an unfixed advisory AND for one whose upper bound is
				// the last AFFECTED version — the cloud already collapses both
				// to null, because offering that version would send someone to a
				// still-vulnerable release.
				'fixed_in'          => isset( $finding['fixedIn'] ) && is_string( $finding['fixedIn'] ) ? $finding['fixedIn'] : null,
				'reference_links'   => $links,
				'cve_ids'           => array_values(
					array_filter(
						is_array( $finding['cveIds'] ?? null ) ? $finding['cveIds'] : array(),
						static function ( $cve_id ): bool {
							return is_string( $cve_id ) && 1 === preg_match( '/^CVE-\d{4}-\d{4,}$/', $cve_id );
						}
					)
				),
			);
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return self::severity_rank( $a['severity'] ) <=> self::severity_rank( $b['severity'] );
			}
		);

		return $rows;
	}


	/**
	 * The three hero states, never collapsed into two.
	 *
	 * A never-scanned site and a stale-corpus site both have no findings and
	 * `isVerifiedClean === false`, but they are different facts the reader needs
	 * told apart: one has no data yet, the other has data we no longer trust.
	 * Mirrors `resources/js/features/site-security/site-security-dashboard.tsx`
	 * exactly — the same surface rendered in two places (`docs/adr/0021`) must
	 * not disagree with itself.
	 *
	 * @param array<string, mixed>       $security The cloud payload.
	 * @param list<array<string, mixed>> $findings Normalised findings.
	 * @param int                        $changed  How many changed files count as issues ({@see self::changed_file_count()}).
	 * @return array{state: string, heading: string, body: string}
	 */
	private static function security_hero( array $security, array $findings, int $changed = 0 ): array {
		$evaluated_at = is_string( $security['evaluatedAtLabel'] ?? null ) ? $security['evaluatedAtLabel'] : null;
		$corpus_stale = (bool) ( $security['corpusStale'] ?? false );
		$verified     = (bool) ( $security['isVerifiedClean'] ?? false );
		$issue_count  = count( $findings ) + $changed;
		// Resolved server-side. NEVER re-derived here as clean + findings +
		// uncovered: one component can carry several advisories, so that sum
		// double-counts it and overstates the site.
		$component_count = (int) ( $security['componentsCheckedCount'] ?? 0 );
		$pending_count   = (int) ( $security['pendingCheckCount'] ?? 0 );
		// The REPORTED total, not the checked count — "2 of 12 haven't been
		// checked" needs the denominator to include the ones we could not check.
		$reported_count = (int) ( $security['componentsReportedCount'] ?? 0 );

		if ( null === $evaluated_at && 0 === $issue_count ) {
			return array(
				'state'   => 'unscanned',
				'heading' => __( 'Not checked yet', 'brawnbase' ),
				'body'    => __( 'Brawnbase hasn’t scanned this site yet. It reports in on its next check-in, and results appear here automatically — nothing to do.', 'brawnbase' ),
			);
		}

		// Deliberately ABOVE the $verified branch: both can be true at once, and
		// this is the honest answer. A site that added a plugin since its last
		// sweep still reports a fresh corpus and no findings, so isVerifiedClean
		// says yes while software nobody has checked sits in the coverage list.
		if ( 0 === $issue_count && $pending_count > 0 ) {
			return array(
				'state'   => 'unscanned',
				'heading' => __( 'Still checking', 'brawnbase' ),
				'body'    => sprintf(
					/* translators: 1: number of components not yet checked, 2: total number of components. */
					_n(
						'Nothing found so far, but %1$d of %2$d component hasn’t been checked yet — it’s queued for the next sweep. Results appear here automatically.',
						'Nothing found so far, but %1$d of %2$d components haven’t been checked yet — they’re queued for the next sweep. Results appear here automatically.',
						$reported_count,
						'brawnbase'
					),
					$pending_count,
					$reported_count
				),
			);
		}

		if ( $verified && 0 === $changed ) {
			return array(
				'state'   => 'ok',
				'heading' => __( 'No known issues', 'brawnbase' ),
				'body'    => sprintf(
					/* translators: 1: number of components checked, 2: a relative time such as "2 hours ago". */
					_n(
						'Checked %1$d component (core, plugins and themes) %2$s.',
						'Checked %1$d components (core, plugins and themes) %2$s.',
						$component_count,
						'brawnbase'
					),
					$component_count,
					$evaluated_at
				),
			);
		}

		if ( 0 === $issue_count && $corpus_stale ) {
			return array(
				'state'   => 'unscanned',
				'heading' => __( 'Results may be out of date', 'brawnbase' ),
				'body'    => sprintf(
					/* translators: %s: a relative time such as "2 hours ago". */
					__( 'Last checked %s — the vulnerability data behind this hasn’t refreshed recently. A fresh check is due shortly.', 'brawnbase' ),
					$evaluated_at
				),
			);
		}

		$breakdown = self::severity_breakdown( $findings, $changed );

		// The time and the count are the vulnerability check's. A site's files
		// are checked apart, and may be found changed before its first one.
		$has_results = self::security_has_results( $security );

		if ( ! $has_results ) {
			$body = sprintf(
				/* translators: %s: what was found, such as "1 changed file". */
				__( '%s. Vulnerabilities haven’t been checked yet.', 'brawnbase' ),
				$breakdown
			);
		} elseif ( null === $evaluated_at ) {
			$body = sprintf(
				/* translators: %s: what was found, such as "1 critical, 2 high, 1 changed file". */
				__( '%s. The first full check hasn’t finished yet.', 'brawnbase' ),
				$breakdown
			);
		} elseif ( $changed > 0 ) {
			$body = sprintf(
				/* translators: 1: what was found, such as "1 high, 2 changed files", 2: a relative time, 3: number of components checked. */
				_n(
					'%1$s. Vulnerabilities last checked %2$s against %3$d component.',
					'%1$s. Vulnerabilities last checked %2$s against %3$d components.',
					$component_count,
					'brawnbase'
				),
				$breakdown,
				$evaluated_at,
				$component_count
			);
		} else {
			$body = sprintf(
				/* translators: 1: what was found, such as "1 critical, 2 high", 2: a relative time, 3: number of components checked. */
				_n(
					'%1$s — checked %2$s against %3$d component.',
					'%1$s — checked %2$s against %3$d components.',
					$component_count,
					'brawnbase'
				),
				$breakdown,
				$evaluated_at,
				$component_count
			);
		}

		// What was found never hides what nobody has checked yet.
		if ( $has_results && $pending_count > 0 ) {
			$body .= ' ' . sprintf(
				/* translators: 1: number of components not yet checked, 2: total number of components. */
				_n( '%1$d of %2$d component hasn’t been checked yet.', '%1$d of %2$d components haven’t been checked yet.', $reported_count, 'brawnbase' ),
				$pending_count,
				$reported_count
			);
		}

		return array(
			'state'   => 'warn',
			'heading' => sprintf(
				/* translators: %d: number of security issues found. */
				_n( '%d issue found', '%d issues found', $issue_count, 'brawnbase' ),
				$issue_count
			),
			'body'    => $body,
		);
	}

	/**
	 * "1 critical, 2 high, 1 unscored, 1 changed file" — in severity order,
	 * omitting tiers with no findings, then the changed files.
	 *
	 * @param list<array<string, mixed>> $findings Normalised findings.
	 * @param int                        $changed  How many files changed.
	 */
	private static function severity_breakdown( array $findings, int $changed ): string {
		$counts = array();

		foreach ( $findings as $finding ) {
			$severity            = (string) $finding['severity'];
			$counts[ $severity ] = ( $counts[ $severity ] ?? 0 ) + 1;
		}

		$parts = array();

		foreach ( array_keys( self::SEVERITY_LABELS ) as $severity ) {
			if ( isset( $counts[ $severity ] ) ) {
				$parts[] = sprintf(
					/* translators: 1: a count, 2: a lowercase severity name such as "critical". */
					__( '%1$d %2$s', 'brawnbase' ),
					$counts[ $severity ],
					strtolower( self::severity_label( $severity ) )
				);
			}
		}

		if ( $changed > 0 ) {
			/* translators: %d: how many files differ from their official release. */
			$parts[] = sprintf( _n( '%d changed file', '%d changed files', $changed, 'brawnbase' ), $changed );
		}

		return implode( __( ', ', 'brawnbase' ), $parts );
	}

	/**
	 * The site's own display name for a component, falling back to the slug it
	 * is keyed by. Shared by findings and uncovered rows, which carry the same
	 * two fields.
	 *
	 * @param array<string, mixed> $component A finding or uncovered-component row from the cloud payload.
	 */
	private static function component_label( array $component ): string {
		$name = isset( $component['componentName'] ) && is_string( $component['componentName'] )
			? trim( $component['componentName'] )
			: '';

		return '' !== $name ? $name : (string) ( $component['componentSlug'] ?? '' );
	}

	/**
	 * Rendered severity order, most urgent first. `none` ("no CVSS published")
	 * is a real tier with a real place in the order, not an absence.
	 *
	 * @var array<string, string>
	 */
	private const SEVERITY_LABELS = array(
		'critical' => 'Critical',
		'high'     => 'High',
		'medium'   => 'Medium',
		'low'      => 'Low',
		'none'     => 'Unscored',
	);

	/**
	 * Where a severity sorts. An unrecognised value sorts LAST rather than
	 * first — a source inventing a new severity word must not be able to push
	 * itself above a real critical.
	 *
	 * @param string $severity The severity key from the cloud payload.
	 */
	private static function severity_rank( string $severity ): int {
		$order = array_search( $severity, array_keys( self::SEVERITY_LABELS ), true );

		return false === $order ? count( self::SEVERITY_LABELS ) : (int) $order;
	}

	/**
	 * The translated label for a severity, falling back to the "Unscored" tier
	 * for anything unrecognised — the honest side, never a guessed number.
	 *
	 * @param string $severity The severity key from the cloud payload.
	 */
	private static function severity_label( string $severity ): string {
		switch ( $severity ) {
			case 'critical':
				return __( 'Critical', 'brawnbase' );
			case 'high':
				return __( 'High', 'brawnbase' );
			case 'medium':
				return __( 'Medium', 'brawnbase' );
			case 'low':
				return __( 'Low', 'brawnbase' );
			default:
				return __( 'Unscored', 'brawnbase' );
		}
	}

	/**
	 * Why a component could not be checked. The three cases are genuinely
	 * different and are never presented identically — one is a property of the
	 * software, one of what the site reported, one of how far the corpus sweep
	 * has got.
	 *
	 * @param string $reason The `UncoveredReason` key from the cloud payload.
	 */
	private static function uncovered_reason_label( string $reason ): string {
		switch ( $reason ) {
			case 'no_source_of_truth':
				return __( 'not on WordPress.org — no vulnerability feed covers it', 'brawnbase' );
			case 'no_version_reported':
				return __( 'no version reported — can’t be checked', 'brawnbase' );
			case 'not_yet_checked':
				return __( 'not yet checked — the corpus sweep hasn’t reached it', 'brawnbase' );
			default:
				return __( 'not covered', 'brawnbase' );
		}
	}

	/**
	 * The steps of the backup or full-site restore in progress, or null
	 * (`plans/phase_105.md` `105.9q`, {@see Brawnbase_Work_Progress}).
	 *
	 * @param array<string, mixed> $status The cloud's status response.
	 * @return array<string, mixed>|null
	 */
	private static function work_progress( array $status ): ?array {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-work-progress.php';

		$backups = is_array( $status['backups'] ?? null ) ? $status['backups'] : array();
		$latest  = is_array( $backups[0] ?? null ) ? $backups[0] : null;
		$running = null !== $latest && 'running' === ( $latest['status'] ?? null ) && is_string( $latest['id'] ?? null ) ? $latest['id'] : null;

		return Brawnbase_Work_Progress::view_model( $running, ! empty( $status['driveUnreachable'] ) );
	}

	/**
	 * The hero/site-pill state, derived only from data the status payload
	 * actually returns — never a capability this codebase hasn't shipped.
	 *
	 * @param array<string, mixed> $status The combined status payload from Brawnbase_Cloud_Client::status().
	 * @return 'ok'|'warn'|'partial'|'unprotected'|'running'
	 */
	private static function hero_state( array $status ): string {
		$backups = is_array( $status['backups'] ?? null ) ? $status['backups'] : array();
		$latest  = is_array( $backups[0] ?? null ) ? $backups[0] : null;

		if ( null !== $latest && 'running' === ( $latest['status'] ?? null ) ) {
			return 'running';
		}

		if ( null === ( $status['lastBackup'] ?? null ) ) {
			// No complete backup, but an incomplete one holds whichever part
			// arrived (`plans/phase_87.md` `87.2g`). One with neither has
			// nothing to restore, so it protects nothing.
			$missing = $status['partialBackup']['missing'] ?? null;

			return null !== $missing && 'database_and_files' !== $missing ? 'partial' : 'unprotected';
		}

		return null !== ( $status['lastFailure'] ?? null ) || null !== ( $status['lastIncomplete'] ?? null ) ? 'warn' : 'ok';
	}

	/**
	 * A backup row's one line (`plans/phase_112.md` `112.8`): which part an
	 * incomplete run lacks. Empty for a word the cloud has not defined
	 * (`Modules\SiteBackup\Services\IncompleteBackups`' `MISSING_*`), so
	 * the row never names a part it cannot vouch for; its "Why?" still opens
	 * the cloud's own sentences.
	 *
	 * @param string $missing The cloud's `missing` value.
	 */
	private static function missing_short( string $missing ): string {
		if ( ! in_array( $missing, array( 'database', 'files', 'database_and_files', 'content' ), true ) ) {
			return '';
		}

		/* translators: %s: the part a backup lacks, such as "its database". */
		return sprintf( __( 'Missing %s', 'brawnbase' ), self::missing_words( $missing ) );
	}

	/**
	 * What an incomplete backup lacks, as the dashboard words it
	 * (`resources/js/features/site-backup/missing-part-words.ts`).
	 *
	 * @param string $missing The cloud's `missing` value.
	 */
	private static function missing_words( string $missing ): string {
		switch ( $missing ) {
			case 'files':
				return __( 'its files', 'brawnbase' );
			case 'database_and_files':
				return __( 'its database and files', 'brawnbase' );
			case 'content':
				return __( 'its content export', 'brawnbase' );
			default:
				return __( 'its database', 'brawnbase' );
		}
	}

	/**
	 * The hero's line for a site with only incomplete backups: what can be
	 * restored, and what no backup has yet.
	 *
	 * @param string $missing The cloud's `missing` value.
	 */
	private static function partly_protected_words( string $missing ): string {
		switch ( $missing ) {
			case 'files':
				return __( 'Your database can be restored. No backup has a copy of your files yet.', 'brawnbase' );
			case 'database_and_files':
				return __( 'No backup has a copy of your database or files yet, so there is nothing to restore.', 'brawnbase' );
			case 'content':
				return __( 'Your whole site can be restored. No backup has a content export yet.', 'brawnbase' );
			default:
				return __( 'Your files can be restored. No backup has a copy of your database yet.', 'brawnbase' );
		}
	}

	/**
	 * What the notes about a capture come to, beside their count: how many
	 * name something left out, and how many something captured with a caveat
	 * (*"1 not captured · 2 captured with a note"*). A note that says neither
	 * reads as left out, as the list under it reads it.
	 *
	 * @param array<array-key, mixed> $gaps The cloud's notes.
	 */
	private static function capture_notes_summary( array $gaps ): string {
		$captured = count( array_filter( $gaps, static fn ( $gap ): bool => is_array( $gap ) && false === ( $gap['notCaptured'] ?? true ) ) );
		$left_out = count( $gaps ) - $captured;
		$parts    = array();

		if ( $left_out > 0 ) {
			/* translators: %s: how many content types a backup left out. */
			$parts[] = sprintf( _n( '%s not captured', '%s not captured', $left_out, 'brawnbase' ), number_format_i18n( $left_out ) );
		}

		if ( $captured > 0 ) {
			/* translators: %s: how many content types a backup captured with a caveat. */
			$parts[] = sprintf( _n( '%s captured with a note', '%s captured with a note', $captured, 'brawnbase' ), number_format_i18n( $captured ) );
		}

		return implode( ' · ', $parts );
	}

	/**
	 * When a backup started, from the cloud's `startedAt` (an ISO 8601 UTC
	 * instant), or null when it is absent or unreadable: an older cloud does
	 * not send it. One reading for every time on the screen
	 * (`Brawnbase_Backup_Time::instant()`), so a row's label and its restore
	 * note never disagree.
	 *
	 * @param array<string, mixed> $backup One backup, as the cloud sends it.
	 */
	private static function started_at( array $backup ): ?int {
		return Brawnbase_Backup_Time::instant( $backup['startedAt'] ?? null );
	}

	/**
	 * What "Restore full site" does to the site, added to its confirmation.
	 *
	 * A backup holding the database replaces every table
	 * (`Brawnbase_Database_Importer`), so everything recorded since the backup
	 * is gone, the site's people and their activity included (`plans/phase_87.md`
	 * `87.2l`, `wedge/restore-in-place-activity`): the confirmation says when the
	 * backup was made and what that replaces, as BlogVault's does. A backup
	 * missing a part says which part of the site stays as it is (`87.2g`): the
	 * restorer skips a part the backup has no copy of
	 * (`Brawnbase_Restore_Orchestrator`).
	 *
	 * Only a backup the cloud says has no database leaves the warning out. Any
	 * other `missing` value, one this version does not know included, keeps it:
	 * a warning shown when nothing is lost costs less than one left out.
	 *
	 * @param string   $missing       The cloud's `missing` value, `''` for a whole backup.
	 * @param int|null $made_at       When the backup started, as a Unix timestamp, or null when the cloud did not say.
	 * @param bool     $back_up_first Whether the note stands alone, in the browser's confirmation: it then also says the site closes for the database step, and ends with the way to keep the site as it is. The restore dialog says both once, below its two choices.
	 */
	private static function restore_note( string $missing, ?int $made_at, bool $back_up_first = true ): string {
		switch ( $missing ) {
			case 'database':
				return __( 'This backup has no copy of your database, so your posts, pages and settings stay as they are now. To restore them too, restore a complete backup.', 'brawnbase' ) . ' ' . self::files_words();
			case 'database_and_files':
				return __( 'This backup has no copy of your database or files, so this site stays as it is. Restore a complete backup instead.', 'brawnbase' );
			case 'files':
				return self::database_replaced_words( $made_at, $back_up_first, false ) . ' ' . __( 'This backup has no copy of your files, so your plugins, themes and uploads stay as they are now. To restore them too, restore a complete backup.', 'brawnbase' );
			default:
				return self::database_replaced_words( $made_at, $back_up_first, true );
		}
	}

	/**
	 * What restoring a backup's files writes, for every note of a backup that
	 * holds them (`docs/adr/0129` § *Amendment — 2026-12-15*): every entry the
	 * backup holds in wp-content, with what was added since moved aside.
	 */
	private static function files_words(): string {
		return __( 'Every file the backup holds in wp-content is restored from the backup\'s own files: uploads, plugins and themes (premium, custom and changed ones included), must-use plugins and drop-ins. This site\'s copies are set aside first, restored if the restore cannot finish, and kept once it finishes, in a copy you can delete, with anything added since the backup inside a folder it restores, such as an upload or a language file. A plugin, theme or must-use plugin added since the backup is moved aside into a copy you can delete too. On a move to a new host, its own must-use plugins stay, and a cache drop-in is restored only where it already has one. The result lists each of them.', 'brawnbase' );
	}

	/**
	 * What restoring a backup's database replaces, for the restore note: when
	 * the backup was made, in the site's own timezone and formats (`wp_date()`),
	 * then what is lost since. The cloud's `dateLabel` is relative ("Yesterday")
	 * and in the app's timezone, so it cannot say where the cut-off falls on the
	 * owner's clock; with no `startedAt` the time is left out, never guessed.
	 *
	 * @param int|null $made_at       When the backup started, as a Unix timestamp, or null.
	 * @param bool     $back_up_first Whether the note stands alone; see restore_note().
	 * @param bool     $with_files    Whether the backup holds files, which {@see self::files_words()} then says what becomes of.
	 */
	private static function database_replaced_words( ?int $made_at, bool $back_up_first, bool $with_files ): string {
		$made_on      = null === $made_at ? false : wp_date( (string) get_option( 'date_format' ), $made_at );
		$made_at_time = null === $made_at ? false : wp_date( (string) get_option( 'time_format' ), $made_at );

		$words = array();

		if ( is_string( $made_on ) && '' !== $made_on && is_string( $made_at_time ) && '' !== $made_at_time ) {
			$words[] = sprintf(
				/* translators: 1: the date the backup was made, in the site's date format, 2: the time, in its time format. */
				__( 'This backup was made on %1$s at %2$s.', 'brawnbase' ),
				$made_on,
				$made_at_time
			);
		}

		$words[] = __( 'Restoring it replaces everything recorded on this site since the backup was made, including new sign-ups, orders, comments, posts and members\' course progress.', 'brawnbase' );

		if ( $with_files ) {
			$words[] = self::files_words();
		}

		if ( $back_up_first ) {
			$words[] = self::site_closes_words();
			$words[] = self::back_up_first_words();
		}

		return implode( ' ', $words );
	}

	/**
	 * What "Migrate from another site" does to this site, added to its
	 * confirmation. Its backup id is typed in, so which parts that backup holds
	 * is not known when the page renders: the note says what each part
	 * replaces, and that the database, when the backup holds one, takes this
	 * site's people and their activity with it (`87.2l`).
	 */
	private static function migrate_note(): string {
		return implode(
			' ',
			array(
				__( 'This replaces this site with the other site\'s backup, for every part that backup holds: the database, uploads, plugins and themes.', 'brawnbase' ),
				__( 'If it holds the database, everything recorded on this site is replaced, including its sign-ups, orders, comments, posts and members\' course progress.', 'brawnbase' ),
				self::files_words(),
				self::site_closes_words(),
				self::back_up_first_words(),
			)
		);
	}

	/**
	 * What visitors meet while the restore runs, as the restore dialog says it
	 * below its choices (`plans/phase_112.md` `112.5c`): the site stays open
	 * while the backup is prepared, what they add meanwhile is replaced at the
	 * switch, and the switch shows WordPress's own maintenance page for a
	 * moment. Orders are named only where WooCommerce runs: it fires
	 * `woocommerce_loaded` once it has loaded.
	 */
	private static function site_closes_words(): string {
		$replaced = did_action( 'woocommerce_loaded' ) > 0
			? __( 'Visitors can use your site while the backup is prepared. Anything added in that time, such as comments, orders or sign-ups, is replaced when it switches over.', 'brawnbase' )
			: __( 'Visitors can use your site while the backup is prepared. Anything added in that time, such as comments or sign-ups, is replaced when it switches over.', 'brawnbase' );

		return $replaced . ' ' . __( 'While it switches over, visitors see WordPress\'s maintenance page for a moment.', 'brawnbase' );
	}

	/** The way to keep the site as it is now, shared by both notes. */
	private static function back_up_first_words(): string {
		return __( 'To keep a copy of the site as it is now, back up first.', 'brawnbase' );
	}

	/**
	 * Renders the multisite screen (`plans/phase_94.md` `94.1`): one state
	 * card saying the plugin does nothing on a network, and why.
	 *
	 * @param bool        $connected Whether a connection is stored: a network that connected before the guard.
	 * @param string|null $error     A stashed error message to show, if any.
	 * @param string|null $notice    A stashed success message to show, if any.
	 */
	private static function render_multisite( bool $connected, ?string $error, ?string $notice ): void {
		self::render_template(
			'screen-multisite',
			array(
				'state'                  => Brawnbase_Multisite_Guard::state_card( $connected ),
				// A network that connected before the guard can still let go of
				// its connection; one that never connected has nothing to do here.
				'disconnect_nonce_field' => $connected ? self::nonce_field_markup( 'brawnbase_disconnect' ) : null,
				'support_url'            => self::support_url(),
				'notice'                 => $notice,
				'error'                  => $error,
			)
		);
	}

	/**
	 * Renders the "not connected" state: the connect link plus the code-paste form.
	 *
	 * @param string|null                $reason `'expired'` if a previously stored credential was just invalidated,
	 *                                           `'undecryptable'` if one was stored but could no longer be read, else null.
	 * @param string|null                $error  A stashed error message to show, if any.
	 * @param string|null                $notice A stashed success message to show, if any.
	 * @param array<string, string>|null $card   A state card to show instead of `$reason`'s,
	 *                                           e.g. `Brawnbase_Containment::reconnect_card()`.
	 */
	private static function render_connect_state( ?string $reason, ?string $error, ?string $notice, ?array $card = null ): void {
		// Minted fresh on every render and embedded in the outbound link;
		// `maybe_handle_return_leg()` verifies it against the SAME action name
		// when the browser lands back here. Opaque to the cloud — it only
		// relays this unmodified, see `Client::consent_url()`.
		$nonce       = wp_create_nonce( self::RETURN_NONCE_ACTION );
		$consent_url = self::connection()->consent_url( home_url( '/' ), get_bloginfo( 'name' ), $nonce );

		self::render_template(
			'screen-connect',
			array(
				'state'                => $card ?? ( null !== $reason ? ( self::state_card_definitions()[ $reason ] ?? null ) : null ),
				'consent_url'          => $consent_url,
				'exchange_nonce_field' => self::nonce_field_markup( 'brawnbase_exchange' ),
				'notice'               => $notice,
				'error'                => $error,
			)
		);
	}

	/**
	 * Renders the right state for a failed `Brawnbase_Cloud_Client::status()`
	 * call — distinguishing a genuinely transient failure from a permanent
	 * authorization one, same distinction the pre-`12.2` version of this
	 * class already made.
	 *
	 * A 401/403 means the credential is revoked, expired or missing a scope,
	 * and no amount of refreshing changes that — `screen-status-error.php`
	 * says so plainly. Every other `WP_Error` (DNS, timeout, refused
	 * connection) is a real transport failure, reusing `screen-unreachable.php`
	 * — the connect-handshake layer (`Connection::status()`) already
	 * confirmed this site IS connected, so the copy and the disconnect
	 * escape hatch are identical to that screen's own case.
	 *
	 * Both `render()`'s credential read and `render_connected()`'s status
	 * read come through here when they fail (`plans/phase_105.md` `105.9de`).
	 *
	 * Both branches pass `$notice`/`$error` through to their template —
	 * `render()` already consumed (and deleted) those stashed transients
	 * unconditionally before dispatching here, so a message set by e.g. a
	 * just-failed restore lands on whichever of these two screens the very
	 * next request happens to resolve to; dropping either would lose it with
	 * no way to recover it on a later request (`/code-review high` finding).
	 * The *Unreachable* card also keeps them for the load its own reload
	 * makes (`keep_flash_for_the_next_load()`), which would otherwise draw
	 * the page without them.
	 *
	 * @param WP_Error    $error       The failed status call.
	 * @param string|null $flash_error A stashed error message to show, if any.
	 * @param string|null $notice      A stashed success message to show, if any.
	 * @param string      $support_url `support_url()`: a connection is still stored, so both screens keep "Get help".
	 */
	private static function render_status_error( WP_Error $error, ?string $flash_error, ?string $notice, string $support_url ): void {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : null;

		if ( 401 === $status || 403 === $status ) {
			self::render_template(
				'screen-status-error',
				array(
					'state'                  => self::state_card_definitions()['invalid_credential'],
					// The reported reason verbatim: the cloud's own message
					// names the actual problem ("This credential lacks the
					// required scope."), far more actionable than a generic
					// auth failure and what makes a support conversation short.
					'message'                => $error->get_error_message(),
					'disconnect_nonce_field' => self::nonce_field_markup( 'brawnbase_disconnect' ),
					'support_url'            => $support_url,
					'notice'                 => $notice,
					'error'                  => $flash_error,
				)
			);

			return;
		}

		self::keep_flash_for_the_next_load( $flash_error, $notice );

		self::render_template(
			'screen-unreachable',
			array(
				'state'                  => self::state_card_definitions()['unreachable'],
				'disconnect_nonce_field' => self::nonce_field_markup( 'brawnbase_disconnect' ),
				'support_url'            => $support_url,
				'notice'                 => $notice,
				'error'                  => $flash_error,
			)
		);
	}

	/**
	 * Keeps the messages the *Unreachable* card shows for the load its own
	 * reload makes (`plans/phase_105.md` `105.9de`, review). The card reloads
	 * the page by itself once the cloud answers (`admin.js`'s
	 * `initUnreachableRetry()`), and it shows mostly right after *Back up
	 * now* or *Restore*, the clicks that set a message: without this, what
	 * the click said (*Backup started*, or why a restore did not start) went
	 * with the card. Kept apart from the ordinary flash, which any load
	 * shows, so that only a load carrying `STATUS_RETRY_ARG` shows them
	 * (`take_flash_the_card_kept()`), never *Disconnect*'s landing or a later
	 * visit. Kept for `FLASH_KEPT_BY_THE_CARD_SECONDS`, and again by each
	 * load that lands on the card.
	 *
	 * @param string|null $error  The error the card shows, if any.
	 * @param string|null $notice The notice the card shows, if any.
	 */
	private static function keep_flash_for_the_next_load( ?string $error, ?string $notice ): void {
		if ( null === $error && null === $notice ) {
			return;
		}

		set_transient(
			self::flash_key( 'kept_by_the_card' ),
			array(
				'error'  => $error,
				'notice' => $notice,
			),
			self::FLASH_KEPT_BY_THE_CARD_SECONDS
		);
	}

	/**
	 * The messages the *Unreachable* card kept (`keep_flash_for_the_next_load()`),
	 * for the load its own reload or *Retry now* makes, which carries
	 * `STATUS_RETRY_ARG` and this person's nonce for it. Every load takes
	 * them away, so a load without it (*Disconnect*'s landing, a link, a
	 * reload by hand) drops them rather than leaving them for a later one.
	 * A sign-in between drops them too: a nonce belongs to its session.
	 *
	 * @return array{error: string|null, notice: string|null}
	 */
	private static function take_flash_the_card_kept(): array {
		$none = array(
			'error'  => null,
			'notice' => null,
		);
		$key  = self::flash_key( 'kept_by_the_card' );
		$kept = get_transient( $key );

		if ( false === $kept ) {
			return $none;
		}

		delete_transient( $key );

		if ( ! is_array( $kept ) || ! isset( $_GET[ self::STATUS_RETRY_ARG ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET[ self::STATUS_RETRY_ARG ] ) ), self::STATUS_RETRY_ARG ) ) {
			return $none;
		}

		return array(
			'error'  => isset( $kept['error'] ) && is_string( $kept['error'] ) ? $kept['error'] : null,
			'notice' => isset( $kept['notice'] ) && is_string( $kept['notice'] ) ? $kept['notice'] : null,
		);
	}

	/**
	 * Adds `STATUS_RETRY_ARG` to the arguments core takes out of the address
	 * bar once an admin page loads (`wp_admin_canonical_url()`), as it does
	 * its own `updated`: the card's reload is one load, and a reload by hand
	 * after it must not carry it.
	 *
	 * @param string[] $args The query arguments core removes.
	 * @return string[]
	 */
	public static function removable_query_args( array $args ): array {
		$args[] = self::STATUS_RETRY_ARG;

		return $args;
	}

	/**
	 * Handles the connect handshake's return leg (session `12.0b`): the
	 * browser landing back on this page carrying `?brawnbase_code=&state=`
	 * after the admin approved the connection on the Brawnbase consent
	 * screen, instead of copy-pasting the code by hand. A no-op — normal
	 * rendering proceeds — unless both query args are present.
	 *
	 * Hooked to `load-toplevel_page_{PAGE_SLUG}` (`register_menu()`), NOT
	 * called from `render()`. `wp-admin/admin.php` fires that hook, then
	 * requires `admin-header.php` (which sends output — headers can no
	 * longer be set after that), and only then invokes `render()` via
	 * `do_action( $page_hook )`. A `wp_safe_redirect()` from inside
	 * `render()` would run after output had already started and silently
	 * fail, leaving the admin on a broken half-rendered page instead of the
	 * clean "already connected" landing this exists to produce — confirmed
	 * against WP core's own `wp-admin/admin.php` source, not assumed.
	 *
	 * `state` is THIS plugin's own nonce (minted in `render_connect_state()`
	 * before the outbound link is built); the cloud only relays it, it never
	 * validates it. A missing or invalid state means this GET did not
	 * originate from an outbound link this WP install itself just issued —
	 * e.g. a bookmarked/replayed URL, or a crafted link sent to trick an admin
	 * into connecting an attacker-controlled site — so the code is refused
	 * rather than exchanged. Either way, this always redirects to a clean
	 * URL: the code must never sit in the address bar or browser history once
	 * it has been consumed (or refused).
	 */
	public static function maybe_handle_return_leg(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! isset( $_GET['brawnbase_code'], $_GET['state'] ) ) {
			return;
		}

		$state = sanitize_text_field( wp_unslash( $_GET['state'] ) );

		if ( ! wp_verify_nonce( $state, self::RETURN_NONCE_ACTION ) ) {
			self::redirect_with_error( __( 'Could not verify this connection attempt. Please try connecting again.', 'brawnbase' ) );
		}

		self::refuse_on_a_network();

		$code = sanitize_text_field( wp_unslash( $_GET['brawnbase_code'] ) );

		if ( '' === $code ) {
			self::redirect_with_error( __( 'Missing connection code.', 'brawnbase' ) );
		}

		$error = self::connection()->connect( $code, home_url( '/' ) );

		if ( null !== $error ) {
			self::redirect_with_error( $error );
		}

		// A fresh credential: a remembered pause (containment's or the
		// address's, `112.9`) or reconnect belonged to the old one, and so
		// did the last check-in's answer and what was reported to it,
		// however that connection ended.
		self::forget_what_was_reported();
		Brawnbase_Containment::forget();
		Brawnbase_Address_Pause::forget();
		self::forget_check_in();
		Brawnbase_Dam_Delivery::forget_everything();
		Brawnbase_Image_Cdn::forget_switch();

		// A disconnect's mark (`105.10` R3) belonged to the connection it
		// ended: a lapse of this one keeps its run (`plans/phase_112.md`
		// `112.7g`), even if the clock stepped back since the disconnect
		// (`/code-review high` of `plans/phase_105.md` `105.9dm`).
		require_once __DIR__ . '/class-brawnbase-archive-run-state.php';
		Brawnbase_Archive_Run_State::forget_departed_now();

		// The cloud reads core content as the user who connected the site.
		Brawnbase_Cloud_Read_Identity::record( get_current_user_id() );

		// `105.9p`: what this site captures reaches the cloud before the first
		// backup can start, not on the archive's first tick, in a check-in
		// that also brings the new account's settings (`105.9ci`).
		// Best-effort: a failure is logged, and the tick checks in again.
		self::check_in_now();

		// `105.9p`: a reconnected site keeps its Image CDN as the cloud holds it.
		Brawnbase_Image_Cdn::adopt_after_connect();

		// Usage reports a pass run while disconnected could not send.
		Brawnbase_Plugin::schedule_dam_usage_resync();

		self::redirect_with_notice( __( 'Connected to Brawnbase.', 'brawnbase' ) );
	}

	/**
	 * Pushes site-owned settings to the cloud as soon as a save changes them
	 * (session 12.8, `docs/adr/0024`).
	 *
	 * `options.php` redirects back here after a save, so this runs on the very
	 * next page load rather than waiting for the archiver's cron tick, which
	 * matters because the conflict banner is only useful to the person who
	 * just pressed Save. It pushes only a payload the cloud has not been told
	 * and no earlier load has tried (`Brawnbase_Settings_Sync::push_if_unattempted()`),
	 * so it reads nothing from the request: WordPress's `settings-updated`
	 * redirect marker carries no nonce (`plans/phase_112.md` `112.1d`). The
	 * tick retries a failed push, so a save whose redirect the user abandoned,
	 * or whose push failed, is not lost. A save that changed what this site
	 * captures also checks in (`plans/phase_105.md` `105.9ci`).
	 */
	public static function maybe_push_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// `plans/phase_94.md` `94.1`: a network syncs no settings, as its
		// archiver tick does not.
		self::require_multisite_guard();

		if ( Brawnbase_Multisite_Guard::applies() ) {
			return;
		}

		Brawnbase_Settings_Sync::push_if_unattempted();

		// `105.9ci`: a save that changed what this site captures reaches the
		// cloud now, not at the next check-in a day away, so a run the cloud
		// opens next neither waits for nor skips this site's archive on the
		// old preference. Sends nothing when it did not change.
		require_once __DIR__ . '/class-brawnbase-check-in.php';
		Brawnbase_Check_In::send_if_preference_changed();
	}

	// --- admin-post handlers --------------------------------------------

	/**
	 * `admin_post_brawnbase_exchange` handler: exchanges the pasted
	 * code for a credential and redirects back to the settings page.
	 */
	public static function handle_exchange(): void {
		check_admin_referer( 'brawnbase_exchange' );
		self::authorize();
		self::refuse_on_a_network();

		$code = isset( $_POST['brawnbase_code'] ) ? sanitize_text_field( wp_unslash( $_POST['brawnbase_code'] ) ) : '';

		if ( '' === $code ) {
			self::redirect_with_error( __( 'Enter the connection code shown on the Brawnbase page.', 'brawnbase' ) );
		}

		$error = self::connection()->connect( $code, home_url( '/' ) );

		if ( null !== $error ) {
			self::redirect_with_error( $error );
		}

		// A fresh credential: a remembered pause (containment's or the
		// address's, `112.9`) or reconnect belonged to the old one, and so
		// did the last check-in's answer and what was reported to it,
		// however that connection ended.
		self::forget_what_was_reported();
		Brawnbase_Containment::forget();
		Brawnbase_Address_Pause::forget();
		self::forget_check_in();
		Brawnbase_Dam_Delivery::forget_everything();
		Brawnbase_Image_Cdn::forget_switch();

		// A disconnect's mark (`105.10` R3) belonged to the connection it
		// ended: a lapse of this one keeps its run (`plans/phase_112.md`
		// `112.7g`), even if the clock stepped back since the disconnect
		// (`/code-review high` of `plans/phase_105.md` `105.9dm`).
		require_once __DIR__ . '/class-brawnbase-archive-run-state.php';
		Brawnbase_Archive_Run_State::forget_departed_now();

		// The cloud reads core content as the user who connected the site.
		Brawnbase_Cloud_Read_Identity::record( get_current_user_id() );

		// `105.9p`: what this site captures reaches the cloud before the first
		// backup can start, not on the archive's first tick, in a check-in
		// that also brings the new account's settings (`105.9ci`).
		// Best-effort: a failure is logged, and the tick checks in again.
		self::check_in_now();

		// `105.9p`: a reconnected site keeps its Image CDN as the cloud holds it.
		Brawnbase_Image_Cdn::adopt_after_connect();

		// Usage reports a pass run while disconnected could not send.
		Brawnbase_Plugin::schedule_dam_usage_resync();

		self::redirect_with_notice( __( 'Connected to Brawnbase.', 'brawnbase' ) );
	}

	/**
	 * Forgets what this site reported to a connection, on a disconnect and
	 * again on each connect, since a connection also ends without one: the
	 * cloud's 401 or a credential that no longer decrypts
	 * (`Brawnbase\Connection\Connection::status()`), which forget only the
	 * credential.
	 *
	 * - The security-scan inventory fingerprint (session `12.8b`), a "we
	 *   already reported exactly this" marker. The cloud keeps NO inventory
	 *   for a disconnected site, so leaving it would make the first report
	 *   after a reconnect look redundant and be skipped; with no
	 *   `site_scan_inventories` row on the cloud side, that site is then never
	 *   dispatched for a scan at all, and scanning silently never starts.
	 * - The core-integrity check, for the same reason: the next connection
	 *   gets today's result at once, not tomorrow's, and never a result the
	 *   last one was still to receive (`plans/phase_112.md` `112.7`).
	 * - Plugin updates (`105.9cm`): one waiting names a backup of the account
	 *   before, which the next never reports finished, and an outcome would
	 *   reach the next account as news of its own.
	 */
	private static function forget_what_was_reported(): void {
		delete_option( 'brawnbase_scan_inventory_fingerprint' );

		require_once __DIR__ . '/class-brawnbase-core-integrity-checker.php';
		Brawnbase_Core_Integrity_Checker::forget();

		require_once __DIR__ . '/class-brawnbase-plugin-update.php';
		Brawnbase_Plugin_Update::forget();
	}

	/**
	 * `admin_post_brawnbase_disconnect` handler: revokes the connection in
	 * the cloud and forgets the local credential, whatever the cloud answers
	 * (`Brawnbase\Connection\Connection::disconnect()`, `plans/phase_105.md`
	 * `105.10` L2), then redirects back to the settings page.
	 */
	public static function handle_disconnect(): void {
		check_admin_referer( 'brawnbase_disconnect' );
		self::authorize();
		self::connection()->disconnect();
		Brawnbase_Cloud_Read_Identity::forget();

		// Drop the cached settings document too (session 12.8). It mirrors an
		// authoritative copy belonging to the account we just disconnected
		// from, so keeping it would let a reconnect under a DIFFERENT account
		// render the previous one's configuration until its first sync — and
		// would let the archiver ACT on it in the meantime.
		Brawnbase_Settings_Sync::forget();

		// And the last check-in's answer (`105.9ci`), for the same reason: its
		// version and run belong to the disconnected account.
		self::forget_check_in();

		self::forget_what_was_reported();

		// And the remembered pause (`26.3d`): left behind, the connect screen
		// would greet a deliberate disconnect with "The pause is lifted".
		Brawnbase_Containment::forget();

		// And an address pause (`112.9`): disconnecting is the *copy* answer,
		// and this copy may connect again as a site of its own.
		Brawnbase_Address_Pause::forget();

		// And what the cloud said about this site's images: each entry is the
		// disconnected account's, and the next one's images are not in it.
		Brawnbase_Dam_Delivery::forget_everything();
		Brawnbase_Image_Cdn::forget_switch();

		// And the staging folder's name (`plans/phase_105.md` `105.10` R3),
		// which the account just left could know: drawn again now, or, while
		// a run or a tick's lock puts it off, at the end of the tick that
		// frees it. A backup in flight is the departed account's: the
		// disconnect is marked, and the next tick drops whatever run it
		// finds, one a tick stores as this runs included, and draws the
		// name. The request
		// removes no files itself, so its work never grows with the folder
		// (`AGENTS.md` § *Engineering Principles*): the backup's tick is made
		// due now, rather than at WP-Cron's next event, and empties the old
		// folder as it ends (`/code-review high` of `105.9dm`).
		require_once __DIR__ . '/class-brawnbase-archive-run-state.php';
		require_once __DIR__ . '/class-brawnbase-scratch-directory.php';
		require_once __DIR__ . '/class-brawnbase-archive-cron.php';
		require_once __DIR__ . '/class-brawnbase-work-runner.php';
		Brawnbase_Archive_Run_State::mark_departed();
		Brawnbase_Scratch_Directory::redraw();
		Brawnbase_Work_Runner::make_due_now( Brawnbase_Archive_Cron::HOOK );

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * `admin_post_brawnbase_run` handler: triggers a manual backup.
	 */
	public static function handle_backup_now(): void {
		check_admin_referer( 'brawnbase_run' );
		self::authorize();
		self::refuse_on_a_network();

		$started = self::start_backup();

		// A paused site's refusal (`26.3d`): the flash says the click did not
		// start a backup, and the page it returns to draws the paused card,
		// which says why, in place of Back up now. The flash stands on its own
		// if that page's status read then fails, so the click never reads as
		// having done nothing.
		if ( 'paused' === $started['outcome'] ) {
			self::redirect_with_error( __( 'The backup did not start because this site is paused.', 'brawnbase' ) );
		}

		// One run per site (`105.9p`): a backup already running is news, not a
		// failure, and the page it returns to shows that run and follows it.
		if ( 'running' === $started['outcome'] ) {
			self::redirect_with_notice( __( 'A backup is already running. This page follows it and updates on its own.', 'brawnbase' ) );
		}

		if ( 'started' !== $started['outcome'] ) {
			self::redirect_with_error( $started['message'] );
		}

		self::redirect_with_notice( __( 'Backup started. This page follows it and updates on its own.', 'brawnbase' ) );
	}

	/**
	 * Back up now's request (`105.9p`), shared by the Backup tab's button and
	 * the Security tab's *Back up and update* (`105.9cm`).
	 *
	 * @param bool $for_update Whether it is the backup before a plugin update (`105.9cm3`, {@see Brawnbase_Cloud_Client::backup_now()}).
	 * @return array{outcome: 'started'|'running'|'paused'|'refused', backup_id: string, message: string}
	 */
	private static function start_backup( bool $for_update = false ): array {
		// `105.9p`: the cloud closes a run on its content alone unless this
		// site has said it captures its files and database, and it once said
		// so only from the archive's five-minute tick. A Back up now pressed
		// first made a content-only backup the screen called complete.
		self::check_in_now();

		$result = Brawnbase_Cloud_Client::backup_now( $for_update );

		if ( null !== Brawnbase_Containment::paused_after( $result ) ) {
			return self::backup_answer( 'paused' );
		}

		if ( is_wp_error( $result ) && self::is_already_running( $result ) ) {
			return self::backup_answer( 'running' );
		}

		if ( is_wp_error( $result ) ) {
			return self::backup_answer( 'refused', $result->get_error_message() );
		}

		// A run a pre-flight check refused (out of storage, a restore in
		// flight) answers 202 already failed, with its reason (`105.9p`).
		if ( 'failed' === ( $result['status'] ?? null ) ) {
			$reason = is_string( $result['failureReason'] ?? null ) ? $result['failureReason'] : '';

			return self::backup_answer(
				'refused',
				'' === $reason
					? __( 'The backup did not start.', 'brawnbase' )
					/* translators: %s: the Brawnbase cloud's reason, in its own words. */
					: sprintf( __( 'The backup did not start: %s', 'brawnbase' ), $reason )
			);
		}

		// `105.9q`: the first tick runs at the end of this request, once the
		// browser has its redirect, not at WP-Cron's next tick. It owes a
		// check-in, to find the run just started (`105.9ci`), which a tick
		// WP-Cron runs instead pays as well.
		require_once __DIR__ . '/class-brawnbase-check-in.php';
		Brawnbase_Check_In::owe();
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-work-runner.php';
		Brawnbase_Work_Runner::defer( array( 'Brawnbase_Archive_Cron', 'run' ), static fn () => Brawnbase_Work_Runner::make_due_now( Brawnbase_Archive_Cron::HOOK ) );

		return self::backup_answer( 'started', '', is_string( $result['backupId'] ?? null ) ? $result['backupId'] : '' );
	}

	/**
	 * One of {@see self::start_backup()}'s answers.
	 *
	 * @param 'started'|'running'|'paused'|'refused' $outcome   What happened.
	 * @param string                                 $message   Why it was refused, in words to show.
	 * @param string                                 $backup_id The run started, or empty.
	 * @return array{outcome: 'started'|'running'|'paused'|'refused', backup_id: string, message: string}
	 */
	private static function backup_answer( string $outcome, string $message = '', string $backup_id = '' ): array {
		return array(
			'outcome'   => $outcome,
			'backup_id' => $backup_id,
			'message'   => $message,
		);
	}

	/**
	 * `admin_post_brawnbase_back_up_and_update` handler (`plans/phase_105.md`
	 * `105.9cm`, D1–D2): an administrator's click on a vulnerable plugin's row
	 * starts Back up now, or waits for the backup already running, and
	 * records the update to send once it has landed. Nothing is updated
	 * here: the Security tab this returns to sends the update itself
	 * ({@see self::ajax_update_plugin()}).
	 *
	 * The row must still offer the click, worked out as the tab worked it
	 * out (`Brawnbase_Plugin_Update::annotate()`): a plugin with an advisory
	 * the cloud lists, a WordPress.org package newer than its fix, this
	 * site able to run it, `update_plugins`, and file changes allowed.
	 */
	public static function handle_back_up_and_update(): void {
		check_admin_referer( self::BACK_UP_AND_UPDATE_ACTION );
		self::authorize();
		self::refuse_on_a_network();

		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'brawnbase' ), 403 );
		}

		$plugin_file = isset( $_POST['plugin'] ) ? plugin_basename( sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) ) : '';

		if ( '' === $plugin_file || 0 !== validate_file( $plugin_file ) ) {
			self::redirect_with_error( __( 'No plugin was named, so nothing was backed up or updated.', 'brawnbase' ), 'security' );
		}

		$status   = Brawnbase_Cloud_Client::status();
		$security = Brawnbase_Cloud_Client::security_status();

		if ( is_wp_error( $status ) || is_wp_error( $security ) ) {
			self::redirect_with_error( __( 'Brawnbase could not be reached, so nothing was backed up or updated. Try again in a minute.', 'brawnbase' ), 'security' );
		}

		require_once __DIR__ . '/class-brawnbase-plugin-update.php';

		$update = null;

		foreach ( Brawnbase_Plugin_Update::annotate( self::security_findings( is_array( $security['findings'] ?? null ) ? $security['findings'] : array() ), $status ) as $finding ) {
			// The plugin's update is on its one row neither covered by nor
			// waiting for another (`Brawnbase_Plugin_Update::annotate()`).
			if ( $plugin_file === $finding['update']['plugin_file'] && ! in_array( $finding['update']['state'], array( 'covered', 'not_offered' ), true ) ) {
				$update = $finding['update'];
				break;
			}
		}

		// Another administrator's waiting update: this click takes it over,
		// keeping its backup (`Brawnbase_Plugin_Update::take_over()`).
		if ( null !== $update && 'awaiting_starter' === $update['state'] ) {
			if ( Brawnbase_Plugin_Update::take_over( $plugin_file ) ) {
				self::redirect_with_notice( __( 'The update now runs from this tab. Keep it open: WordPress updates the plugin here once the backup is safe.', 'brawnbase' ), 'security' );
			}

			self::redirect_with_notice( __( 'This plugin’s update has already begun in another administrator’s tab. Its row shows how it ends.', 'brawnbase' ), 'security' );
		}

		if ( null !== $update && in_array( $update['state'], array( 'backing_up', 'updating' ), true ) ) {
			self::redirect_with_notice( __( 'This plugin’s update is already waiting for its backup. Keep this tab open.', 'brawnbase' ), 'security' );
		}

		if ( null === $update || ! in_array( $update['state'], array( 'offer', 'backup_failed', 'update_failed' ), true ) ) {
			self::redirect_with_error( __( 'This plugin’s update is no longer offered here, so nothing was backed up or updated. Its row says why.', 'brawnbase' ), 'security' );
		}

		$backup_id = Brawnbase_Plugin_Update::running_backup_id( $status );

		// `105.9cm3`: asked for even while a backup runs, so the cloud
		// photographs the site's page before the update. A run already going
		// answers 409 and starts nothing; the update waits for it.
		$started = self::start_backup( true );

		if ( 'started' === $started['outcome'] && '' !== $started['backup_id'] ) {
			$backup_id = $started['backup_id'];
		}

		if ( null === $backup_id ) {
			if ( 'paused' === $started['outcome'] ) {
				self::redirect_with_error( __( 'Nothing was backed up or updated because this site is paused.', 'brawnbase' ), 'security' );
			}

			if ( 'refused' === $started['outcome'] ) {
				/* translators: %s: why the backup did not start. */
				self::redirect_with_error( sprintf( __( 'Nothing was updated. %s', 'brawnbase' ), $started['message'] ), 'security' );
			}

			$backup_id = $started['backup_id'];

			// A run started elsewhere since the status read: wait for that one.
			if ( '' === $backup_id ) {
				$status    = Brawnbase_Cloud_Client::status();
				$backup_id = is_wp_error( $status ) ? null : Brawnbase_Plugin_Update::running_backup_id( $status );
			}
		}

		if ( null === $backup_id || '' === $backup_id || ! Brawnbase_Plugin_Update::start( $plugin_file, $update['from_version'], $update['target_version'], $backup_id ) ) {
			self::redirect_with_error( __( 'The update could not be set to wait for the backup, so nothing will be updated. Try again in a minute.', 'brawnbase' ), 'security' );
		}

		self::redirect_with_notice( __( 'Backing up first. Keep this tab open: WordPress updates the plugin here once the backup is safe.', 'brawnbase' ), 'security' );
	}

	/**
	 * `wp_ajax_brawnbase_update_plugin` handler (`105.9cm`, D2–D3): the
	 * update step, sent by the Security tab its administrator keeps open
	 * once the backup their click started has landed. Never sent by the
	 * cloud, and it updates nothing without that click's pending update and
	 * its completed backup ({@see Brawnbase_Plugin_Update_Run::run()}).
	 */
	public static function ajax_update_plugin(): void {
		check_ajax_referer( self::PLUGIN_UPDATE_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'brawnbase' ) ), 403 );
		}

		self::require_multisite_guard();

		if ( Brawnbase_Multisite_Guard::applies() ) {
			wp_send_json_error( array( 'message' => Brawnbase_Multisite_Guard::message() ), 403 );
		}

		$plugin_file = isset( $_POST['plugin'] ) ? plugin_basename( sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) ) : '';

		if ( '' === $plugin_file || 0 !== validate_file( $plugin_file ) ) {
			wp_send_json_error( array( 'message' => __( 'No plugin was named.', 'brawnbase' ) ), 400 );
		}

		$status = Brawnbase_Cloud_Client::status();

		require_once __DIR__ . '/class-brawnbase-plugin-update.php';

		$pending = Brawnbase_Plugin_Update::pending( $plugin_file );

		// The page may list every run (*Show all*) where the short history
		// left this one out: read it the way that page did.
		if ( ! is_wp_error( $status ) && null !== $pending && null === Brawnbase_Plugin_Update::run( $status, $pending['backup_id'] ) ) {
			$status = Brawnbase_Cloud_Client::status( true );
		}

		if ( is_wp_error( $status ) ) {
			wp_send_json_error( array( 'message' => $status->get_error_message() ), 502 );
		}

		require_once __DIR__ . '/class-brawnbase-plugin-update-run.php';

		wp_send_json_success( Brawnbase_Plugin_Update_Run::run( $plugin_file, $status ) );
	}

	/**
	 * Checks in now (`plans/phase_105.md` `105.9ci`): tells the cloud whether
	 * this site captures its files and database, so a run waits for them
	 * (`SiteBackupRunCloser`), and applies what it answers. Connecting and
	 * Back up now check in first (`105.9p`). Best-effort: a failure is logged,
	 * and the tick checks in again.
	 */
	private static function check_in_now(): void {
		require_once __DIR__ . '/class-brawnbase-check-in.php';
		Brawnbase_Check_In::send_or_log();
	}

	/**
	 * Forgets the last check-in's answer, which belonged to the credential
	 * before.
	 */
	private static function forget_check_in(): void {
		require_once __DIR__ . '/class-brawnbase-check-in.php';
		Brawnbase_Check_In::forget();
	}

	/**
	 * Whether the cloud refused Back up now because a run of this site is
	 * already running (`WpSiteBackupNowController`'s 409, `105.9p`).
	 *
	 * @param WP_Error $error The refusal.
	 */
	private static function is_already_running( WP_Error $error ): bool {
		$data = $error->get_error_data();

		return is_array( $data ) && 409 === (int) ( $data['status'] ?? 0 );
	}

	/**
	 * `admin_post_brawnbase_full_site_restore` handler (Phase 12 session
	 * 12.6): starts a full-site restore/host-migration for the backup id
	 * posted from either of the Backup screen's two forms — "Restore full
	 * site" (this site's own backup) or "Migrate from another site" (a
	 * different, already-connected site's backup id typed in by the admin).
	 *
	 * **Deliberately ONE handler for both**, matching
	 * `Modules\SiteBackup\Services\FullSiteRestoreAccessResolver`'s own
	 * design: whether this is a restore-in-place or a host migration is
	 * decided CLOUD-SIDE, purely from whether `$backup_id` belongs to this
	 * site or a different one — the plugin never declares which, and so
	 * cannot get it wrong.
	 */
	public static function handle_full_site_restore(): void {
		check_admin_referer( 'brawnbase_full_site_restore' );
		self::authorize();
		self::refuse_on_a_network();

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( '' === $backup_id ) {
			self::redirect_with_error( __( 'Missing backup id.', 'brawnbase' ) );
		}

		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-orchestrator.php';

		// `docs/adr/0098` d1: chosen here, by the user this request
		// authorized, and recorded in the run's own state.
		$keep_activity = isset( $_POST['restore_mode'] ) && 'keep' === sanitize_key( wp_unslash( $_POST['restore_mode'] ) );

		// `plans/phase_112.md` `112.1`: the kept-path rules the confirmation
		// showed (audit F11), and whether the administrator ticked the
		// confirmation for an archive this site has no record of (audit F5).
		$kept_rules_hash   = isset( $_POST['kept_rules'] ) ? sanitize_key( wp_unslash( $_POST['kept_rules'] ) ) : '';
		$accept_unverified = isset( $_POST['accept_unverified'] ) && '1' === sanitize_key( wp_unslash( $_POST['accept_unverified'] ) );

		// `plans/phase_105.md` `105.10`, R1: the address the confirmation said
		// the backup is moved from, which the restore must still be.
		$confirmed_source = isset( $_POST['confirmed_source'] ) ? esc_url_raw( wp_unslash( $_POST['confirmed_source'] ) ) : null;

		// `105.10`'s security pass, F1: whether the page the tick was given on
		// said this site has no record of the archive. A page without the
		// field said nothing of the kind.
		$confirmed_unverified = isset( $_POST['confirmed_unverified'] ) && '1' === sanitize_key( wp_unslash( $_POST['confirmed_unverified'] ) );

		if ( '' === $kept_rules_hash ) {
			self::redirect_with_error( __( 'This page is out of date. Reload it and start the restore again. Nothing on this site was changed.', 'brawnbase' ) );
		}

		$result = Brawnbase_Restore_Orchestrator::start( $backup_id, $keep_activity, $accept_unverified, $kept_rules_hash, '' === $confirmed_source ? null : $confirmed_source, $confirmed_unverified );

		if ( is_wp_error( $result ) && 'brawnbase_restore_unverified' === $result->get_error_code() ) {
			$data = $result->get_error_data();

			set_transient(
				self::unverified_restore_key(),
				array(
					'backup_id'     => $backup_id,
					'keep_activity' => $keep_activity,
					'source'        => is_array( $data ) && is_string( $data['source'] ?? null ) ? $data['source'] : '',
					'migration'     => is_array( $data ) && ! empty( $data['migration'] ),
					'verified'      => is_array( $data ) && ! empty( $data['verified'] ),
					'target'        => is_array( $data ) && is_string( $data['target'] ?? null ) ? $data['target'] : '',
					'captured_at'   => is_array( $data ) && is_string( $data['captured_at'] ?? null ) ? $data['captured_at'] : null,
				),
				self::UNVERIFIED_RESTORE_TTL_SECONDS
			);

			wp_safe_redirect( self::page_url() );
			exit;
		}

		// The confirmation this tick was given on is out of date: dropped, so
		// the next click asks the cloud again and shows the one that now
		// applies, never the same box, which would be refused again.
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'brawnbase_restore_answer_changed', 'brawnbase_restore_address_changed' ), true ) ) {
			delete_transient( self::unverified_restore_key() );
		}

		if ( is_wp_error( $result ) ) {
			self::redirect_with_error( $result->get_error_message() );
		}

		delete_transient( self::unverified_restore_key() );

		// `105.9q`: the first tick runs at the end of this request.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-work-runner.php';
		Brawnbase_Work_Runner::defer( array( 'Brawnbase_Restore_Cron', 'run' ), static fn () => Brawnbase_Work_Runner::make_due_now( Brawnbase_Restore_Cron::HOOK ) );

		self::redirect_with_notice( __( 'Full-site restore started. It continues in the background, and this page follows it.', 'brawnbase' ) );
	}

	/**
	 * The current user's pending confirmation of an unverified archive
	 * ({@see self::handle_full_site_restore()}).
	 */
	private static function unverified_restore_key(): string {
		return 'brawnbase_unverified_restore_' . get_current_user_id();
	}

	/**
	 * The confirmation an archive this site has no record of needs before it
	 * is restored (`plans/phase_112.md` `112.1`, audit F5), or null when none
	 * is waiting: it says the archive was not verified by this site, names
	 * where it came from and when it was taken, and has a checkbox nobody has
	 * ticked yet. Never refused, never applied silently. A restore that moves
	 * the site's address needs it too, even for a backup this site recorded
	 * (`plans/phase_105.md` `105.10`, R1): it then names the address the
	 * backup is moved from and this site's own, and the form carries the
	 * former back for the restore to pin.
	 *
	 * @return array{backup_id: string, keep_activity: bool, migration: bool, verified: bool, source_address: string, target: string, source: string, captured_label: string, nonce_field: string}|null
	 */
	private static function unverified_restore_view_model(): ?array {
		$pending = get_transient( self::unverified_restore_key() );

		if ( ! is_array( $pending ) || ! is_string( $pending['backup_id'] ?? null ) ) {
			return null;
		}

		$captured = is_string( $pending['captured_at'] ?? null ) ? strtotime( $pending['captured_at'] ) : false;
		$source   = (string) ( $pending['source'] ?? '' );

		return array(
			'backup_id'      => $pending['backup_id'],
			'keep_activity'  => ! empty( $pending['keep_activity'] ),
			'migration'      => ! empty( $pending['migration'] ),
			'verified'       => ! empty( $pending['verified'] ),
			'source_address' => empty( $pending['migration'] ) ? '' : $source,
			'target'         => (string) ( $pending['target'] ?? '' ),
			'source'         => empty( $pending['migration'] )
				/* translators: %s: this site's address. */
				? sprintf( __( 'This site (%s)', 'brawnbase' ), $source )
				: $source,
			'captured_label' => false === $captured
				? __( 'Unknown', 'brawnbase' )
				: (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $captured ),
			'nonce_field'    => self::nonce_field_markup( 'brawnbase_full_site_restore' ),
		);
	}

	/**
	 * What a full-site restore started now would keep from the live site, for
	 * every restore confirmation to show, and the hash of its rules for the
	 * form to carry (`plans/phase_112.md` `112.1`, audit F11). It names the
	 * paths on this site the rules keep, one each, not the rules: most name
	 * folders other plugins make, which a site without them does not have
	 * (`112.7e`). A rule no single read can resolve is shown as written,
	 * after them. The hash stays the rules', so a change to any of them
	 * still stops a restore this page started; a kept path that appears or
	 * goes does not, since the rules keep it either way
	 * ({@see Brawnbase_Restore_Orchestrator::kept_rules_hash()}). `words`
	 * holds the same as plain lines, for the browser's own confirmation
	 * where `<dialog>` is missing.
	 *
	 * @return array{lead: string, paths: list<string>, patterns: string, words: string, hash: string}
	 */
	private static function restore_kept_rules(): array {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-exclusions.php';
		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-orchestrator.php';

		$rules = Brawnbase_Archive_Exclusions::active_rules();
		$kept  = Brawnbase_Archive_Exclusions::kept_on_site( $rules );

		$matching = implode( ', ', $kept['patterns'] );
		$patterns = '';

		if ( array() !== $kept['paths'] ) {
			$lead = __( 'Kept as they are on this site, because backups leave them out:', 'brawnbase' );

			if ( '' !== $matching ) {
				/* translators: %s: a comma-separated list of path patterns, such as wp-content/*.log. */
				$patterns = sprintf( __( 'Also kept: anything on this site matching %s.', 'brawnbase' ), $matching );
			}
		} elseif ( '' !== $matching ) {
			/* translators: %s: a comma-separated list of path patterns, such as wp-content/*.log. */
			$lead = sprintf( __( 'Kept as they are on this site, because backups leave them out: anything matching %s.', 'brawnbase' ), $matching );
		} else {
			$lead = __( 'Nothing on this site is kept as it is: every file comes from the backup.', 'brawnbase' );
		}

		return array(
			'lead'     => $lead,
			'paths'    => $kept['paths'],
			'patterns' => $patterns,
			'words'    => implode( "\n", array_merge( array( $lead ), $kept['paths'], '' === $patterns ? array() : array( $patterns ) ) ),
			'hash'     => Brawnbase_Restore_Orchestrator::kept_rules_hash( $rules ),
		);
	}

	/**
	 * `admin_post_brawnbase_download_report` handler: streams a
	 * backup's portability report straight through to the browser.
	 */
	public static function handle_download_report(): void {
		check_admin_referer( 'brawnbase_download_report' );
		self::authorize();

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( '' === $backup_id ) {
			self::redirect_with_error( __( 'Missing backup id.', 'brawnbase' ) );
		}

		$result = Brawnbase_Cloud_Client::download_report( $backup_id );

		if ( is_wp_error( $result ) ) {
			self::redirect_with_error( $result->get_error_message() );
		}

		$report = self::report_document( $result['body'] );

		if ( null === $report ) {
			self::redirect_with_error( __( 'The backup report could not be read. Please try again.', 'brawnbase' ) );
		}

		nocache_headers();
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $result['filename'] ) . '"' );
		wp_send_json( $report, null, JSON_PRETTY_PRINT );
	}

	/**
	 * The portability report the cloud sent, decoded, or null when it is not
	 * a JSON object. The download writes it again with `wp_send_json()` rather
	 * than echoing the body as received (`plans/phase_12.md` `12.11`'s
	 * security pass), so what reaches the browser is JSON whatever the cloud
	 * sent. Objects stay objects, so `{}` is never turned into `[]`, and the
	 * cloud's pretty-printed encoding (`WpSitePortabilityReportController`)
	 * comes out byte for byte: the cloud encodes with PHP's own `json_encode()`,
	 * so every integer it sends fits `PHP_INT_MAX`, every float round-trips at
	 * `serialize_precision` -1, and nothing it writes nests past the 512 levels
	 * either side allows.
	 *
	 * @param string $body The cloud's response body.
	 */
	public static function report_document( string $body ): ?object {
		$report = json_decode( $body );

		return is_object( $report ) ? $report : null;
	}

	/**
	 * `wp_ajax_brawnbase_backup_report`: what one backup captured, for the
	 * history's details panel (`plans/phase_113.md` `113.1`), read from the
	 * same cloud report the *Download report* action saves, once when the
	 * panel opens. Only the counts and the notes reach the browser, each a
	 * label and a number or a sentence; the site's credential never does.
	 */
	public static function ajax_backup_report(): void {
		check_ajax_referer( self::REPORT_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		$backup_id = isset( $_GET['backup_id'] ) ? sanitize_text_field( wp_unslash( $_GET['backup_id'] ) ) : '';

		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/', $backup_id ) ) {
			wp_send_json_error( null, 400 );
		}

		$summary = Brawnbase_Cloud_Client::report_summary( $backup_id );

		if ( is_array( $summary ) && is_array( $summary['stats'] ?? null ) && is_array( $summary['gaps'] ?? null ) ) {
			wp_send_json_success( self::summary_for_panel( $summary ) );
		}

		// A cloud older than the summary sends the report alone.
		$result = Brawnbase_Cloud_Client::download_report( $backup_id );
		$report = is_wp_error( $result ) ? null : json_decode( $result['body'], true );

		if ( ! is_array( $report ) ) {
			wp_send_json_error( null, 502 );
		}

		wp_send_json_success( self::report_summary( $report ) );
	}

	/**
	 * The cloud's summary of one backup (`Brawnbase_Cloud_Client::report_summary()`)
	 * in the details panel's shape, each field checked, as the cloud is
	 * semi-trusted.
	 *
	 * @param array<string, mixed> $summary The cloud's summary, decoded.
	 * @return array{counts: list<array{label: string, count: int}>, notes: list<array{label: string, reason: string, notCaptured: bool}>}
	 */
	public static function summary_for_panel( array $summary ): array {
		$counts = array();
		$notes  = array();

		foreach ( is_array( $summary['stats'] ?? null ) ? $summary['stats'] : array() as $stat ) {
			if ( is_array( $stat ) && is_string( $stat['label'] ?? null ) && is_int( $stat['count'] ?? null ) ) {
				$counts[] = array(
					'label' => $stat['label'],
					'count' => $stat['count'],
				);
			}
		}

		foreach ( is_array( $summary['gaps'] ?? null ) ? $summary['gaps'] : array() as $gap ) {
			if ( is_array( $gap ) && is_string( $gap['subject'] ?? null ) && is_string( $gap['reason'] ?? null ) ) {
				$notes[] = array(
					'label'       => $gap['subject'],
					'reason'      => $gap['reason'],
					// Absent means left out, as the card reads it.
					'notCaptured' => false !== ( $gap['notCaptured'] ?? true ),
				);
			}
		}

		return array(
			'counts' => $counts,
			'notes'  => $notes,
		);
	}

	/**
	 * A portability report as the details panel draws it, from a cloud
	 * older than the summary (`summary_for_panel()`): each captured type with
	 * its count, under the site's own label, and each note. That cloud's
	 * own labels for a type are not in the report, so two types WordPress
	 * labels alike can read alike here until the cloud is updated.
	 *
	 * @param array<string, mixed> $report The cloud's report, decoded.
	 * @return array{counts: list<array{label: string, count: int}>, notes: list<array{label: string, reason: string, notCaptured: bool}>}
	 */
	public static function report_summary( array $report ): array {
		$counts = is_array( $report['capturedCounts'] ?? null ) ? $report['capturedCounts'] : array();
		$labels = is_array( $report['capturedLabels'] ?? null ) ? $report['capturedLabels'] : array();
		$rows   = array();

		foreach ( $counts as $subject => $count ) {
			if ( ! is_int( $count ) ) {
				continue;
			}

			$label  = is_string( $labels[ $subject ] ?? null ) ? $labels[ $subject ] : ucfirst( str_replace( array( '-', '_' ), ' ', (string) $subject ) );
			$rows[] = array(
				'label' => $label,
				'count' => $count,
			);
		}

		$notes = array();

		foreach ( is_array( $report['notes'] ?? null ) ? $report['notes'] : array() as $note ) {
			if ( ! is_array( $note ) || ! is_string( $note['reason'] ?? null ) || 'captured' === ( $note['status'] ?? null ) ) {
				continue;
			}

			$notes[] = array(
				'label'       => is_string( $note['label'] ?? null ) ? $note['label'] : ( is_string( $note['subject'] ?? null ) ? $note['subject'] : '' ),
				'reason'      => $note['reason'],
				'notCaptured' => 'not_captured' === ( $note['status'] ?? null ),
			);
		}

		return array(
			'counts' => $rows,
			'notes'  => $notes,
		);
	}

	/**
	 * `admin_post_brawnbase_remove_leftover_copy`: queues the deletion of a
	 * copy a restore left (`plans/phase_113.md` `113.1`, Vote 35 V7), for an
	 * administrator, after the page's confirmation, and never while a restore
	 * runs. The request names the copy by its key, so it can only reach a
	 * folder the screen listed.
	 */
	public static function handle_remove_leftover_copy(): void {
		check_admin_referer( 'brawnbase_remove_leftover_copy' );
		self::authorize();

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-site-health.php';

		if ( self::restore_in_progress() ) {
			self::redirect_with_error( __( 'A restore is running. Delete the copy once it has finished.', 'brawnbase' ), 'backup' );
		}

		$key    = isset( $_POST['copy'] ) ? sanitize_key( wp_unslash( $_POST['copy'] ) ) : '';
		$queued = Brawnbase_Restore_Site_Health::queue_removal( $key );

		if ( is_wp_error( $queued ) ) {
			self::redirect_with_error( $queued->get_error_message(), 'backup' );
		}

		self::redirect_with_notice( __( 'Deleting the copy. It disappears from this page once it is gone.', 'brawnbase' ), 'backup' );
	}

	/**
	 * `wp_ajax_brawnbase_update_pictures` handler (`plans/phase_105.md`
	 * `105.9cm3`): the pictures of the updates the Security tab still waits
	 * on, drawn again, so a row follows a picture being taken without the page
	 * reloading (`admin.js`). One read of the security report, which the
	 * cloud answers with the links already signed; read only, and for an
	 * administrator. Only updates the report lists are drawn, so the report
	 * bounds the work, and a request naming none reads nothing.
	 */
	public static function ajax_update_pictures(): void {
		check_ajax_referer( self::POLL_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'brawnbase' ) ), 403 );
		}

		$asked = isset( $_POST['report_ids'] ) && is_array( $_POST['report_ids'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['report_ids'] ) ) : array();
		$asked = array_values( array_unique( array_filter( $asked, 'wp_is_uuid' ) ) );

		if ( array() === $asked ) {
			wp_send_json_success( array( 'pictures' => array() ) );
		}

		$security = Brawnbase_Cloud_Client::security_status();

		if ( is_wp_error( $security ) ) {
			$data = $security->get_error_data();
			wp_send_json_error( array( 'message' => $security->get_error_message() ), is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502 );
		}

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-plugin-update.php';

		$pictures = Brawnbase_Plugin_Update::pictures( $security );
		$html     = array();

		foreach ( $asked as $report_id ) {
			if ( ! isset( $pictures[ $report_id ] ) ) {
				continue;
			}

			ob_start();
			self::render_template(
				'partial-update-pictures',
				array(
					'report_id' => $report_id,
					'pictures'  => $pictures[ $report_id ],
				)
			);
			$html[ $report_id ] = (string) ob_get_clean();
		}

		wp_send_json_success( array( 'pictures' => $html ) );
	}

	/**
	 * `wp_ajax_brawnbase_poll_status` handler: a re-check of whether the most
	 * recent backup is still running, polled by `assets/js/admin.js` while the
	 * hero shows a run in progress. Never exposes anything beyond that one
	 * boolean and the card's steps — the full status payload (storage
	 * figures, tier detail, history) stays server-side.
	 *
	 * **It is what moves a full-site restore while the administrator watches**
	 * (`plans/phase_112.md` `112.1`, audit F3): each poll from their open page
	 * runs one restore tick after its answer has gone, as UpdraftPlus's restore
	 * page does. The cloud's signed request never moves a restore
	 * (`Brawnbase_Rest_Controller::post_work_advance()`), so this nonce- and
	 * `manage_options`-checked request and WP-Cron are the only things that
	 * do.
	 */
	public static function ajax_poll_status(): void {
		check_ajax_referer( self::POLL_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'brawnbase' ) ), 403 );
		}

		self::drive_restore_from_this_request();

		$status = Brawnbase_Cloud_Client::status();

		if ( is_wp_error( $status ) ) {
			$data         = $status->get_error_data();
			$error_status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502;
			wp_send_json_error( array( 'message' => $status->get_error_message() ), $error_status );
		}

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';

		// A full-site restore's card polls as a running backup's does
		// (`105.9p`), and the page reloads onto its result card when it ends.
		$running  = 'running' === self::hero_state( $status ) || self::restore_in_progress();
		$progress = self::work_progress( $status );
		$html     = '';

		// `105.9q`: the card's steps drawn again, so the page follows the work
		// without reloading until it ends.
		if ( $running && null !== $progress ) {
			ob_start();
			self::render_template( 'partial-work-progress', $progress );
			$html = (string) ob_get_clean();
		}

		wp_send_json_success(
			array(
				'running'  => $running,
				'progress' => $html,
			)
		);
	}

	/**
	 * Runs one full-site restore tick after this administrator's request has
	 * been answered, when a restore is in progress or its window's close is
	 * still to send ({@see self::ajax_poll_status()}). Where the server cannot
	 * end a response early, the tick's WP-Cron event is made due now instead,
	 * so the page never waits on it. Its caller has checked the nonce and
	 * `manage_options`.
	 */
	private static function drive_restore_from_this_request(): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-window.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-work-runner.php';

		if ( 'restore' !== Brawnbase_Work_Runner::pending_work() ) {
			return;
		}

		Brawnbase_Work_Runner::defer(
			array( 'Brawnbase_Restore_Cron', 'run' ),
			static fn () => Brawnbase_Work_Runner::make_due_now( Brawnbase_Restore_Cron::HOOK )
		);
	}

	/**
	 * `heartbeat_received` filter: answers the Backup screen's question whether
	 * a backup or restore is now working on this site (`plans/phase_105.md`
	 * `105.9q`, `initWorkListener()` in `admin.js`). Read from local state
	 * alone, so a Heartbeat never calls the cloud; only for someone who could
	 * see the Backup screen.
	 *
	 * @param mixed $response The Heartbeat response so far.
	 * @param mixed $data     What the page sent.
	 * @return mixed The response, with `brawnbase_work` when it was asked for.
	 */
	public static function heartbeat_received( $response, $data ) {
		if ( ! is_array( $response ) || ! is_array( $data ) || empty( $data['brawnbase_work'] ) || ! current_user_can( 'manage_options' ) ) {
			return $response;
		}

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';

		// A backup or restore this site is working on, and only that: a window
		// close still waiting to land is no work a card would show.
		$response['brawnbase_work'] = null !== Brawnbase_Restore_Run_State::get()
			? 'restore'
			: ( null !== Brawnbase_Archive_Run_State::get() ? 'backup' : 'idle' );

		return $response;
	}

	/**
	 * Why hotlink protection cannot change now, or null when it can: only where
	 * the card draws its switch unlocked. A paused site's switch is locked, and
	 * so is a CDN stopped by a takedown, which the cloud's current answer says
	 * (`Brawnbase_Image_Cdn_Card`, `plans/phase_74.md` `74.3k`);
	 * `Brawnbase_Image_Cdn::switch_hotlink()` refuses a site that is off here.
	 *
	 * @param bool $paused Whether this site is paused.
	 */
	public static function hotlink_refusal( bool $paused ): ?WP_Error {
		if ( $paused ) {
			return new WP_Error( 'brawnbase_image_cdn_paused', __( 'Hotlink protection can’t change while this site is paused.', 'brawnbase' ) );
		}

		$current = Brawnbase_Image_Cdn::refresh();

		if ( is_array( $current ) && 'takedown' === ( $current['disabled_reason'] ?? null ) ) {
			return new WP_Error( 'brawnbase_image_cdn_stopped', __( 'Hotlink protection can’t change while the Image CDN is stopped on this site.', 'brawnbase' ) );
		}

		return null;
	}

	/**
	 * `wp_ajax_brawnbase_image_cdn` handler: the card's switch and its retry.
	 * Answers with the card drawn again, so every state comes from one template.
	 * Nothing here spends: the switch serves images, and a plan's limits and
	 * its billing stay the cloud's (`docs/adr/0083` Amendment 4, ruling 3).
	 */
	public static function ajax_image_cdn(): void {
		check_ajax_referer( self::IMAGE_CDN_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'brawnbase' ) ), 403 );
		}

		$action = isset( $_POST['cdn_action'] ) ? sanitize_key( wp_unslash( $_POST['cdn_action'] ) ) : '';
		$paused = Brawnbase_Containment::paused_view_model();
		$error  = '';

		if ( 'on' === $action ) {
			$result = Brawnbase_Image_Cdn::turn_on();
		} elseif ( 'off' === $action ) {
			$result = Brawnbase_Image_Cdn::turn_off();
		} elseif ( 'hotlink_on' === $action || 'hotlink_off' === $action ) {
			$result = self::hotlink_refusal( null !== $paused ) ?? Brawnbase_Image_Cdn::switch_hotlink( 'hotlink_on' === $action );
		} else {
			$result = Brawnbase_Image_Cdn::refresh();
		}

		if ( 'retry' !== $action && is_wp_error( $result ) ) {
			$error  = $result->get_error_message();
			$result = Brawnbase_Image_Cdn::refresh();
		}

		ob_start();
		self::render_template( 'partial-image-cdn', self::image_cdn_view_model( $result, $paused, $error ) );

		wp_send_json_success(
			array(
				'html'  => (string) ob_get_clean(),
				'badge' => Brawnbase_Image_Cdn_Card::badge( $result, null !== $paused ),
			)
		);
	}

	/**
	 * The Asset Library tab's own parts (`plans/phase_113.md` `113.2`): where
	 * the library is, and the storage it shares with backups, read from the
	 * status read the page already made (the rail's pool says the same).
	 *
	 * @param array<string, mixed> $status The combined status payload from Brawnbase_Cloud_Client::status().
	 * @return array{url: string, pool: string}
	 */
	private static function asset_library_view_model( array $status ): array {
		$storage = is_array( $status['storage'] ?? null ) ? $status['storage'] : null;
		$cap     = $storage['capBytes'] ?? null;

		// A zero allowance is a denied or misconfigured state
		// (`UsageApi::effectiveCap()`), never a figure to quote: the Backup
		// screen offers *Add storage* for it (`storage_billing_label()`).
		if ( null === $storage || ( is_int( $cap ) && $cap <= 0 ) ) {
			$pool = '';
		} elseif ( is_int( $cap ) ) {
			$pool = sprintf(
				/* translators: %s: the account's storage, e.g. "25 GB". */
				__( 'Shares the %s pool with backups', 'brawnbase' ),
				Brawnbase_Byte_Size::label( $cap )
			);
		} else {
			$pool = __( 'Shares your storage with backups', 'brawnbase' );
		}

		return array(
			'url'  => self::dashboard_url( self::ASSET_LIBRARY_PATH ),
			'pool' => $pool,
		);
	}

	/**
	 * The card's view model: the cloud's answer, and what only this site knows.
	 *
	 * @param array<string, mixed>|WP_Error $cloud  The cloud's answer.
	 * @param array<string, mixed>|null     $paused `Brawnbase_Containment::paused_view_model()`.
	 * @param string                        $error  What just went wrong, if anything.
	 * @return array<string, mixed>
	 */
	private static function image_cdn_view_model( $cloud, ?array $paused, string $error = '' ): array {
		$images = 0;

		foreach ( (array) wp_count_attachments( 'image' ) as $mime => $count ) {
			if ( 'trash' !== $mime && is_numeric( $count ) ) {
				$images += (int) $count;
			}
		}

		$review_url = $paused['review_url'] ?? null;

		return Brawnbase_Image_Cdn_Card::view_model(
			$cloud,
			array(
				'on'          => Brawnbase_Image_Cdn::is_on(),
				'paused_url'  => null === $paused ? null : ( is_string( $review_url ) && '' !== $review_url ? $review_url : self::site_backup_url( '/site-security' ) ),
				'images'      => $images,
				'sizes'       => $images * ( count( wp_get_registered_image_subsizes() ) + 1 ),
				'billing_url' => self::dashboard_url( '/billing' ),
				'traffic_url' => self::dashboard_url( self::IMAGE_TRAFFIC_PATH ),
				'plans_url'   => self::plans_url(),
				'error'       => $error,
			)
		);
	}

	// --- Settings API sanitize callbacks --------------------------------

	/**
	 * Sanitizes `OPTION_EXCLUSION_RULES`: plain strings, trimmed, length- and
	 * count-bounded, empties dropped, and each one inside `wp-content/`
	 * ({@see self::is_inside_wp_content()}).
	 *
	 * @param mixed $value The raw `$_POST` value for this option.
	 * @return list<string>
	 */
	public static function sanitize_exclusion_rules( $value ): array {
		// Refuse the write outright once Brawnbase owns this key
		// (`docs/adr/0024` decision 3) by returning what is already stored, so
		// `options.php` writes the existing value back rather than the posted
		// one. The template renders no input in that state, so reaching here
		// means a hand-crafted POST — which is exactly the case worth
		// refusing rather than assuming cannot happen.
		if ( Brawnbase_Settings_Sync::is_cloud_owned( Brawnbase_Settings_Sync::KEY_EXCLUSION_RULES ) ) {
			return self::local_exclusion_rules_option();
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$rules = array();

		foreach ( $value as $rule ) {
			if ( ! is_string( $rule ) ) {
				continue;
			}

			$rule = substr( sanitize_text_field( $rule ), 0, self::MAX_EXCLUSION_RULE_LENGTH );

			if ( '' === $rule || ! self::is_inside_wp_content( $rule ) ) {
				continue;
			}

			$rules[] = $rule;

			if ( count( $rules ) >= self::MAX_LIST_OPTION_ENTRIES ) {
				break;
			}
		}

		return array_values( array_unique( $rules ) );
	}

	/**
	 * Sanitizes `OPTION_CAPTURE_COMPONENTS`: a fixed set of known keys,
	 * cast to booleans from the submitted checkbox array — never trusts
	 * an arbitrary submitted key.
	 *
	 * @param mixed $value The raw `$_POST` value for this option.
	 * @return array<string, bool>
	 */
	public static function sanitize_capture_components( $value ): array {
		// Same refusal as sanitize_exclusion_rules() above — see its comment.
		if ( Brawnbase_Settings_Sync::is_cloud_owned( Brawnbase_Settings_Sync::KEY_CAPTURE_COMPONENTS ) ) {
			return self::local_capture_components_option();
		}

		$selected = is_array( $value ) ? $value : array();
		$result   = array();

		foreach ( self::CAPTURE_COMPONENT_KEYS as $key ) {
			$result[ $key ] = in_array( $key, $selected, true );
		}

		return $result;
	}

	/**
	 * Sanitizes `OPTION_NOTIFICATION_RECIPIENTS`: valid emails only,
	 * deduped, count-bounded — falls back to the site admin email if every
	 * submitted address was invalid or the list was emptied entirely, since
	 * a failed backup with nowhere to alert is a silent failure mode.
	 *
	 * @param mixed $value The raw `$_POST` value for this option.
	 * @return list<string>
	 */
	public static function sanitize_notification_recipients( $value ): array {
		$emails = array();

		if ( is_array( $value ) ) {
			foreach ( $value as $email ) {
				if ( ! is_string( $email ) ) {
					continue;
				}

				$email = sanitize_email( $email );

				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}

				$emails[] = $email;

				if ( count( $emails ) >= self::MAX_LIST_OPTION_ENTRIES ) {
					break;
				}
			}
		}

		$emails = array_values( array_unique( $emails ) );

		return array() === $emails ? array( get_option( 'admin_email' ) ) : $emails;
	}

	/**
	 * Sanitizes `OPTION_STORAGE_THRESHOLD`: one of the offered percentages,
	 * or {@see self::STORAGE_WARNING_OFF}. Anything else keeps the default.
	 *
	 * @param mixed $value The raw `$_POST` value for this option.
	 */
	public static function sanitize_storage_threshold( $value ): int {
		$value = is_numeric( $value ) ? (int) $value : null;

		return self::STORAGE_WARNING_OFF === $value || in_array( $value, self::STORAGE_THRESHOLD_OPTIONS, true )
			? $value
			: self::STORAGE_THRESHOLD_OPTIONS[0];
	}

	// --- small data helpers ----------------------------------------------

	/**
	 * Reads `OPTION_EXCLUSION_RULES`.
	 *
	 * Public (session `12.5b`): {@see Brawnbase_Archive_Walker} reads this
	 * same site-owned setting to decide what the full-site archiver skips —
	 * reusing this accessor rather than a second `get_option()` call keeps
	 * the option key and its default in exactly one place.
	 *
	 * @return list<string>
	 */
	public static function exclusion_rules_option(): array {
		$value = Brawnbase_Settings_Sync::cloud_value(
			Brawnbase_Settings_Sync::KEY_EXCLUSION_RULES,
			self::local_exclusion_rules_option()
		);

		return is_array( $value ) ? self::rules_inside_wp_content( $value ) : array();
	}

	/**
	 * The value stored in THIS site's own options table, ignoring the cloud.
	 *
	 * Two callers, both deliberate: `exclusion_rules_option()` above uses it as
	 * the fallback for a site that has never successfully synced (so an upgrade
	 * does not change what a site captures on its first tick), and
	 * `Brawnbase_Settings_Sync` reports it as observed state. Never read it to
	 * decide what to exclude — that is `exclusion_rules_option()`'s job, and it
	 * prefers the authoritative copy.
	 *
	 * Bounded as the rules in force are: a rule an earlier version stored
	 * outside `wp-content/` is one this build never applies, and the cloud
	 * refuses a report holding it (`SiteSettingsRegistry`'s `ExclusionRules`),
	 * which would refuse the whole settings push it travels in.
	 *
	 * @return list<string>
	 */
	public static function local_exclusion_rules_option(): array {
		$value = get_option( self::OPTION_EXCLUSION_RULES, array() );

		return is_array( $value ) ? self::rules_inside_wp_content( $value ) : array();
	}

	/**
	 * The strings of `$value` that {@see self::is_inside_wp_content()} keeps.
	 *
	 * @param array<mixed> $value A stored or cloud-sent list of rules.
	 * @return list<string>
	 */
	private static function rules_inside_wp_content( array $value ): array {
		return array_values(
			array_filter(
				$value,
				static fn ( $rule ): bool => is_string( $rule ) && self::is_inside_wp_content( $rule )
			)
		);
	}

	/**
	 * Whether an exclusion rule stays inside `wp-content/`, the only folder
	 * backups walk and restores replace (`plans/phase_105.md` `105.10`, L3).
	 *
	 * A rule is a path relative to `ABSPATH` that a restore keeps as it is on
	 * this site and whose existence its confirmation reads
	 * ({@see Brawnbase_Archive_Exclusions::kept_on_site()}), so one from the
	 * cloud is as hostile as any other field it sends: `../wp-config.php` or
	 * `/etc/passwd` would reach outside the folder, and `*`, `wp-content*`,
	 * `wp-content/` or `wp-content/*` would keep all of it. A rule must start
	 * `wp-content/` (a leading `/` fails that), hold no `..` anywhere, and
	 * name at least one character other than a wildcard before its first
	 * folder ends, the same test the cloud's
	 * `SiteSettingsRegistry::EXCLUSION_RULE_PATTERN` applies, so the dashboard
	 * never saves a rule this drops. A wildcard can still match widely, since
	 * `*` matches `/` too (`wp-content/*p*`): the restore's confirmation lists
	 * every such rule as written, and that is where the owner sees it.
	 *
	 * @param string $rule One exclusion rule.
	 */
	private static function is_inside_wp_content( string $rule ): bool {
		return 1 === preg_match( '#\Awp-content/[*?]*[^*?/]#', $rule ) && ! str_contains( $rule, '..' );
	}

	/**
	 * Reads `OPTION_CAPTURE_COMPONENTS`.
	 *
	 * Public (session `12.5b`) for the same reason as
	 * {@see self::exclusion_rules_option()} above — this is the exact
	 * preference `12.1b`'s own decision said "the archiver reads … once it
	 * exists."
	 *
	 * @return array<string, bool>
	 */
	public static function capture_components_option(): array {
		$value = Brawnbase_Settings_Sync::cloud_value(
			Brawnbase_Settings_Sync::KEY_CAPTURE_COMPONENTS,
			self::local_capture_components_option()
		);

		return is_array( $value ) ? self::known_components( $value ) : self::all_capture_components_enabled();
	}

	/**
	 * The value stored in THIS site's own options table, ignoring the cloud —
	 * the same two-caller split as `local_exclusion_rules_option()` above.
	 *
	 * @return array<string, bool>
	 */
	public static function local_capture_components_option(): array {
		$value = get_option( self::OPTION_CAPTURE_COMPONENTS, self::all_capture_components_enabled() );

		return is_array( $value ) ? self::known_components( $value ) : self::all_capture_components_enabled();
	}

	/**
	 * `$value` with only the keys this build can act on. A key the archiver
	 * has no switch for (a retired `comments` or `menus_widgets`, or one a
	 * newer cloud declares) would otherwise count towards "is anything
	 * enabled": a site with only *Comments* left on walked `wp-content`
	 * anyway, with every folder switch off.
	 *
	 * @param array<mixed> $value A stored or mirrored capture-components map.
	 * @return array<string, bool>
	 */
	private static function known_components( array $value ): array {
		$known = array();

		foreach ( self::CAPTURE_COMPONENT_KEYS as $key ) {
			if ( array_key_exists( $key, $value ) ) {
				$known[ $key ] = (bool) $value[ $key ];
			}
		}

		return $known;
	}

	/**
	 * The default `OPTION_CAPTURE_COMPONENTS` value: every component included.
	 *
	 * @return array<string, bool>
	 */
	private static function all_capture_components_enabled(): array {
		return array_fill_keys( self::CAPTURE_COMPONENT_KEYS, true );
	}

	/**
	 * The i18n label for each `CAPTURE_COMPONENT_KEYS` entry.
	 *
	 * @return array<string, string>
	 */
	private static function capture_component_labels(): array {
		return array(
			'plugins'  => __( 'Plugins', 'brawnbase' ),
			'themes'   => __( 'Themes', 'brawnbase' ),
			'uploads'  => __( 'Uploads', 'brawnbase' ),
			'database' => __( 'Database', 'brawnbase' ),
		);
	}

	/**
	 * Reads `OPTION_NOTIFICATION_RECIPIENTS`.
	 *
	 * @return list<string>
	 */
	public static function notification_recipients_option(): array {
		$value = get_option( self::OPTION_NOTIFICATION_RECIPIENTS, array( get_option( 'admin_email' ) ) );

		return is_array( $value ) && array() !== $value ? array_values( $value ) : array( get_option( 'admin_email' ) );
	}

	/**
	 * Reads `OPTION_STORAGE_THRESHOLD`.
	 *
	 * Extracted in session 12.8 — `settings_view_model()` read this inline via
	 * `get_option()` and `Brawnbase_Settings_Sync` now needs the same value to
	 * push it, and two `get_option()` calls with independently-written
	 * fallbacks is exactly how a default drifts.
	 */
	public static function storage_threshold_option(): int {
		$value = get_option( self::OPTION_STORAGE_THRESHOLD, self::STORAGE_THRESHOLD_OPTIONS[0] );

		// An empty string is *Don't warn* too: an earlier build saved it as
		// `null`, which the options table holds as ''.
		return '' === $value ? self::STORAGE_WARNING_OFF : self::sanitize_storage_threshold( $value );
	}

	/**
	 * Renders `settings_fields( 'brawnbase_settings' )` to a string, so the
	 * template can echo it inline rather than this class ever emitting
	 * markup outside a template's own escaping boundary.
	 */
	private static function settings_fields_markup(): string {
		ob_start();
		settings_fields( 'brawnbase_settings' );

		// `options.php` returns to the referer, and `settings_fields()` names
		// the address this page was loaded at: another tab's, when Settings was
		// opened from the rail without a reload. The later field wins, so a
		// save lands back here, beside its *Settings saved* message.
		printf(
			'<input type="hidden" name="_wp_http_referer" value="%s" />',
			esc_attr( add_query_arg( 'tab', 'settings', self::page_url() ) )
		);

		return (string) ob_get_clean();
	}

	/**
	 * Renders `wp_nonce_field( $action, '_wpnonce', true, false )` to a
	 * string — same reasoning as `settings_fields_markup()` above.
	 *
	 * @param string $action The nonce action.
	 */
	private static function nonce_field_markup( string $action ): string {
		return (string) wp_nonce_field( $action, '_wpnonce', true, false );
	}

	/**
	 * What a template lets through when it prints {@see self::nonce_field_markup()}
	 * or {@see self::settings_fields_markup()}: hidden inputs and nothing else,
	 * passed to `wp_kses()` where the markup is echoed, so the template escapes
	 * it as late as anything else it prints (`plans/phase_12.md` `12.11`'s
	 * security pass) and keeps WordPress's own fields byte for byte.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function hidden_fields_allowed_html(): array {
		return array(
			'input' => array(
				'type'  => true,
				'id'    => true,
				'name'  => true,
				'value' => true,
			),
		);
	}

	/**
	 * The tier matching `$status['wedgeTierKey']` out of `$status['wedgeTiers']`,
	 * or null if no tier matches. Originally consolidated after
	 * `/code-review high 203` flagged an identical lookup loop repeated
	 * across the pre-`12.2` flat page's own rendering methods; `12.2`'s
	 * `backup_view_model()`/`settings_view_model()` each still call this
	 * once rather than re-deriving it.
	 *
	 * @param array<string, mixed> $status The combined status payload from Brawnbase_Cloud_Client::status().
	 * @return array<string, mixed>|null
	 */
	private static function current_tier( array $status ): ?array {
		$tiers       = is_array( $status['wedgeTiers'] ?? null ) ? $status['wedgeTiers'] : array();
		$current_key = $status['wedgeTierKey'] ?? null;

		foreach ( $tiers as $tier ) {
			if ( is_array( $tier ) && ( $tier['key'] ?? null ) === $current_key ) {
				return $tier;
			}
		}

		return null;
	}

	/**
	 * Shared guard for every admin-post handler, called right after the
	 * handler's own `check_admin_referer()`: the current user is still
	 * allowed to act. Each handler checks its nonce itself, in its own scope
	 * and before it reads `$_POST`, where WordPress's checks look for it
	 * (`plans/phase_112.md` `112.1`, vote 6).
	 */
	private static function authorize(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'brawnbase' ), 403 );
		}
	}

	/**
	 * Redirects back with the multisite refusal on a network, before an action
	 * connects, backs up or restores anything (`plans/phase_94.md` `94.1`).
	 * After `authorize()`, so a forged request learns nothing it could not
	 * already see. The page it returns to draws the multisite screen.
	 */
	private static function refuse_on_a_network(): void {
		self::require_multisite_guard();

		if ( Brawnbase_Multisite_Guard::applies() ) {
			self::redirect_with_error( Brawnbase_Multisite_Guard::message() );
		}
	}

	/**
	 * Loads `Brawnbase_Multisite_Guard` where this class uses it, as every
	 * other guarded call site does, so the guard never depends on which
	 * request loaded this class. By this file's own folder rather than
	 * `BRAWNBASE_DIR`: the unit suite loads this class without the plugin's
	 * main file, and its tests each define that constant their own way.
	 */
	private static function require_multisite_guard(): void {
		require_once __DIR__ . '/class-brawnbase-multisite-guard.php';
	}

	/**
	 * Builds a fresh connection facade.
	 */
	private static function connection(): Connection {
		return new Connection( BRAWNBASE_API_BASE );
	}

	/**
	 * The Backup screen's storage action: *"Store more than 25 GB"* until the
	 * account is billed by usage, then *"Manage storage billing"*; *"Add
	 * storage"* for a zero allowance; empty for an uncapped account, which has
	 * nothing to raise.
	 *
	 * @param mixed $cap            The cloud's `capBytes`: an int, or null when uncapped.
	 * @param bool  $billed_by_usage The cloud's `billedByUsage`.
	 */
	private static function storage_billing_label( $cap, bool $billed_by_usage ): string {
		if ( ! is_int( $cap ) ) {
			return '';
		}

		if ( $billed_by_usage ) {
			return __( 'Manage storage billing', 'brawnbase' );
		}

		// A zero allowance is a denied or misconfigured state
		// (`UsageApi::effectiveCap()`), never a figure to quote.
		if ( $cap <= 0 ) {
			return __( 'Add storage', 'brawnbase' );
		}

		return sprintf(
			/* translators: %s: the account's storage allowance, e.g. "25 GB". */
			__( 'Store more than %s', 'brawnbase' ),
			Brawnbase_Byte_Size::label( $cap )
		);
	}

	/**
	 * How full the account's storage is, as a whole percentage capped at
	 * 100, or 0 with no cap.
	 *
	 * @param int   $used The bytes held.
	 * @param mixed $cap  The cap in bytes, or null for none.
	 */
	private static function storage_percent( int $used, $cap ): int {
		return is_int( $cap ) && $cap > 0 ? min( 100, (int) round( ( $used / $cap ) * 100 ) ) : 0;
	}

	/**
	 * Whether storage has reached the person's own warning point
	 * (Settings → Notifications).
	 *
	 * @param mixed $cap The cap in bytes, or null for none.
	 * @param int   $pct `storage_percent()`.
	 */
	private static function storage_near_limit( $cap, int $pct ): bool {
		$threshold = self::storage_threshold_option();

		return is_int( $cap ) && $cap > 0 && self::STORAGE_WARNING_OFF !== $threshold && $pct >= $threshold;
	}

	/**
	 * A link onto one of the dashboard's backup pages that names this site
	 * (`plans/phase_113.md` `113.1`, `/code-review high`). Those pages show
	 * the site the person last chose in the dashboard, so a link from a
	 * workspace's second site would otherwise open the first one's backups;
	 * the dashboard selects the site the link names, and ignores an id that
	 * is not one of the signed-in account's sites, as the support link's.
	 *
	 * @param string                $path  The dashboard-relative path.
	 * @param array<string, string> $query The page's own query.
	 */
	private static function site_backup_url( string $path, array $query = array() ): string {
		$connection = Store::get();
		$site_id    = null === $connection ? '' : $connection['site_id'];

		if ( '' !== $site_id ) {
			$query['site'] = $site_id;
		}

		return array() === $query ? self::dashboard_url( $path ) : add_query_arg( array_map( 'rawurlencode', $query ), self::dashboard_url( $path ) );
	}

	/**
	 * Builds an absolute URL onto the Brawnbase cloud dashboard.
	 *
	 * @param string $path The dashboard-relative path, e.g. `/site-backup`.
	 */
	private static function dashboard_url( string $path ): string {
		return untrailingslashit( BRAWNBASE_API_BASE ) . $path;
	}

	/**
	 * The "Get help" link: the dashboard's new-ticket dialog with this site
	 * chosen (`plans/phase_21.md` `21.5a`). A site credential is not a user,
	 * so the plugin never files a ticket itself; the person signs in to the
	 * dashboard and files it there (`docs/adr/0107` amendment 34).
	 *
	 * Its callers render only screens where a connection is stored; the empty
	 * return for none is defensive, and hides every link built from it. A
	 * stored row with no site id still links, to the dialog with no site
	 * chosen. The site id came from the cloud, which is semi-trusted, so it is
	 * encoded like any other value; the dashboard ignores an id that is not
	 * one of the signed-in account's sites.
	 */
	private static function support_url(): string {
		$connection = Store::get();

		if ( null === $connection ) {
			return '';
		}

		$query = array(
			'new'    => '1',
			'site'   => rawurlencode( $connection['site_id'] ),
			'source' => self::SUPPORT_SOURCE,
		);

		if ( '' === $connection['site_id'] ) {
			unset( $query['site'] );
		}

		return add_query_arg( $query, self::dashboard_url( self::SUPPORT_PATH ) );
	}

	/**
	 * The dashboard's plans page, where a plan is compared and changed.
	 * Every "Manage plan" and "Change plan" link points here; until `12.10a`
	 * they pointed at `/site-backup`, the backups page, which only links on.
	 */
	private static function plans_url(): string {
		return self::dashboard_url( '/billing/site-protection' );
	}

	/**
	 * Builds this settings page's own admin URL.
	 *
	 * Deliberately `admin_url()` and NOT `menu_page_url()`. Every caller of
	 * this method is an `admin_post_*` handler, which runs inside
	 * `wp-admin/admin-post.php` — and that entry point never loads
	 * `wp-admin/menu.php`, so `admin_menu` never fires, `add_menu_page()`
	 * never runs, and the `$_parent_pages`/`$admin_page_hooks` globals
	 * `menu_page_url()` reads are empty. It therefore returned `''`,
	 * `wp_safe_redirect( '' )` sent no `Location` header at all
	 * (`wp_redirect()` bails early on an empty location), and the following
	 * `exit` left the browser sitting on `admin-post.php` with a zero-byte
	 * body — a blank page the user could only escape with the Back button.
	 *
	 * That hit EVERY handler on this page (connect, disconnect, back up now,
	 * restore, download report), not just one, and it also meant every flash
	 * notice this class sets — including "Connected to Brawnbase." and every
	 * error message — was stored and then never displayed, because the render
	 * that would have consumed it never happened. Reported as
	 * "disconnect/reconnect goes blank"; reproduced live in WordPress 7.0 and
	 * confirmed identical on a second, unrelated handler before fixing.
	 *
	 * `admin_url()` needs no menu registration, so it is correct in both
	 * contexts — the page render and the `admin-post.php` handler alike.
	 */
	public static function page_url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * Stashes an error message for the current user and redirects back to
	 * the settings page to display it.
	 *
	 * @param string $message The error to show on next render.
	 * @param string $tab     The tab to return to; the default tab when empty.
	 */
	private static function redirect_with_error( string $message, string $tab = '' ): never {
		set_transient( self::flash_key( 'error' ), $message, 45 );
		wp_safe_redirect( '' === $tab ? self::page_url() : add_query_arg( 'tab', $tab, self::page_url() ) );
		exit;
	}

	/**
	 * Stashes a success message for the current user and redirects back to
	 * the settings page to display it.
	 *
	 * @param string $message The notice to show on next render.
	 * @param string $tab     The tab to return to; the default tab when empty.
	 */
	private static function redirect_with_notice( string $message, string $tab = '' ): never {
		set_transient( self::flash_key( 'notice' ), $message, 45 );
		wp_safe_redirect( '' === $tab ? self::page_url() : add_query_arg( 'tab', $tab, self::page_url() ) );
		exit;
	}

	/**
	 * Reads and clears the current user's stashed error message, if any.
	 */
	private static function consume_flash_error(): ?string {
		return self::consume_flash( 'error' );
	}

	/**
	 * Reads and clears the current user's stashed success message, if any.
	 */
	private static function consume_flash_notice(): ?string {
		return self::consume_flash( 'notice' );
	}

	/**
	 * Reads and clears a stashed flash message of the given type.
	 *
	 * @param string $type Either `'error'` or `'notice'`.
	 */
	private static function consume_flash( string $type ): ?string {
		$key     = self::flash_key( $type );
		$message = get_transient( $key );

		if ( false === $message ) {
			return null;
		}

		delete_transient( $key );

		return is_string( $message ) ? $message : null;
	}

	/**
	 * Builds this user's flash-message transient key.
	 *
	 * @param string $type Either `'error'` or `'notice'`.
	 */
	private static function flash_key( string $type ): string {
		return 'brawnbase_' . $type . '_' . get_current_user_id();
	}
}
