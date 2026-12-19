<?php
/**
 * REST routes: lock, checkout, Stripe webhook.
 *
 * @package Xtra
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public and webhook REST API.
 */
class Xtra_Rest {

	public const NS = 'xtra/v1';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NS,
			'/lock',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'lock' ),
				'permission_callback' => array( __CLASS__, 'public_permission' ),
			)
		);
		register_rest_route(
			self::NS,
			'/unlock',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'unlock' ),
				'permission_callback' => array( __CLASS__, 'public_permission' ),
			)
		);
		register_rest_route(
			self::NS,
			'/checkout',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'checkout' ),
				'permission_callback' => array( __CLASS__, 'public_permission' ),
			)
		);
		register_rest_route(
			self::NS,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Logged-out donors: valid wp_rest nonce is enough.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function public_permission( WP_REST_Request $request ): bool {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! $nonce ) {
			$nonce = $request->get_param( '_wpnonce' );
		}
		return (bool) wp_verify_nonce( (string) $nonce, 'wp_rest' );
	}

	/**
	 * Lock selected cells as pending.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function lock( WP_REST_Request $request ) {
		if ( ! Xtra_Plugin::stripe_configured() ) {
			return new WP_Error(
				'not_configured',
				__( 'Payments are not configured yet. You can view the grid, but checkout is unavailable.', 'xtra' ),
				array( 'status' => 400 )
			);
		}

		$rate_error = self::enforce_lock_rate_limit();
		if ( is_wp_error( $rate_error ) ) {
			return $rate_error;
		}

		$position_id = absint( $request->get_param( 'position_id' ) );
		$cells_in    = $request->get_param( 'cells' );
		if ( $position_id < 1 || get_post_type( $position_id ) !== Xtra_Cpt::POST_TYPE ) {
			return new WP_Error( 'bad_position', __( 'That position was not found.', 'xtra' ), array( 'status' => 404 ) );
		}
		if ( ! is_array( $cells_in ) || empty( $cells_in ) ) {
			return new WP_Error( 'no_cells', __( 'Select at least one hour.', 'xtra' ), array( 'status' => 400 ) );
		}

		$meta     = Xtra_Cpt::get_meta( $position_id );
		$schedule = $meta['schedule'];
		$rate     = (int) $meta['hourly_monthly_rate'];
		if ( $rate < 1 ) {
			return new WP_Error( 'no_rate', __( 'This position does not have a monthly rate set.', 'xtra' ), array( 'status' => 400 ) );
		}

		$cells = array();
		$seen  = array();
		foreach ( $cells_in as $cell ) {
			if ( ! is_array( $cell ) ) {
				continue;
			}
			$dow  = isset( $cell['dow'] ) ? (int) $cell['dow'] : 0;
			$hour = isset( $cell['hour'] ) ? (int) $cell['hour'] : -1;
			if ( ! Xtra_Cpt::is_lockable( $schedule, $dow, $hour ) ) {
				return new WP_Error( 'bad_cell', __( 'One of the selected hours is not available to sponsor.', 'xtra' ), array( 'status' => 400 ) );
			}
			$key = $dow . '-' . $hour;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$cells[]      = array(
				'dow'  => $dow,
				'hour' => $hour,
			);
		}

		if ( empty( $cells ) ) {
			return new WP_Error( 'no_cells', __( 'Select at least one hour.', 'xtra' ), array( 'status' => 400 ) );
		}

		$max_cells = max( 1, Xtra_Plugin::max_lock_cells() );
		if ( count( $cells ) > $max_cells ) {
			return new WP_Error(
				'too_many_cells',
				sprintf(
					/* translators: %d maximum hours */
					__( 'Please select at most %d hours at a time.', 'xtra' ),
					$max_cells
				),
				array( 'status' => 400 )
			);
		}

		$held = self::pending_cells_for_ip();
		$max_held = max( 1, Xtra_Plugin::max_pending_cells_per_ip() );
		if ( ( $held + count( $cells ) ) > $max_held ) {
			return new WP_Error(
				'pending_cap',
				__( 'You already have hours reserved. Please complete checkout or go back to the grid to release them.', 'xtra' ),
				array( 'status' => 429 )
			);
		}

		$ids = Xtra_Db::lock_cells( $position_id, $cells, $rate );
		if ( is_wp_error( $ids ) ) {
			$ids->add_data( array( 'status' => 409 ) );
			return $ids;
		}

		$token = wp_generate_password( 32, false, false );
		$ttl   = Xtra_Plugin::pending_minutes() * 60;
		set_transient(
			'xtra_lock_' . $token,
			array(
				'ids'         => $ids,
				'position_id' => $position_id,
				'created'     => time(),
				'ip'          => Xtra_Plugin::client_ip(),
			),
			$ttl
		);
		self::remember_ip_lock( $token, count( $ids ), $ttl );

		$amount = $rate * count( $ids );

		return rest_ensure_response(
			array(
				'ok'             => true,
				'token'          => $token,
				'sponsorship_ids'=> $ids,
				'count'          => count( $ids ),
				'amount_cents'   => $amount,
				'amount_label'   => Xtra_Plugin::format_aud( $amount ),
				'pending_minutes'=> Xtra_Plugin::pending_minutes(),
			)
		);
	}

	/**
	 * Release a pending hold when the visitor goes back to the grid.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function unlock( WP_REST_Request $request ) {
		$token = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$lock  = $token !== '' ? get_transient( 'xtra_lock_' . $token ) : false;
		if ( ! is_array( $lock ) || empty( $lock['ids'] ) ) {
			return rest_ensure_response(
				array(
					'ok'       => true,
					'released' => 0,
				)
			);
		}

		$ids  = array_map( 'intval', (array) $lock['ids'] );
		$rows = Xtra_Db::get_rows_by_ids( $ids );
		foreach ( $rows as $row ) {
			$session_id = isset( $row->stripe_session_id ) ? (string) $row->stripe_session_id : '';
			if ( $session_id !== '' ) {
				Xtra_Stripe::expire_checkout_session( $session_id );
			}
		}

		$released = Xtra_Db::release_pending_ids( $ids );
		delete_transient( 'xtra_lock_' . $token );
		self::forget_ip_lock( $token );

		return rest_ensure_response(
			array(
				'ok'       => true,
				'released' => $released,
			)
		);
	}

	/**
	 * Create Stripe Checkout Session for a lock token.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function checkout( WP_REST_Request $request ) {
		if ( ! Xtra_Plugin::stripe_configured() ) {
			return new WP_Error(
				'not_configured',
				__( 'Payments are not configured yet. You can view the grid, but checkout is unavailable.', 'xtra' ),
				array( 'status' => 400 )
			);
		}

		$token = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$lock  = $token !== '' ? get_transient( 'xtra_lock_' . $token ) : false;
		if ( ! is_array( $lock ) || empty( $lock['ids'] ) ) {
			return new WP_Error(
				'lock_expired',
				__( 'Your reservation has expired. Please select the hours again.', 'xtra' ),
				array( 'status' => 410 )
			);
		}

		$first = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
		$last  = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$phone = sanitize_text_field( (string) $request->get_param( 'phone' ) );
		$address = sanitize_text_field( (string) $request->get_param( 'address' ) );
		$suburb  = sanitize_text_field( (string) $request->get_param( 'suburb' ) );
		$state   = strtoupper( sanitize_text_field( (string) $request->get_param( 'state' ) ) );
		$postcode = sanitize_text_field( (string) $request->get_param( 'postcode' ) );
		$message = sanitize_textarea_field( (string) $request->get_param( 'message' ) );
		$terms   = (bool) $request->get_param( 'terms' );
		$return  = esc_url_raw( (string) $request->get_param( 'return_url' ) );

		// Defaults if absent: news off (no newsletter connected yet), hour-start off.
		$opt_in_news_param = $request->get_param( 'opt_in_news' );
		$opt_in_news       = null === $opt_in_news_param ? false : (bool) $opt_in_news_param;
		$opt_in_hour_param = $request->get_param( 'opt_in_hour_start' );
		$opt_in_hour_start = null === $opt_in_hour_param ? false : (bool) $opt_in_hour_param;

		if ( $first === '' || $last === '' ) {
			return new WP_Error( 'name', __( 'Please enter your first and last name.', 'xtra' ), array( 'status' => 400 ) );
		}
		if ( $email === '' || ! is_email( $email ) ) {
			return new WP_Error( 'email', __( 'Please enter a valid email address.', 'xtra' ), array( 'status' => 400 ) );
		}
		if ( $postcode !== '' && ! preg_match( '/^[0-9]{4}$/', $postcode ) ) {
			return new WP_Error( 'postcode', __( 'Please enter a 4-digit postcode, or leave the address blank.', 'xtra' ), array( 'status' => 400 ) );
		}
		if ( ! $terms ) {
			return new WP_Error(
				'terms',
				__( 'Please accept the terms and conditions.', 'xtra' ),
				array( 'status' => 400 )
			);
		}

		$rows = Xtra_Db::get_rows_by_ids( $lock['ids'] );
		$live = array();
		foreach ( $rows as $row ) {
			if ( empty( $row->ended_at ) && $row->status === 'pending' ) {
				$live[] = $row;
			}
		}
		if ( count( $live ) !== count( $lock['ids'] ) ) {
			return new WP_Error(
				'lock_expired',
				__( 'Your reservation has expired. Please select the hours again.', 'xtra' ),
				array( 'status' => 410 )
			);
		}

		$donor = array(
			'name'             => trim( $first . ' ' . $last ),
			'email'            => $email,
			'phone'            => $phone,
			'address'          => $address,
			'suburb'           => $suburb,
			'state'            => $state,
			'postcode'         => $postcode,
			'message'          => $message,
			'opt_in_news'      => $opt_in_news ? 1 : 0,
			'opt_in_hour_start'=> $opt_in_hour_start ? 1 : 0,
		);

		$sep     = str_contains( $return, '?' ) ? '&' : '?';
		$success = $return . $sep . 'xtra_success=1&session_id={CHECKOUT_SESSION_ID}';
		$cancel  = $return . $sep . 'xtra_cancelled=1&session_id={CHECKOUT_SESSION_ID}';

		$session = Xtra_Stripe::create_checkout_session( $live, $donor, $success, $cancel );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		if ( empty( $session['url'] ) ) {
			return new WP_Error( 'no_url', __( 'Stripe did not return a checkout URL.', 'xtra' ), array( 'status' => 502 ) );
		}

		$fresh = Xtra_Db::get_rows_by_ids( $lock['ids'] );
		Xtra_Mail::checkout_received( $fresh );

		return rest_ensure_response(
			array(
				'ok'  => true,
				'url' => (string) $session['url'],
			)
		);
	}

	/**
	 * Stripe webhook. Signature required.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function webhook( WP_REST_Request $request ) {
		$payload   = $request->get_body();
		$sig       = (string) $request->get_header( 'stripe-signature' );
		$secret    = (string) Xtra_Plugin::options()['stripe_webhook_secret'];

		error_log( 'Xtra Webhook Received. Sig present: ' . ( $sig !== '' ? 'yes' : 'no' ) );

		if ( $secret === '' ) {
			error_log( 'Xtra Webhook Error: No secret configured.' );
			return new WP_Error( 'no_secret', __( 'Webhook secret is not configured.', 'xtra' ), array( 'status' => 500 ) );
		}
		if ( ! Xtra_Stripe::verify_signature( $payload, $sig, $secret ) ) {
			error_log( 'Xtra Webhook Error: Invalid Stripe signature.' );
			return new WP_Error( 'bad_sig', __( 'Invalid Stripe signature.', 'xtra' ), array( 'status' => 400 ) );
		}

		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) ) {
			error_log( 'Xtra Webhook Error: Invalid JSON.' );
			return new WP_Error( 'bad_json', __( 'Invalid JSON.', 'xtra' ), array( 'status' => 400 ) );
		}

		error_log( 'Xtra Webhook Event: ' . ( $event['type'] ?? 'unknown' ) );

		$result = Xtra_Stripe::handle_event( $event );
		if ( is_wp_error( $result ) ) {
			error_log( 'Xtra Webhook Error: ' . $result->get_error_message() );
			return $result;
		}

		error_log( 'Xtra Webhook Handled Successfully.' );
		return rest_ensure_response( array( 'received' => true ) );
	}

	/**
	 * Reject lock floods from one IP.
	 *
	 * @return true|WP_Error
	 */
	private static function enforce_lock_rate_limit() {
		$ip     = Xtra_Plugin::client_ip();
		$key    = 'xtra_lock_rl_' . md5( $ip );
		$window = max( 60, Xtra_Plugin::lock_rate_window() );
		$limit  = max( 1, Xtra_Plugin::lock_rate_limit() );
		$count  = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return new WP_Error(
				'rate_limited',
				__( 'Too many reservation attempts. Please wait a few minutes and try again.', 'xtra' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $key, $count + 1, $window );
		return true;
	}

	/**
	 * Transient key for pending lock tokens held by the current IP.
	 */
	private static function ip_lock_key(): string {
		return 'xtra_lock_ip_' . md5( Xtra_Plugin::client_ip() );
	}

	/**
	 * Live pending cell count currently attributed to this IP.
	 */
	private static function pending_cells_for_ip(): int {
		$held = get_transient( self::ip_lock_key() );
		if ( ! is_array( $held ) ) {
			return 0;
		}
		$total = 0;
		foreach ( $held as $token => $count ) {
			$lock = get_transient( 'xtra_lock_' . $token );
			if ( ! is_array( $lock ) || empty( $lock['ids'] ) ) {
				continue;
			}
			$live = 0;
			foreach ( Xtra_Db::get_rows_by_ids( (array) $lock['ids'] ) as $row ) {
				if ( $row->status === 'pending' && empty( $row->ended_at ) ) {
					++$live;
				}
			}
			if ( $live > 0 ) {
				$total += $live;
			}
		}
		return $total;
	}

	/**
	 * Remember a lock token against this IP.
	 */
	private static function remember_ip_lock( string $token, int $count, int $ttl ): void {
		$key  = self::ip_lock_key();
		$held = get_transient( $key );
		if ( ! is_array( $held ) ) {
			$held = array();
		}
		$held[ $token ] = $count;
		set_transient( $key, $held, max( 60, $ttl ) );
	}

	/**
	 * Drop a lock token from this IP's pending map.
	 */
	private static function forget_ip_lock( string $token ): void {
		$key  = self::ip_lock_key();
		$held = get_transient( $key );
		if ( ! is_array( $held ) || ! isset( $held[ $token ] ) ) {
			return;
		}
		unset( $held[ $token ] );
		if ( empty( $held ) ) {
			delete_transient( $key );
			return;
		}
		set_transient( $key, $held, Xtra_Plugin::pending_minutes() * 60 );
	}
}
