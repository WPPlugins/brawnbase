<?php
/**
 * Points a site's own image URLs at the Image CDN, at render time.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-image-cdn.php';

/**
 * Turns a URL beneath this site's uploads into a signed CDN URL
 * (`plans/phase_105.md` `105.8i`, `docs/adr/0083` Amendments 3 to 5).
 * `Brawnbase_Dam_Delivery` owns the hooks; this owns the rules.
 *
 * **Coverage is the finished page, not one function's answer.** Hooks reach what
 * WordPress renders; `Brawnbase_Dam_Delivery::filter_page()` reaches what a theme
 * printed itself, a builder's inline background included. What
 * `wp_get_attachment_image_src()` returns is left alone, unlike Jetpack's
 * `image_downsize`, because a plugin that maps that URL back to a file on disk
 * would break. Rule 3 still holds: nothing outside the uploads folder.
 *
 * **Each file is served as itself, which is how cropped sizes stay cropped.**
 * `photo-150x150.jpg` is its own file, signed and fetched by its own path, so a
 * hard crop survives without this class knowing any crop. Nothing a page names
 * changes shape, and the markup keeps one `<img>`: the Worker answers AVIF or
 * WebP from the `Accept` header, so no `<picture>` is needed.
 *
 * **Anything that cannot be served stays exactly as it was.** A URL on another
 * host, a query string, a file not on this disk, a type the CDN does not serve
 * a name the Worker's path rules refuse, or an animation: each keeps the site's
 * own URL. So does anything the browser fetches in CORS mode, an `<img
 * crossorigin>` or a CSS mask: the Worker's fallback is a redirect to the site,
 * and a site's own file carries no CORS header, so a fallback would break what
 * works today. An offloaded image stays on its own host, which nothing here
 * claims to cover, and a page can only ever improve.
 *
 * **A stat per file, no database read.** The version is the file's modified
 * time, so a replaced image gets a new URL and a stale copy is never served,
 * and a missing file is found here rather than by a visitor. A PNG or a WebP
 * also has its header read, and a file with no known width its size. Each file
 * is looked at once per request and nothing is kept between requests: a page
 * cache already stands in front of this, and it is small beside a render.
 *
 * @phpstan-import-type Uploads from Brawnbase_Image_Cdn
 * @phpstan-type Context array{key: string, site_id: string, base_url: string, widths: array<int, int>, uploads: Uploads}
 * @phpstan-type Signed array{url: string, width: int}
 */
final class Brawnbase_Image_Cdn_Rewriter {

	/** A PNG's signature, which its chunks follow. */
	private const PNG_SIGNATURE_BYTES = 8;

	/** How many chunks are read for an `acTL` before giving up. */
	private const PNG_CHUNKS_READ = 64;

	/** A WebP's `VP8X` flags are the 21st byte. */
	private const WEBP_HEADER_BYTES = 21;

	/** The bit of a WebP's `VP8X` flags that says it animates. */
	private const WEBP_ANIMATION_FLAG = 0x02;

	/**
	 * What this request signs with, once read.
	 *
	 * @var array<string, mixed>|null
	 * @phpstan-var Context|null
	 */
	private static ?array $context = null;

	/**
	 * Whether {@see self::$context} has been read this request.
	 *
	 * @var bool
	 */
	private static bool $context_read = false;

	/**
	 * Each file's modified time this request, or false when it has none.
	 *
	 * @var array<string, int|false>
	 */
	private static array $modified = array();

	/**
	 * Each file's width this request, or 0 when it cannot be told.
	 *
	 * @var array<string, int>
	 */
	private static array $widths = array();

	/**
	 * Whether each file animates, this request.
	 *
	 * @var array<string, bool>
	 */
	private static array $animated = array();

	/**
	 * Forgets what this request read: the switch moved, or a test began.
	 */
	public static function forget_request(): void {
		self::$context      = null;
		self::$context_read = false;
		self::$modified     = array();
		self::$widths       = array();
		self::$animated     = array();
	}

	/**
	 * Whether anything is being served at all. The cheap test, so an ordinary
	 * site with this off does nothing else per image.
	 */
	public static function is_serving(): bool {
		return null !== self::context();
	}

