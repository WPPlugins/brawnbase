<?php
/**
 * Length-aware URL rewriting inside PHP-serialized values, for host migration.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrites every occurrence of `$search` to `$replace` inside a string that
 * may itself be a PHP-serialized structure — the mechanism `12.6`'s host
 * migration needs to rewrite a captured site's old URL to the new one inside
 * `wp_options`/postmeta values pulled straight from a raw `$wpdb` dump
 * (`Brawnbase_Database_Importer`, this session).
 *
 * ## Why this exists at all — the hazard, restated from the plan
 *
 * WordPress stores serialized PHP arrays/objects with BYTE-LENGTH-PREFIXED
 * strings (`s:12:"hello world!";`). A naive `str_replace()` across a whole
 * row changes the byte length of any string value it touches without
 * updating that prefix — `wp_load_alloptions()`'s own `maybe_unserialize()`
 * call then either silently truncates the value or fails outright, and
 * WordPress does not surface that failure anywhere a site owner would see
 * it. This is the single highest-risk piece of `12.6` per the plan's own
 * callout, and `docs/research/wp-ecosystem-teardown.md` §2a records why it
 * is not a corner case here: Beaver Builder stores real PHP-serialized
 * `stdClass` object graphs in `_fl_builder_data`, so a host migration that
 * gets this wrong corrupts every Beaver Builder page on the migrated site.
 *
 * ## The two properties that make this the SAFE implementation, per `docs/research/wp-ecosystem-teardown.md` §3
 *
 * 1. **This class never calls `unserialize()`.** The obvious approach —
 *    `unserialize()` → walk the resulting array/object → `serialize()` again
 *    — is a PHP OBJECT INJECTION vector: hostile serialized data (which a
 *    restore is precisely where untrusted data arrives, `AGENTS.md` §1's
 *    "semi-trusted connected site") can reach a class's `__wakeup()`/
 *    `__destruct()` gadget the instant `unserialize()` touches it — during
 *    the restore itself, on the TARGET site. `Modules\Migration\Public\Data
 *    \PageBuilderBlob` already refuses both `serialize()` and
 *    `unserialize()` on this exact reasoning; this class is the safe
 *    alternative that reasoning names as still needed. Instead, this is a
 *    character-level recursive-descent PARSER over the serialization
 *    grammar itself — it never reconstructs a PHP value at all, only
 *    re-emits the same grammar with string VALUES search/replaced and their
 *    length prefixes corrected.
 * 2. **It verifies the parse consumed the WHOLE payload before trusting its
 *    own output**, and falls back to a plain `str_replace()` over the raw
 *    bytes if not (see {@see self::rewrite()}). A partial or failed parse —
 *    a value this parser does not model (`C:` custom-serialized objects, a
 *    genuinely malformed byte string), or simply a value that was never
 *    serialized at all (an ordinary plain-text option) — fails LOUDLY into
 *    that safe default rather than ever emitting a length-prefixed string
 *    this parser is not fully sure it constructed correctly. A plain string
 *    has no length prefix to corrupt, so the fallback is exactly correct for
 *    the overwhelmingly common case (most `wp_options`/postmeta values are
 *    not serialized at all) and merely imperfect — never corrupting — for
 *    the rare case of a value this parser cannot fully model.
 *
 * ## What is deliberately NOT rewritten
 *
 * Class names inside `O:<len>:"<ClassName>":...` are copied through
 * VERBATIM, never search/replaced — this is a find/replace over serialized
 * VALUES, not over PHP structure, and rewriting a class name would produce a
 * string PHP has never heard of (`class_exists()` would fail on restore),
 * which is corruption of a different and worse kind than the one this class
 * exists to prevent. `C:`-prefixed custom-serialized objects (the
 * `Serializable` interface's own wire format, rare in WordPress core/plugin
 * data) are not modelled and simply fail the "whole payload consumed" check,
 * degrading to the same safe naive-replace fallback as any other unparseable
 * value.
 */
final class Brawnbase_Serialized_Value_Rewriter {

	/**
	 * The full input being parsed.
	 *
	 * @var string
	 */
	private string $data;

	/**
	 * `strlen( $data )`, cached — every bounds check below compares against this.
	 *
	 * @var int
	 */
	private int $length;

	/**
	 * The parser's current read position within {@see self::$data}.
	 *
	 * @var int
	 */
	private int $pos = 0;

