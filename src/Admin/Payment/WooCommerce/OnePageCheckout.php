<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Addons\AddonManager;
use MHMRentiva\Admin\Addons\AddonSelection;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Admin\Core\SecurityHelper;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\Core\Money;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * One-page booking on the checkout page: the dates and extras above
 * WooCommerce's fields, the rental's summary beside them, and the rental
 * agreement above the order button.
 *
 * A change rides on WooCommerce's own order review request
 * (woocommerce_checkout_update_order_review): the cart line is changed before
 * the totals are counted, so one answer carries the new totals and what this
 * page shows of the rental. A refused change leaves the line as it was and
 * marks it (REFUSED), and an order is never placed on dates, extras or a total
 * other than those the page showed (check_submission()).
 *
 * The agreement follows the line (WooCommerceBridge::TERMS_DUE), not the
 * page: a line that ends up in a two-step checkout is still asked for it.
 */
final class OnePageCheckout {

	/** On the cart line: why the last change asked for was not made. */
	public const REFUSED = 'mhmrentiva_change_refused';

	/** Posted by a page that carries the dates and extras: the vehicle it shows. */
	public const FIELD = 'mhmrentiva_one_page';

	/** Posted beside it: what the page last showed of the rental and its charge (quote()). */
	private const FIELD_QUOTE = 'mhmrentiva_one_page_quote';

	private const FIELD_PICKUP_DATE = 'mhmrentiva_pickup_date';
	private const FIELD_RETURN_DATE = 'mhmrentiva_dropoff_date';
	private const FIELD_PICKUP_TIME = 'mhmrentiva_pickup_time';

	/** Id prefix of the page's fields; one form a page, and the same in every answer. */
	private const UID = 'rvs-op';

	/** Changes priced, per visitor: 30 a minute. */
	private const CHANGE_LIMIT  = 30;
	private const CHANGE_WINDOW = MINUTE_IN_SECONDS;

	private const AGREEMENT_KEYS = array( 'terms_accepted_at', 'terms_version', 'terms_text' );

	public static function register(): void
	{
		add_action('wp_enqueue_scripts', array( self::class, 'enqueue_assets' ), 20, 0);
		add_filter('body_class', array( self::class, 'body_class' ), 11, 1);
		add_filter('woocommerce_form_field', array( self::class, 'with_address_heading' ), 10, 2);
		add_action('woocommerce_review_order_before_payment', array( self::class, 'render_methods_heading' ), 20, 0);

		add_action('woocommerce_checkout_before_customer_details', array( self::class, 'render_fields' ), 5, 0);
		add_action('woocommerce_checkout_before_customer_details', array( self::class, 'open_details_heading' ), 10, 0);
		add_action('woocommerce_before_checkout_billing_form', array( self::class, 'close_heading' ), 0, 0);
		add_action('woocommerce_checkout_before_order_review_heading', array( self::class, 'open_payment_heading' ), 10, 0);
		add_action('woocommerce_checkout_before_order_review', array( self::class, 'close_heading' ), 0, 0);
		add_action('woocommerce_checkout_order_review', array( self::class, 'render_table_mark' ), 6, 0);
		add_action('woocommerce_review_order_before_submit', array( self::class, 'render_agreement' ), 5, 0);
		add_action('woocommerce_checkout_after_order_review', array( self::class, 'render_box' ), 10, 0);
		add_filter('woocommerce_order_button_text', array( self::class, 'button_text' ), 20, 1);

		add_action('woocommerce_checkout_update_order_review', array( self::class, 'refresh' ), 10, 1);
		add_filter('woocommerce_update_order_review_fragments', array( self::class, 'fragments' ), 20, 1);

		// Before the price refusals (WooCommerceBridge, 10): they judge the line as changed here.
		add_action('woocommerce_after_checkout_validation', array( self::class, 'check_submission' ), 9, 2);
		// After them: a new price has a refusal of its own there.
		add_action('woocommerce_after_checkout_validation', array( self::class, 'check_quote' ), 11, 2);
		// After WooCommerceBridge (10), whose once-only refusals look for earlier errors.
		add_action('woocommerce_store_api_cart_errors', array( self::class, 'store_api_errors' ), 20, 2);
	}

