<?php
/**
 * The Image CDN card's view model.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns what the cloud says into the states `plans/phase_105.md` `105.8g` drew
 * (`templates/partial-image-cdn.php`). Words and arithmetic only: every figure
 * and price is read from the cloud's answer, so a plan changed in the console
 * reaches this card without a release, and nothing here decides what a plan
 * allows.
 *
 * **A count that cannot be read is a dash, never a zero** (`plans/phase_74.md`
 * decision 3).
 *
 * @phpstan-type Site array{on: bool, paused_url: string|null, images: int, sizes: int, billing_url: string, traffic_url: string, plans_url: string, error?: string}
 */
final class Brawnbase_Image_Cdn_Card {

	/** What a figure reads when it could not be read. */
	private const UNREAD = '—';

	/**
	 * The card's view model.
	 *
	 * @param array<string, mixed>|WP_Error $cloud The cloud's answer.
	 * @param array<string, mixed>          $site  What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	public static function view_model( $cloud, array $site ): array {
		$vm = is_array( $cloud ) ? self::from_cloud( $cloud, $site ) : self::unreadable( $site );

		// While the CDN is on, which `from_cloud()` allows only on a plan. A
		// paused or stopped card keeps showing it, drawn locked as the CDN's
		// own switch is: the Worker goes on refusing while either lasts.
		if ( is_array( $cloud ) && true === $vm['on'] && is_array( $cloud['hotlink'] ?? null ) ) {
			$vm['hotlink'] = self::hotlink( $cloud['hotlink'], $site, true === $vm['locked'] );
		}

		if ( isset( $site['error'] ) && '' !== $site['error'] ) {
			$vm['error'] = $site['error'];
		}

		return $vm;
	}

	/**
	 * The rail's badge: how far through the allowance, once that is worth
	 * saying, and otherwise *CDN on* while it serves (`plans/phase_113.md`
	 * `113.2`, as the canvas draws it). Nothing while it is off, not on the
	 * plan, stopped, paused or unread, and never *CDN on* while the traffic
	 * ceiling holds it: the card's own states, read the same way.
	 *
	 * @param array<string, mixed>|WP_Error $cloud  The cloud's answer.
	 * @param bool                          $paused Whether the site is paused (`Brawnbase_Containment::paused_view_model()`).
	 * @return array{label: string, tone: string} An empty label draws no badge.
	 */
	public static function badge( $cloud, bool $paused ): array {
		$none = array(
			'label' => '',
			'tone'  => '',
		);

		if ( $paused || ! is_array( $cloud ) || true !== ( $cloud['on'] ?? false ) || true !== ( $cloud['on_plan'] ?? false ) || 'takedown' === ( $cloud['disabled_reason'] ?? null ) ) {
			return $none;
		}

		$shares  = array();
		$usage   = is_array( $cloud['usage'] ?? null ) ? $cloud['usage'] : null;
		$traffic = is_array( $cloud['traffic'] ?? null ) ? $cloud['traffic'] : null;

		if ( null !== $usage && ( true === ( $usage['near'] ?? false ) || in_array( $cloud['state'] ?? '', array( 'past_billed', 'past_own', 'cap_reached' ), true ) ) ) {
			$shares[] = self::int( $usage['percent_used'] ?? 0 );
		}

		// The traffic limit warns too (`plans/phase_74.md` `74.3e`): the larger share is the one to see.
		if ( null !== $traffic && ( true === ( $traffic['near'] ?? false ) || true === ( $traffic['held'] ?? false ) ) ) {
			$shares[] = self::int( $traffic['percent_used'] ?? 0 );
		}

		if ( array() === $shares ) {
			if ( self::is_held( $cloud ) ) {
				return $none;
			}

			return array(
				'label' => __( 'CDN on', 'brawnbase' ),
				'tone'  => '',
			);
		}

		return array(
			'label' => sprintf(
				/* translators: %d: how much of the month's allowance or traffic limit is used, as a percentage. */
				__( '%d%%', 'brawnbase' ),
				max( $shares )
			),
			'tone'  => 'warn',
		);
	}

