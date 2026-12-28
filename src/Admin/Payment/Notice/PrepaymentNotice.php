<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Notice;

use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An optional notice above the Place order button of a booking: the amount
 * the customer agrees to prepay when confirming, as text or as a tick box.
 *
 * Off by default. When on, each confirmation is recorded with the booking:
 * where it was shown, the text version, the amount and whether the page that
 * was submitted really carried the notice. "Shown" is written only for hidden
 * fields the notice printed itself: signed with the site's salt, under two
 * hours old, for the text in force, and for the amount and the very sentence
 * the page showed. Anything else is "unverified" -- a theme that removed the
 * hook, an old page, a cart changed in another tab, a request built by hand.
 *
 * The remaining-amount order pays the balance of a booking already
 * confirmed: it gets no notice and no record. Neither does a rental request
 * (pay at pickup), which prepays nothing.
 *
 * @since 6.6.0
 */
final class PrepaymentNotice {

	public const META = '_mhmrentiva_prepayment_notice';

	private const OPT_ENABLED = 'mhmrentiva_prepayment_notice_enabled';
	private const OPT_TEXT    = 'mhmrentiva_prepayment_notice_text';
	private const OPT_MODE    = 'mhmrentiva_prepayment_notice_mode';

	private const FIELD_VERSION  = 'mhmrentiva_prepayment_notice_version';
	private const FIELD_AT       = 'mhmrentiva_prepayment_notice_at';
	private const FIELD_STAMP    = 'mhmrentiva_prepayment_notice_stamp';
	private const FIELD_AMOUNT   = 'mhmrentiva_prepayment_notice_amount';
	private const FIELD_TEXT     = 'mhmrentiva_prepayment_notice_texthash';
	private const FIELD_ACCEPTED = 'mhmrentiva_prepayment_accepted';

	/**
	 * How long a printed page counts as showing the notice.
	 */
	private const STAMP_TTL = 2 * HOUR_IN_SECONDS;