	/**
	 * One URL signed, at the width the file is.
	 *
	 * @param string   $url   A URL from the markup.
	 * @param int|null $width The file's width, when the caller knows it.
	 * @return array{url: string, width: int}|null Null to leave the URL alone.
	 * @phpstan-return Signed|null
	 */
	public static function sign( string $url, ?int $width = null ): ?array {
		$context = self::context();

		if ( null === $context ) {
			return null;
		}

		$path = self::path_of( $url, $context['uploads'] );

		if ( null === $path ) {
			return null;
		}

		$modified = self::modified_at( $context['uploads']['dir'] . $path );

		if ( false === $modified || self::is_animated( $context['uploads']['dir'] . $path ) ) {
			return null;
		}

		$width = $width ?? self::width_of( $context['uploads']['dir'] . $path );

		if ( $width <= 0 ) {
			return null;
		}

		return array(
			'url'   => self::url_at( $context, $path, $modified, Brawnbase_Image_Cdn_Url::width_on_grid( $width, $context['widths'] ) ),
			'width' => min( $width, (int) end( $context['widths'] ) ),
		);
	}

	/**
	 * Core's candidates, each pointed at the CDN (`wp_calculate_image_srcset`).
	 * A candidate wider than the grid arrives at the grid's edge, so it says so.
	 *
	 * @param array<int|string, array<string, mixed>> $sources Core's candidates, by width.
	 * @return array<int|string, array<string, mixed>>
	 */
	public static function sign_sources( array $sources ): array {
		$seen = array();

		foreach ( $sources as $key => $source ) {
			$url   = $source['url'] ?? null;
			$value = $source['value'] ?? null;

			if ( ! is_string( $url ) || ! is_numeric( $value ) || 'w' !== ( $source['descriptor'] ?? null ) ) {
				continue;
			}

			$signed = self::sign( $url, (int) $value );

			if ( null === $signed ) {
				continue;
			}

			if ( isset( $seen[ $signed['width'] ] ) ) {
				unset( $sources[ $key ] );
				continue;
			}

			$seen[ $signed['width'] ] = true;

			$sources[ $key ]['url']   = $signed['url'];
			$sources[ $key ]['value'] = $signed['width'];
		}

		return $sources;
	}

	/**
	 * A `srcset` attribute's own URLs pointed at the CDN, for markup core did not
	 * write. A candidate that cannot be served keeps its URL, and a value with
	 * nothing to sign comes back as it was.
	 *
	 * Read as the HTML standard reads it: a URL is everything up to whitespace, so
	 * `a.jpg 300w,b.jpg 600w` is two candidates and a minifier's output survives.
	 *
	 * @param string $srcset The attribute.
	 */
	public static function sign_srcset( string $srcset ): string {
		preg_match_all( '/[\s,]*(\S*[^\s,])(?:\s+([^,]*))?/', $srcset, $found, PREG_SET_ORDER );

		$candidates = array();
		$any_signed = false;

		foreach ( $found as $candidate ) {
			$url        = $candidate[1];
			$descriptor = trim( $candidate[2] ?? '' );
			$width      = 1 === preg_match( '/^(\d+)w$/', $descriptor, $matches ) ? (int) $matches[1] : null;
			$signed     = self::sign( $url, $width );

			if ( null === $signed ) {
				$candidates[] = trim( $url . ' ' . $descriptor );
				continue;
			}

			$any_signed   = true;
			$candidates[] = null === $width ? trim( $signed['url'] . ' ' . $descriptor ) : $signed['url'] . ' ' . $signed['width'] . 'w';
		}

		return $any_signed ? implode( ', ', $candidates ) : $srcset;
	}

	/**
	 * Every `url()` of this site's own images in a piece of CSS: a background a
	 * theme or a builder set inline. At the file's own width, because CSS names
	 * no layout to choose one from. A mask or a `shape-outside` is matched whole
	 * and handed back, because the browser fetches those in CORS mode.
	 *
	 * @param string $css The CSS.
	 */
	public static function sign_css( string $css ): string {
		if ( false === stripos( $css, 'url(' ) ) {
			return $css;
		}

		$signed = preg_replace_callback(
			'/(?<![\w-])((?:-webkit-)?mask[\w-]*|shape-outside)\s*:[^;{}]*|url\(\s*([\'"]?)([^\'")]+)\2\s*\)/i',
			static function ( array $found ): string {
				if ( '' !== $found[1] ) {
					return $found[0];
				}

				$signed = self::sign( $found[3] );

				return null === $signed ? $found[0] : 'url(' . $found[2] . $signed['url'] . $found[2] . ')';
			},
			$css
		);

		// Null is a backtrack limit, on a long `data:` URL or the like: the CSS
		// stays, rather than a page losing its styles to a cast.
		return $signed ?? $css;
	}

