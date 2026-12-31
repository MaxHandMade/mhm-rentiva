<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Emails\Core;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Emails\Templates\BookingNotifications;
use MHMRentiva\Admin\Emails\Templates\RefundEmails;
use MHMRentiva\Admin\Emails\Templates\EmailPreview;



use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Emails\Ajax\EmailAjaxHandler;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;


use MHMRentiva\Admin\Core\Security\VerifiedRequest;

final class EmailTemplates {




	public static function register(): void
	{
		// Menu registration is now done centrally in Menu.php
		// admin_post_mhmrentiva_email_send_test -> handle_send() was removed:
		// zero shipped nonce producer and zero consumer anywhere. The live
		// sibling is the differently-named mhmrentiva_send_test_email
		// (EmailTestAction.php). build_context() (used by handle_send())
		// survives -- it is also called live from EmailAjaxHandler.

		// Admin AJAX for emails
		\MHMRentiva\Admin\Emails\Ajax\EmailAjaxHandler::register();

		// Email templates form processing
		add_action('admin_post_mhmrentiva_save_email_templates', array( self::class, 'handle_save_templates' ));

		// Assets for the Settings > Email Templates tab. show_save_notice() was
		// removed: its guard required ?page=mhm-rentiva-email-templates, a page no
		// menu registers, so it never printed. The Settings-form save reports
		// through SettingsHandler::handle_email_templates()'s settings error.
		add_action('admin_enqueue_scripts', array( self::class, 'enqueue_scripts' ));
	}



	// render_page() and render_standalone_page() were removed:
	// render_page()'s only caller was its own class
	// (render_standalone_page()), and neither was ever wired to a menu/
	// add_options_page -- zero rendering surface anywhere. The live renderer
	// is render_content_only() below, called from TabRendererRegistry inside
	// the Settings > Email Templates tab.

	/**
	 * Render only the body for the Settings tab, without the surrounding form.
	 */
	public static function render_content_only(): void
	{
		// Define email template types
		$email_types = self::get_email_type_tabs();

		$current_type = self::get_key('type', 'booking_notifications');
		if (! isset($email_types[ $current_type ])) {
			$current_type = 'booking_notifications';
		}

		$email_settings_url = admin_url('admin.php?page=mhm-rentiva-settings&tab=email');

		// Unified Header
		?>
		<div class="mhm-settings-tab-header">
			<div class="mhm-settings-title-group">
				<h2><?php esc_html_e('Notification Templates', 'mhm-rentiva'); ?></h2>
				<p class="description"><?php esc_html_e('Customize automated email communications. If a field is empty, the system automatically uses the Gold Standard layout.', 'mhm-rentiva'); ?></p>
			</div>

			<div class="mhm-settings-header-actions">
				<a href="<?php echo esc_url($email_settings_url); ?>" class="button button-secondary">
					<span class="dashicons dashicons-email-alt"></span>
					<?php esc_html_e('Email Settings', 'mhm-rentiva'); ?>
				</a>

				<button type="button" id="mhm-reset-email-templates-btn" class="button button-secondary" data-tab="email-templates">
					<span class="dashicons dashicons-undo"></span>
					<?php esc_html_e('Restore Gold Standard', 'mhm-rentiva'); ?>
				</button>
			</div>
		</div>
		<?php // No wp-header-end here: the Settings page header already prints one, and a second makes common.js clone every notice. ?>

		<h2 class="nav-tab-wrapper" style="margin-top: 20px;">
			<?php
			$current_parent_tab = self::get_key('tab', 'email-templates');

			foreach ($email_types as $type => $label) {
				$active = ( $current_type === $type ) ? ' nav-tab-active' : '';
				$url    = add_query_arg(
					array(
						'page' => 'mhm-rentiva-settings',
						'tab'  => $current_parent_tab,
						'type' => $type,
					),
					admin_url('admin.php')
				);

				printf('<a href="%s" class="nav-tab %s">%s</a>', esc_url($url), esc_attr($active), esc_html($label));
			}
			?>
		</h2>

		<div class="mhm-email-template-content" style="margin-top: 20px;">
			<?php
			// Render content (without form)
			if ($current_type === 'booking_notifications') {
				BookingNotifications::render();
			} elseif ($current_type === 'refund_emails') {
				RefundEmails::render();
			} elseif ($current_type === 'preview') {
				EmailPreview::render();
			} else {
				/**
				 * Neutral seam for any email-type tab Lite does not own (e.g.
				 * the add-on's message_emails/vendor_emails). The add-on renders its own tabs
				 * here.
				 *
				 * @param string $current_type The active email-type tab key.
				 */
				do_action('mhmrentiva_render_email_type', $current_type);
			}
			?>
		</div>
		<?php
	}

