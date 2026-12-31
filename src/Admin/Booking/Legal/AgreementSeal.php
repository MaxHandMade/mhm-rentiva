<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Core\LocationContext;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Helpers\AgreementText;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seals the rental agreement the renter accepted online as a
 * `rental_agreement` document of the booking.
 *
 * The booking form hands the acceptance over with the cart: when (UTC),
 * which text (its sha256) and the text itself. The booking keeps those as
 * meta; this class turns them into a sealed document once the booking
 * exists, together with what the agreement was about at that moment (the
 * business, the renter, the vehicle, the dates and the amounts).
 *
 * It runs inside the customer's checkout, so it never throws and never
 * stops the booking: a seal that fails is logged and marked on the booking,
 * and staff seal it later from the Documents box (the text is the accepted
 * one, kept in the booking's meta).
 *
 * @since 6.6.0
 */
final class AgreementSeal {

	public const DOC_TYPE = 'rental_agreement';

	public const REQUEST_KEY = 'agreement:online';

	/** A seal that failed: {at, code}. */
	public const FAILED_META = '_mhmrentiva_agreement_seal_failed';

	/** No acceptance on the booking. */
	public const COPY_NONE = 'none';

	/** Accepted, but the accepted text was not kept (bookings made before the text was stored). */
	public const COPY_MISSING = 'missing';

	/** Accepted, and the accepted text is on the booking. */
	public const COPY_KEPT = 'kept';

	/**
	 * Seal the booking's online acceptance. Returns the sealed document (the
	 * one already there, if the booking has one), or null when the booking
	 * has no acceptance with its text, or the seal failed.
	 */
	public static function seal_online( int $booking_id ): ?array {
		try {
			$existing = LegalRecord::latest( $booking_id, self::DOC_TYPE );
			if ( null !== $existing ) {
				delete_post_meta( $booking_id, self::FAILED_META );
				return $existing;
			}

			$acceptance = self::acceptance( $booking_id );
			if ( null === $acceptance || null === $acceptance['text'] ) {
				return null;
			}
			// A trashed booking takes no document (LegalRecord refuses it):
			// a refusal, not a sealing failure to mark on the booking.
			if ( LiveBooking::is_trashed( $booking_id ) ) {
				return null;
			}

			$doc = LegalRecord::seal( $booking_id, self::DOC_TYPE, self::payload( $booking_id, $acceptance ), self::REQUEST_KEY );
		} catch ( \Throwable $e ) {
			$doc = new WP_Error( 'mhmrentiva_agreement_seal_exception', $e->getMessage() );
		}

		if ( is_wp_error( $doc ) ) {
			self::report( $booking_id, 'The accepted rental agreement could not be sealed', (string) $doc->get_error_code(), true );
			return null;
		}

		delete_post_meta( $booking_id, self::FAILED_META );

		try {
			/**
			 * Fires after the agreement the renter accepted was sealed on a booking.
			 *
			 * @since 6.6.0
			 *
			 * @param int   $booking_id Booking ID.
			 * @param array $doc        The sealed `rental_agreement` envelope.
			 */
			do_action( 'mhmrentiva_agreement_frozen', $booking_id, $doc );
		} catch ( \Throwable $e ) {
			// The document is sealed; a listener's failure stays out of the checkout.
			self::report( $booking_id, 'A listener of the sealed rental agreement failed', 'mhmrentiva_agreement_listener_exception', false );
		}

		return $doc;
	}

	/**
	 * Log a failure (booking ID and code only) and, when the seal itself
	 * failed, mark it on the booking. Nothing here may reach the checkout.
	 */
	private static function report( int $booking_id, string $message, string $code, bool $mark ): void {
		try {
			AdvancedLogger::error(
				$message,
				array(
					'booking_id' => $booking_id,
					'code'       => $code,
				),
				AdvancedLogger::CATEGORY_BOOKING
			);
			if ( $mark ) {
				update_post_meta(
					$booking_id,
					self::FAILED_META,
					array(
						'at'   => time(),
						'code' => $code,
					)
				);
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Whether the booking holds a copy of the text its renter accepted:
	 * COPY_NONE, COPY_MISSING or COPY_KEPT.
	 */
	public static function text_copy( int $booking_id ): string {
		$acceptance = self::acceptance( $booking_id );
		if ( null === $acceptance ) {
			return self::COPY_NONE;
		}

		return null === $acceptance['text'] ? self::COPY_MISSING : self::COPY_KEPT;
	}

	/**
	 * The acceptance on the booking, or null when there is none. `text` is
	 * null when the text kept on the booking is missing or is not the text
	 * the version names.
	 *
	 * @return array{at:string,version:string,text:?string}|null
	 */
	private static function acceptance( int $booking_id ): ?array {
		$at      = (string) get_post_meta( $booking_id, '_mhmrentiva_terms_accepted_at', true );
		$version = (string) get_post_meta( $booking_id, '_mhmrentiva_terms_version', true );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at ) || ! preg_match( '/^[0-9a-f]{64}$/', $version ) ) {
			return null;
		}

		$text = (string) get_post_meta( $booking_id, '_mhmrentiva_terms_text', true );

		return array(
			'at'      => $at,
			'version' => $version,
			'text'    => '' !== $text && hash_equals( $version, hash( 'sha256', $text ) ) ? $text : null,
		);
	}

	/**
	 * What the sealed agreement says.
	 *
	 * @param array{at:string,version:string,text:?string} $acceptance
	 * @return array<string, mixed>
	 */
	private static function payload( int $booking_id, array $acceptance ): array {
		$text       = (string) $acceptance['text'];
		$vehicle_id = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
		$start_ts   = (int) get_post_meta( $booking_id, '_mhmrentiva_start_ts', true );
		$end_ts     = (int) get_post_meta( $booking_id, '_mhmrentiva_end_ts', true );
		$place      = self::place( $vehicle_id );
		$total      = self::meta( $booking_id, '_mhmrentiva_total_price' );
		// A request is paid whole at pickup; its deposit and remainder are 0 on
		// the booking. A full payment may still carry the deposit it was offered.
		$at_pickup  = PayAtPickup::is_marked( $booking_id );
		$prepayment = 'full' === self::meta( $booking_id, '_mhmrentiva_payment_type' ) ? $total : self::meta( $booking_id, '_mhmrentiva_deposit_amount' );

		return array(
			'acceptance'            => array(
				'method'        => 'online_checkbox',
				'at'            => (int) strtotime( $acceptance['at'] . ' UTC' ),
				'terms_version' => $acceptance['version'],
				'staff_user_id' => null,
			),
			'text_source'           => $text,
			'text_rendered_hash'    => hash( 'sha256', AgreementText::to_html( $text ) ),
			'business'              => BusinessIdentity::for_booking( $booking_id ),
			'renter'                => array(
				'name'    => self::meta( $booking_id, '_mhmrentiva_customer_name' ),
				'email'   => self::meta( $booking_id, '_mhmrentiva_customer_email' ),
				'phone'   => self::meta( $booking_id, '_mhmrentiva_customer_phone' ),
				'address' => null,
			),
			'vehicle'               => self::booked( $booking_id, $vehicle_id ),
			'rental'                => array(
				'start_ts'      => $start_ts,
				'end_ts'        => $end_ts,
				'pickup_at'     => $start_ts > 0 ? wp_date( 'Y-m-d H:i', $start_ts ) : '',
				'dropoff_at'    => $end_ts > 0 ? wp_date( 'Y-m-d H:i', $end_ts ) : '',
				'pickup_place'  => $place,
				'dropoff_place' => $place,
			),
			'services'              => self::services( $booking_id ),
			'total'                 => $total,
			'prepayment'            => $at_pickup ? '0' : $prepayment,
			'remaining'             => $at_pickup ? $total : self::meta( $booking_id, '_mhmrentiva_remaining_amount' ),
			'currency'              => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'security_deposit_note' => trim( (string) SettingsCore::get( 'mhmrentiva_booking_security_deposit_note', '' ) ),
			'cancellation'          => self::cancellation( $booking_id ),
			'status'                => 'accepted',
		);
	}

	/**
	 * What the booking takes: its vehicle, or by its name alone what was booked
	 * instead of one.
	 *
	 * @return array<string, int|string>
	 */
	private static function booked( int $booking_id, int $vehicle_id ): array {
		$vehicle = self::vehicle( $vehicle_id );
		$label   = BookingResources::label_of( $booking_id );

		return '' === $label ? $vehicle : array_merge( $vehicle, array( 'title' => $label ) );
	}

	/**
	 * The vehicle as the agreement names it.
	 *
	 * @return array<string, int|string>
	 */
	public static function vehicle( int $vehicle_id ): array {
		$vehicle = array(
			'id'           => $vehicle_id,
			'title'        => $vehicle_id > 0 ? (string) get_the_title( $vehicle_id ) : '',
			'plate'        => self::meta( $vehicle_id, '_mhmrentiva_license_plate' ),
			'brand'        => self::meta( $vehicle_id, '_mhmrentiva_brand' ),
			'model'        => self::meta( $vehicle_id, '_mhmrentiva_model' ),
			'year'         => self::meta( $vehicle_id, '_mhmrentiva_year' ),
			'transmission' => self::meta( $vehicle_id, '_mhmrentiva_transmission' ),
			'fuel_type'    => self::meta( $vehicle_id, '_mhmrentiva_fuel_type' ),
		);

		return $vehicle;
	}

	/**
	 * The vehicle's own pickup point, empty when it has none.
	 */
	private static function place( int $vehicle_id ): string {
		$location = $vehicle_id > 0 ? LocationContext::for_vehicle( $vehicle_id ) : null;

		return is_object( $location ) && isset( $location->name ) ? (string) $location->name : '';
	}

	/**
	 * The booked add-on services: title, quantity and line total.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function services( int $booking_id ): array {
		$details = get_post_meta( $booking_id, '_mhmrentiva_addon_details', true );
		if ( ! is_array( $details ) ) {
			return array();
		}

		$out = array();
		foreach ( $details as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$out[] = array(
				'title'      => is_scalar( $line['title'] ?? null ) ? (string) $line['title'] : '',
				'quantity'   => is_scalar( $line['quantity'] ?? null ) ? (string) $line['quantity'] : '1',
				'line_total' => is_scalar( $line['line_total'] ?? null ) ? (string) $line['line_total'] : '',
			);
		}

		return $out;
	}

	/**
	 * The cancellation terms the booking is under, as the renter is shown them.
	 */
	private static function cancellation( int $booking_id ): string {
		if ( ! class_exists( \MHMRentiva\Admin\Booking\Helpers\CancellationHandler::class ) ) {
			return '';
		}
		$info = \MHMRentiva\Admin\Booking\Helpers\CancellationHandler::get_cancellation_info( $booking_id );

		return is_scalar( $info['message'] ?? null ) ? wp_strip_all_tags( (string) $info['message'] ) : '';
	}

	/**
	 * A meta value as a string ('' for anything that is not a plain value).
	 */
	private static function meta( int $post_id, string $key ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		$value = get_post_meta( $post_id, $key, true );

		return is_scalar( $value ) ? (string) $value : '';
	}
}
