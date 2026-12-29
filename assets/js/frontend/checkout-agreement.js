/**
 * The rental agreement on WooCommerce's checkout (OnePageCheckout::render_agreement()).
 *
 * The order carries the box itself. The refresh asked for here puts the tick on
 * the cart line as well, for a payment button that places the order without this
 * form. WooCommerce may draw the payment block again, always unticked: the tick
 * is put back, as WooCommerce does for its own terms, unless the text is another
 * one by then.
 */
(function ($) {
	'use strict';

	const CONSENT = '[data-rvs-agreement-consent]';
	const VERSION = '[data-rvs-agreement-version]';

	$(function () {
		const $checkout = $('form.checkout').first();
		let accepted = $checkout.find(CONSENT).is(':checked');
		let version = text(); // Of the text that was accepted.
		let refreshing = false;
		let ordered = null; // What the page charged when an order was held back; null for none.

		function text() {
			return $checkout.find(VERSION).val();
		}

		function mark(valid) {
			$checkout.find(CONSENT).attr('aria-invalid', valid ? 'false' : 'true');
			$checkout.find('[data-rvs-agreement-error]').prop('hidden', valid);
		}

		function shown() {
			return $checkout.find('.order-total, .rvs-op-summary').text();
		}

		function refresh() {
			refreshing = true;
			$(document.body).trigger('update_checkout');
		}

		$checkout.on('change', CONSENT, function () {
			accepted = this.checked;
			version = text();
			if (accepted) {
				mark(true);
			}
			refresh();
		});

		// An order sent beside the refresh would have its emptied cart written
		// over by it: the order goes out when the refresh is in, unless that
		// brought another total or other dates.
		$checkout.on('checkout_place_order', function () {
			if (!refreshing) {
				return;
			}
			ordered = shown();
			// The submission has just cancelled a refresh that was about to start.
			refresh();
			return false;
		});

		function answered() {
			refreshing = false;
			const before = ordered;
			ordered = null;
			if (before !== null && before === shown()) {
				$checkout.trigger('submit');
			}
		}

		$(document.body).on('updated_checkout', function () {
			if (accepted && $checkout.find(CONSENT).length && text() !== version) {
				accepted = false;
				ordered = null;
				mark(false);
			}
			if (accepted) {
				$checkout.find(CONSENT).prop('checked', true);
			}
			answered();
		});

		$(document).on('ajaxError', function (event, xhr, settings) {
			if (refreshing && settings && /update_order_review/.test(settings.url || '') && 'abort' !== xhr.statusText) {
				answered();
			}
		});

		$(document.body).on('checkout_error', function () {
			if ($checkout.find(CONSENT).length && !accepted) {
				mark(false);
			}
		});
	});
})(jQuery);