	/**
	 * The states the cloud's answer can reach.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @param array<string, mixed> $site  What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function from_cloud( array $cloud, array $site ): array {
		$on = true === ( $cloud['on'] ?? false );

		if ( 'takedown' === ( $cloud['disabled_reason'] ?? null ) ) {
			return self::stopped( $on );
		}

		if ( true !== ( $cloud['on_plan'] ?? false ) ) {
			return self::free( $cloud, $site );
		}

		if ( null !== $site['paused_url'] ) {
			return self::paused( $cloud, $on, $site['paused_url'] );
		}

		if ( $on && self::is_held( $cloud ) ) {
			return self::held( $cloud, $site );
		}

		return $on ? self::traffic_near( self::on( $cloud, $site ), $cloud, $site ) : self::off( $cloud, $site );
	}

	/**
	 * Whether the account's sites are held at their monthly traffic ceiling
	 * (`plans/phase_74.md` `74.3c`, `74.3e`): the cloud withholds the signing
	 * key, so every image here loads from this site again.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 */
	private static function is_held( array $cloud ): bool {
		$traffic = is_array( $cloud['traffic'] ?? null ) ? $cloud['traffic'] : array();

		return 'traffic_ceiling' === ( $cloud['disabled_reason'] ?? null ) || true === ( $traffic['held'] ?? false );
	}

