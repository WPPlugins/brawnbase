<?php
/**
 * Shared path-traversal rejection for anything that resolves an untrusted
 * relative path against a fixed root before writing to it.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extracted from {@see Brawnbase_Restore_Unpacker::is_unsafe_zip_entry_name()}
 * (Phase 12 session 12.5b), after clean-file restore (Phase 13 session 13.3,
 * removed by `plans/phase_112.md` `112.6`) had shipped a hand-copied
 * duplicate of it. Pure PHP string logic with no
 * WordPress API surface, so it is real-tested via `tests/Unit/` rather than
 * Playground-only, matching {@see Brawnbase_Serialized_Value_Rewriter}'s own
 * precedent for exactly this class of function.
 *
 * The one rule: never let a caller-controlled relative path
 * resolve OUTSIDE the root it is about to be joined against.
 */
final class Brawnbase_Path_Safety {

	/**
	 * True if `$path` could resolve outside whatever root it is joined
	 * against once concatenated onto it: an absolute POSIX path, a Windows
	 * drive letter (this may run on a Windows-hosted shared server), any
	 * `..` segment, or an empty whole path/segment (`''`, or `foo//bar` —
	 * never a legitimate zip entry name or a legitimate relative file path
	 * either). A `.` segment is refused too: `x/.` names `x` itself, so a
	 * restore told to delete `.` emptied its whole staging tree
	 * (`plans/phase_87.md` `87.2b`). No walker or scan ever writes one.
	 *
	 * @param string $path A relative path, or a single path segment, to check.
	 */
	public static function is_unsafe_relative_path( string $path ): bool {
		if ( '' === $path || str_starts_with( $path, '/' ) || 1 === preg_match( '#^[A-Za-z]:#', $path ) ) {
			return true;
		}

		foreach ( explode( '/', str_replace( '\\', '/', $path ) ) as $segment ) {
			if ( '..' === $segment || '.' === $segment || '' === $segment ) {
				return true;
			}
		}

		return false;
	}
}