	// ------------------------------------------------------------------ page

	/** Scripts and styles, in the head or foot of the checkout page itself. */
	public static function enqueue_assets(): void
	{
		if (! function_exists('is_checkout') || ! is_checkout() || is_wc_endpoint_url()) {
			return;
		}

		if (null !== OnePageBooking::checkout_line()) {
			AssetManager::enqueue_rvs_booking();
			wp_enqueue_script(
				'mhm-rentiva-checkout-one-page',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/checkout-one-page.js',
				array( 'jquery', BookingForm::enqueue_for_checkout() ),
				MHMRENTIVA_VERSION,
				true
			);
			wp_localize_script(
				'mhm-rentiva-checkout-one-page',
				'mhmRentivaOnePage',
				array( 'goToPayment' => __('Go to payment', 'mhm-rentiva') )
			);
		}

		// A change can bring the box to a line that had none (WooCommerceBridge::change_rental_line()).
		if (self::asks_for_agreement() || ( null !== OnePageBooking::checkout_line() && BookingForm::agreement_view()['enabled'] )) {
			AssetManager::enqueue_rvs_booking();
			wp_enqueue_script(
				'mhm-rentiva-checkout-agreement',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/checkout-agreement.js',
				array( 'jquery' ),
				MHMRENTIVA_VERSION,
				true
			);
		}
	}

	/**
	 * `rvs-one-page` on the checkout the one page is drawn on; the stylesheet's
	 * one-page rules are all under it.
	 *
	 * @param mixed $classes The body's classes.
	 * @return mixed
	 */
	public static function body_class($classes)
	{
		if (is_array($classes) && function_exists('is_checkout') && is_checkout() && ! is_wc_endpoint_url() && null !== OnePageBooking::checkout_line()) {
			$classes[] = 'rvs-one-page';
		}

		return $classes;
	}

	/**
	 * "Billing address" above the first address field. A row of its own:
	 * WooCommerce's address-i18n.js sorts the rows by data-priority.
	 *
	 * @param mixed $field The field's markup.
	 * @param mixed $key   The field's name.
	 * @return mixed
	 */
	public static function with_address_heading($field, $key)
	{
		if (! is_string($field) || 'billing_country' !== $key || null === OnePageBooking::checkout_line()) {
			return $field;
		}

		return '<p class="form-row form-row-wide rvs-op-sub" data-priority="19">' . esc_html__('Billing address', 'mhm-rentiva') . '</p>' . $field;
	}

	/** Under the payment choice, above WooCommerce's payment methods. */
	public static function render_methods_heading(): void
	{
		if (null !== OnePageBooking::checkout_line() && WC()->cart->needs_payment()) {
			echo '<p class="rvs-op-sub">' . esc_html__('Payment Method', 'mhm-rentiva') . '</p>';
		}
	}

	/** Sections 1 and 2, inside form.checkout: its post carries them. */
	public static function render_fields(): void
	{
		// A page drawn anew shows each line as it is, whatever an earlier one asked
		// for; one without these fields could never take the refusal back.
		foreach (WC()->cart instanceof \WC_Cart ? array_keys(WC()->cart->get_cart()) : array() as $key) {
			self::set_refusal( (string) $key, '');
		}

		$line = OnePageBooking::checkout_line();
		if (null === $line) {
			return;
		}

		$data = $line['data'];
		$view = array(
			'uid'         => self::UID,
			'vehicle_id'  => (int) ( $data['vehicle_id'] ?? 0 ),
			'pickup_time' => (string) ( $data['pickup_time'] ?? '' ),
			'status'      => self::status_html($line),
			'quote'       => self::quote_field($line),
			'names'       => array(
				'marker'       => self::FIELD,
				'pickup_date'  => self::FIELD_PICKUP_DATE,
				'dropoff_date' => self::FIELD_RETURN_DATE,
				'pickup_time'  => self::FIELD_PICKUP_TIME,
			),
			'iso_pickup'  => (string) ( $data['pickup_date'] ?? '' ),
			'iso_return'  => (string) ( $data['dropoff_date'] ?? '' ),
			'fixed'       => null,
		);

		$selection = OnePageBooking::extras_of($data);
		if ($line['retried']) {
			// Booked by the unpaid order of this checkout: shown, not changed.
			$view['fixed'] = array(
				'dates'  => (string) BookingForm::line_summary($data, $selection)['card']['dates'],
				'extras' => array_map(
					static fn(array $row): string => AddonManager::line_label($row),
					array_values(array_filter( (array) ( $data['addon_lines'] ?? array() ), 'is_array'))
				),
			);
		} else {
			$view += BookingForm::line_fields($data, $selection);
		}

		Templates::render('partials/booking/one-page-fields', $view);
	}