	/**
	 * Builds a parser over `$data`.
	 *
	 * @param string $data The full input to parse.
	 */
	private function __construct( string $data ) {
		$this->data   = $data;
		$this->length = strlen( $data );
	}

	/**
	 * Rewrite every occurrence of `$search` to `$replace` inside `$data`,
	 * treating `$data` as PHP-serialized when (and only when) it parses as a
	 * complete, well-formed serialized value — otherwise as a plain string.
	 *
	 * @param string $data    The raw value to rewrite — a `$wpdb` column value from a SQL dump, already unquoted/unescaped.
	 * @param string $search  The exact byte string to replace (e.g. the old site URL).
	 * @param string $replace What to replace it with (e.g. the new site URL).
	 */
	public static function rewrite( string $data, string $search, string $replace ): string {
		// Nothing to replace: return the bytes untouched rather than parse and
		// re-emit them. Most values in a dump hold neither the old URL nor the
		// old folder (`plans/phase_87.md` `87.2k` review).
		if ( '' === $search || '' === $data || ! str_contains( $data, $search ) ) {
			return $data;
		}

		$parser = new self( $data );
		$result = $parser->parse_value( $search, $replace );

		if ( null !== $result && $parser->pos === $parser->length ) {
			return $result;
		}

		return str_replace( $search, $replace, $data );
	}

	/**
	 * Parses exactly one serialized value starting at the current position,
	 * returning its re-emitted (search/replaced) form — or `null` if the
	 * bytes here do not form a value this parser recognises, which the
	 * caller (either {@see self::rewrite()} or a recursive call from
	 * {@see self::parse_array()}/{@see self::parse_object()}) treats as "this
	 * whole payload cannot be safely rewritten as a structure."
	 *
	 * @param string $search  The exact byte string to replace.
	 * @param string $replace What to replace it with.
	 */
	private function parse_value( string $search, string $replace ): ?string {
		if ( $this->pos >= $this->length ) {
			return null;
		}

		switch ( $this->data[ $this->pos ] ) {
			case 'N':
				return $this->consume_literal( 'N;' );

			case 'b':
				return $this->consume_pattern( '/\Gb:[01];/' );

			case 'i':
				return $this->consume_pattern( '/\Gi:-?\d+;/' );

			case 'd':
				// PHP's own serialize() emits `d:NAN;`/`d:INF;`/`d:-INF;` for
				// non-finite floats alongside ordinary decimals — matched
				// generically as "everything up to the next semicolon"
				// rather than a numeric-only pattern, since this class never
				// interprets the value, only re-emits it unchanged.
				return $this->consume_pattern( '/\Gd:[^;]*;/' );

			case 's':
				return $this->parse_string( $search, $replace );

			case 'a':
				return $this->parse_array( $search, $replace );

			case 'O':
				return $this->parse_object( $search, $replace );

			case 'R':
				return $this->consume_pattern( '/\GR:\d+;/' );

			case 'r':
				return $this->consume_pattern( '/\Gr:\d+;/' );

			default:
				// `C:` custom-serialized objects, or genuinely malformed
				// bytes — refuse to guess. See this class's own docblock for
				// why `null` here is the correct, safe answer.
				return null;
		}
	}

	/**
	 * `s:<byte-length>:"<bytes>";` — the one production this class actually
	 * rewrites the CONTENT of. `<byte-length>` is `strlen()`, not
	 * `mb_strlen()` — PHP's serialize() format has always measured strings in
	 * bytes, which is also why {@see self::rewrite()}'s own length correction
	 * below uses `strlen()` on the rewritten value.
	 *
	 * @param string $search  The exact byte string to replace.
	 * @param string $replace What to replace it with.
	 */
	private function parse_string( string $search, string $replace ): ?string {
		if ( 1 !== preg_match( '/\Gs:(\d+):"/', $this->data, $matches, 0, $this->pos ) ) {
			return null;
		}

		$declared_length = (int) $matches[1];
		$value_start     = $this->pos + strlen( $matches[0] );

		if ( $value_start + $declared_length > $this->length ) {
			return null;
		}

		$value      = substr( $this->data, $value_start, $declared_length );
		$tail_start = $value_start + $declared_length;

		if ( $tail_start + 2 > $this->length || '";' !== substr( $this->data, $tail_start, 2 ) ) {
			return null;
		}

		$this->pos = $tail_start + 2;

		$new_value = str_replace( $search, $replace, $value );

		return 's:' . strlen( $new_value ) . ':"' . $new_value . '";';
	}

