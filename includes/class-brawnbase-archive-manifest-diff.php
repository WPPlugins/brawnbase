<?php
/**
 * Pure comparison logic for incremental full-site-files capture.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two questions incremental capture needs answered, both pure functions
 * with no WordPress API surface (Phase 12 session 12.7) — deliberately
 * extracted this way, matching {@see Brawnbase_Serialized_Value_Rewriter}'s
 * own precedent (`tests/bootstrap.php`'s own docblock): a class with no
 * WordPress dependency needs no stub to unit test, so the actual comparison
 * logic — the part most worth getting right — is verified directly rather
 * than only through WPCS + a live Playground pass.
 *
 * {@see Brawnbase_Archive_Walker} is what actually WALKS the filesystem and
 * decides per-file whether to re-add bytes to the zip; this class only
 * answers "given what I already know, is this file unchanged" and "given
 * what I actually visited, what disappeared."
 */
final class Brawnbase_Archive_Manifest_Diff {

	/**
	 * Whether `$path` is unchanged relative to `$baseline` — same size AND
	 * same content hash. Both must match: a same-size file with different
	 * content is exactly what a byte-for-byte comparison exists to catch,
	 * and comparing size alone would silently skip re-adding a file whose
	 * content changed without changing length.
	 *
	 * @param array<string, array{sizeBytes: int, hash: string}> $baseline The previous run's manifest, keyed by path.
	 * @param string                                             $path     The candidate path, relative to `wp-content`.
	 * @param int                                                $size_bytes The candidate's CURRENT size.
	 * @param string                                             $hash     The candidate's CURRENT `sha256:<hex>` hash.
	 */
	public static function is_unchanged( array $baseline, string $path, int $size_bytes, string $hash ): bool {
		$known = $baseline[ $path ] ?? null;

		if ( null === $known ) {
			return false;
		}

		return $known['sizeBytes'] === $size_bytes && $known['hash'] === $hash;
	}

	/**
	 * Every path present in `$baseline` but absent from `$visited_paths` —
	 * i.e. every file this run's walk did NOT find, and which the delta
	 * archive must therefore tell the restore side to remove.
	 *
	 * Computed as a set difference rather than during the walk itself: the
	 * walk visits paths in directory-traversal order across many WP-Cron
	 * ticks, and "what never showed up" can only be known once it is
	 * genuinely complete — trying to infer a deletion mid-walk would
	 * misclassify any path the walk simply has not reached yet.
	 *
	 * Each key is cast back to a string: PHP stores a decimal-integer key such
	 * as a top-level file named `404` as an int, which JSON then writes as a
	 * number, and every reader skips a `deleted` item that is not a string.
	 *
	 * @param array<string, array{sizeBytes: int, hash: string}> $baseline      The previous run's manifest, keyed by path.
	 * @param array<int, string>                                 $visited_paths Every path THIS run's completed walk actually found.
	 * @return list<string>
	 */
	public static function deleted_paths( array $baseline, array $visited_paths ): array {
		return array_map( 'strval', array_values( array_diff( array_keys( $baseline ), $visited_paths ) ) );
	}
}