	/** "Billing details" is section 3. RentalMoneyLabels closes what a theme's template leaves open. */
	public static function open_details_heading(): void
	{
		if (null !== OnePageBooking::checkout_line()) {
			RentalMoneyLabels::open('Billing details', __('Your details', 'mhm-rentiva'));
		}
	}

	/** "Your order" is section 4. */
	public static function open_payment_heading(): void
	{
		if (null !== OnePageBooking::checkout_line()) {
			RentalMoneyLabels::open('Your order', __('Payment', 'mhm-rentiva'));
		}
	}

	public static function close_heading(): void
	{
		if (null !== OnePageBooking::checkout_line()) {
			RentalMoneyLabels::close_window();
		}
	}

	/**
	 * Right before WooCommerce's order table: whether that table says more than
	 * the summary does (is_plain()). The stylesheet reads it.
	 */
	public static function render_table_mark(): void
	{
		$line = OnePageBooking::checkout_line();
		if (null !== $line) {
			echo wp_kses_post(self::table_mark_html($line));
		}
	}

	/** The summary and the amount due, the last thing in form.checkout; the stylesheet puts it beside the sections. */
	public static function render_box(): void
	{
		$line = OnePageBooking::checkout_line();
		if (null !== $line) {
			Templates::render('partials/booking/one-page-box', array( 'view' => self::box_view($line) ));
		}
	}

	/**
	 * @param mixed $text "Place order".
	 * @return mixed
	 */
	public static function button_text($text)
	{
		return null === OnePageBooking::checkout_line() ? $text : __('Complete your booking', 'mhm-rentiva');
	}

	/**
	 * What this page shows of the rental, again after every refresh. Each value
	 * is one element: checkout.js calls `$(key).replaceWith(value)`.
	 *
	 * @param mixed $fragments WooCommerce's order review fragments.
	 * @return mixed
	 */
	public static function fragments($fragments)
	{
		$line = OnePageBooking::checkout_line();
		if (! is_array($fragments) || null === $line) {
			return $fragments;
		}

		$view                           = self::box_view($line);
		$fragments['.rvs-op-status']    = self::status_html($line);
		$fragments['.rvs-op-quote']     = self::quote_field($line);
		$fragments['.rvs-op-tablemark'] = self::table_mark_html($line);
		foreach (array( 'summary', 'due', 'note' ) as $part) {
			$fragments[ '.rvs-op-' . $part ] = trim( (string) Templates::render('partials/booking/one-page-' . $part, array( 'view' => $view ), true));
		}

		return $fragments;
	}

	/**
	 * @param array{key: string, data: array<string, mixed>, retried: bool} $line OnePageBooking::checkout_line().
	 * @return array<string, mixed>
	 */
	private static function box_view(array $line): array
	{
		$summary   = BookingForm::line_summary($line['data'], OnePageBooking::extras_of($line['data']));
		$on_pickup = $summary['breakdown']['on_pickup'] ?? null;
		$note      = '';
		if (is_array($on_pickup)) {
			$note = isset($on_pickup['due_label'])
				? esc_html( (string) $on_pickup['due_label']) . ': ' . $on_pickup['html']
				/* translators: %s: the amount still to be paid. */
				: sprintf(esc_html__('The remaining %s is paid when you pick up the vehicle.', 'mhm-rentiva'), $on_pickup['html']);
		}

		return array(
			'uid'     => self::UID,
			'summary' => array( 'breakdown' => $summary['breakdown'] ) + $summary['card'],
			'plain'   => self::is_plain($line),
			'due'     => wc_price( (float) WC()->cart->get_total('edit')),
			'note'    => $note,
		);
	}

