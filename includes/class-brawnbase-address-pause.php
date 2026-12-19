<?php
/**
 * A copied site stops acting as the live one (`plans/phase_112.md` `112.9`,
 * `docs/adr/0127`).
 *
 * The connection is one option in the database, so a copy of the database
 * (a staging site, a migration tool's clone) holds the live site's
 * credential. The cloud keeps the address the site connected at where no
 * search and replace reaches it, so the cloud decides: every call to it says
 * where this site runs now, and a call from somewhere else is refused with
 * `site_address_changed`. This class is the plugin's whole part in that, and
 * it is built on WordPress's own HTTP API filters, so it covers every call
 * the plugin makes to the cloud, through any path, without each one knowing:
 *
 *  - `http_request_args` adds `home_url()` and `wp_get_environment_type()`
 *    to each call that carries the site's credential;
 *  - `http_response` reads the cloud's answer: a refusal pauses, and the
 *    connection status read says whether the pause still holds;
 *  - `pre_http_request` answers every other call itself while paused, so
 *    nothing is sent until an administrator answers.
 *
 * The plugin decides nothing about addresses itself: what counts as the same
 * site (`https`, `www.`) is the cloud's comparison.
 *
 * While paused, an administrator chooses on the Brawnbase screen: *This site
 * moved here* (confirmed in Brawnbase with a second factor; the next status
 * read lifts the pause), *This is a copy* (the ordinary disconnect, which
 * forgets the connection on this copy only), or *Keep paused* (hides the
 * notice on other admin screens).
 *
 * Multisite: `Brawnbase_Multisite_Guard` refuses a network; a network
 * connected before it sends the address of the site making the call, and
 * the cloud compares it like any other.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Connection;
use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-site-identity.php';

/**
 * Pauses this site's calls to the cloud while the cloud says it runs
 * somewhere it is not connected at.
 */
final class Brawnbase_Address_Pause {

	/**
	 * The pause: both addresses as the cloud named them, why, since when,
	 * and whether an administrator hid the notice. Absent while not paused.
	 * Carried as live across a restore (`Brawnbase_Restore_Site_Identity`).
	 */
	public const OPTION = 'brawnbase_address_pause';

	/**
	 * The daily re-read while paused: the move may have been confirmed from
	 * Brawnbase while nobody opened this site's admin screens.
	 */
	public const CHECK_HOOK = 'brawnbase_address_pause_check';

	/** The header carrying `home_url()`; the cloud's `SiteAddressClaim::HOME_URL_HEADER`. */
	public const HOME_URL_HEADER = 'X-Brawnbase-Home-Url';

	/** The header carrying `wp_get_environment_type()`; the cloud's `SiteAddressClaim::ENVIRONMENT_TYPE_HEADER`. */
	public const ENVIRONMENT_TYPE_HEADER = 'X-Brawnbase-Environment-Type';

	/** The `admin-post.php` action behind *Keep paused*. */
	public const KEEP_PAUSED_ACTION = 'brawnbase_address_keep_paused';

	/**
	 * The cloud's connection status read: the one call a paused site still
	 * makes, because its answer is how the pause lifts.
	 */
	private const STATUS_PATH = '/api/wp-connect/credential';

	/** The cloud's refusal of a call from another address. */
	private const REFUSAL_CODE = 'site_address_changed';

	/** The cloud's reasons, as `SiteAddressChangeReason` names them. */
	private const REASONS = array( 'address', 'local_environment' );

	/** The code of the error a held call answers with. */
	private const HELD_CODE = 'brawnbase_address_paused';

	/**
	 * The most of a streamed refusal read back from its file: the cloud's
	 * refusal is a few hundred bytes of JSON, and a larger file is not one.
	 * The one bound, read by `Brawnbase_Cloud_Client`'s file list too.
	 */
	public const STREAMED_REFUSAL_MAX_BYTES = 65536;