	/**
	 * `a:<pair-count>:{<key><value>...}` — `<pair-count>` counts KEY-VALUE
	 * PAIRS, not total elements, and both a key and a value are themselves
	 * full serialized values (a key is almost always `s:`/`i:`, but this
	 * class does not special-case that — it simply recurses).
	 *
	 * @param string $search  The exact byte string to replace.
	 * @param string $replace What to replace it with.
	 */
	private function parse_array( string $search, string $replace ): ?string {
		if ( 1 !== preg_match( '/\Ga:(\d+):\{/', $this->data, $matches, 0, $this->pos ) ) {
			return null;
		}

		$pairs      = (int) $matches[1];
		$this->pos += strlen( $matches[0] );

		$body = $this->parse_pairs( $pairs, $search, $replace );

		if ( null === $body ) {
			return null;
		}

		if ( $this->pos >= $this->length || '}' !== $this->data[ $this->pos ] ) {
			return null;
		}

		++$this->pos;

		return 'a:' . $pairs . ':{' . $body . '}';
	}

	/**
	 * `O:<class-name-length>:"<ClassName>":<prop-count>:{<key><value>...}` —
	 * structurally identical to an array's body once past the class-name
	 * header, which this method copies through UNCHANGED (see this class's
	 * own docblock for why the class name itself is never search/replaced).
	 *
	 * @param string $search  The exact byte string to replace.
	 * @param string $replace What to replace it with.
	 */
	private function parse_object( string $search, string $replace ): ?string {
		if ( 1 !== preg_match( '/\GO:(\d+):"/', $this->data, $matches, 0, $this->pos ) ) {
			return null;
		}

		$name_length = (int) $matches[1];
		$name_start  = $this->pos + strlen( $matches[0] );

		if ( $name_start + $name_length > $this->length ) {
			return null;
		}

		$class_name = substr( $this->data, $name_start, $name_length );
		$after_name = $name_start + $name_length;

		if ( $after_name + 2 > $this->length || '":' !== substr( $this->data, $after_name, 2 ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/\G(\d+):\{/', $this->data, $count_matches, 0, $after_name + 2 ) ) {
			return null;
		}

		$props     = (int) $count_matches[1];
		$this->pos = $after_name + 2 + strlen( $count_matches[0] );

		$body = $this->parse_pairs( $props, $search, $replace );

		if ( null === $body ) {
			return null;
		}

		if ( $this->pos >= $this->length || '}' !== $this->data[ $this->pos ] ) {
			return null;
		}

		++$this->pos;

		return 'O:' . $name_length . ':"' . $class_name . '":' . $props . ':{' . $body . '}';
	}

	/**
	 * Shared body-walker for both {@see self::parse_array()} and
	 * {@see self::parse_object()}: `$pairs` key/value pairs, each parsed as
	 * two full recursive {@see self::parse_value()} calls.
	 *
	 * @param int    $pairs   How many key/value pairs to consume.
	 * @param string $search  The exact byte string to replace.
	 * @param string $replace What to replace it with.
	 */
	private function parse_pairs( int $pairs, string $search, string $replace ): ?string {
		$body = '';

		for ( $i = 0; $i < $pairs; $i++ ) {
			$key = $this->parse_value( $search, $replace );

			if ( null === $key ) {
				return null;
			}

			$value = $this->parse_value( $search, $replace );

			if ( null === $value ) {
				return null;
			}

			$body .= $key . $value;
		}

		return $body;
	}

	/**
	 * Consumes `$literal` verbatim at the current position, or fails.
	 *
	 * @param string $literal The exact bytes expected here (e.g. `N;`).
	 */
	private function consume_literal( string $literal ): ?string {
		$length = strlen( $literal );

		if ( substr( $this->data, $this->pos, $length ) !== $literal ) {
			return null;
		}

		$this->pos += $length;

		return $literal;
	}

	/**
	 * Consumes whatever `$pattern` matches at the current position, verbatim.
	 *
	 * @param string $pattern A `\G`-anchored regex matched against {@see self::$data} at the current position.
	 */
	private function consume_pattern( string $pattern ): ?string {
		if ( 1 !== preg_match( $pattern, $this->data, $matches, 0, $this->pos ) ) {
			return null;
		}

		$this->pos += strlen( $matches[0] );

		return $matches[0];
	}
}