	/**
	 * Is the amount due exactly what the rental charges now? A coupon, a fee or
	 * tax on top is explained by WooCommerce's order table, which is shown then.
	 *
	 * @param array{key: string, data: array<string, mixed>, retried: bool} $line
	 */
	private static function is_plain(array $line): bool
	{
		$cart   = WC()->cart;
		$charge = (float) ( $cart->get_cart_item($line['key'])['mhmrentiva_booking_price'] ?? 0 );

		return Money::toMinor($charge) === Money::toMinor( (float) $cart->get_total('edit'))
			&& array() === $cart->get_applied_coupons()
			&& array() === $cart->get_fees();
	}

	/** @param array{key: string, data: array<string, mixed>, retried: bool} $line */
	private static function table_mark_html(array $line): string
	{
		return '<div class="rvs-op-tablemark" data-plain="' . ( self::is_plain($line) ? '1' : '0' ) . '"></div>';
	}

	/** @param array{key: string, data: array<string, mixed>, retried: bool} $line */
	private static function quote_field(array $line): string
	{
		return '<input type="hidden" class="rvs-op-quote" name="' . esc_attr(self::FIELD_QUOTE) . '" value="' . esc_attr(self::quote($line)) . '">';
	}

	/**
	 * The rental and what it charges now, as one short text. The page posts the
	 * one it was last given: when that is not the line's, the customer has not
	 * seen what the order would be placed for (an answer that was lost, another
	 * tab, a coupon taken off there). Taxes and fees are not in it: WooCommerce
	 * counts those at the order.
	 *
	 * @param array{key: string, data: array<string, mixed>, retried: bool} $line
	 */
	private static function quote(array $line): string
	{
		return md5(
			(string) wp_json_encode(
				array(
					(int) ( $line['data']['vehicle_id'] ?? 0 ),
					OnePageBooking::window_of($line['data']),
					self::quantities(OnePageBooking::extras_of($line['data'])),
					(string) ( $line['data']['payment_type'] ?? '' ),
					Money::toMinor( (float) ( WC()->cart->get_cart_item($line['key'])['mhmrentiva_booking_price'] ?? 0 )),
					get_woocommerce_currency(),
					WC()->cart->get_applied_coupons(),
				)
			)
		);
	}

	/**
	 * The line under the dates: free, or why the change asked for was not made.
	 *
	 * @param array{key: string, data: array<string, mixed>, retried: bool} $line
	 */
	private static function status_html(array $line): string
	{
		if ($line['retried']) {
			return '<div class="rvs-op-status" hidden></div>';
		}

		$refusal = self::refusal_of($line['key']);

		return '<div class="rvs-op-status rvs-booking__availability" data-rvs-availability data-state="' . ( '' === $refusal ? 'ok' : 'error' ) . '"><p class="rvs-booking__status-text">'
			. esc_html('' === $refusal ? __('Vehicle is available', 'mhm-rentiva') : $refusal)
			. '</p></div>';
	}

	// ---------------------------------------------------------------- change

	/**
	 * WooCommerce refreshes the order review, its nonce checked, its totals not
	 * yet counted. An address change comes through here too: a selection that is
	 * the line's own costs nothing.
	 *
	 * @param mixed $post_data The whole checkout form as one query string, unslashed.
	 */
	public static function refresh($post_data): void
	{
		if (! is_string($post_data) || '' === $post_data) {
			return;
		}
		wp_parse_str($post_data, $fields);
		$request = VerifiedRequest::from(wp_slash($fields));

		self::note_agreement($request);

		if ('' === $request->text(self::FIELD)) {
			return;
		}
		$line = self::shown_line($request);
		if (null !== $line) {
			self::take_change($line, $request);
		} elseif (WC()->session instanceof \WC_Session) {
			// Another tab left another cart: WooCommerce has the page loaded again.
			WC()->session->set('reload_checkout', true);
		}
	}

