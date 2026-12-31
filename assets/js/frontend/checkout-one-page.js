/**
 * One-page booking on WooCommerce's checkout.
 *
 * Markup: templates/partials/booking/one-page-*.php (OnePageCheckout). The
 * calendar, its blocked days, the return time and the steppers are the booking
 * form's (booking-form.js). What differs: there is no quote of its own. A change
 * goes out with WooCommerce's order review refresh (`update_checkout`), and that
 * one answer carries the new totals and what this page shows of the rental.
 *
 * - Until the answer is in, the order cannot be placed: it would charge a total
 *   the page does not show yet. The server checks the same again.
 * - The button in the summary stands for WooCommerce's own (#place_order), which
 *   stays in the page for the payment methods that watch it. A payment method
 *   with a button of its own hides that one; ours then leads to it.
 */
(function ($) {
	'use strict';

	const TOTALS = '.woocommerce-checkout-review-order-table'; // The key of WooCommerce's fragment too.
	const VEILED = '.woocommerce-checkout-payment, ' + TOTALS;
	const DEBOUNCE_MS = 300;

	function reducedMotion() {
		return typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	}

	/** Hidden by a stylesheet or a script, itself or through a parent inside the form. */
	function isHidden(element, form) {
		for (let el = element; el && el !== form; el = el.parentElement) {
			const style = window.getComputedStyle(el);
			if (style.display === 'none' || style.visibility === 'hidden') {
				return true;
			}
		}
		return false;
	}

	/** The button in the summary. */
	class SummaryButton {
		constructor(form, isWaiting) {
			this.form = form;
			this.isWaiting = isWaiting;
			this.button = form.querySelector('[data-rvs-op-submit]');
			if (!this.button) {
				return;
			}
			this.button.addEventListener('click', () => this.press());
			this.button.hidden = false;
			// Payment methods change WooCommerce's button at any time: its words, its state, whether it shows.
			if (typeof window.MutationObserver === 'function') {
				new window.MutationObserver(() => this.sync()).observe(form.querySelector('#order_review') || form, {
					subtree: true,
					childList: true,
					characterData: true,
					attributes: true,
					attributeFilter: ['style', 'class', 'disabled', 'value']
				});
			}
			this.sync();
		}

		own() {
			return this.form.querySelector('#place_order');
		}

		sync() {
			if (!this.button) {
				return;
			}
			const own = this.own();
			this.stands = !!own && !isHidden(own, this.form);
			this.form.classList.toggle('rvs-op-proxied', this.stands);
			if (this.stands) {
				own.setAttribute('tabindex', '-1');
				own.setAttribute('aria-hidden', 'true');
			}

			const text = this.stands
				? (own.textContent.trim() || own.value || '')
				: ((window.mhmRentivaOnePage && window.mhmRentivaOnePage.goToPayment) || '');
			if (this.button.textContent !== text) {
				this.button.textContent = text;
			}
			this.button.disabled = this.isWaiting() || (this.stands && own.disabled);
		}

		press() {
			const own = this.own();
			if (this.stands && own) {
				own.click();
				return;
			}
			const payment = this.form.querySelector('#payment');
			if (payment && typeof payment.scrollIntoView === 'function') {
				payment.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' });
			}
			const method = payment && payment.querySelector('input[name="payment_method"]:checked');
			if (method) {
				method.focus({ preventScroll: true });
			}
		}
	}

	$(function () {
		const Form = window.MHMRentivaBookingForm;
		const $checkout = $('form.checkout').first();
		const $fields = $checkout.find('[data-rvs-one-page]').first();
		if (!$checkout.length) {
			return;
		}

		let waiting = false;      // A change the page shows and the totals do not.
		let asked = false;        // The refresh that carries it was asked for.
		let timer = null;
		let serverStatus = null;  // The server's line under the dates, while ours stands in its place.
		let carOpen = false;

		const button = new SummaryButton($checkout[0], () => waiting);
		const message = (key) => window.mhmRentivaBookingForm?.strings?.[key] || '';

		// WooCommerce draws a fragment again only when it differs from the last
		// one: a line of ours is taken back by hand when the answer is the same.
		function say(state, key) {
			const line = $checkout.find('.rvs-op-status')[0];
			if (!line) {
				return;
			}
			if (serverStatus === null) {
				serverStatus = line.outerHTML;
			}
			line.hidden = false;
			line.setAttribute('data-state', state);
			line.setAttribute('data-rvs-local', '1');
			const text = document.createElement('p');
			text.className = 'rvs-booking__status-text';
			text.textContent = message(key);
			line.replaceChildren(text);
		}

		function showServerStatus() {
			if (serverStatus !== null) {
				$checkout.find('.rvs-op-status[data-rvs-local]').replaceWith(serverStatus);
				serverStatus = null;
			}
		}

		function wait() {
			waiting = true;
			asked = false;
			$checkout.find('.rvs-op-summary').attr('aria-busy', 'true');
			button.sync();
		}

		function settle() {
			clearTimeout(timer);
			waiting = false;
			asked = false;
			$checkout.find('.rvs-op-summary').removeAttr('aria-busy');
			button.sync();
		}

		function refresh() {
			asked = true;
			$(document.body).trigger('update_checkout');
		}

		function changed() {
			wait();
			clearTimeout(timer);
			timer = setTimeout(refresh, DEBOUNCE_MS);
		}

		// Nothing new came, and WooCommerce leaves its veil: the order is not held
		// back for good, the server compares what is posted with the cart.
		function failed() {
			settle();
			say('error', 'availability_check_failed');
			if ($.fn.unblock) {
				$(VEILED).unblock();
			}
		}

		if (Form && $fields.length) {
			class OnePageForm extends Form {
				findForm() {
					return this.container;
				}

				// The server names a window it refuses, under the dates.
				validateRentalLimits() {
					return true;
				}

				// The cart has these dates already, and the add-ons.
				initializeDefaults() {}

				restoreAddons() {}

				updateSummaryDates() {}

				autoCheckAvailability() {
					const data = this.getFormData();
					this.hook('iso-pickup').val(data.pickup_date || '');
					this.hook('iso-dropoff').val(data.dropoff_date || '');
					if (!data.pickup_date || !data.dropoff_date) {
						settle();
						say('error', 'please_enter_dates');
						return;
					}
					say('busy', 'checking_availability');
					changed();
				}

				autoCalculatePrice() {
					if (this.hook('iso-pickup').val() && this.hook('iso-dropoff').val()) {
						changed();
					}
				}
			}
			new OnePageForm($fields);
		}

		// WooCommerce asks this handler before it sends the order.
		$checkout.on('checkout_place_order', function () {
			if (!waiting) {
				return;
			}
			if (asked) {
				// The submission has just cancelled a refresh that was about to
				// start (reset_update_checkout_timer()): ask for it again.
				refresh();
			}
			return false;
		});

		$(document.body).on('updated_checkout', function (event, data) {
			// The answer to something asked before this change says nothing about it.
			if (waiting && !asked) {
				return;
			}
			if (waiting && !(data && data.fragments && data.fragments[TOTALS])) {
				failed();
				return;
			}
			showServerStatus();
			settle();
			if (carOpen) {
				$checkout.find('.rvs-op-car').prop('open', true);
			}
		});

		$(document).on('ajaxError', function (event, xhr, settings) {
			if (waiting && asked && settings && /update_order_review/.test(settings.url || '') && 'abort' !== xhr.statusText) {
				failed();
			}
		});

		// The phone's vehicle card, drawn again with every new total.
		$(document.body).on('update_checkout', function () {
			carOpen = $checkout.find('.rvs-op-car').prop('open') === true;
		});
	});
})(jQuery);