	/**
	 * Held at the traffic ceiling: never broken, back on the 1st, and what
	 * raises it. The switch stays the customer's.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @param array<string, mixed> $site  What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function held( array $cloud, array $site ): array {
		$usage   = is_array( $cloud['usage'] ?? null ) ? self::figures( $cloud, false ) : self::unread_figures( $cloud );
		$traffic = is_array( $cloud['traffic'] ?? null ) ? $cloud['traffic'] : array();

		return array(
			'on'        => true,
			'locked'    => false,
			'disclosed' => true,
			'chip'      => self::chip( __( 'Traffic limit reached', 'brawnbase' ), 'incomplete' ),
			'usage'     => $usage + array(
				'note'  => array(
					'text' => sprintf(
						/* translators: %s: when the limit resets, such as "Dec 1" or "the month resets". */
						__( 'Your sites reached this month’s image traffic limit, so every image loads from your own server until %s. None of them break. Each paid site adds to the limit, or contact support to raise it.', 'brawnbase' ),
						self::until_reset( $traffic['resets_on'] ?? '' )
					),
					'warn' => true,
					'link' => self::traffic_link( $site ),
				),
				'stats' => self::stats( $cloud ),
			),
		);
	}

	/**
	 * Near the traffic ceiling: said before it is reached, beside whatever the
	 * count says, never instead of it.
	 *
	 * @param array<string, mixed> $vm    The card's view model so far.
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @param array<string, mixed> $site  What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function traffic_near( array $vm, array $cloud, array $site ): array {
		$traffic = is_array( $cloud['traffic'] ?? null ) ? $cloud['traffic'] : array();

		if ( true !== ( $traffic['near'] ?? false ) || ! isset( $vm['usage'] ) || ! is_array( $vm['usage'] ) ) {
			return $vm;
		}

		$percent = self::int( $traffic['percent_used'] ?? 0 );
		$resets  = self::until_reset( $traffic['resets_on'] ?? '' );
		$text    = true === ( $traffic['lower_bound'] ?? false )
			? sprintf(
				/* translators: 1: the share of the limit used, at least. 2: when the limit resets, such as "Dec 1" or "the month resets". */
				__( 'Your sites have used at least %1$d%% of this month’s image traffic limit. At the limit, images load from your own server until %2$s, and none of them break.', 'brawnbase' ),
				$percent,
				$resets
			)
			: sprintf(
				/* translators: 1: the share of the limit used. 2: when the limit resets, such as "Dec 1" or "the month resets". */
				__( 'Your sites have used %1$d%% of this month’s image traffic limit. At the limit, images load from your own server until %2$s, and none of them break.', 'brawnbase' ),
				$percent,
				$resets
			);
		$note = is_array( $vm['usage']['note'] ?? null ) ? $vm['usage']['note'] : null;

		// Whatever the state already says (a bill, a cap, a count it cannot
		// read) stays, chip and all; the traffic sentence joins it as a warning.
		if ( null !== $note ) {
			$vm['usage']['note'] = array(
				'text' => $note['text'] . ' ' . $text,
				'warn' => true,
				'link' => self::traffic_link( $site ),
			);

			return $vm;
		}

		$vm['chip']          = self::chip( __( 'Near your traffic limit', 'brawnbase' ), 'incomplete' );
		$vm['usage']['note'] = array(
			'text' => $text,
			'warn' => true,
			'link' => self::traffic_link( $site ),
		);

		return $vm;
	}

	/**
	 * This month's traffic, beside the sentence that says how much of the
	 * limit is used (`plans/phase_74.md` `74.3m`): Billing's Image traffic
	 * section, each site's share and each day.
	 *
	 * @param array<string, mixed> $site What only this site knows.
	 * @phpstan-param Site $site
	 * @return array{label: string, url: string}
	 */
	private static function traffic_link( array $site ): array {
		return array(
			'label' => __( 'See this month’s traffic', 'brawnbase' ),
			'url'   => $site['traffic_url'],
		);
	}

	/**
	 * Hotlink protection's switch (`plans/phase_74.md` `74.3m`, the copy
	 * `74.3i` approved): off by default, refusing this site's images on other
	 * websites' pages. While on, the requests it refused this month, or that
	 * none are counted yet, never a zero for a count not read
	 * (`plans/phase_74.md` decision 3). The other sites allowed are Billing's,
	 * so this links there.
	 *
	 * @param array<string, mixed> $hotlink The cloud's `hotlink`.
	 * @param array<string, mixed> $site    What only this site knows.
	 * @param bool                 $locked  The card is paused or stopped.
	 * @phpstan-param Site $site
	 * @return array{on: bool, locked: bool, refused: string|null, allow: array{label: string, url: string}}
	 */
	private static function hotlink( array $hotlink, array $site, bool $locked ): array {
		$on      = true === ( $hotlink['on'] ?? false );
		$refused = null;

		if ( $on ) {
			$count = $hotlink['refused'] ?? null;

			if ( ! is_numeric( $count ) ) {
				$refused = __( 'Refused requests show within the hour.', 'brawnbase' );
			} else {
				$n       = self::int( $count );
				$refused = sprintf(
					true === ( $hotlink['refused_lower_bound'] ?? false )
						/* translators: %s: how many requests were refused this month, at least. */
						? _n( 'At least %s refused this month.', 'At least %s refused this month.', $n, 'brawnbase' )
						/* translators: %s: how many requests were refused this month. */
						: _n( '%s refused this month.', '%s refused this month.', $n, 'brawnbase' ),
					self::number( $n )
				);
			}
		}

		return array(
			'on'      => $on,
			'locked'  => $locked,
			'refused' => $refused,
			'allow'   => array(
				'label' => __( 'Allow other sites', 'brawnbase' ),
				'url'   => $site['traffic_url'],
			),
		);
	}

	/**
	 * The cloud gave no answer: this site's own switch, and a way to look again.
	 *
	 * @param array<string, mixed> $site What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function unreadable( array $site ): array {
		$on = $site['on'];

		return array(
			'on'        => $on,
			'locked'    => null !== $site['paused_url'],
			'disclosed' => true,
			'chip'      => $on ? self::chip( __( 'On', 'brawnbase' ), 'success' ) : self::chip( __( 'Off', 'brawnbase' ), 'off' ),
			'usage'     => array(
				'figure'    => self::UNREAD,
				'figure_of' => '',
				'resets'    => '',
				'note'      => array(
					'text' => __( 'We can’t reach Brawnbase right now. Your images are not affected.', 'brawnbase' ),
					'warn' => false,
				),
				'retry'     => array(
					'label'   => __( 'Try again', 'brawnbase' ),
					'primary' => false,
				),
			),
		);
	}

	/**
	 * A takedown: the switch is not the customer's until support lifts it.
	 *
	 * @param bool $on Whether the switch stayed on.
	 * @return array<string, mixed>
	 */
	private static function stopped( bool $on ): array {
		return array(
			'on'        => $on,
			'locked'    => true,
			'disclosed' => true,
			'chip'      => self::chip( __( 'Stopped', 'brawnbase' ), 'incomplete' ),
			'usage'     => array(
				'figure'    => self::UNREAD,
				'figure_of' => '',
				'resets'    => '',
				'note'      => array(
					'text' => __( 'The Image CDN was stopped on this site, so every image loads from your own server. Contact support to start it again.', 'brawnbase' ),
					'warn' => true,
				),
			),
		);
	}

	/**
	 * A plan with no images, which keeps what Free has.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @param array<string, mixed> $site  What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function free( array $cloud, array $site ): array {
		$names = array();
		$sizes = array();

		foreach ( is_array( $cloud['plans'] ?? null ) ? $cloud['plans'] : array() as $plan ) {
			if ( is_array( $plan ) && is_string( $plan['name'] ?? null ) ) {
				$names[] = $plan['name'];
				$sizes[] = self::number( self::int( $plan['included_sizes'] ?? 0 ) );
			}
		}

		return array(
			'on'        => false,
			'locked'    => true,
			'disclosed' => false,
			'chip'      => self::chip( array() === $names ? __( 'Paid plans', 'brawnbase' ) : self::listed( $names ), 'off' ),
			'plans'     => array(
				'text'  => array() === $names
					? __( 'Your Asset Library images already load from the CDN on Free. Serving every image on this site is part of a paid plan.', 'brawnbase' )
					: sprintf(
						/* translators: 1: the plans that include it. 2: what each includes. */
						__( 'Your Asset Library images already load from the CDN on Free. Serving every image on this site is part of %1$s, with %2$s new sizes a month.', 'brawnbase' ),
						self::listed( $names ),
						self::listed( $sizes )
					),
				'label' => __( 'See what each plan includes', 'brawnbase' ),
				'url'   => $site['plans_url'],
			),
		);
	}

	/**
	 * Off, with the check before turning on.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @param array<string, mixed> $site  What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function off( array $cloud, array $site ): array {
		$included = self::included( $cloud );
		$billing  = self::billing( $cloud );

		if ( $billing['on'] ) {
			$past = null === $billing['cap']
				? sprintf(
					/* translators: %s: the rate, such as "$1 per 1,000". */
					__( 'Past the allowance, new sizes are %s through your usage billing.', 'brawnbase' ),
					$billing['rate']
				)
				: sprintf(
					/* translators: 1: the rate, such as "$1 per 1,000". 2: the spending cap. */
					__( 'Past the allowance, new sizes are %1$s through your usage billing, up to your %2$s cap. After that they load from your own server until the month resets.', 'brawnbase' ),
					$billing['rate'],
					$billing['cap']
				);
		} else {
			$past = __( 'If you reach the allowance, new sizes load from your own server until the month resets. Nothing costs extra unless usage billing is on.', 'brawnbase' );
		}

		return array(
			'on'        => false,
			'locked'    => false,
			'disclosed' => true,
			'chip'      => self::chip( __( 'Off', 'brawnbase' ), 'off' ),
			'preflight' => array(
				'images'   => self::number( $site['images'] ),
				'sizes'    => self::number( $site['sizes'] ),
				'included' => null === $included ? self::UNREAD : self::number( $included ),
				'past'     => $past,
			),
		);
	}

	/**
	 * Paused: it keeps its state, and cannot change it.
	 *
	 * @param array<string, mixed> $cloud      The cloud's answer.
	 * @param bool                 $on         Whether the switch is on.
	 * @param string               $paused_url Where the pause is lifted.
	 * @return array<string, mixed>
	 */
	private static function paused( array $cloud, bool $on, string $paused_url ): array {
		$usage = is_array( $cloud['usage'] ?? null ) ? self::figures( $cloud, false ) : self::unread_figures( $cloud );

		return array(
			'on'        => $on,
			'locked'    => true,
			'disclosed' => true,
			'chip'      => self::chip( __( 'Paused', 'brawnbase' ), 'paused' ),
			'usage'     => $usage + array(
				'note'   => array(
					'text' => __( 'This site is paused, so the switch is locked and no new sizes are converted. New sizes load from your own server, and sizes already converted stay on the CDN. Lift the pause in Brawnbase to carry on.', 'brawnbase' ),
					'warn' => true,
				),
				'action' => array(
					'label'   => __( 'Open in Brawnbase', 'brawnbase' ),
					'url'     => $paused_url,
					'primary' => false,
				),
			),
		);
	}

	/**
	 * On: chosen by the count, unless the site itself cannot be reached.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @param array<string, mixed> $site  What only this site knows.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function on( array $cloud, array $site ): array {
		$base = array(
			'on'        => true,
			'locked'    => false,
			'disclosed' => true,
		);

		if ( ! is_array( $cloud['usage'] ?? null ) ) {
			return $base + array(
				'chip'  => self::chip( __( 'On', 'brawnbase' ), 'success' ),
				'usage' => self::unread_figures( $cloud ) + array(
					'note'  => array(
						'text' => __( 'We can’t read this month’s count right now. Your images are not affected.', 'brawnbase' ),
						'warn' => false,
					),
					'retry' => array(
						'label'   => __( 'Try again', 'brawnbase' ),
						'primary' => false,
					),
				),
			);
		}

		$since       = $cloud['unreachable_since'] ?? null;
		$unreachable = is_string( $since ) && false !== strtotime( $since );
		$usage       = self::figures( $cloud, ! $unreachable );
		$stats       = self::stats( $cloud );

		if ( $unreachable ) {
			return $base + array(
				'chip'  => self::chip( __( 'Can’t reach this site', 'brawnbase' ), 'incomplete' ),
				'usage' => $usage + array(
					'note'  => array(
						'text' => sprintf(
							/* translators: 1: when it started. 2: this site's host. */
							__( 'Since %1$s Brawnbase can’t fetch images from %2$s. Your images are all still loading: new sizes come from your own server, and every size already converted stays on the CDN. A firewall, a security plugin or a password on the site is the usual cause.', 'brawnbase' ),
							wp_date( 'M j, g:i a', (int) strtotime( $since ) ),
							self::host( $cloud )
						),
						'warn' => true,
					),
					'retry' => array(
						'label'   => __( 'Check again', 'brawnbase' ),
						'primary' => true,
					),
				),
			);
		}

		return $base + self::by_count( $cloud, $site, $usage, $stats );
	}

	/**
	 * The states the count alone chooses.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @param array<string, mixed> $site  What only this site knows.
	 * @param array<string, mixed> $usage The figures.
	 * @param array<string, mixed> $stats The stats.
	 * @phpstan-param Site $site
	 * @return array<string, mixed>
	 */
	private static function by_count( array $cloud, array $site, array $usage, array $stats ): array {
		$counts   = is_array( $cloud['usage'] ) ? $cloud['usage'] : array();
		$billing  = self::billing( $cloud );
		$included = self::included( $cloud ) ?? 0;
		$used     = self::int( $counts['used_sizes'] ?? 0 );
		$resets   = self::until_reset( $counts['resets_on'] ?? '' );
		$state    = $cloud['state'] ?? '';

		if ( 'past_billed' === $state ) {
			$billed = self::int( $counts['billed_sizes'] ?? 0 );

			return array(
				'chip'  => self::chip( __( 'Past your allowance', 'brawnbase' ), 'incomplete' ),
				'usage' => array_replace_recursive(
					$usage,
					self::billed_bar( $cloud, $billing, $included, $billed, __( 'Only once the cap is reached', 'brawnbase' ) )
				) + array(
					'note'   => array(
						'text' => sprintf(
							/* translators: 1: sizes past the allowance. 2: what they add to the next bill. */
							__( '%1$s sizes past your allowance so far, %2$s on your next bill. Each one is billed once. Keeping and serving it after that is part of your plan.', 'brawnbase' ),
							self::number( $billed ),
							self::money( self::int( $counts['charge_cents'] ?? 0 ) )
						),
						'warn' => false,
					),
					'action' => self::billing_action( __( 'Change your cap', 'brawnbase' ), $site, false ),
					'stats'  => $stats,
				),
			);
		}

		if ( 'cap_reached' === $state ) {
			return array(
				'chip'  => self::chip( __( 'Cap reached', 'brawnbase' ), 'incomplete' ),
				'usage' => array_replace_recursive(
					$usage,
					self::billed_bar( $cloud, $billing, $included, null, __( 'New sizes are here now', 'brawnbase' ) )
				) + array(
					'note'   => array(
						'text' => sprintf(
							/* translators: 1: the spending cap. 2: the date new sizes resume. */
							__( 'You reached your %1$s cap, so nothing more will be charged. New sizes load from your own server until %2$s, and every size already converted stays on the CDN.', 'brawnbase' ),
							$billing['cap'] ?? '',
							$resets
						),
						'warn' => true,
					),
					'action' => self::billing_action( __( 'Raise your cap', 'brawnbase' ), $site, true ),
					'stats'  => $stats,
				),
			);
		}

		if ( 'past_own' === $state ) {
			return array(
				'chip'  => self::chip( __( 'Allowance used', 'brawnbase' ), 'incomplete' ),
				'usage' => $usage + array(
					'note'   => array(
						'text' => sprintf(
							/* translators: %s: the date new sizes resume. */
							__( 'Your images are all still loading. New sizes come from your own server until %s, and every size already converted stays on the CDN.', 'brawnbase' ),
							$resets
						),
						'warn' => true,
					),
					'action' => self::billing_action( __( 'Turn on usage billing', 'brawnbase' ), $site, true ),
					'stats'  => $stats,
				),
			);
		}

		if ( true === ( $counts['near'] ?? false ) ) {
			$left = self::number( max( 0, $included - $used ) );

			return array(
				'chip'  => self::chip( __( 'Near your allowance', 'brawnbase' ), 'incomplete' ),
				'usage' => $usage + array(
					'note'  => array(
						'text' => $billing['on']
							? sprintf(
								/* translators: 1: sizes left this month. 2: the rate, such as "$1 per 1,000". */
								__( 'You have %1$s new sizes left this month. After that, new sizes are %2$s through your usage billing.', 'brawnbase' ),
								$left,
								$billing['rate']
							)
							: sprintf(
								/* translators: 1: sizes left this month. 2: the date the allowance resets. 3: the rate, such as "$1 per 1,000". */
								__( 'You have %1$s new sizes left this month. After that, new sizes load from your own server until %2$s. Turn on usage billing to keep converting at %3$s.', 'brawnbase' ),
								$left,
								$resets,
								$billing['rate']
							),
						'warn' => true,
					),
					'stats' => $stats,
				) + ( $billing['on'] ? array() : array( 'action' => self::billing_action( __( 'Turn on usage billing', 'brawnbase' ), $site, false ) ) ),
			);
		}

		return array(
			'chip'  => self::chip( __( 'Serving images', 'brawnbase' ), 'success' ),
			'usage' => $usage + array( 'stats' => $stats ),
		);
	}

	/**
	 * The figures every state with a count shares. `$converting` is false while
	 * held, paused or unable to reach the site: new sizes already come from the
	 * site's own server then, so what is *left* would say nothing true.
	 *
	 * @param array<string, mixed> $cloud      The cloud's answer, with a `usage`.
	 * @param bool                 $converting Whether the CDN converts new sizes now.
	 * @return array<string, mixed>
	 */
	private static function figures( array $cloud, bool $converting ): array {
		$counts   = is_array( $cloud['usage'] ) ? $cloud['usage'] : array();
		$used     = self::int( $counts['used_sizes'] ?? 0 );
		$included = self::included( $cloud );
		$past     = null !== $included && $used > $included;

		// The panel's own heading says *New image sizes this month*
		// (`plans/phase_113.md` `113.2`), so the figure says only what it is out of.
		$figures = array(
			'figure'    => self::number( $used ),
			'figure_of' => null === $included
				? ''
				: sprintf(
					/* translators: %s: the month's allowance. */
					$past ? __( 'past the %s included', 'brawnbase' ) : __( 'of %s included', 'brawnbase' ),
					self::number( $included )
				),
			'resets'    => '' === self::date( $counts['resets_on'] ?? '' ) ? '' : sprintf(
				/* translators: %s: the date the allowance resets. */
				__( 'Resets %s', 'brawnbase' ),
				self::date( $counts['resets_on'] ?? '' )
			),
		);

		if ( null !== $included ) {
			$figures['bar'] = array(
				'included_pct'   => min( 100, self::int( $counts['percent_used'] ?? 0 ) ),
				'included_label' => sprintf(
					/* translators: %s: the month's allowance. */
					__( '%s new sizes a month', 'brawnbase' ),
					self::number( $included )
				),
				'billed_pct'     => null,
				'own_label'      => __( 'Already-converted sizes stay on the CDN', 'brawnbase' ),
				'label'          => sprintf(
					/* translators: 1: sizes used. 2: the month's allowance. */
					__( '%1$s of %2$s included sizes used this month', 'brawnbase' ),
					self::number( min( $used, $included ) ),
					self::number( $included )
				),
			);
		}

		// What is left, and what happens once it is gone, under the bar
		// (`113.2`). Only while some is left and nothing says it already:
		// past it, the state's own note says what happens now, and near it,
		// the warning note gives the same count.
		if ( $converting && null !== $included && $used < $included && true !== ( $counts['near'] ?? false ) ) {
			$billing         = self::billing( $cloud );
			$figures['left'] = array(
				'count' => sprintf(
					/* translators: %s: new sizes left this month. */
					__( '%s left', 'brawnbase' ),
					self::number( $included - $used )
				),
				'then'  => self::left_then( $billing ),
			);
		}

		$sites = self::int( $counts['sites'] ?? 0 );

		if ( $sites > 1 ) {
			$figures['share'] = sprintf(
				/* translators: 1: how many sites share the allowance. 2: sizes this site has used. */
				__( 'Shared across your %1$d sites. This site has used %2$s.', 'brawnbase' ),
				$sites,
				self::number( self::int( $counts['site_sizes'] ?? 0 ) )
			);
		}

		return $figures;
	}

	/**
	 * The figures when the count is a gap: the allowance is still known.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @return array{figure: string, figure_of: string, resets: string}
	 */
	private static function unread_figures( array $cloud ): array {
		$included = self::included( $cloud );

		return array(
			'figure'    => self::UNREAD,
			'figure_of' => null === $included
				? ''
				: sprintf(
					/* translators: %s: the month's allowance. */
					__( 'of %s included', 'brawnbase' ),
					self::number( $included )
				),
			'resets'    => '',
		);
	}

	/**
	 * The billed zone of the bar.
	 *
	 * @param array<string, mixed>                            $cloud    The cloud's answer.
	 * @param array{on: bool, rate: string, cap: string|null} $billing  The terms.
	 * @param int                                             $included The month's allowance.
	 * @param int|null                                        $billed   Sizes billed, or null when the cap is reached.
	 * @param string                                          $own      The last zone's label.
	 * @return array{bar: array<string, mixed>}
	 */
	private static function billed_bar( array $cloud, array $billing, int $included, ?int $billed, string $own ): array {
		$terms = is_array( $cloud['billing'] ?? null ) ? $cloud['billing'] : array();
		$rate  = $terms['usd_per_thousand'] ?? 0;
		$cap   = self::int( $terms['spending_cap_cents'] ?? 0 );
		$fits  = is_numeric( $rate ) && (float) $rate > 0.0 ? (int) floor( $cap * 10 / (float) $rate ) : 0;

		$percent = null === $billed || 0 === $fits ? 100 : min( 100, max( 1, (int) floor( $billed * 100 / $fits ) ) );

		return array(
			'bar' => array(
				'billed_pct'  => $percent,
				'billed_rate' => $billing['rate'],
				'billed_cap'  => null === $billing['cap'] ? '' : sprintf(
					/* translators: %s: the spending cap. */
					__( 'up to your %s cap', 'brawnbase' ),
					$billing['cap']
				),
				'own_label'   => $own,
				'label'       => null === $billed
					? sprintf(
						/* translators: 1: the month's allowance. 2: sizes the cap paid for. */
						__( '%1$s included sizes and %2$s billed sizes used, the cap is reached', 'brawnbase' ),
						self::number( $included ),
						self::number( $fits )
					)
					: sprintf(
						/* translators: 1: the month's allowance. 2: sizes billed. 3: sizes the cap allows. */
						__( '%1$s included sizes used and %2$s billed sizes, out of %3$s your cap allows', 'brawnbase' ),
						self::number( $included ),
						self::number( $billed ),
						self::number( $fits )
					),
			),
		);
	}

	/**
	 * What follows the sizes left, under the bar (`113.2`): billed when usage
	 * billing is on, with its rate when the cloud gave one, and otherwise
	 * served from the site's own server.
	 *
	 * @param array{on: bool, rate: string, cap: string|null} $billing `billing()`.
	 */
	private static function left_then( array $billing ): string {
		if ( ! $billing['on'] ) {
			return __( 'before new sizes come from your own server', 'brawnbase' );
		}

		if ( '' === $billing['rate'] ) {
			return __( 'before new sizes are billed through your usage billing', 'brawnbase' );
		}

		return sprintf(
			/* translators: %s: the rate, such as "$1 per 1,000". */
			__( 'before new sizes are %s through your usage billing', 'brawnbase' ),
			$billing['rate']
		);
	}

	/**
	 * What the plan's terms say, ready to print.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @return array{on: bool, rate: string, cap: string|null}
	 */
	private static function billing( array $cloud ): array {
		$terms = is_array( $cloud['billing'] ?? null ) ? $cloud['billing'] : array();
		$rate  = $terms['rate_label'] ?? null;
		$cap   = $terms['spending_cap_cents'] ?? null;

		return array(
			'on'   => true === ( $terms['usage_billing_on'] ?? false ),
			'rate' => is_string( $rate ) ? $rate : '',
			'cap'  => is_int( $cap ) ? self::money( $cap ) : null,
		);
	}

	/**
	 * What has been kept and saved. A saving with nothing to compare is left out
	 * rather than shown as nothing saved. No traffic figure: nothing measures it
	 * until `plans/phase_74.md` `74.2`.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 * @return array{kept: string, saving?: string}
	 */
	private static function stats( array $cloud ): array {
		$stats  = is_array( $cloud['stats'] ?? null ) ? $cloud['stats'] : array();
		$source = self::int( $stats['source_bytes'] ?? 0 );
		$out    = array( 'kept' => self::number( self::int( $stats['kept_sizes'] ?? 0 ) ) );

		if ( $source > 0 ) {
			$out['saving'] = sprintf(
				/* translators: %d: a percentage, shown above the words "Smaller, than the originals, on average". */
				__( '%d%%', 'brawnbase' ),
				max( 0, (int) floor( ( 1 - self::int( $stats['converted_bytes'] ?? 0 ) / $source ) * 100 ) )
			);
		}

		return $out;
	}

	/**
	 * A link to Billing. The plugin never spends (Amendment 4, ruling 3).
	 *
	 * @param string               $label   The label.
	 * @param array<string, mixed> $site    What only this site knows.
	 * @param bool                 $primary Whether it is the main action.
	 * @phpstan-param Site $site
	 * @return array{label: string, url: string, primary: bool}
	 */
	private static function billing_action( string $label, array $site, bool $primary ): array {
		return array(
			'label'   => $label,
			'url'     => $site['billing_url'],
			'primary' => $primary,
		);
	}

	/**
	 * The month's allowance, or null where none applies.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 */
	private static function included( array $cloud ): ?int {
		$allowance = is_array( $cloud['allowance'] ?? null ) ? $cloud['allowance'] : array();
		$included  = $allowance['included_sizes'] ?? null;

		return is_int( $included ) ? $included : null;
	}

	/**
	 * This site's host, from the cloud's own record.
	 *
	 * @param array<string, mixed> $cloud The cloud's answer.
	 */
	private static function host( array $cloud ): string {
		$delivery = is_array( $cloud['delivery'] ?? null ) ? $cloud['delivery'] : array();
		$origin   = $delivery['origin'] ?? null;
		$host     = is_string( $origin ) ? wp_parse_url( $origin, PHP_URL_HOST ) : null;

		return is_string( $host ) ? $host : __( 'this site', 'brawnbase' );
	}

	/**
	 * A chip.
	 *
	 * @param string $label The label.
	 * @param string $tone  Its tone.
	 * @return array{label: string, tone: string}
	 */
	private static function chip( string $label, string $tone ): array {
		return array(
			'label' => $label,
			'tone'  => $tone,
		);
	}

	/**
	 * A list in words.
	 *
	 * @param array<int, string> $items The items.
	 */
	private static function listed( array $items ): string {
		$last = array_pop( $items );

		return array() === $items ? (string) $last : sprintf(
			/* translators: 1: the first items. 2: the last. */
			__( '%1$s and %2$s', 'brawnbase' ),
			implode( ', ', $items ),
			(string) $last
		);
	}

	/**
	 * A date as the card shows it, in UTC: the month the allowance runs on.
	 *
	 * @param mixed $date A `Y-m-d` date.
	 */
	private static function date( $date ): string {
		// `strtotime( ' 00:00:00 UTC' )` is today, so an absent date would read as today's.
		$time = is_string( $date ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? strtotime( $date . ' 00:00:00 UTC' ) : false;

		return false === $time ? '' : (string) wp_date( 'M j', $time, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * When a monthly limit resets, for "until %s": the date, or the month's
	 * reset in words when the cloud left the date out, never a blank.
	 *
	 * @param mixed $date A `Y-m-d` date.
	 */
	private static function until_reset( $date ): string {
		$day = self::date( $date );

		return '' === $day ? __( 'the month resets', 'brawnbase' ) : $day;
	}

	/**
	 * Cents as dollars, with no cents when there are none.
	 *
	 * @param int $cents An amount in cents.
	 */
	private static function money( int $cents ): string {
		return '$' . number_format_i18n( $cents / 100, 0 === $cents % 100 ? 0 : 2 );
	}

	/**
	 * A count, in the site's locale.
	 *
	 * @param int $number The count.
	 */
	private static function number( int $number ): string {
		return number_format_i18n( $number );
	}

	/**
	 * An integer from an answer that is semi-trusted.
	 *
	 * @param mixed $value The value.
	 */
	private static function int( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