	/**
	 * The rental the posting page shows; null when the cart holds something else by now.
	 *
	 * @return array{key: string, data: array<string, mixed>, retried: bool}|null
	 */
	private static function shown_line(VerifiedRequest $request): ?array
	{
		$line = OnePageBooking::checkout_line();

		return null !== $line && (string) (int) ( $line['data']['vehicle_id'] ?? 0 ) === $request->text(self::FIELD) ? $line : null;
	}

	/**
	 * Bring the line to the dates and extras the page posted.
	 *
	 * @param array{key: string, data: array<string, mixed>, retried: bool} $line
	 * @return string|null Null when the line is what the page shows; '' when it was changed; else the refusal, the line as before.
	 */
	private static function take_change(array $line, VerifiedRequest $request): ?string
	{
		$window = array( $request->text(self::FIELD_PICKUP_DATE), $request->text(self::FIELD_RETURN_DATE), $request->text(self::FIELD_PICKUP_TIME) );
		$extras = AddonSelection::from_input($request->intList('addons'), $request->arr('addon_qty'));
		if (OnePageBooking::window_of($line['data']) === $window && self::quantities(OnePageBooking::extras_of($line['data'])) === self::quantities($extras)) {
			self::set_refusal($line['key'], '');

			return null;
		}

		$refusal = self::change($line, $window, $extras, $request);
		self::set_refusal($line['key'], $refusal);

		return $refusal;
	}

	/**
	 * @param array{key: string, data: array<string, mixed>, retried: bool} $line
	 * @param array{0: string, 1: string, 2: string}                        $window Pickup date, return date, pickup time.
	 * @return string The refusal; '' when the line was changed.
	 */
	private static function change(array $line, array $window, AddonSelection $extras, VerifiedRequest $request): string
	{
		if ($line['retried']) {
			return __('You already have an unpaid booking for this rental. Keep its dates and extras as they are and complete the payment.', 'mhm-rentiva');
		}
		if ('' === $window[0] || '' === $window[1]) {
			return __('Please enter pickup and dropoff dates', 'mhm-rentiva');
		}
		if (! SecurityHelper::check_rate_limit('one_page_change', self::CHANGE_LIMIT, self::CHANGE_WINDOW)) {
			return __('Too many requests. Please wait.', 'mhm-rentiva');
		}

		// Always priced for a deposit: change_rental_line() puts the choice on it.
		$answer = BookingForm::rental_line(
			VerifiedRequest::from(
				wp_slash(
					array(
						'vehicle_id'   => (string) ( $line['data']['vehicle_id'] ?? '' ),
						'pickup_date'  => $window[0],
						'dropoff_date' => $window[1],
						'pickup_time'  => $window[2],
						'payment_type' => 'deposit',
						'addons'       => array_map('strval', $extras->ids()),
						'addon_qty'    => array_map('strval', $extras->quantities()),
					)
				)
			),
			true
		);
		if (! $answer['ok']) {
			return BookingForm::refusal_text($answer['data']);
		}

		return WooCommerceBridge::change_rental_line($line['key'], $answer['data']['booking_data'], self::choice($line['data'], $request))
			? ''
			: BookingForm::cart_changed_message();
	}

	/**
	 * The payment choice the page shows. A line without a deposit of its own
	 * showed no choice, and "full" was not chosen there: when the new dates
	 * allow a deposit, it is offered as on a first visit.
	 *
	 * @param array<string, mixed> $data The line's snapshot before the change.
	 */
	private static function choice(array $data, VerifiedRequest $request): string
	{
		$deposit = Money::toMinor( (float) ( $data['deposit_amount'] ?? 0 ));
		if ($deposit <= 0 || $deposit >= Money::toMinor( (float) ( $data['total_price'] ?? 0 ))) {
			return 'deposit';
		}

		return 'full' === $request->text('mhmrentiva_booking_payment_type', (string) ( $data['payment_type'] ?? '' )) ? 'full' : 'deposit';
	}

