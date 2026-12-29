<?php
/**
 * Pay at pickup: its part of the Payment tab.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Settings\Groups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestLimit;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Settings;

/**
 * The third rental payment type, the time to answer a request, and what stands
 * in the way of a request: no checkout page, e-mails that are switched off.
 *
 * Everything is drawn whatever the stored type is, and assets/js/admin/
 * pickup-settings.js shows what belongs to the chosen one: elements marked
 * data-mhm-pickup="on" with this mode, "off" with the others.
 */
final class PickupSettingsFields {

	/** Also the action of its nonce. */
	private const CREATE_PAGE = 'mhmrentiva_create_checkout_page';

	private const PAGE_OPTION = 'woocommerce_checkout_page_id';

	public static function register(): void {
		add_action( 'wp_ajax_' . self::CREATE_PAGE, array( self::class, 'create_checkout_page' ) );
	}

	/**
	 * The payment type with its third choice.
	 *
	 * @param array<string, string> $choices The two other types.
	 * @param string                $usual   What the field says about them.
	 */
	public static function add_type_field( string $page, string $section, array $choices, string $usual ): void {
		$choices[ PayAtPickup::VALUE ] = __( 'Pay at pickup', 'mhm-rentiva' );
		$id                            = 'mhm-rental-payment-type';

		add_settings_field(
			PayAtPickup::TYPE_OPTION_KEY,
			__( 'Rental Payment Type', 'mhm-rentiva' ),
			static function () use ( $id, $choices, $usual ): void {
				$chosen = (string) SettingsCore::get( PayAtPickup::TYPE_OPTION_KEY, 'percentage' );
				printf( '<select id="%s" name="mhmrentiva_settings[%s]">', esc_attr( $id ), esc_attr( PayAtPickup::TYPE_OPTION_KEY ) );
				foreach ( $choices as $value => $label ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $chosen, $value, false ), esc_html( $label ) );
				}
				echo '</select>';
				printf( '<p class="description" data-mhm-pickup="off">%s</p>', esc_html( $usual ) );
				echo '<div data-mhm-pickup="on">';
				printf(
					'<p class="description mhm-pickup-about">%s</p>',
					esc_html__( 'No card, bank transfer or deposit is asked for on the site. The booking reaches you as a request and is final once you approve it. You take the whole amount when you hand over the vehicle. The deposit rates of single vehicles are not used with this choice.', 'mhm-rentiva' )
				);
				self::render_page_alert();
				self::render_mail_alert();
				echo '</div>';
			},
			$page,
			$section,
			array( 'label_for' => $id )
		);
	}

	/** The time to answer a request, and where the mode applies. */
	public static function add_request_fields( string $page, string $section ): void {
		$id = 'mhm-approval-hours';

		add_settings_field(
			PayAtPickup::HOURS_OPTION_KEY,
			__( 'Time to approve a request (hours)', 'mhm-rentiva' ),
			static function () use ( $id ): void {
				$hours = SettingsCore::get( PayAtPickup::HOURS_OPTION_KEY, 24 );
				printf(
					'<input type="number" class="small-text" min="1" max="720" step="1" id="%s" name="mhmrentiva_settings[%s]" value="%d" />',
					esc_attr( $id ),
					esc_attr( PayAtPickup::HOURS_OPTION_KEY ),
					is_numeric( $hours ) ? (int) $hours : 24
				);
				// Always there when transfers are requests, whatever is chosen for rentals.
				$shown = PayAtPickup::transfers_active() ? '' : ' data-mhm-pickup="on"';
				printf(
					'<p class="description"%s>%s</p>',
					$shown, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- One of two fixed strings, just above.
					esc_html__( 'A request you do not approve in this time is cancelled, the vehicle can be rented again and the customer gets an e-mail. If the pickup is sooner, the time ends at the pickup.', 'mhm-rentiva' )
				);
				$refused = RequestLimit::refused_in_last_days();
				if ( $refused > 0 ) {
					printf(
						'<p class="description mhm-pickup-refused"%s>%s</p>',
						$shown, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- As above.
						esc_html(
							sprintf(
								/* translators: %d: number of rental requests. */
								_n( '%d request was refused in the last 7 days because of the limit on unanswered requests.', '%d requests were refused in the last 7 days because of the limit on unanswered requests.', $refused, 'mhm-rentiva' ),
								$refused
							)
						)
					);
				}
			},
			$page,
			$section,
			array( 'label_for' => $id )
		);

		/**
		 * Which rentals "Pay at pickup" applies to, as one sentence. Empty: the
		 * line is not drawn, since every vehicle of the site is the site's own.
		 *
		 * @param string $text Plain text.
		 */
		$scope = apply_filters( 'mhmrentiva_pickup_scope_text', '' );
		if ( is_string( $scope ) && '' !== trim( $scope ) ) {
			add_settings_field(
				'mhmrentiva_pickup_scope',
				__( 'Applies to', 'mhm-rentiva' ),
				static function () use ( $scope ): void {
					printf( '<p class="description mhm-pickup-scope" data-mhm-pickup="on">%s</p>', esc_html( $scope ) );
				},
				$page,
				$section
			);
		}
	}

	/**
	 * Whether visitors can open the page a request is sent from.
	 *
	 * @return string 'ready', 'missing' (none, or in the trash) or 'hidden' (not published).
	 */
	public static function page_state(): string {
		if ( PayAtPickup::checkout_page_ready() ) {
			return 'ready';
		}
		$page = (int) get_option( self::PAGE_OPTION );

		return $page > 0 && in_array( get_post_status( $page ), array( 'draft', 'pending', 'private', 'future' ), true ) ? 'hidden' : 'missing';
	}

	/** Also drawn beside the transfer's own payment type. */
	public static function render_page_alert(): void {
		$state = self::page_state();
		if ( 'ready' === $state ) {
			return;
		}
		$edit = self::edit_link();

		echo '<div class="mhm-pickup-alert mhm-pickup-page" role="alert">';
		printf(
			'<p><strong class="mhm-pickup-page-text">%s</strong> %s</p>',
			esc_html( 'hidden' === $state ? self::hidden_text() : __( 'Your checkout page is missing.', 'mhm-rentiva' ) ),
			esc_html__( 'Visitors cannot send their request without this page.', 'mhm-rentiva' )
		);
		if ( 'hidden' === $state && '' !== $edit ) {
			printf( '<a class="button mhm-edit-checkout-page" href="%s">%s</a>', esc_url( $edit ), esc_html__( 'Edit the page', 'mhm-rentiva' ) );
		} elseif ( 'missing' === $state && self::may_create_page() ) {
			printf( '<button type="button" class="button" id="mhm-create-checkout-page">%s</button>', esc_html__( 'Create the checkout page', 'mhm-rentiva' ) );
		}
		echo '</div>';
	}

	/** The customer hears of a request by e-mail only, so a switched-off one is worth a word where the mode is chosen. */
	public static function render_mail_alert(): void {
		$silenced = count( RequestMails::silenced() );
		if ( 0 === $silenced ) {
			return;
		}
		$tab = RequestMails::silencing_tab();
		$tab = '' === $tab ? 'email-templates&type=booking_notifications' : $tab;

		printf(
			'<div class="mhm-pickup-alert mhm-pickup-silenced"><p>%s</p><a class="button" href="%s">%s</a></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of e-mails, 1 to 3. */
					_n( '%d of the 3 customer e-mails of a request is switched off, so customers will not hear from you.', '%d of the 3 customer e-mails of a request are switched off, so customers will not hear from you.', $silenced, 'mhm-rentiva' ),
					$silenced
				)
			),
			esc_url( admin_url( 'admin.php?page=mhm-rentiva-settings&tab=' . $tab ) ),
			esc_html__( 'Open the e-mail settings', 'mhm-rentiva' )
		);
	}

	private static function hidden_text(): string {
		return __( 'Your checkout page is not published.', 'mhm-rentiva' );
	}

	private static function edit_link(): string {
		return (string) get_edit_post_link( (int) get_option( self::PAGE_OPTION ), 'raw' );
	}

	private static function may_create_page(): bool {
		return function_exists( 'WC' ) && current_user_can( 'manage_options' ) && current_user_can( 'publish_pages' );
	}

	/**
	 * Make the checkout page, and no other WooCommerce page. WooCommerce takes a
	 * page that already has the checkout, which may be a draft: the answer says
	 * what the page is now.
	 */
	public static function create_checkout_page(): void {
		if ( ! check_ajax_referer( self::CREATE_PAGE, 'nonce', false ) || ! self::may_create_page() ) {
			wp_send_json_error( array(), 403 );
		}
		if ( ! function_exists( 'wc_create_page' ) ) {
			require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
		}
		if ( 'missing' === self::page_state() ) {
			wc_create_page( 'checkout', self::PAGE_OPTION, __( 'Checkout', 'mhm-rentiva' ), '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' );
		}

		$state = self::page_state();
		if ( 'missing' === $state ) {
			wp_send_json_error( array(), 500 );
		}
		wp_send_json_success( array( 'state' => $state ) + ( 'hidden' === $state ? array( 'edit' => self::edit_link() ) : array() ) );
	}

	/** Both tabs with a payment type. Called by SettingsCore::enqueue_assets(), which has already checked the screen. */
	public static function enqueue_assets(): void {
		if ( ! in_array( Settings::current_tab(), array( 'payment', 'transfer' ), true ) ) {
			return;
		}

		wp_enqueue_script( 'mhm-rentiva-pickup-settings', AssetManager::get_asset_url( 'assets/js/admin/pickup-settings.js' ), array(), \MHMRENTIVA_VERSION, true );
		wp_localize_script(
			'mhm-rentiva-pickup-settings',
			'mhmPickupSettings',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::CREATE_PAGE ),
				'transfers' => PayAtPickup::transfers_active() ? '1' : '',
				'i18n'      => array(
					'creating' => __( 'Creating…', 'mhm-rentiva' ),
					'failed'   => __( 'The page could not be created. Reload this screen and try again.', 'mhm-rentiva' ),
					'hidden'   => self::hidden_text(),
					'edit'     => __( 'Edit the page', 'mhm-rentiva' ),
				),
			)
		);
	}
}
