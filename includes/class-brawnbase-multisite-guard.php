<?php
/**
 * The guard that keeps the plugin from connecting, backing up or restoring on
 * a WordPress multisite network.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Refuses every connection, backup and restore on a multisite network until
 * network support ships (`docs/adr/0102` d1, `plans/phase_94.md` `94.1`).
 *
 * **Why a refusal and not a warning.** Every site on a network shares one
 * `wp-content` and one set of user tables, and nothing else in this plugin
 * knows that (`docs/research/wordpress-multisite.md` § 2). Restoring one
 * subsite would roll back every other subsite's uploads, plugins and themes;
 * restoring the main site would roll back every subsite's tables and every
 * user on the network. A notice that still let the restore run would be the
 * same hazard with a label on it.
 *
 * **Where it is enforced**, server-side, every place an action can start:
 * the connect handshake (`Brawnbase_Settings_Page::handle_exchange()` and its
 * return leg), Back up now and both restore handlers, the full-site restore's
 * own `Brawnbase_Restore_Orchestrator::start()`, the archiver's WP-Cron tick,
 * every `brawnbase/v1` route the cloud calls, and the cloud's verified reads
 * of core content (`Brawnbase_Cloud_Read_Identity`). A network that connected
 * before this guard keeps its connection, so its credential still rotates,
 * but nothing captures or restores.
 *
 * **One error code, shared with the cloud.** Every refusal the cloud can meet
 * carries `ERROR_CODE`, and the cloud's `WpSiteClient` turns it into its own
 * failure reason, so the dashboard says why a network's backup did not run
 * instead of "the site rejected the request". The code is a protocol
 * constant: change it in both places or neither.
 *
 * **A full-site restore already under way is left to finish.** The guard
 * refuses to start one; it does not stop `Brawnbase_Restore_Orchestrator`'s
 * tick halfway through, because a database half imported is worse than either
 * end of the restore.
 */
final class Brawnbase_Multisite_Guard {

	/**
	 * The WordPress error code of every refusal. The cloud's
	 * `Modules\Migration\Support\BrawnbasePluginRoutes::MULTISITE_UNSUPPORTED_CODE`
	 * names the same string.
	 */
	public const ERROR_CODE = 'brawnbase_multisite_unsupported';

	/**
	 * `409 Conflict`: the request is valid and authorised, and refused only
	 * because of what this site is. Not 401 or 403, which the cloud reads as a
	 * credential that no longer works.
	 */
	private const REFUSAL_STATUS = 409;

	/**
	 * Whether this site is part of a multisite network, so the guard applies.
	 */
	public static function applies(): bool {
		return is_multisite();
	}

	/**
	 * The refusal every guarded path returns.
	 */
	public static function refusal(): WP_Error {
		return new WP_Error( self::ERROR_CODE, self::message(), array( 'status' => self::REFUSAL_STATUS ) );
	}

	/**
	 * What a refused action says, in one sentence.
	 */
	public static function message(): string {
		return __( 'Multisite support is coming soon. Until it arrives, Brawnbase does not back up or restore networks, so nothing on this site was changed.', 'brawnbase' );
	}

	/**
	 * The screen's state card: `partial-state-card.php`'s view model
	 * (`12.10a`'s notice component), in its neutral tone. It leads with what
	 * is coming, not with the refusal (owner, 2026-11-08), and gives the
	 * reason as what keeps the owner's other sites safe meanwhile. The
	 * connected line promises no start date for this site's backups: when
	 * `94.8` lifts the guard, a network on Free keeps this screen with an
	 * upgrade path (`docs/adr/0102` d5).
	 *
	 * @param bool $connected Whether this network connected before the guard shipped.
	 * @return array{tag: string, icon: string, class: string, title: string, desc: string, detail?: string}
	 */
	public static function state_card( bool $connected ): array {
		$card = array(
			'tag'   => __( 'Coming soon', 'brawnbase' ),
			'icon'  => 'info',
			'class' => 'multisite',
			'title' => __( 'Multisite support is coming soon', 'brawnbase' ),
			'desc'  => __( 'We are building backups and restores for multisite networks, so each site on a network can be protected on its own. Every site on a network shares its files and users, so until that ships, Brawnbase holds off connecting, backing up and restoring here. That way no other site on your network can be rolled back by mistake.', 'brawnbase' ),
		);

		if ( $connected ) {
			$card['detail'] = __( 'This site stays connected to your Brawnbase account. Backups and restores are paused here until multisite support arrives, and any backup scheduled meanwhile shows why on your Brawnbase dashboard.', 'brawnbase' );
		}

		return $card;
	}
}