	public static function register(): void {
		add_action( 'woocommerce_review_order_before_submit', array( self::class, 'render_checkout' ) );
		add_action( 'woocommerce_pay_order_before_submit', array( self::class, 'render_order_pay' ) );
		// First on the hook: before WooCommerce logs a new customer in.
		add_action( 'woocommerce_checkout_process', array( self::class, 'capture_checkout_request' ), 1 );
		add_action( 'woocommerce_checkout_process', array( self::class, 'validate_checkout' ) );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'record_checkout' ), 10, 2 );
		// After the plugin's own order-pay checks (5 and 10): a payment they
		// stopped is not recorded.
		add_action( 'woocommerce_before_pay_action', array( self::class, 'before_pay' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'store_api_update_order' ), 10, 2 );
		self::register_store_api_data();
	}

	/**
	 * Declares extensions.mhmrentiva.prepayment_accepted on the Store API
	 * checkout. Without it the Store API drops the data from the request
	 * before the order hook runs. Only while the notice is on: off, the
	 * Store API is left as it is.
	 *
	 * @return bool Whether it was registered.
	 */
	public static function register_store_api_data(): bool {
		if ( ! self::enabled() || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema' ) ) {
			return false;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER,
				'namespace'       => 'mhmrentiva',
				'schema_callback' => static fn(): array => array(
					'prepayment_accepted' => array(
						'description' => 'Whether the customer confirmed the prepayment notice.',
						'type'        => 'boolean',
						'context'     => array( 'view', 'edit' ),
						'optional'    => true,
					),
				),
				'schema_type'     => ARRAY_A,
			)
		);

		return true;
	}

	public static function enabled(): bool {
		return '1' === (string) SettingsCore::get( self::OPT_ENABLED, '0' );
	}

	/**
	 * 'text' (the notice is shown) or 'checkbox' (the customer ticks it).
	 */
	public static function mode(): string {
		return 'checkbox' === (string) SettingsCore::get( self::OPT_MODE, 'text' ) ? 'checkbox' : 'text';
	}

	/**
	 * The text with its {prepayment_amount} placeholder; an empty setting
	 * uses the built-in sentence.
	 */
	public static function template(): string {
		$text = trim( (string) SettingsCore::get( self::OPT_TEXT, '' ) );
		return '' !== $text ? $text : self::default_text();
	}

	public static function default_text(): string {
		/* translators: {prepayment_amount} is replaced with the amount, keep it as it is. */
		return __( 'When you confirm the booking you agree to make a prepayment of {prepayment_amount}.', 'mhm-rentiva' );
	}

	/**
	 * Identifies the text and mode in force: twelve hex characters.
	 */
	public static function version(): string {
		return substr( hash( 'sha256', self::mode() . "\n" . self::template() ), 0, 12 );
	}

	/**
	 * The notice as the customer reads it, plain text.
	 *
	 * @param array{surface: string, amount: float, currency: string, order_id?: int} $context
	 */
	public static function text( array $context ): string {
		$amount = html_entity_decode(
			wp_strip_all_tags( wc_price( (float) $context['amount'], array( 'currency' => (string) $context['currency'] ) ) ),
			ENT_QUOTES,
			'UTF-8'
		);
		$text   = str_replace( '{prepayment_amount}', $amount, self::template() );

		/**
		 * Filters the prepayment notice text.
		 *
		 * @since 6.6.0
		 *
		 * @param string $text    Plain text, the amount filled in.
		 * @param array  $context surface ('checkout' or 'order_pay'), amount, currency, order_id on order-pay.
		 */
		return (string) apply_filters( 'mhmrentiva_prepayment_notice_text', $text, $context );
	}

	/**
	 * The amount in minor units at the given precision.
	 */
	public static function amount_minor( float $amount, int $decimals ): int {
		return (int) round( round( $amount, $decimals ) * ( 10 ** $decimals ) );
	}

	/**
	 * The signature of a printed notice: where it was printed, which text,
	 * when, and the amount and currency it named. A page that named another
	 * amount than the order placed does not verify.
	 *
	 * @param string $context      'checkout', or the order id on order-pay.
	 * @param int    $amount_minor The amount named, in minor units at the store's precision.
	 * @param string $text_hash    text_hash() of the sentence shown.
	 */
	public static function stamp( string $context, string $version, int $at, int $amount_minor, string $currency, string $text_hash ): string {
		return hash_hmac( 'sha256', $context . '|' . $version . '|' . $at . '|' . $amount_minor . '|' . $currency . '|' . $text_hash, wp_salt( 'nonce' ) );
	}

	/**
	 * A short fingerprint of the sentence shown, filters applied: sixteen hex
	 * characters.
	 *
	 * @param array{surface: string, amount: float, currency: string, order_id?: int} $context
	 */
	public static function text_hash( array $context ): string {
		return self::fingerprint( self::text( $context ) );
	}

	/**
	 * The fingerprint of a sentence already built: sixteen hex characters.
	 */
	private static function fingerprint( string $text ): string {
		return substr( hash( 'sha256', $text ), 0, 16 );
	}

	// ------------------------------------------------------------------ display

	/**
	 * Above the Place order button of the checkout, for a cart with a booking.
	 */
	public static function render_checkout(): void {
		if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC()->cart || ! WooCommerceBridge::cart_has_booking() || PayAtPickup::covers_cart() ) {
			return;
		}

		self::render(
			array(
				'surface'  => 'checkout',
				'amount'   => (float) WC()->cart->get_total( 'edit' ),
				'currency' => get_woocommerce_currency(),
			),
			'checkout'
		);
	}

	/**
	 * Above the Pay button of the order-pay page, for the first order of a
	 * booking.
	 */
	public static function render_order_pay(): void {
		if ( ! self::enabled() ) {
			return;
		}
		$order = CheckoutJourney::pay_page_order();
		if ( ! $order instanceof \WC_Order || ! self::applies_to_order( $order ) ) {
			return;
		}

		self::render(
			array(
				'surface'  => 'order_pay',
				'amount'   => (float) $order->get_total(),
				'currency' => $order->get_currency(),
				'order_id' => $order->get_id(),
			),
			(string) $order->get_id()
		);
	}

	/**
	 * @param array{surface: string, amount: float, currency: string, order_id?: int} $context
	 */
	private static function render( array $context, string $stamp_context ): void {
		$version = self::version();
		$at      = time();
		// Built once: the sentence printed is the sentence signed.
		$text = self::text( $context );

		echo '<div class="mhm-prepayment-notice" data-mhm-prepayment-notice>';
		echo '<p class="mhm-prepayment-notice__text">' . esc_html( $text ) . '</p>';
		if ( 'checkbox' === self::mode() ) {
			echo '<p class="form-row validate-required mhm-prepayment-notice__consent">';
			echo '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">';
			echo '<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="' . esc_attr( self::FIELD_ACCEPTED ) . '" value="1"' . ( self::ticked_before_redraw() ? ' checked' : '' ) . '> ';
			echo '<span>' . esc_html__( 'I agree to make this prepayment.', 'mhm-rentiva' ) . '</span>';
			echo '&nbsp;<abbr class="required" title="' . esc_attr__( 'required', 'mhm-rentiva' ) . '">*</abbr>';
			echo '</label></p>';
		}
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::FIELD_VERSION ), esc_attr( $version ) );
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::FIELD_AT ), esc_attr( (string) $at ) );
		$amount    = self::amount_minor( (float) $context['amount'], wc_get_price_decimals() );
		$text_hash = self::fingerprint( $text );
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::FIELD_AMOUNT ), esc_attr( (string) $amount ) );
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::FIELD_TEXT ), esc_attr( $text_hash ) );
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::FIELD_STAMP ), esc_attr( self::stamp( $stamp_context, $version, $at, $amount, (string) $context['currency'], $text_hash ) ) );
		echo '</div>';
	}

	/**
	 * Whether the box was ticked when WooCommerce redrew the payment block
	 * (update_order_review posts the whole form as post_data, after its own
	 * nonce check). Without this a change of payment type silently unticked it.
	 * A full page load always starts unticked.
	 */
	private static function ticked_before_redraw(): bool {
		if ( ! wp_doing_ajax() ) {
			return false;
		}
		// The nonce WC_AJAX::update_order_review() checks, checked here again so
		// the reads below stand on their own.
		$nonce = isset( $_POST['security'] ) && is_string( $_POST['security'] ) ? sanitize_text_field( wp_unslash( $_POST['security'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'update-order-review' ) ) {
			return false;
		}
		$action = isset( $_GET['wc-ajax'] ) && is_string( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
		// Sanitized before parsing: that drops %-encoded octets from other
		// fields of this throwaway copy, but the one flag read is plain ASCII.
		$posted = isset( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ? sanitize_text_field( wp_unslash( $_POST['post_data'] ) ) : '';
		if ( 'update_order_review' !== $action || '' === $posted ) {
			return false;
		}
		$form = array();
		wp_parse_str( $posted, $form );

		return '1' === ( $form[ self::FIELD_ACCEPTED ] ?? '' );
	}

	/**
	 * A fingerprint of the whole form the last checkout_request() read: the
	 * captured fields are used again only for that very submission.
	 */
	private static string $checkout_fingerprint = '';

	/**
	 * The checkout's posted fields, once the checkout nonce WooCommerce
	 * checked is checked here again (it accepts either field name,
	 * class-wc-checkout.php). Empty when it does not verify.
	 */
	private static function checkout_request(): VerifiedRequest {
		$nonce = isset( $_POST['woocommerce-process-checkout-nonce'] ) && is_string( $_POST['woocommerce-process-checkout-nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce-process-checkout-nonce'] ) ) : '';
		if ( '' === $nonce && isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );
		}
		$verified = wp_verify_nonce( $nonce, 'woocommerce-process_checkout' );
		// Every posted field, the nonce among them: two submissions share it only
		// when they are the same form with the same answers. A form JSON cannot
		// encode (past its depth limit) gets no fingerprint, so its captured
		// fields are never reused -- otherwise every such form would share one.
		$form                       = wp_json_encode( map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) );
		self::$checkout_fingerprint = '' === $nonce || ! is_string( $form ) ? '' : hash( 'sha256', $form );

		return $verified ? VerifiedRequest::from( $_POST ) : VerifiedRequest::none();
	}

	/**
	 * The checkout's verified fields for the request in progress: the form's
	 * nonce verified now, or -- when WooCommerce has since logged a new
	 * customer in -- the fields captured on woocommerce_checkout_process for
	 * this very submission (same fingerprint). Fields captured for another
	 * submission, even with the same nonce, are never used. Known limit: a
	 * plugin that changes $_POST between the two hooks for a guest creating an
	 * account makes the fingerprint differ, and that order is recorded as
	 * unverified, not accepted -- the safe side.
	 */
	private static function current_checkout(): VerifiedRequest {
		$request = self::checkout_request();
		if ( array() !== $request->keys() ) {
			return $request;
		}
		if ( null !== self::$checkout_fields && '' !== self::$checkout_fingerprint && hash_equals( self::$checkout_fields['fingerprint'], self::$checkout_fingerprint ) ) {
			return self::$checkout_fields['request'];
		}

		return VerifiedRequest::none();
	}

	/**
	 * The order-pay form's posted fields, once the pay nonce
	 * WC_Form_Handler::pay_action() checked is checked here again. Empty when
	 * it does not verify.
	 */
	private static function pay_request(): VerifiedRequest {
		$nonce = isset( $_POST['woocommerce-pay-nonce'] ) && is_string( $_POST['woocommerce-pay-nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce-pay-nonce'] ) ) : '';
		if ( '' === $nonce && isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );
		}

		return wp_verify_nonce( $nonce, 'woocommerce-pay' ) ? VerifiedRequest::from( $_POST ) : VerifiedRequest::none();
	}

	/**
	 * Whether the box was ticked: the value the form sends, '1'.
	 */
	private static function ticked( VerifiedRequest $request ): bool {
		return '1' === $request->text( self::FIELD_ACCEPTED );
	}

	// --------------------------------------------------------------- the checkout

	/**
	 * The checkout's verified fields, taken on woocommerce_checkout_process.
	 * WooCommerce logs a guest who creates an account in (process_customer())
	 * between that hook and woocommerce_checkout_create_order, and the form's
	 * nonce, made for the guest, no longer verifies for the new user.
	 */
	/** @var array{fingerprint: string, request: VerifiedRequest}|null */
	private static ?array $checkout_fields = null;

	/**
	 * Takes the checkout's fields while the nonce still verifies (first on
	 * woocommerce_checkout_process), tied to that submission's fingerprint.
	 */
	public static function capture_checkout_request(): void {
		$request               = self::checkout_request();
		self::$checkout_fields = array(
			'fingerprint' => self::$checkout_fingerprint,
			'request'     => $request,
		);
	}

	/**
	 * Forgets the captured checkout fields. Tests only.
	 */
	public static function reset_for_tests(): void {
		self::$checkout_fields      = null;
		self::$checkout_fingerprint = '';
	}

	/**
	 * With the tick box, a booking cart is not placed unticked.
	 *
	 * A page opened as a request paid at pickup had no box. When that mode was
	 * turned off meanwhile, RequestCheckout::refuse_at_checkout() stops the
	 * order and says why; a second reason would ask for a box nobody saw.
	 */
	public static function validate_checkout(): void {
		if ( ! self::enabled() || 'checkbox' !== self::mode() || ! WooCommerceBridge::cart_has_booking() || PayAtPickup::covers_cart() ) {
			return;
		}
		$request = self::current_checkout();
		if ( PayAtPickup::released() && PayAtPickup::GATEWAY_ID === $request->text( 'payment_method' ) ) {
			return;
		}
		if ( ! self::ticked( $request ) ) {
			wc_add_notice( self::refusal_message(), 'error' );
		}
	}

	/**
	 * The checkout's record, kept on the order until its bookings exist
	 * (copy_order_rows_to_booking()).
	 *
	 * @param \WC_Order $order
	 * @param mixed     $data  The posted checkout data (unused).
	 */
	public static function record_checkout( $order, $data = array() ): void {
		unset( $data );
		if ( ! $order instanceof \WC_Order || ! self::enabled() || ! self::applies_to_order( $order ) ) {
			return;
		}

		$request               = self::current_checkout();
		self::$checkout_fields = null;
		$accepted              = 'text' === self::mode() || self::ticked( $request );
		$order->update_meta_data( self::META, self::row( $order, 'checkout', self::verify_posted( $request, 'checkout', $order ), $accepted ) );
	}

	// --------------------------------------------------------------- order-pay

	/**
	 * Order-pay: refuses an unticked box (WooCommerce does not call the
	 * gateway with an error notice), and records the notice on the order's
	 * bookings.
	 *
	 * The row records the customer's confirmation, not the payment's outcome:
	 * a later check (the terms box, the gateway's own fields, a declined card)
	 * may still stop the payment, and the next attempt adds its own row. An
	 * order with nothing to pay is completed by WooCommerce whatever this
	 * hook says; a rental order always has an amount due.
	 *
	 * @param \WC_Order $order
	 */
	public static function before_pay( $order ): void {
		if ( ! $order instanceof \WC_Order || ! self::enabled() || ! self::applies_to_order( $order ) ) {
			return;
		}

		$request = self::pay_request();
		if ( 'checkbox' === self::mode() && ! self::ticked( $request ) ) {
			wc_add_notice( self::refusal_message(), 'error' );
			return;
		}
		if ( wc_notice_count( 'error' ) > 0 ) {
			// Another check already stopped this payment.
			return;
		}

		$row = self::row( $order, 'order_pay', self::verify_posted( $request, (string) $order->get_id(), $order ), true );
		$order->update_meta_data( self::META, $row );
		$order->save();

		foreach ( self::order_booking_ids( $order ) as $booking_id ) {
			self::add_row( $booking_id, $row );
		}
	}

	// -------------------------------------------------------------- Store API

	/**
	 * The Store API shows no notice: its record is always "unverified", and
	 * with the tick box the request must carry
	 * extensions.mhmrentiva.prepayment_accepted = true or it is refused
	 * before any payment.
	 *
	 * @param \WC_Order        $order
	 * @param \WP_REST_Request $request
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the tick is missing.
	 */
	public static function store_api_update_order( $order, $request ): void {
		if ( ! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request || ! self::enabled() || ! self::applies_to_order( $order ) ) {
			return;
		}
		// The same hook runs for PUT/PATCH form updates of a draft order after
		// a failed payment; only the POST that places the order is held and
		// recorded.
		if ( 'POST' !== strtoupper( $request->get_method() ) ) {
			return;
		}

		// The Store API validated extensions against the registered schema
		// (register_store_api_data()) and left the result on the request.
		$extensions = $request['extensions'];
		$accepted   = is_array( $extensions ) && true === ( $extensions['mhmrentiva']['prepayment_accepted'] ?? null );

		if ( 'checkbox' === self::mode() && ! $accepted ) {
			// Escaped like every other message the plugin throws. The sentence has
			// no apostrophe or ampersand in any bundled locale, so the JSON text
			// reads the same as the unescaped one.
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'mhmrentiva_prepayment_not_accepted', esc_html( self::refusal_message() ), 400 );
		}

		$order->update_meta_data(
			self::META,
			self::row(
				$order,
				'store_api',
				array(
					'shown'            => 'unverified',
					'version_mismatch' => false,
					'amount_mismatch'  => false,
				),
				true
			)
		);
	}

	// ------------------------------------------------------------- the record

	/**
	 * Copies the record an order carries to a booking it made. Run once per
	 * booking when the order makes its bookings; a second run adds nothing.
	 */
	public static function copy_order_rows_to_booking( int $order_id, int $booking_id ): void {
		$order = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || $booking_id <= 0 ) {
			return;
		}
		$row = $order->get_meta( self::META, true );
		if ( ! is_array( $row ) || ! isset( $row['id'], $row['surface'], $row['at'] ) ) {
			return;
		}
		$row['order_id'] = $order_id;

		self::add_row( $booking_id, $row );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function add_row( int $booking_id, array $row ): void {
		// The same confirmation copied again (an order processed twice) is not
		// a second row.
		foreach ( (array) get_post_meta( $booking_id, self::META, false ) as $existing ) {
			if ( is_array( $existing ) && isset( $existing['id'], $row['id'] ) && $existing['id'] === $row['id'] ) {
				return;
			}
		}
		// The meta API strips one level of slashes.
		add_post_meta( $booking_id, self::META, wp_slash( $row ), false );
	}

	/**
	 * @param array{shown: true|string, version_mismatch: bool, amount_mismatch: bool} $verdict
	 * @return array<string, mixed>
	 */
	private static function row( \WC_Order $order, string $surface, array $verdict, bool $accepted ): array {
		$decimals = wc_get_price_decimals();

		return array(
			// One id per confirmation: two in the same second stay two rows.
			'id'               => wp_generate_uuid4(),
			'surface'          => $surface,
			'order_id'         => $order->get_id() > 0 ? $order->get_id() : null,
			'at'               => time(),
			'notice_version'   => self::version(),
			'amount_minor'     => self::amount_minor( (float) $order->get_total(), $decimals ),
			'decimals'         => $decimals,
			'currency'         => $order->get_currency(),
			'version_mismatch' => $verdict['version_mismatch'],
			'amount_mismatch'  => $verdict['amount_mismatch'],
			'mode'             => self::mode(),
			'accepted'         => $accepted,
			'shown'            => $verdict['shown'],
			'order_kind'       => 'first',
		);
	}

	/**
	 * Whether the posted fields are the ones the notice printed for this
	 * page, recently, for the text in force and for the amount of the order
	 * placed.
	 *
	 * @param string $context 'checkout', or the order id on order-pay.
	 * @return array{shown: true|string, version_mismatch: bool, amount_mismatch: bool}
	 */
	private static function verify_posted( VerifiedRequest $request, string $context, \WC_Order $order ): array {
		// A field that is not a plain value (an array, built by hand) reads as empty.
		$version = $request->text( self::FIELD_VERSION );
		$at      = (int) $request->text( self::FIELD_AT );
		$amount  = '' === $request->text( self::FIELD_AMOUNT ) ? -1 : (int) $request->text( self::FIELD_AMOUNT );
		$text    = $request->text( self::FIELD_TEXT );
		$stamp   = $request->text( self::FIELD_STAMP );

		$verdict = array(
			'shown'            => 'unverified',
			'version_mismatch' => false,
			'amount_mismatch'  => false,
		);
		if ( '' === $version || $at <= 0 || $amount < 0 || '' === $text || '' === $stamp ) {
			return $verdict;
		}
		// Signed by this site, for this page, recently: the posted version,
		// amount and sentence fingerprint are the ones printed.
		if ( ! hash_equals( self::stamp( $context, $version, $at, $amount, $order->get_currency(), $text ), $stamp ) || time() - $at > self::STAMP_TTL || $at > time() + MINUTE_IN_SECONDS ) {
			return $verdict;
		}
		// The page named another amount than the order placed (the cart
		// changed in another tab, say): the customer was not shown this one.
		if ( self::amount_minor( (float) $order->get_total(), wc_get_price_decimals() ) !== $amount ) {
			$verdict['amount_mismatch'] = true;
			return $verdict;
		}
		// The text in force (settings or a filter) is not the one shown.
		$shown_now = array(
			'surface'  => 'checkout' === $context ? 'checkout' : 'order_pay',
			'amount'   => (float) $order->get_total(),
			'currency' => $order->get_currency(),
		);
		if ( 'checkout' !== $context ) {
			$shown_now['order_id'] = $order->get_id();
		}
		if ( ! hash_equals( self::version(), $version ) || ! hash_equals( self::text_hash( $shown_now ), $text ) ) {
			$verdict['version_mismatch'] = true;
			return $verdict;
		}

		$verdict['shown'] = true;
		return $verdict;
	}

	/**
	 * A booking order (a line with booking data or a booking), not the order
	 * that pays a booking's remaining amount and not a request, which pays none.
	 */
	private static function applies_to_order( \WC_Order $order ): bool {
		if ( '1' === (string) $order->get_meta( '_mhmrentiva_is_remaining_payment', true ) || PayAtPickup::is_request_method( (string) $order->get_payment_method() ) ) {
			return false;
		}
		foreach ( $order->get_items() as $item ) {
			if ( $item->get_meta( '_mhmrentiva_booking_data', true ) || (int) $item->get_meta( '_mhmrentiva_booking_id', true ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return list<int>
	 */
	private static function order_booking_ids( \WC_Order $order ): array {
		$ids = array();
		foreach ( $order->get_items() as $item ) {
			$id = (int) $item->get_meta( '_mhmrentiva_booking_id', true );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		$order_level = (int) $order->get_meta( '_mhmrentiva_booking_id', true );
		if ( array() === $ids && $order_level > 0 ) {
			$ids[] = $order_level;
		}
		return array_values( array_unique( $ids ) );
	}

	private static function refusal_message(): string {
		return __( 'To place your booking, please confirm the prepayment.', 'mhm-rentiva' );
	}
}