	/** @return array<int, int> Service id => quantity, in one order whatever was ticked first. */
	private static function quantities(AddonSelection $selection): array
	{
		$map = array();
		foreach ($selection->ids() as $id) {
			$map[ $id ] = $selection->quantity($id);
		}
		ksort($map);

		return $map;
	}

	private static function refusal_of(string $key): string
	{
		return (string) ( WC()->cart->get_cart_item($key)[ self::REFUSED ] ?? '' );
	}

	private static function set_refusal(string $key, string $refusal): void
	{
		if ('' !== $refusal) {
			WC()->cart->cart_contents[ $key ][ self::REFUSED ] = $refusal;
		} elseif ('' !== self::refusal_of($key)) {
			unset(WC()->cart->cart_contents[ $key ][ self::REFUSED ]);
			WC()->cart->set_session();
		}
	}

	// ----------------------------------------------------------------- order

	/**
	 * Classic checkout: no order on dates, extras or a total the page did not
	 * show. When a refresh was lost or refused, the change is made now and the
	 * order refused once, with the new total on the page.
	 *
	 * @param mixed $data   The posted checkout data.
	 * @param mixed $errors The validation errors.
	 */
	public static function check_submission($data, $errors): void
	{
		unset($data);
		if (! $errors instanceof \WP_Error || ! function_exists('WC') || ! WC()->cart instanceof \WC_Cart) {
			return;
		}

		$request = WooCommerceBridge::verified_checkout_request();
		self::check_agreement($errors, $request);

		if (null === $request || '' === $request->text(self::FIELD)) {
			// A payment button that does not carry this page's fields, or a page
			// without them: the line is paid as it is, unless the page asks for other dates.
			self::name_refused_changes($errors);

			return;
		}

		$line = self::shown_line($request);
		if (null === $line) {
			$errors->add('mhmrentiva_one_page_cart', BookingForm::cart_changed_message());

			return;
		}

		$refusal = self::take_change($line, $request);
		if (null === $refusal) {
			return;
		}
		$errors->add('mhmrentiva_one_page_change', '' !== $refusal ? $refusal : self::changed_message());
		WC()->cart->calculate_totals();
		// The totals were saved to the session before the checkout validated.
		WC()->cart->set_session();
		WooCommerceBridge::refresh_order_review();
	}

	/**
	 * Classic checkout: the cart holds what was asked for, and the page may
	 * still show the total from before it (quote()). Refused once: the answer
	 * has WooCommerce refresh the page.
	 *
	 * @param mixed $data   The posted checkout data.
	 * @param mixed $errors The validation errors.
	 */
	public static function check_quote($data, $errors): void
	{
		unset($data);
		$request = WooCommerceBridge::verified_checkout_request();
		if (! $errors instanceof \WP_Error || $errors->has_errors() || null === $request || '' === $request->text(self::FIELD)) {
			return;
		}

		$line = self::shown_line($request);
		if (null !== $line && ! hash_equals(self::quote($line), $request->text(self::FIELD_QUOTE))) {
			$errors->add('mhmrentiva_one_page_change', self::changed_message());
			WooCommerceBridge::refresh_order_review();
		}
	}

	private static function changed_message(): string
	{
		return __('Your dates or extras have changed. Check the new total and complete your booking again.', 'mhm-rentiva');
	}

	private static function name_refused_changes(\WP_Error $errors): void
	{
		foreach (WC()->cart->get_cart() as $item) {
			if (! empty($item[ self::REFUSED ])) {
				$errors->add('mhmrentiva_one_page_change', (string) $item[ self::REFUSED ]);
			}
		}
	}

	/**
	 * The same two gates for an order placed through the Store API (express
	 * payment buttons). Only for that request: the cart's own answers would
	 * show the customer an error for something not asked yet.
	 *
	 * @param mixed $errors Collected by WooCommerce.
	 * @param mixed $cart   The cart.
	 */
	public static function store_api_errors($errors, $cart): void
	{
		if (! $errors instanceof \WP_Error || ! $cart instanceof \WC_Cart || ! WooCommerceBridge::is_placing_store_order()) {
			return;
		}

		self::check_agreement($errors, null);
		self::name_refused_changes($errors);
	}

