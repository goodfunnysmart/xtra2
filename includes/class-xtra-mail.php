<?php
/**
 * Hard-coded wp_mail templates (Australian English).
 *
 * @package Xtra
 */

defined( 'ABSPATH' ) || exit;

/**
 * Outbound email.
 */
class Xtra_Mail {

	/**
	 * Send a message using plugin from-name / from-email.
	 */
	public static function send( string $to, string $subject, string $body ): bool {
		if ( $to === '' || ! is_email( $to ) ) {
			return false;
		}
		$opts = Xtra_Plugin::options();
		$from_name  = sanitize_text_field( (string) $opts['from_name'] );
		$from_email = sanitize_email( (string) $opts['from_email'] );
		if ( $from_email === '' ) {
			$from_email = (string) get_option( 'admin_email' );
		}

		$headers = array(
			'Content-Type: text/plain; charset=UTF-8',
			'From: ' . $from_name . ' <' . $from_email . '>',
		);

		$subject = apply_filters( 'xtra_mail_subject', $subject, $to );
		$body    = apply_filters( 'xtra_mail_body', $body, $to );

		$ok = (bool) wp_mail( $to, $subject, $body, $headers );
		if ( ! $ok ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Xtra_Mail::send failed for ' . $to . ' subject=' . $subject );
		}
		return $ok;
	}

	/**
	 * Send an HTML email (with plain-text key content already in the HTML).
	 *
	 * @param string $to      Recipient.
	 * @param string $subject Subject.
	 * @param string $html    HTML body.
	 * @param string $plain   Optional plain-text fallback, set as the PHPMailer AltBody (multipart/alternative).
	 */
	public static function send_html( string $to, string $subject, string $html, string $plain = '' ): bool {
		if ( $to === '' || ! is_email( $to ) ) {
			return false;
		}
		$opts = Xtra_Plugin::options();
		$from_name  = sanitize_text_field( (string) $opts['from_name'] );
		$from_email = sanitize_email( (string) $opts['from_email'] );
		if ( $from_email === '' ) {
			$from_email = (string) get_option( 'admin_email' );
		}

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . $from_name . ' <' . $from_email . '>',
		);

		$subject = apply_filters( 'xtra_mail_subject', $subject, $to );
		$html    = apply_filters( 'xtra_mail_html_body', $html, $to, $plain );