	/**
	 * This site's own URLs for anything already signed: an `<img crossorigin>`,
	 * whose `srcset` core wrote through {@see self::sign_sources()} before anyone
	 * could see the tag.
	 *
	 * @param string $value A signed URL, or a `srcset` of them.
	 */
	public static function back_to_site( string $value ): string {
		$context = self::context();

		if ( null === $context ) {
			return $value;
		}

		$signed = preg_quote( $context['base_url'] . '/wpsites/' . rawurlencode( $context['site_id'] ), '#' );
		$site   = trailingslashit( wp_get_upload_dir()['baseurl'] );

		return preg_replace_callback( '#' . $signed . '/[^/\s]+/[^/\s]+/\d+/#', static fn (): string => $site, $value ) ?? $value;
	}

	/**
	 * Whether a page could name anything of this site's: the cheap test that
	 * spares a page with no image of ours a parse.
	 *
	 * @param string $html The page.
	 */
	public static function page_names_uploads( string $html ): bool {
		$context = self::context();

		return null !== $context && false !== strpos( $html, $context['uploads']['path'] . '/' );
	}

	/**
	 * The narrower widths an image with no `srcset` could be sent at: an image
	 * pasted in, or written by a builder, with no attachment for core to read.
	 * The one case of a file at several widths (`docs/adr/0083` Amendment 6): core
	 * made no smaller file, so without this a phone fetches the whole image. Only
	 * a width a visitor asks for is converted, and so counted.
	 *
	 * @param string $url   The image's URL, as it was before signing.
	 * @param int    $width The width `sign()` answered, held to the grid.
	 * @return string Empty when the file is too narrow to need one.
	 */
	public static function grid_srcset( string $url, int $width ): string {
		$context = self::context();
		$path    = null === $context ? null : self::path_of( $url, $context['uploads'] );

		if ( null === $context || null === $path ) {
			return '';
		}

		$modified = self::modified_at( $context['uploads']['dir'] . $path );

		if ( false === $modified ) {
			return '';
		}

		$candidates = array();

		foreach ( $context['widths'] as $candidate ) {
			if ( $candidate < $width ) {
				$candidates[] = self::url_at( $context, $path, $modified, $candidate ) . ' ' . $candidate . 'w';
			}
		}

		if ( array() === $candidates ) {
			return '';
		}

		$candidates[] = self::url_at( $context, $path, $modified, Brawnbase_Image_Cdn_Url::width_on_grid( $width, $context['widths'] ) ) . ' ' . $width . 'w';

		return implode( ', ', $candidates );
	}

	/**
	 * What this request signs with, or null when nothing should change: off,
	 * no key, or uploads on a host the Worker would not fetch them from.
	 *
	 * @return array<string, mixed>|null
	 * @phpstan-return Context|null
	 */
	private static function context(): ?array {
		if ( self::$context_read ) {
			return self::$context;
		}

		self::$context_read = true;

		$state = Brawnbase_Image_Cdn::state();
		$key   = Brawnbase_Image_Cdn::signing_key();

		if ( null === $state || null === $key ) {
			return null;
		}

		$uploads = Brawnbase_Image_Cdn::uploads();

		if ( null === $uploads || ! Brawnbase_Image_Cdn::is_on_host( $state['origin'], $uploads['host'] ) ) {
			return null;
		}

		self::$context = array(
			'key'      => $key,
			'site_id'  => $state['site_id'],
			'base_url' => $state['base_url'],
			'widths'   => $state['widths'],
			'uploads'  => $uploads,
		);

		return self::$context;
	}

	/**
	 * The signed URL of one file at one width.
	 *
	 * @param array<string, mixed> $context  What this request signs with.
	 * @param string               $path     Beneath the uploads folder, decoded.
	 * @param int                  $modified The file's modified time.
	 * @param int                  $width    A width on the grid.
	 * @phpstan-param Context $context
	 */
	private static function url_at( array $context, string $path, int $modified, int $width ): string {
		return Brawnbase_Image_Cdn_Url::build(
			$context['base_url'],
			$context['key'],
			$context['site_id'],
			Brawnbase_Image_Cdn_Url::version_of( $modified ),
			$width,
			$path
		);
	}