	// ------------------------------------------------------------- agreement

	/**
	 * The rental agreement of a line that has yet to be accepted here, above
	 * the order button. Always printed unticked: the page's own script puts the
	 * tick back after a refresh, as WooCommerce does for its terms. Ticked by
	 * the server the box would change, and be replaced under the customer's hand.
	 */
	public static function render_agreement(): void
	{
		$agreement = BookingForm::agreement_view();
		if (! $agreement['enabled'] || array() === self::lines_to_accept()) {
			return;
		}

		Templates::render('partials/booking/one-page-agreement', array(
			'uid'       => self::UID,
			'agreement' => $agreement,
		));
	}

	/** Is there a line whose agreement is accepted on this page? */
	public static function asks_for_agreement(): bool
	{
		return array() !== self::lines_to_accept() && BookingForm::agreement_view()['enabled'];
	}

	/** @return list<string> Cart keys. */
	private static function lines_to_accept(): array
	{
		$cart = function_exists('WC') ? WC()->cart : null;
		if (! $cart instanceof \WC_Cart) {
			return array();
		}

		return array_map('strval', array_keys(array_filter($cart->get_cart(), static fn($item): bool => is_array($item) && ! empty($item[ WooCommerceBridge::TERMS_DUE ]) && is_array($item['mhmrentiva_booking_data'] ?? null))));
	}

	/**
	 * Keep the tick on the line, where the order takes it from; and take it off
	 * again. A request without the box (another page's) says nothing.
	 *
	 * A rental its unpaid order has booked keeps the agreement it was booked
	 * with: another time on the line is another cart to WooCommerce, which then
	 * starts a second order instead of trying this one's payment again.
	 */
	private static function note_agreement(VerifiedRequest $request): void
	{
		$keys = self::lines_to_accept();
		if (array() === $keys || ! $request->has('terms_version')) {
			return;
		}

		$acceptance = BookingForm::agreement_acceptance();
		$accepted   = array() !== $acceptance
			&& '1' === $request->text('terms_accepted')
			&& hash_equals($acceptance['terms_version'], $request->text('terms_version'));
		foreach ($keys as $key) {
			$data = (array) WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'];
			if (array() !== $acceptance && self::has_accepted($data, $acceptance['terms_version'])
				&& ( $accepted || WooCommerceBridge::own_booking_of_cart_line($data) > 0 )) {
				continue;
			}
			$data = array_diff_key($data, array_flip(self::AGREEMENT_KEYS));

			WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'] = $accepted ? $data + $acceptance : $data;
		}
	}

	/** @param array<string, mixed> $data A line's snapshot. */
	private static function has_accepted(array $data, string $version): bool
	{
		return ! empty($data['terms_accepted_at']) && hash_equals($version, (string) ( $data['terms_version'] ?? '' ));
	}

	/**
	 * No order without the agreement in force. The box on the page decides; a
	 * request without one (an express payment button) is held to what the line
	 * already carries.
	 *
	 * @param VerifiedRequest|null $request The classic submission, null for the Store API.
	 */
	private static function check_agreement(\WP_Error $errors, ?VerifiedRequest $request): void
	{
		$keys       = self::lines_to_accept();
		$acceptance = BookingForm::agreement_acceptance();
		if (array() === $keys || array() === $acceptance) {
			return;
		}

		if (null !== $request && $request->has('terms_version')) {
			self::note_agreement($request);
			if ('1' !== $request->text('terms_accepted')) {
				$errors->add('mhmrentiva_agreement', BookingForm::agreement_missing_message());
			} elseif (! hash_equals($acceptance['terms_version'], $request->text('terms_version'))) {
				$errors->add('mhmrentiva_agreement', BookingForm::agreement_changed_message());
			}

			return;
		}

		foreach ($keys as $key) {
			if (! self::has_accepted( (array) WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'], $acceptance['terms_version'])) {
				$errors->add('mhmrentiva_agreement', BookingForm::agreement_missing_message());

				return;
			}
		}
	}
}
