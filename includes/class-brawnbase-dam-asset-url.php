<?php
/**
 * Reads the Brawnbase id out of an asset's public URL.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One reader of the URL shapes the cloud hands the picker, so the usage
 * scanner and image delivery cannot disagree about which images are ours.
 *
 * Two shapes, both live:
 *
 * - **`https://{asset host}/{id}/{filename}`**, the frozen public path
 *   (`docs/adr/0026` §B), wherever an asset origin is configured: production,
 *   and a site's own asset domain. `{id}` is an asset id, or the id of the
 *   asset's stripped copy once one exists (`docs/adr/0083` decision 4), so it
 *   is an id for the cloud to resolve, never one to treat as an asset's.
 * - **`…/uploads/{workspace id}/{asset id}/{filename}`**, the storage key,
 *   which only a checkout with no asset origin emits. A post saved on one
 *   keeps the URL it was given.
 *
 * **No host is matched, deliberately:** a site's custom asset domain is the
 * customer's choice (`docs/adr/0026` §D), so the plugin cannot know it. A
 * third party's URL of the same shape is sent to the cloud and resolves to
 * nothing: `WpSiteReconcileAssetUsageController` and
 * `WpSiteAssetDeliveryController` only act on an id of this workspace.
 */
final class Brawnbase_Dam_Asset_Url {

	private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

	/**
	 * Every Brawnbase id in the given text, lower-cased, once each.
	 *
	 * @param string $text Post content, a builder layout, or a single URL.
	 * @return array<int, string>
	 */
	public static function ids_in( string $text ): array {
		$pattern = '#(?|uploads/' . self::UUID . '/(' . self::UUID . ')/|https?://[^/\s"\'<>()]+/(' . self::UUID . ')/[^/\s"\'<>()]++(?!/))#i';

		if ( ! preg_match_all( $pattern, $text, $matches ) ) {
			return array();
		}

		return array_values( array_unique( array_map( 'strtolower', $matches[1] ) ) );
	}
}
