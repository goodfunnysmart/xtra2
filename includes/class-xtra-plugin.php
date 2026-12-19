<?php
/**
 * Core plugin container and options.
 *
 * @package Xtra
 */

defined( 'ABSPATH' ) || exit;

/**
 * Singleton bootstrap.
 */
final class Xtra_Plugin {

	public const OPTION_KEY       = 'xtra_options';
	public const FAIL_COUNTS_KEY  = 'xtra_fail_counts';
	public const PROCESSED_EVENTS = 'xtra_processed_events';

	public const DEFAULT_PRIMARY_COLOUR = '#0c2a54';
	public const DEFAULT_ACCENT_COLOUR  = '#16bac3';
	public const DEFAULT_ACCENT_HOVER   = '#1098a0';
	public const DEFAULT_ACCENT_SOFT    = '#e6f7f8';

	/**
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Wire hooks.
	 */
	public function init(): void {
		Xtra_Db::maybe_upgrade();

		load_plugin_textdomain( 'xtra', false, dirname( plugin_basename( XTRA_FILE ) ) . '/languages' );

		Xtra_Cpt::init();
		Xtra_Admin::init();
		Xtra_Public::init();
		Xtra_Rest::init();
		Xtra_Cron::init();
	}

	/**
	 * Default option values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'stripe_pk'             => '',
			'stripe_sk'             => '',
			'stripe_webhook_secret' => '',
			'from_name'             => get_bloginfo( 'name' ),
			'from_email'            => (string) get_option( 'admin_email' ),
			'pending_minutes'       => 15,
			'terms_url'             => '',
			'portal_login_url'      => '',
			'privacy_url'           => '',
			'receipt_logo_id'       => 0,
			'receipt_issuer_name'   => get_bloginfo( 'name' ),
			'receipt_abn'           => '',
			'receipt_address'       => '',
			'receipt_dgr_statement' => '',
			'primary_colour'        => self::DEFAULT_PRIMARY_COLOUR,
			'accent_colour'         => self::DEFAULT_ACCENT_COLOUR,
		);
	}

	/**
	 * Normalise a hex colour to #rrggbb, or return the fallback.
	 *
	 * Accepts #rgb, rgb, #rrggbb, and rrggbb. Blank or invalid values use $fallback.
	 *
	 * @param mixed  $value    Raw colour.
	 * @param string $fallback Fallback hex (#rrggbb).
	 */
	public static function sanitize_hex_colour( $value, string $fallback ): string {
		$fallback = strtolower( $fallback );
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return $fallback;
		}
		$hex = strtolower( trim( (string) $value ) );
		if ( $hex === '' ) {
			return $fallback;
		}
		if ( $hex[0] !== '#' ) {
			$hex = '#' . $hex;
		}
		if ( preg_match( '/^#([0-9a-f]{3})$/', $hex, $m ) ) {
			$hex = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
		}
		if ( ! preg_match( '/^#[0-9a-f]{6}$/', $hex ) ) {
			return $fallback;
		}
		return $hex;
	}

	/**
	 * Mix two #rrggbb colours. $weight is the share of $hex_a (0–1).
	 */
	public static function mix_hex_colours( string $hex_a, string $hex_b, float $weight ): string {
		$weight = max( 0.0, min( 1.0, $weight ) );
		$a      = self::hex_to_rgb( $hex_a );
		$b      = self::hex_to_rgb( $hex_b );
		$rgb    = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$rgb[ $i ] = (int) round( ( $a[ $i ] * $weight ) + ( $b[ $i ] * ( 1 - $weight ) ) );
		}
		return sprintf( '#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2] );
	}

	/**
	 * @return array{0:int,1:int,2:int}
	 */
	private static function hex_to_rgb( string $hex ): array {
		$hex = ltrim( self::sanitize_hex_colour( $hex, '#000000' ), '#' );
		return array(
			hexdec( substr( $hex, 0, 2 ) ),
			hexdec( substr( $hex, 2, 2 ) ),
			hexdec( substr( $hex, 4, 2 ) ),
		);
	}

	/**
	 * Resolved brand colours, with defaults when unset or blank.
	 *
	 * @return array{primary:string,accent:string,accent_hover:string,accent_soft:string,accent_disabled:string,primary_soft:string}
	 */
	public static function brand_colours(): array {
		$opts    = self::options();
		$primary = self::sanitize_hex_colour( $opts['primary_colour'] ?? '', self::DEFAULT_PRIMARY_COLOUR );
		$accent  = self::sanitize_hex_colour( $opts['accent_colour'] ?? '', self::DEFAULT_ACCENT_COLOUR );

		$accent_hover = ( $accent === self::DEFAULT_ACCENT_COLOUR )
			? self::DEFAULT_ACCENT_HOVER
			: self::mix_hex_colours( $accent, '#000000', 0.82 );
		$accent_soft  = ( $accent === self::DEFAULT_ACCENT_COLOUR )
			? self::DEFAULT_ACCENT_SOFT
			: self::mix_hex_colours( $accent, '#ffffff', 0.12 );

		return array(
			'primary'         => $primary,
			'accent'          => $accent,
			'accent_hover'    => $accent_hover,
			'accent_soft'     => $accent_soft,
			'accent_disabled' => self::mix_hex_colours( $accent, '#1f2933', 0.55 ),
			'primary_soft'    => self::mix_hex_colours( $primary, '#ffffff', 0.10 ),
		);
	}

	/**
	 * Inline CSS custom properties for the public .xtra wrapper.
	 */
	public static function brand_css_variables(): string {
		$c = self::brand_colours();
		return sprintf(
			'--xtra-primary:%1$s;--xtra-accent:%2$s;--xtra-accent-hover:%3$s;--xtra-accent-soft:%4$s;--xtra-accent-disabled:%5$s;--xtra-primary-soft:%6$s;',
			$c['primary'],
			$c['accent'],
			$c['accent_hover'],
			$c['accent_soft'],
			$c['accent_disabled'],
			$c['primary_soft']
		);
	}

	/**
	 * Merged saved options.
	 *
	 * @return array<string, mixed>
	 */
	public static function options(): array {
		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$merged                    = array_merge( self::defaults(), $saved );
		$merged['primary_colour']  = self::sanitize_hex_colour( $merged['primary_colour'] ?? '', self::DEFAULT_PRIMARY_COLOUR );
		$merged['accent_colour']   = self::sanitize_hex_colour( $merged['accent_colour'] ?? '', self::DEFAULT_ACCENT_COLOUR );
		return $merged;
	}

	/**
	 * Persist a subset of options.
	 *
	 * @param array<string, mixed> $values Values to merge.
	 */
	public static function update_options( array $values ): void {
		$current = self::options();
		update_option( self::OPTION_KEY, array_merge( $current, $values ) );
	}

	/**
	 * Whether both publishable and secret keys are present.
	 */
	public static function stripe_configured(): bool {
		$o = self::options();
		return ( $o['stripe_pk'] !== '' && $o['stripe_sk'] !== '' );
	}

	/**
	 * Maximum hours a visitor may lock in one request.
	 */
	public static function max_lock_cells(): int {
		return (int) apply_filters( 'xtra_max_lock_cells', 8 );
	}

	/**
	 * Maximum lock attempts per IP in the rate-limit window.
	 */
	public static function lock_rate_limit(): int {
		return (int) apply_filters( 'xtra_lock_rate_limit', 12 );
	}

	/**
	 * Rate-limit window for public lock requests, in seconds.
	 */
	public static function lock_rate_window(): int {
		return (int) apply_filters( 'xtra_lock_rate_window', 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Maximum live pending cells one IP may hold at once.
	 */
	public static function max_pending_cells_per_ip(): int {
		return (int) apply_filters( 'xtra_max_pending_cells_per_ip', 8 );
	}

	/**
	 * Best-effort visitor IP for public rate limits.
	 */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$ip = sanitize_text_field( $ip );
		return $ip !== '' ? $ip : 'unknown';
	}

	/**
	 * Pending lock window in minutes.
	 */
	public static function pending_minutes(): int {
		$minutes = (int) self::options()['pending_minutes'];
		if ( $minutes < 5 ) {
			$minutes = 5;
		}
		if ( $minutes > 120 ) {
			$minutes = 120;
		}
		return $minutes;
	}

	/**
	 * Format cents as AUD display (no currency code).
	 */
	public static function format_aud( int $cents ): string {
		return '$' . number_format( $cents / 100, 2, '.', ',' );
	}

	/**
	 * Weekday short labels, 1 = Monday.
	 *
	 * @return array<int, string>
	 */
	public static function day_labels(): array {
		return array(
			1 => __( 'Mon', 'xtra' ),
			2 => __( 'Tue', 'xtra' ),
			3 => __( 'Wed', 'xtra' ),
			4 => __( 'Thu', 'xtra' ),
			5 => __( 'Fri', 'xtra' ),
			6 => __( 'Sat', 'xtra' ),
			7 => __( 'Sun', 'xtra' ),
		);
	}

	/**
	 * Full weekday names, 1 = Monday.
	 *
	 * @return array<int, string>
	 */
	public static function day_names(): array {
		return array(
			1 => __( 'Monday', 'xtra' ),
			2 => __( 'Tuesday', 'xtra' ),
			3 => __( 'Wednesday', 'xtra' ),
			4 => __( 'Thursday', 'xtra' ),
			5 => __( 'Friday', 'xtra' ),
			6 => __( 'Saturday', 'xtra' ),
			7 => __( 'Sunday', 'xtra' ),
		);
	}

	/**
	 * Hour label, e.g. 9 → "9:00".
	 */
	public static function hour_label( int $hour ): string {
		return sprintf( '%d:00', $hour );
	}

	/**
	 * Cell label, e.g. "Tue 9:00".
	 */
	public static function cell_label( int $dow, int $hour ): string {
		$days = self::day_labels();
		$day  = $days[ $dow ] ?? (string) $dow;
		return $day . ' ' . self::hour_label( $hour );
	}

	/**
	 * End of current calendar month in the WordPress timezone.
	 * If that instant is under an hour away, use the end of next month.
	 */
	public static function end_of_cancel_month(): DateTimeImmutable {
		$tz  = wp_timezone();
		$now = new DateTimeImmutable( 'now', $tz );
		$end = $now->modify( 'last day of this month' )->setTime( 23, 59, 59 );
		if ( $end->getTimestamp() <= $now->getTimestamp() + 3600 ) {
			$end = $now->modify( 'last day of next month' )->setTime( 23, 59, 59 );
		}
		return $end;
	}

	/**
	 * MySQL datetime in WP local time.
	 */
	public static function now_mysql(): string {
		return current_time( 'mysql' );
	}
}