		$alt_cb = null;
		if ( $plain !== '' ) {
			$alt_cb = static function ( $phpmailer ) use ( $plain ) {
				if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'AltBody' ) ) {
					$phpmailer->AltBody = $plain;
				}
			};
			add_action( 'phpmailer_init', $alt_cb );
		}

		$ok = (bool) wp_mail( $to, $subject, $html, $headers );

		if ( null !== $alt_cb ) {
			remove_action( 'phpmailer_init', $alt_cb );
		}
		if ( ! $ok ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Xtra_Mail::send_html failed for ' . $to . ' subject=' . $subject );
		}
		return $ok;
	}

	/**
	 * Org + role labels from a row.
	 *
	 * @param object $row Sponsorship row.
	 * @return array{org:string, role:string}
	 */
	private static function context_from_row( object $row ): array {
		$position_id = (int) $row->position_id;
		$org         = (string) get_post_meta( $position_id, Xtra_Cpt::META_ORG, true );
		$role        = get_the_title( $position_id );
		if ( $org === '' ) {
			$org = get_bloginfo( 'name' );
		}
		if ( $role === '' ) {
			$role = __( 'staff position', 'xtra' );
		}
		return array(
			'org'  => $org,
			'role' => $role,
		);
	}

	/**
	 * Bullet list of cells.
	 *
	 * @param array<int, object> $rows Rows.
	 */
	private static function hours_list( array $rows ): string {
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = '- ' . Xtra_Plugin::cell_label( (int) $row->dow, (int) $row->hour );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Monthly total for a set of rows (rate × hours, stored per cell).
	 *
	 * @param array<int, object> $rows Rows.
	 */
	private static function monthly_total( array $rows ): int {
		$total = 0;
		foreach ( $rows as $row ) {
			$total += (int) $row->amount_cents;
		}
		return $total;
	}

	/**
	 * Stripe customer id from the first row/payment that has one.
	 *
	 * @param array<int, object> $rows Rows or payments.
	 */
	public static function customer_id_from( array $rows ): string {
		foreach ( $rows as $row ) {
			$cid = isset( $row->stripe_customer_id ) ? (string) $row->stripe_customer_id : '';
			if ( $cid !== '' ) {
				return $cid;
			}
		}
		return '';
	}

	/**
	 * Plain-text "Manage your sponsorship" block (empty when no URL).
	 */
	public static function manage_block_text( string $url ): string {
		if ( $url === '' ) {
			return '';
		}
		return sprintf(
			"%s:\n%s\n%s\n\n",
			__( 'Manage your sponsorship', 'xtra' ),
			$url,
			__( 'Enter your email at the link to update your card or cancel.', 'xtra' )
		);
	}

	/**
	 * HTML "Manage your sponsorship" block (empty when no URL).
	 */
	public static function manage_block_html( string $url ): string {
		if ( $url === '' ) {
			return '';
		}
		return '<p style="margin:0 0 4px;"><a href="' . esc_url( $url ) . '" style="color:#0b57d0;font-weight:bold;">' . esc_html__( 'Manage your sponsorship', 'xtra' ) . '</a></p>'
			. '<p style="margin:0 0 16px;color:#555;font-size:13px;">' . esc_html__( 'Enter your email at the link to update your card or cancel.', 'xtra' ) . '</p>';
	}

	/**
	 * Checkout received — cells are pending.
	 *
	 * @param array<int, object> $rows Rows.
	 */
	public static function checkout_received( array $rows ): void {
		if ( empty( $rows ) ) {
			return;
		}
		$first   = $rows[0];
		$ctx     = self::context_from_row( $first );
		$minutes = Xtra_Plugin::pending_minutes();
		$subject = sprintf(
			/* translators: %s organisation name */
			__( 'We have reserved your hours — %s', 'xtra' ),
			$ctx['org']
		);
		$body = sprintf(
			"Hello %s,\n\nThank you for choosing to sponsor hours of the %s at %s.\n\nWe have reserved the following hours for %d minutes while you complete payment:\n\n%s\n\nMonthly amount: %s AUD\n\nIf payment is not completed in time, the hours will be released for others.\n\n%s\n",
			$first->donor_name !== '' ? $first->donor_name : __( 'there', 'xtra' ),
			$ctx['role'],
			$ctx['org'],
			$minutes,
			self::hours_list( $rows ),
			Xtra_Plugin::format_aud( self::monthly_total( $rows ) ),
			$ctx['org']
		);
		self::send( (string) $first->donor_email, $subject, $body );
	}

	/**
	 * Payment confirmed.
	 *
	 * @param array<int, object> $rows        Rows.
	 * @param string             $portal_url  Customer portal URL.
	 * @return bool Whether wp_mail reported success.
	 */
	public static function payment_confirmed( array $rows, string $portal_url ): bool {
		if ( empty( $rows ) ) {
			return false;
		}
		$first   = $rows[0];
		$ctx     = self::context_from_row( $first );
		$subject = sprintf(
			/* translators: %s organisation name */
			__( 'Your monthly sponsorship is confirmed — %s', 'xtra' ),
			$ctx['org']
		);
		$portal_block = $portal_url !== ''
			? self::manage_block_text( $portal_url ) . __( 'Cancelling takes effect at the end of the calendar month.', 'xtra' ) . "\n\n"
			: '';
		$body = sprintf(
			"Hello %s,\n\nYour sponsorship is confirmed. You are funding the following hours every week:\n\n%s\n\nMonthly amount: %s AUD\n\n%sThank you for supporting this work.\n\n%s\n",
			$first->donor_name !== '' ? $first->donor_name : __( 'there', 'xtra' ),
			self::hours_list( $rows ),
			Xtra_Plugin::format_aud( self::monthly_total( $rows ) ),
			$portal_block,
			$ctx['org']
		);
		return self::send( (string) $first->donor_email, $subject, $body );
	}

	/**
	 * Cancel scheduled for end of calendar month.
	 *
	 * @param array<int, object> $rows      Rows.
	 * @param string             $cancel_at MySQL datetime.
	 */
	public static function cancel_scheduled( array $rows, string $cancel_at ): void {
		if ( empty( $rows ) ) {
			return;
		}
		$first = $rows[0];
		$ctx   = self::context_from_row( $first );
		$date  = mysql2date( get_option( 'date_format' ), $cancel_at );
		$subject = sprintf(
			/* translators: 1: date, 2: organisation */
			__( 'Your sponsorship will end on %1$s — %2$s', 'xtra' ),
			$date,
			$ctx['org']
		);
		$body = sprintf(
			"Hello %s,\n\nYour monthly sponsorship of the %s at %s has been scheduled to end on %s.\n\nUntil then you continue to fund:\n\n%s\n\nMonthly amount until then: %s AUD\n\nThe hours will become available for others after that date.\n\n%s%s\n",
			$first->donor_name !== '' ? $first->donor_name : __( 'there', 'xtra' ),
			$ctx['role'],
			$ctx['org'],
			$date,
			self::hours_list( $rows ),
			Xtra_Plugin::format_aud( self::monthly_total( $rows ) ),
			self::manage_block_text( Xtra_Stripe::manage_url( self::customer_id_from( $rows ) ) ),
			$ctx['org']
		);
		self::send( (string) $first->donor_email, $subject, $body );
	}

	/**
	 * Cells released.
	 *
	 * @param array<int, object> $rows Rows.
	 */
	public static function cell_released( array $rows ): void {
		if ( empty( $rows ) ) {
			return;
		}
		$first   = $rows[0];
		$ctx     = self::context_from_row( $first );
		$subject = sprintf(
			/* translators: %s organisation name */
			__( 'Your sponsored hours have been released — %s', 'xtra' ),
			$ctx['org']
		);
		$body = sprintf(
			"Hello %s,\n\nThe following hours of the %s at %s are no longer sponsored and are available again:\n\n%s\n\nThank you for the support you have already given.\n\n%s%s\n",
			$first->donor_name !== '' ? $first->donor_name : __( 'there', 'xtra' ),
			$ctx['role'],
			$ctx['org'],
			self::hours_list( $rows ),
			self::manage_block_text( Xtra_Stripe::manage_url( self::customer_id_from( $rows ) ) ),
			$ctx['org']
		);
		self::send( (string) $first->donor_email, $subject, $body );
	}


	/**
	 * Hour-start notice for a single sponsored cell (opt-in only; caller filters).
	 *
	 * @param object $row Sponsorship row.
	 * @return bool Whether wp_mail reported success.
	 */
	public static function hour_start( object $row ): bool {
		$email = isset( $row->donor_email ) ? (string) $row->donor_email : '';
		if ( $email === '' || ! is_email( $email ) ) {
			return false;
		}
		$ctx   = self::context_from_row( $row );
		$dow   = (int) $row->dow;
		$hour  = (int) $row->hour;
		$days  = Xtra_Plugin::day_names();
		$day   = $days[ $dow ] ?? (string) $dow;
		$when  = $day . ' ' . Xtra_Plugin::hour_label( $hour );
		$name  = ( isset( $row->donor_name ) && $row->donor_name !== '' )
			? (string) $row->donor_name
			: __( 'there', 'xtra' );

		$subject = sprintf(
			/* translators: 1: weekday and hour, 2: organisation */
			__( 'Your %1$s hour is starting — %2$s', 'xtra' ),
			$when,
			$ctx['org']
		);
		$body = sprintf(
			"Hello %s,\n\nRight now, the %s hour you sponsor is beginning.\n\nBecause of you, the %s at %s is available this hour for the people who need that time. That is a real hour of care, made possible by your monthly gift.\n\nThank you for making this hour possible.\n\n%s%s\n",
			$name,
			$when,
			$ctx['role'],
			$ctx['org'],
			self::manage_block_text( Xtra_Stripe::manage_url( self::customer_id_from( array( $row ) ) ) ),
			$ctx['org']
		);
		return self::send( $email, $subject, $body );
	}

	/**
	 * Ask a sponsor to update their card after a failed invoice.
	 *
	 * @param array<int, object> $rows       Rows.
	 * @param string             $manage_url Manage-your-sponsorship URL.
	 */
	public static function payment_failed( array $rows, string $manage_url ): void {
		if ( empty( $rows ) ) {
			return;
		}
		$first = $rows[0];
		$ctx   = self::context_from_row( $first );
		$subject = sprintf(
			/* translators: %s organisation name */
			__( 'Please update your card to keep your sponsorship — %s', 'xtra' ),
			$ctx['org']
		);
		$body = sprintf(
			"Hello %s,\n\nWe could not take the latest monthly payment for your sponsorship of the %s at %s.\n\nYour hours:\n\n%s\n\nMonthly amount: %s AUD\n\nPlease update your card using the Manage your sponsorship link below. If we still cannot take payment after the grace period, the hours will be released and the subscription will be cancelled so you are not billed later.\n\n%sThank you for supporting this work.\n\n%s\n",
			$first->donor_name !== '' ? $first->donor_name : __( 'there', 'xtra' ),
			$ctx['role'],
			$ctx['org'],
			self::hours_list( $rows ),
			Xtra_Plugin::format_aud( self::monthly_total( $rows ) ),
			self::manage_block_text( $manage_url ),
			$ctx['org']
		);
		self::send( (string) $first->donor_email, $subject, $body );
	}

	/**
	 * Email a single payment receipt.
	 */
	public static function payment_receipt( object $payment ): bool {
		if ( empty( $payment->donor_email ) || ! is_email( (string) $payment->donor_email ) ) {
			return false;
		}
		Xtra_Db::ensure_receipt_number( (int) $payment->id );
		$payment = Xtra_Db::get_payment( (int) $payment->id );
		if ( ! $payment ) {
			return false;
		}
		$issuer  = Xtra_Receipts::issuer_details();
		$subject = sprintf(
			/* translators: 1: receipt number, 2: issuer name */
			__( 'Donation receipt %1$s — %2$s', 'xtra' ),
			(string) $payment->receipt_number,
			$issuer['name'] !== '' ? $issuer['name'] : get_bloginfo( 'name' )
		);
		$manage = Xtra_Stripe::manage_url( self::customer_id_from( array( $payment ) ) );
		$plain  = Xtra_Receipts::payment_receipt_body( $payment, $manage );
		$html   = Xtra_Receipts::payment_receipt_html( $payment, $manage );
		return self::send_html(
			(string) $payment->donor_email,
			$subject,
			$html,
			$plain
		);
	}

	/**
	 * Subject line for an annual FY donation summary.
	 */
	public static function annual_summary_subject( string $fy ): string {
		$issuer = Xtra_Receipts::issuer_details();
		return sprintf(
			/* translators: 1: financial year label, 2: issuer name */
			__( 'Donation summary %1$s — %2$s', 'xtra' ),
			Xtra_Receipts::financial_year_short_label( $fy ),
			$issuer['name'] !== '' ? $issuer['name'] : get_bloginfo( 'name' )
		);
	}

	/**
	 * Email an annual financial-year donation summary (HTML, receipt branding, plain-text fallback).
	 * Assigns receipt numbers to any payment that lacks one before rendering.
	 *
	 * @param array<int, object> $payments Successful payments in the FY.
	 */
	public static function annual_summary( string $fy, string $donor_name, string $donor_email, array $payments ): bool {
		if ( $donor_email === '' || ! is_email( $donor_email ) || empty( $payments ) ) {
			return false;
		}
		$fresh = array();
		foreach ( $payments as $payment ) {
			Xtra_Db::ensure_receipt_number( (int) $payment->id );
			$reloaded = Xtra_Db::get_payment( (int) $payment->id );
			$fresh[]  = $reloaded ? $reloaded : $payment;
		}
		$manage = Xtra_Stripe::manage_url( self::customer_id_from( $fresh ) );
		return self::send_html(
			$donor_email,
			self::annual_summary_subject( $fy ),
			Xtra_Receipts::annual_summary_html( $fy, $donor_name, $donor_email, $fresh, $manage ),
			Xtra_Receipts::annual_summary_body( $fy, $donor_name, $donor_email, $fresh, $manage )
		);
	}
}