	/**
	 * Hooks the three HTTP API filters, the daily re-read and the admin
	 * surfaces. Called once from `Brawnbase_Plugin::boot()`.
	 */
	public static function register(): void {
		add_filter( 'http_request_args', array( __CLASS__, 'add_headers' ), 10, 2 );
		// Last, so no earlier preemptive answer can stand in for a call
		// that must not be sent while paused.
		add_filter( 'pre_http_request', array( __CLASS__, 'hold_while_paused' ), PHP_INT_MAX, 3 );
		add_filter( 'http_response', array( __CLASS__, 'read_answer' ), 10, 3 );
		add_action( self::CHECK_HOOK, array( __CLASS__, 'check' ) );
		// However the connection goes (a disconnect, the cloud's 401, a
		// credential that no longer decrypts, the other plugin's disconnect),
		// the pause was about it and goes with it.
		add_action( 'delete_option_' . Brawnbase_Restore_Site_Identity::CONNECTION_OPTION, array( __CLASS__, 'forget' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_post_' . self::KEEP_PAUSED_ACTION, array( __CLASS__, 'handle_keep_paused' ) );
	}

	/**
	 * The pause, or null when this site is not paused.
	 *
	 * @return array{connected_url: string, seen_url: string, reason: string, paused_at: int, notice_hidden: bool}|null
	 */
	public static function current(): ?array {
		$pause = get_option( self::OPTION );

		if ( ! is_array( $pause ) || ! is_string( $pause['connected_url'] ?? null ) || ! is_string( $pause['seen_url'] ?? null ) ) {
			return null;
		}

		return array(
			'connected_url' => $pause['connected_url'],
			'seen_url'      => $pause['seen_url'],
			'reason'        => in_array( $pause['reason'] ?? null, self::REASONS, true ) ? $pause['reason'] : 'address',
			'paused_at'     => (int) ( $pause['paused_at'] ?? 0 ),
			'notice_hidden' => true === ( $pause['notice_hidden'] ?? false ),
		);
	}

	/**
	 * Whether this site is paused.
	 */
	public static function is_paused(): bool {
		return null !== self::current();
	}

	/**
	 * `http_request_args`: says where this site runs on every call that
	 * carries its credential to the cloud.
	 *
	 * @param mixed  $args The request's arguments, as earlier filters left them.
	 * @param string $url  The request's address.
	 * @return mixed
	 */
	public static function add_headers( $args, $url ) {
		if ( ! is_array( $args ) || ! self::is_credentialed_cloud_call( $args, (string) $url ) ) {
			return $args;
		}

		$args['headers'][ self::HOME_URL_HEADER ]         = home_url();
		$args['headers'][ self::ENVIRONMENT_TYPE_HEADER ] = wp_get_environment_type();

		return $args;
	}

	/**
	 * `pre_http_request`: while paused, answers every credentialed call to
	 * the cloud itself, except the status read, so this site sends nothing
	 * as the connected site until an administrator answers. Whatever answer
	 * an earlier filter prepared is replaced: none of them may be sent.
	 *
	 * @param mixed  $response A preemptive answer, or false.
	 * @param mixed  $args     The request's arguments, as earlier filters left them.
	 * @param string $url      The request's address.
	 * @return mixed
	 */
	public static function hold_while_paused( $response, $args, $url ) {
		if ( ! is_array( $args ) || ! self::is_credentialed_cloud_call( $args, (string) $url ) ) {
			return $response;
		}

		if ( self::is_status_read( (string) $url ) || ! self::is_paused() ) {
			return $response;
		}

		return new WP_Error(
			self::HELD_CODE,
			__( 'Brawnbase is paused on this site until an administrator says whether it moved here or is a copy.', 'brawnbase' )
		);
	}

	/**
	 * `http_response`: a refusal from the cloud pauses this site; the status
	 * read's `address_change` keeps the pause or lifts it.
	 *
	 * @param mixed  $response The response, as earlier filters left it.
	 * @param mixed  $args     The request's arguments.
	 * @param string $url      The request's address.
	 * @return mixed
	 */
	public static function read_answer( $response, $args, $url ) {
		if ( ! is_array( $response ) || ! is_array( $args ) || ! self::is_credentialed_cloud_call( $args, (string) $url ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		// Only a refusal or the status read can say anything about the
		// pause, so no other answer's body is decoded again here.
		if ( 409 !== $code && ! ( 200 === $code && self::is_status_read( (string) $url ) ) ) {
			return $response;
		}

		$body = self::decoded_body( $response );

		if ( ! is_array( $body ) ) {
			return $response;
		}

		if ( 409 === $code && self::REFUSAL_CODE === ( $body['error_code'] ?? null ) ) {
			self::pause( $body );
		} elseif ( 200 === $code && self::is_status_read( (string) $url ) && array_key_exists( 'address_change', $body ) ) {
			if ( is_array( $body['address_change'] ) ) {
				self::pause( $body['address_change'] );
			} else {
				self::forget();
			}
		}

		return $response;
	}

	/**
	 * The daily re-read while paused: one status read, whose answer
	 * `read_answer()` acts on.
	 */
	public static function check(): void {
		if ( ! self::is_paused() ) {
			return;
		}

		// A credential that no longer decrypts is a connection that is gone:
		// nothing remains to answer about.
		if ( null === Store::get() ) {
			self::forget();

			return;
		}

		( new Connection( BRAWNBASE_API_BASE ) )->status();
	}

	/**
	 * Ends the pause: the cloud accepts this address again, or the
	 * connection was forgotten (the *copy* answer is the ordinary disconnect).
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
		wp_clear_scheduled_hook( self::CHECK_HOOK );
	}

	/**
	 * Schedules the daily re-read while paused, where nothing has: the
	 * plugin's activation, after `deactivate()` cleared it. A pause whose
	 * connection went while this plugin was off (the other plugin's
	 * disconnect, with no `delete_option_` listener here) ends instead.
	 */
	public static function schedule_check(): void {
		if ( ! self::is_paused() ) {
			return;
		}

		if ( ! Store::exists() ) {
			self::forget();

			return;
		}

		if ( ! wp_next_scheduled( self::CHECK_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CHECK_HOOK );
		}
	}

	/**
	 * Whether a failed call failed only because of the pause: held here, or
	 * refused by the cloud as a call from another address. Either may pass
	 * unchanged once an administrator answers, so a caller keeps what it
	 * would send rather than dropping it as refused on its merits.
	 *
	 * @param WP_Error $error The failure.
	 */
	public static function is_held( WP_Error $error ): bool {
		if ( self::HELD_CODE === $error->get_error_code() ) {
			return true;
		}

		$data = $error->get_error_data();

		return is_array( $data )
			&& 409 === ( $data['status'] ?? null )
			&& is_array( $data['body'] ?? null )
			&& self::REFUSAL_CODE === ( $data['body']['error_code'] ?? null );
	}

	/**
	 * `admin_notices`: one notice on every other admin screen, to those who
	 * can answer, linking to the Brawnbase screen's card. Not on Brawnbase's
	 * own screen, which draws the card itself, and not once hidden.
	 */
	public static function render_notice(): void {
		$pause = self::current();

		if ( null === $pause || $pause['notice_hidden'] || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( null !== $screen && 'toplevel_page_' . Brawnbase_Settings_Page::PAGE_SLUG === $screen->id ) {
			return;
		}

		$why = 'local_environment' === $pause['reason']
			? sprintf(
				/* translators: %s: the address the site is connected at. */
				__( 'It is connected as %s, and WordPress now calls this a local site.', 'brawnbase' ),
				self::host_of( $pause['connected_url'] )
			)
			: sprintf(
				/* translators: 1: the address the site is connected at. 2: the address it is answering at now. */
				__( 'It is connected as %1$s and is now at %2$s.', 'brawnbase' ),
				self::host_of( $pause['connected_url'] ),
				self::host_of( $pause['seen_url'] )
			);

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Brawnbase is paused on this site.', 'brawnbase' ),
			esc_html( $why ),
			esc_url( admin_url( 'admin.php?page=' . Brawnbase_Settings_Page::PAGE_SLUG ) ),
			esc_html__( 'Say whether it moved or is a copy', 'brawnbase' )
		);
	}

	/**
	 * `admin_post_brawnbase_address_keep_paused`: hides the notice on other
	 * admin screens; the card stays, and nothing is sent.
	 */
	public static function handle_keep_paused(): void {
		check_admin_referer( self::KEEP_PAUSED_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'brawnbase' ), '', array( 'response' => 403 ) );
		}

		$pause = get_option( self::OPTION );

		if ( is_array( $pause ) ) {
			$pause['notice_hidden'] = true;
			update_option( self::OPTION, $pause, false );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . Brawnbase_Settings_Page::PAGE_SLUG ) );
		exit;
	}

	/**
	 * The card's words and links, for `templates/screen-address-paused.php`.
	 *
	 * @param array{connected_url: string, seen_url: string, reason: string, paused_at: int, notice_hidden: bool} $pause The pause.
	 * @param string                                                                                              $moved_url Where Brawnbase confirms a move.
	 * @return array<string, mixed>
	 */
	public static function view_model( array $pause, string $moved_url ): array {
		$connected   = self::host_of( $pause['connected_url'] );
		$here        = self::host_of( $pause['seen_url'] );
		$environment = wp_get_environment_type();
		$is_local    = 'local_environment' === $pause['reason'];

		return array(
			'title'            => $is_local
				? __( 'WordPress calls this a local site, so Brawnbase has paused here', 'brawnbase' )
				: __( 'This site is at a new address, so Brawnbase has paused here', 'brawnbase' ),
			'body'             => $is_local
				? __( 'Brawnbase connected this site from somewhere WordPress did not call local. Until you say which this is, this site sends Brawnbase nothing: no backups, reports or checks. That way a copy can never act as the live site.', 'brawnbase' )
				: __( 'Brawnbase knows this site at one address, and it is now answering at another. Until you say which this is, this site sends Brawnbase nothing: no backups, reports or checks. That way a copy can never act as the live site.', 'brawnbase' ),
			'connected_label'  => __( 'Connected as', 'brawnbase' ),
			'connected'        => $connected,
			'here_label'       => __( 'Now at', 'brawnbase' ),
			'here'             => $here,
			'environment_hint' => 'production' === $environment ? '' : sprintf(
				/* translators: %s: the WordPress environment type, such as staging. */
				__( 'WordPress says this is a %s site (WP_ENVIRONMENT_TYPE), so it is most likely a copy.', 'brawnbase' ),
				$environment
			),
			'leads_with_copy'  => 'production' !== $environment,
			'moved_title'      => __( 'This site moved here', 'brawnbase' ),
			'moved_body'       => sprintf(
				/* translators: %s: the address the site is connected at. */
				__( 'You confirm it in Brawnbase with your second factor. Backups resume at this address, and %s stops acting as this site.', 'brawnbase' ),
				$connected
			),
			'moved_label'      => __( 'Confirm the move in Brawnbase', 'brawnbase' ),
			'moved_url'        => $moved_url,
			'copy_title'       => __( 'This is a copy', 'brawnbase' ),
			'copy_body'        => sprintf(
				/* translators: %s: the address the site is connected at. */
				__( 'Disconnects this copy only. %s keeps its connection and its backups. You can connect this copy as a site of its own afterwards.', 'brawnbase' ),
				$connected
			),
			'copy_label'       => __( 'Disconnect this copy', 'brawnbase' ),
			'keep_label'       => __( 'Keep paused for now', 'brawnbase' ),
			'keep_note'        => __( 'hides the notice on other wp-admin pages, keeps this card', 'brawnbase' ),
			'keep_action'      => self::KEEP_PAUSED_ACTION,
			'paused_label'     => __( 'Paused here', 'brawnbase' ),
			'paused_items'     => array(
				__( 'Backups', 'brawnbase' ),
				__( 'Image usage reports', 'brawnbase' ),
				__( 'Security checks', 'brawnbase' ),
				__( 'Credential rotation', 'brawnbase' ),
			),
			'working_label'    => __( 'Still working', 'brawnbase' ),
			'working_items'    => array(
				__( 'This site and its pages', 'brawnbase' ),
				__( 'Images already on the Image CDN', 'brawnbase' ),
				/* translators: %s: the address the site is connected at. */
				sprintf( __( '%s and its backups', 'brawnbase' ), $connected ),
			),
		);
	}

	/**
	 * Records the pause the cloud described, keeping an administrator's
	 * choice to hide the notice, and schedules the daily re-read.
	 *
	 * @param array<string, mixed> $answer The cloud's `connected_url`, `seen_url` and `reason`.
	 */
	private static function pause( array $answer ): void {
		$connected = $answer['connected_url'] ?? null;
		$seen      = $answer['seen_url'] ?? null;

		if ( ! is_string( $connected ) || ! is_string( $seen ) ) {
			return;
		}

		$previous = self::current();

		update_option(
			self::OPTION,
			array(
				'connected_url' => esc_url_raw( $connected ),
				'seen_url'      => esc_url_raw( $seen ),
				'reason'        => in_array( $answer['reason'] ?? null, self::REASONS, true ) ? $answer['reason'] : 'address',
				'paused_at'     => null === $previous ? time() : $previous['paused_at'],
				'notice_hidden' => null !== $previous && $previous['notice_hidden'],
			),
			false
		);

		self::schedule_check();
	}

	/**
	 * A response's JSON body. A streamed request's body is in the file
	 * WordPress wrote it to, which a refusal's small size bounds.
	 *
	 * @param array<string, mixed> $response The response.
	 * @return mixed
	 */
	private static function decoded_body( array $response ) {
		$body = (string) wp_remote_retrieve_body( $response );

		if ( '' !== $body ) {
			return json_decode( $body, true );
		}

		// Only the cloud's JSON answer is read back: an empty file, or a
		// proxy's HTML page, would have WordPress's JSON file reader report a
		// decoding error from inside this filter.
		$file = $response['filename'] ?? null;

		// A header sent more than once comes back as a list of its values.
		$content_type = wp_remote_retrieve_header( $response, 'content-type' );
		$content_type = is_array( $content_type ) ? implode( ',', $content_type ) : $content_type;

		if ( ! str_contains( $content_type, 'json' ) ) {
			return null;
		}

		if ( ! is_string( $file ) || '' === $file || ! is_file( $file ) || 0 === filesize( $file ) || filesize( $file ) > self::STREAMED_REFUSAL_MAX_BYTES ) {
			return null;
		}

		return wp_json_file_decode( $file, array( 'associative' => true ) );
	}

	/**
	 * A call to the cloud's API that carries this site's credential: the
	 * only calls the cloud compares, and so the only ones this class touches.
	 *
	 * @param array<string, mixed> $args The request's arguments.
	 * @param string               $url  The request's address.
	 */
	private static function is_credentialed_cloud_call( array $args, string $url ): bool {
		if ( ! str_starts_with( $url, untrailingslashit( BRAWNBASE_API_BASE ) . '/api/' ) ) {
			return false;
		}

		$headers       = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		$authorization = $headers['Authorization'] ?? null;

		return is_string( $authorization ) && str_starts_with( $authorization, 'Bearer ' );
	}

	/**
	 * Whether `$url` is the connection status read.
	 *
	 * @param string $url The request's address.
	 */
	private static function is_status_read( string $url ): bool {
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return is_string( $path ) && untrailingslashit( $path ) === self::STATUS_PATH;
	}

	/**
	 * An address as a person reads it: host and path, without the scheme.
	 *
	 * @param string $url The address.
	 */
	private static function host_of( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return is_string( $host ) ? $host . untrailingslashit( is_string( $path ) ? $path : '' ) : $url;
	}
}