	// handle_send() was removed with its admin_post_mhmrentiva_email_send_test
	// registration above. build_context() below survives -- it is also
	// called live from EmailAjaxHandler.

	/**
	 * The submitted templates form, or null when it carries neither of the two
	 * nonces that authorise saving it.
	 *
	 * Two screens can post here: the email-templates screen (its own nonce) and
	 * the generic settings screen (_wpnonce for the settings group). Each gets
	 * its own early return rather than being combined into one compound
	 * condition at the call site. The verified payload travels back with the
	 * verdict so the nonce check and the superglobal access stay in one scope --
	 * a helper that only answered true/false would move wp_verify_nonce() out of
	 * the caller and leave every read there unjustified.
	 */
	private static function verified_save_request(): ?VerifiedRequest
	{
		$own_nonce = sanitize_text_field(wp_unslash($_POST['mhmrentiva_email_templates_nonce'] ?? ''));
		if (wp_verify_nonce($own_nonce, 'mhmrentiva_save_email_templates')) {
			return VerifiedRequest::from($_POST);
		}

		$settings_nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? ''));
		if (wp_verify_nonce($settings_nonce, 'mhmrentiva_settings-options')) {
			return VerifiedRequest::from($_POST);
		}

		return null;
	}

	public static function handle_save_templates(): void
	{

		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to perform this action.', 'mhm-rentiva'));
		}

		// Nonce verification.
		$req = self::verified_save_request();
		if (null === $req) {
			wp_die(esc_html__('Security check failed.', 'mhm-rentiva'));
		}

		// Get active tab information. Unlike the render path this value arrives from
		// POST, so it must be validated against the tabs this build actually offers
		// -- otherwise a hand-crafted request could still reach the save handler of
		// a tab that no longer exists (message_emails without the Messages module,
		// vendor_emails without the vendor module) and write settings for a feature
		// that cannot use them.
		$current_tab = sanitize_key($req->text('current_tab')) ?: 'booking_notifications';
		if (! isset(self::get_email_type_tabs()[ $current_tab ])) {
			$current_tab = 'booking_notifications';
		}

		// Process only active tab
		if ($current_tab === 'booking_notifications') {
			self::save_booking_notifications($req);
		} elseif ($current_tab === 'refund_emails') {
			self::save_refund_emails($req);
		} else {
			/**
			 * Neutral seam for any email-type tab Lite does not own (e.g. the add-on's
			 * message_emails/vendor_emails). The add-on saves its own tabs here.
			 *
			 * @param string $current_tab The active (already-validated) tab key.
			 */
			do_action('mhmrentiva_save_email_type', $current_tab);
		}

		// Success message - success flag instead of redirect
		// Don't redirect when called from settings page
		if ($req->text('email_templates_action') === '') {
			// Redirect to settings page since coming from admin-post.php
			$redirect_url = add_query_arg(
				array(
					'page'    => 'mhm-rentiva-settings',
					'tab'     => 'email-templates',
					'type'    => $current_tab,
					'updated' => '1',
				),
				admin_url('admin.php')
			);
			wp_safe_redirect($redirect_url);
			exit;
		}
	}

	private static function save_booking_notifications(VerifiedRequest $req): void
	{

		$fields = array(
			'mhmrentiva_booking_created_enabled'   => 'checkbox',
			'mhmrentiva_booking_created_subject'   => 'text',
			'mhmrentiva_booking_created_body'      => 'html',
			'mhmrentiva_booking_status_enabled'    => 'checkbox',
			'mhmrentiva_booking_status_subject'    => 'text',
			'mhmrentiva_booking_status_body'       => 'html',
			'mhmrentiva_booking_admin_enabled'     => 'checkbox',
			'mhmrentiva_booking_admin_to'          => 'email',
			'mhmrentiva_booking_admin_subject'     => 'text',
			'mhmrentiva_booking_admin_body'        => 'html',
			// Auto Cancel Email
			'mhmrentiva_auto_cancel_email_subject' => 'text',
			'mhmrentiva_auto_cancel_email_content' => 'html',
			// Manual Cancellation Email
			'mhmrentiva_booking_cancelled_enabled' => 'checkbox',
			'mhmrentiva_booking_cancelled_subject' => 'text',
			'mhmrentiva_booking_cancelled_body'    => 'html',
			// Reminder & Welcome
			'mhmrentiva_booking_reminder_enabled'  => 'checkbox',
			'mhmrentiva_booking_reminder_subject'  => 'text',
			'mhmrentiva_booking_reminder_body'     => 'html',
			'mhmrentiva_welcome_email_subject'     => 'text',
			'mhmrentiva_welcome_email_body'        => 'html',
		);

		// Online remainder e-mails: on/off only.
		$remaining_fields = array(
			'mhmrentiva_remaining_reminder_enabled'     => 'checkbox',
			'mhmrentiva_remaining_expired_enabled'      => 'checkbox',
			'mhmrentiva_remaining_hold_enabled'         => 'checkbox',
			'mhmrentiva_remaining_late_payment_enabled' => 'checkbox',
		);

		// Only from a form that drew them: it does so while pay at pickup is on,
		// and a box that is missing from the POST would be stored as unticked.
		$request_fields = $req->has(RequestMails::SHOWN_FIELD)
			? array(
				'mhmrentiva_request_received_enabled' => 'checkbox',
				'mhmrentiva_request_received_subject' => 'text',
				'mhmrentiva_request_received_body'    => 'html',
				'mhmrentiva_request_approved_enabled' => 'checkbox',
				'mhmrentiva_request_approved_subject' => 'text',
				'mhmrentiva_request_approved_body'    => 'html',
				'mhmrentiva_request_declined_enabled' => 'checkbox',
				'mhmrentiva_request_declined_subject' => 'text',
				'mhmrentiva_request_declined_body'    => 'html',
			)
			: array();

		self::save_email_fields(array_merge($fields, $remaining_fields, $request_fields), $req);
	}



	private static function save_refund_emails(VerifiedRequest $req): void
	{
		$fields = array(
			'mhmrentiva_refund_customer_enabled' => 'checkbox',
			'mhmrentiva_refund_customer_subject' => 'text',
			'mhmrentiva_refund_customer_body'    => 'html',
			'mhmrentiva_refund_admin_enabled'    => 'checkbox',
			'mhmrentiva_refund_admin_to'         => 'email',
			'mhmrentiva_refund_admin_subject'    => 'text',
			'mhmrentiva_refund_admin_body'       => 'html',
		);

		self::save_email_fields($fields, $req);
	}

	/**
	 * Tabs for the email-templates screen.
	 *
	 * Lite owns three tabs: Booking Notifications, Refund Emails and Email
	 * Preview. Any other tab -- currently the add-on's Message Notifications and
	 * Vendor Notifications -- is contributed through the
	 * `mhmrentiva_email_types` filter, so Lite never names an add-on class here.
	 *
	 * This list is also what save_email_templates() validates its POSTed
	 * `current_tab` against, so a tab not contributed by an active extension
	 * (e.g. the extension not installed, or installed but not registering) also
	 * closes the save handler for it.
	 *
	 * @return array<string, string>
	 */
	private static function get_email_type_tabs(): array
	{
		$email_types = array(
			'booking_notifications' => __('Booking Notifications', 'mhm-rentiva'),
			'refund_emails'         => __('Refund Emails', 'mhm-rentiva'),
		);

		/**
		 * Let the add-on (or any other extension) add its own email-type tabs before
		 * the Preview tab -- e.g. message_emails, vendor_emails.
		 *
		 * @param array<string, string> $email_types Lite's own tabs so far, keyed by type.
		 */
		$email_types = apply_filters('mhmrentiva_email_types', $email_types);

		$email_types['preview'] = __('Email Preview', 'mhm-rentiva');

		return $email_types;
	}

	/**
	 * Save email fields - to prevent code repetition
	 *
	 * @param array $fields Field definitions
	 */
	private static function save_email_fields(array $fields, VerifiedRequest $req): void
	{
		foreach ($fields as $field_name => $field_type) {
			if (! $req->has($field_name)) {
				if ($field_type === 'checkbox') {
					update_option($field_name, '0');
				}
				continue;
			}

			// Raw here on purpose: the type-specific sanitizer runs in the switch
			// below (html fields need wp_kses_post, not sanitize_text_field).
			$value = $req->raw($field_name);

			// Null check
			if ($value === null) {
				$value = '';
			}

			switch ($field_type) {
				case 'checkbox':
					update_option($field_name, '1');
					break;
				case 'text':
					update_option($field_name, self::unless_untouched($field_name, \MHMRentiva\Admin\Core\Helpers\Sanitizer::line($value)));
					break;
				case 'email':
					update_option($field_name, sanitize_email( (string) ( $value ?: '' )));
					break;
				case 'html':
					update_option($field_name, self::unless_untouched($field_name, wp_kses_post($value ?: '')));
					break;
				default:
					update_option($field_name, \MHMRentiva\Admin\Core\Helpers\Sanitizer::line($value));
					break;
			}
		}
	}

	/** A default text nobody changed is not stored: see EmailSettings::is_untouched_text(). */
	private static function unless_untouched(string $option, string $value): string
	{
		return EmailSettings::is_untouched_text($option, $value) ? '' : $value;
	}

	public static function build_context(string $key, int $booking_id): array
	{
		$ctx = array(
			'site' => array(
				'name' => get_bloginfo('name'),
				'url'  => home_url('/'),
			),
		);
		if ($booking_id > 0) {
			$paymentState = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id );

			// The context the automatic e-mail is built from, so the
			// preview shows what the customer gets: formatted dates, the greeting
			// name, the real total. A cancellation adds what its automatic
			// e-mail adds (status change, reason).
			$ctx = array_merge($ctx, \MHMRentiva\Admin\Emails\Core\Mailer::getBookingContext($booking_id) ?? array());
			if ('booking_cancelled' === $key) {
				// The change TO cancelled, whatever the status is now.
				$status = (string) get_post_meta($booking_id, '_mhmrentiva_status', true);
				$ctx    = array_merge($ctx, \MHMRentiva\Admin\Emails\Notifications\BookingNotifications::status_change_context($booking_id, $status, \MHMRentiva\Admin\Booking\Core\Status::CANCELLED));
			}

			// What the refund templates read on top of it (booking.payment).
			$ctx['booking'] = (array) ( $ctx['booking'] ?? array() ) + array(
				'id'         => $booking_id,
				'display_id' => mhmrentiva_get_display_id( (int) $booking_id ),
				'payment'    => array(
					'status'   => (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true),
					'amount'   => $paymentState->ownPaid(),
					// Falls back to the STORE's currency, not a fixed 'TRY': a
					// booking that never stored one is a booking priced in
					// whatever this shop sells in.
					'currency' => (string) get_post_meta($booking_id, '_mhmrentiva_payment_currency', true)
						?: CurrencyHelper::get_currency_code(),
				),
			);
			// Only where the booking context had nothing (it reads the customer
			// and vehicle through the booking data provider).
			$ctx['customer'] = (array) ( $ctx['customer'] ?? array() ) + array(
				'email' => (string) get_post_meta($booking_id, '_mhmrentiva_contact_email', true),
				'name'  => (string) get_post_meta($booking_id, '_mhmrentiva_contact_name', true),
			);
			$ctx['vehicle']  = (array) ( $ctx['vehicle'] ?? array() ) + array(
				'title' => get_the_title( (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true) ),
			);
		} else {
			// Mock Data for Preview
			$ctx = array_merge($ctx, self::get_mock_context());
		}
		if ($key === 'refund_customer' || $key === 'refund_admin') {
			$amount_kurus = isset($ctx['booking']['payment']['amount']) ? (int) $ctx['booking']['payment']['amount'] : 0;
			$cur          = isset($ctx['booking']['payment']['currency'])
				? (string) $ctx['booking']['payment']['currency']
				: CurrencyHelper::get_currency_code();

			// A refund carries a currency of its own; the canonical helper takes the
			// symbol from it and the placement from the house rule. Hand-rolling
			// "<number> <symbol>" here pinned every refund mail to a right
			// placement, whatever WooCommerce said.
			$ctx['amount'] = CurrencyHelper::format_price( (float) Money::toMajor($amount_kurus), Money::decimals(), $cur !== '' ? $cur : null);
			$ctx['status'] = (string) ( $ctx['booking']['payment']['status'] ?? '' );
			$ctx['reason'] = '';
		}
		if (in_array($key, array( 'remaining_reminder_customer', 'remaining_expired_customer', 'remaining_hold_customer' ), true) && ! isset($ctx['remaining'])) {
			// What their senders add (RemainingSchedule, RemainingHold): the
			// booking's own deadline and debt, or a sample two days ahead.
			$deadline         = ( $booking_id > 0 ? \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::deadline_ts($booking_id) : null ) ?? time() + 2 * DAY_IN_SECONDS;
			$ctx['remaining'] = \MHMRentiva\Admin\Payment\Remaining\RemainingHold::mail_context($booking_id, $deadline, $deadline);
			if ($booking_id <= 0) {
				$ctx['remaining']['amount'] = 1000.0;
			}
		}

		/**
		 * Sample context for previewing (and test-sending) a template.
		 *
		 * Lite's sample covers booking keys only. A template that reads anything
		 * else -- an extension's vendor name, payout amount, report title --
		 * previewed with holes ("Hello ,"). The template's owner fills what its
		 * templates read here. Preview and test send only: real sends build
		 * their context elsewhere (Mailer::getBookingContext() and the senders).
		 *
		 * @param array  $ctx        Sample context so far.
		 * @param string $key        Template key being previewed.
		 * @param int    $booking_id Booking the operator picked, or 0 for mock data.
		 */
		$filtered = apply_filters('mhmrentiva_email_preview_context', $ctx, $key, $booking_id);

		return is_array($filtered) ? $filtered : $ctx;
	}

	/**
	 * Generate comprehensive mock data for previewing without a real booking
	 */
	private static function get_mock_context(): array
	{
		// This used to hand-roll get_currency_code(), and drifted from it in two
		// ways that both changed the answer: it asked whether
		// get_woocommerce_currency() EXISTS rather than whether WooCommerce is
		// active (the function is defined while the store is not in charge), and
		// it read the raw option instead of SettingsCore, so a site relying on
		// the registered default got 'TRY' where the rest of the plugin said
		// 'USD'. A preview that lies about the currency is worse than no preview.
		// It also assigned a $currency_code from get_currency_symbol() that
		// nothing ever read.
		$code = CurrencyHelper::get_currency_code();

		return array(
			'sample'        => true,
			'booking'       => array(
				'id'               => 9999,
				// What every subject prints ({{booking.order_id}}); without it
				// the preview heading read "Booking # Confirmed".
				'order_id'         => 9999,
				'display_id'       => '9999',
				'title'            => __('Mock Booking #9999', 'mhm-rentiva'),
				'status'           => __('confirmed', 'mhm-rentiva'),
				'pickup_date'      => gmdate('d.m.Y H:i', strtotime('+1 day')),
				'return_date'      => gmdate('d.m.Y H:i', strtotime('+4 days')),
				// What the default bodies print (Mailer::getBookingContext()).
				'pickup_time'      => '10:00',
				'return_time'      => '10:00',
				'pickup_datetime'  => gmdate('d.m.Y', strtotime('+1 day')) . ', 10:00',
				'return_datetime'  => gmdate('d.m.Y', strtotime('+4 days')) . ', 10:00',
				'rental_days'      => 3,
				'total_price'      => 1500.00, // MUST be numeric for number_format()
				'payment'          => array(
					'status'   => __('pending', 'mhm-rentiva'),
					'amount'   => 150000, // kuruş
					'currency' => $code, // Dynamic Code
				),
				// Additional fields for booking-created template
				'payment_type'     => 'full',
				'deposit_amount'   => 0,
				'remaining_amount' => 0,
				'payment_method'   => __('credit_card', 'mhm-rentiva'),
				'payment_status'   => __('pending', 'mhm-rentiva'),
				'payment_deadline' => gmdate('Y-m-d H:i:s', strtotime('+30 minutes')),
			),
			'customer'      => array(
				'name'       => 'John Doe',
				'first_name' => 'John',
				'last_name'  => 'Doe',
				'email'      => 'john.doe@example.com',
				'phone'      => '+90 555 123 4567',
			),
			'vehicle'       => array(
				'id'             => 101,
				'title'          => 'Fiat Egea Cross 2024',
				'price_per_day'  => 500.00,
				'featured_image' => '',
			),
			'message'       => array(
				'subject' => __('Example Message Subject', 'mhm-rentiva'),
				'body'    => __('This is a sample message content for preview purposes. It demonstrates how long text will appear in the email body.', 'mhm-rentiva'),
				'reply'   => __('This is a sample reply content from the administrator.', 'mhm-rentiva'),
			),
			// A rental request that waits (PickupView::mail_context()).
			'request'       => PickupView::sample_context('9999', 1500.0, PickupWords::TRANSFER === PickupWords::of_site() ? PickupWords::TRANSFER : PickupWords::RENTAL),
			'transfer'      => array( 'route' => __('Airport', 'mhm-rentiva') . ' → ' . __('City centre', 'mhm-rentiva') ),
			// Status change context (for status emails)
			'status_change' => array(
				'old_status'       => 'pending',
				'new_status'       => 'confirmed',
				'old_status_label' => __('Pending', 'mhm-rentiva'),
				'new_status_label' => __('Confirmed', 'mhm-rentiva'),
			),
		);
	}

	/**
	 * Load scripts and styles for email templates page
	 */
	public static function enqueue_scripts(string $hook): void
	{
		// Settings screen only: no menu registers a standalone email-templates page,
		// so a hook suffix naming one never reaches this callback.
		if (strpos($hook, 'mhm-rentiva-settings') !== false) {
			wp_enqueue_style(
				'mhm-rentiva-email-templates',
				\MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/email-templates.css',
				array( 'mhm-rentiva-css-variables' ),
				\MHMRENTIVA_VERSION
			);

			wp_enqueue_script(
				'mhm-rentiva-email-templates',
				\MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/email-templates.js',
				array( 'jquery' ),
				\MHMRENTIVA_VERSION,
				true
			);

			// ⭐ Localize JavaScript variables (includes data for send test email functionality)
			//
			// `strings` is populated here because email-templates.js reads ten
			// `mhmrentiva_email_templates_vars.strings.*` leaves behind an
			// `(vars.strings && vars.strings.x) || 'English literal'` guard, so a
			// missing key never throws -- every dialog would just silently render
			// the English fallback regardless of site locale. This payload is a
			// full superset of the equivalent one AssetManager.php's now-dead
			// mhm-rentiva_page_mhm-rentiva-email-templates branch used to localize
			// (that branch never fires live -- see AssetManager.php:1044),
			// including the `strings` sub-array that duplicate carried.
			wp_localize_script(
				'mhm-rentiva-email-templates',
				'mhmrentiva_email_templates_vars',
				array(
					'ajax_url'          => admin_url('admin-ajax.php'),
					'admin_post_url'    => admin_url('admin-post.php'),
					// No `nonce` key: the only script that read it was the dead code removed
					// from email-templates.js, and it was minted with the FIELD NAME as its
					// action while verified_save_request() checks the action
					// 'mhmrentiva_save_email_templates' -- it could never have validated.
					// The save path's real nonce is the settings screen's own
					// (settings_fields), and the detached test-email form uses
					// send_test_nonce below.
					'send_test_nonce'   => wp_create_nonce('mhmrentiva_send_template_test'),
					'preview_email'     => __('Email Preview', 'mhm-rentiva'),
					'send_test'         => __('Send Test', 'mhm-rentiva'),
					'test_email_sent'   => __('Test email sent successfully!', 'mhm-rentiva'),
					'test_email_failed' => __('Test email could not be sent.', 'mhm-rentiva'),
					'processing'        => __('Processing...', 'mhm-rentiva'),
					'error_occurred'    => __('An error occurred. Please try again.', 'mhm-rentiva'),
					'strings'           => array(
						'sendTestEmail' => __('Send Test Email', 'mhm-rentiva'),
						'emailAddress'  => __('Email Address', 'mhm-rentiva'),
						'cancel'        => __('Cancel', 'mhm-rentiva'),
						'enterEmail'    => __('Please enter email address', 'mhm-rentiva'),
						'editTemplate'  => __('Edit Template', 'mhm-rentiva'),
						'subject'       => __('Subject:', 'mhm-rentiva'),
						'loading'       => __('Loading...', 'mhm-rentiva'),
						'preview'       => __('Preview', 'mhm-rentiva'),
						'content'       => __('Content', 'mhm-rentiva'),
						'save'          => __('Save', 'mhm-rentiva'),
						'templateSaved' => __('Template saved successfully!', 'mhm-rentiva'),
						'templateReset' => __('Template reset to default!', 'mhm-rentiva'),
					),
				)
			);
		}
	}

	/**
	 * Read a screen-navigation value from the admin URL (?tab=, ?type=). These
	 * select which panel to render and never drive a write, so there is no state
	 * change to protect with a nonce.
	 */
	private static function get_text(string $key, string $default = ''): string
	{
		if (! isset($_GET[ $key ])) {
			return $default;
		}

		return sanitize_text_field(wp_unslash( (string) $_GET[ $key ]));
	}

	private static function get_key(string $key, string $default = ''): string
	{
		$value = self::get_text($key, $default);
		return '' === $value ? $default : sanitize_key($value);
	}
}