	/**
	 * The decoded path of a URL beneath the uploads folder, held to what
	 * `paths.ts` accepts. Any other URL is not this class's to touch, and that
	 * includes one with a query, which can change what an image is: it names no
	 * file a type can be read from, or none on disk.
	 *
	 * @param string $url     A URL from the markup.
	 * @param array  $uploads Where uploads are.
	 * @phpstan-param Uploads $uploads
	 */
	private static function path_of( string $url, array $uploads ): ?string {
		$url = (string) preg_replace( '#^https?:#i', '', trim( $url ) );

		if ( 0 === stripos( $url, $uploads['url'] ) ) {
			$encoded = substr( $url, strlen( $uploads['url'] ) );
		} elseif ( ! str_starts_with( $url, '//' ) && str_starts_with( $url, $uploads['path'] . '/' ) ) {
			$encoded = substr( $url, strlen( $uploads['path'] ) + 1 );
		} else {
			return null;
		}

		$path = rawurldecode( $encoded );

		return Brawnbase_Image_Cdn::is_held_path( $path ) ? $path : null;
	}

	/**
	 * Whether a file animates: a PNG with an `acTL` chunk, or a WebP with the flag
	 * set. A GIF never gets this far. The Worker's conversion is not known to keep
	 * an animation, and a frozen one would make the page worse (Amendment 6).
	 *
	 * @param string $file An absolute path.
	 */
	private static function is_animated( string $file ): bool {
		if ( ! array_key_exists( $file, self::$animated ) ) {
			$extension = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

			self::$animated[ $file ] = ( 'png' === $extension && self::png_animates( $file ) ) || ( 'webp' === $extension && self::webp_animates( $file ) );
		}

		return self::$animated[ $file ];
	}

	/**
	 * Whether a PNG has an `acTL` chunk. It only has to come before `IDAT`, and any
	 * amount of metadata can stand ahead of it, so this walks the chunks rather
	 * than reading a fixed head of the file.
	 *
	 * @param string $file An absolute path.
	 */
	private static function png_animates( string $file ): bool {
		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a local file's chunk headers, and one that cannot be read is simply not known to animate.

		if ( false === $handle ) {
			return false;
		}

		$animated = false;

		fseek( $handle, self::PNG_SIGNATURE_BYTES );

		for ( $chunk = 0; $chunk < self::PNG_CHUNKS_READ; $chunk++ ) {
			$header = fread( $handle, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $header || 8 !== strlen( $header ) || 'IDAT' === substr( $header, 4, 4 ) ) {
				break;
			}

			if ( 'acTL' === substr( $header, 4, 4 ) ) {
				$animated = true;
				break;
			}

			$length = unpack( 'N', substr( $header, 0, 4 ) );

			// The chunk's data, then its checksum.
			fseek( $handle, ( is_array( $length ) ? (int) $length[1] : 0 ) + 4, SEEK_CUR );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $animated;
	}

	/**
	 * Whether a WebP's extended header says it animates.
	 *
	 * @param string $file An absolute path.
	 */
	private static function webp_animates( string $file ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local file's first bytes, and one that cannot be read is simply not known to animate.
		$head = (string) @file_get_contents( $file, false, null, 0, self::WEBP_HEADER_BYTES );

		return self::WEBP_HEADER_BYTES === strlen( $head )
			&& 'WEBP' === substr( $head, 8, 4 )
			&& 'VP8X' === substr( $head, 12, 4 )
			&& 0 !== ( ord( $head[20] ) & self::WEBP_ANIMATION_FLAG );
	}

	/**
	 * A file's modified time.
	 *
	 * @param string $file An absolute path.
	 * @return int|false False when there is no such file.
	 */
	private static function modified_at( string $file ) {
		if ( ! array_key_exists( $file, self::$modified ) ) {
			self::$modified[ $file ] = is_file( $file ) ? filemtime( $file ) : false;
		}

		return self::$modified[ $file ];
	}

	/**
	 * A file's real width, from its own header: a file name can say anything, and
	 * a width attribute says what it is drawn at, so neither names its size key.
	 *
	 * @param string $file An absolute path.
	 */
	private static function width_of( string $file ): int {
		if ( ! array_key_exists( $file, self::$widths ) ) {
			$size = wp_getimagesize( $file );

			self::$widths[ $file ] = is_array( $size ) ? (int) $size[0] : 0;
		}

		return self::$widths[ $file ];
	}
}
