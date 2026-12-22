/**
 * Checkout deposit/full payment-type selector.
 *
 * Extracted from the inline block that WooCommerceBridge::display_payment_type_field()
 * echoed inside the order-review area. WooCommerce replaces the block on `update_checkout`
 * when its markup changed (CheckoutJourney::order_review_fragments()), so the change
 * handler is bound by delegation (survives re-renders) and the selected-state visual is
 * re-applied on `updated_checkout` — mirroring how the inline script re-ran each time it
 * was re-injected. The nonce + ajax fallback come from
 * the localized mhmCheckoutPaymentType object.
 */
jQuery(document).ready(function($) {
	var cfg = window.mhmCheckoutPaymentType || {};
	var TOTALS = '.woocommerce-checkout-review-order-table'; // The key of WooCommerce's fragment too.
	var VEILED = '.woocommerce-checkout-payment, ' + TOTALS;

	function ajaxUrl() {
		return (window.wc_checkout_params && wc_checkout_params.ajax_url) || cfg.ajaxUrl || '';
	}

	function updateSelectedState() {
		$('[data-rvs-payment-option]').removeClass('rvs-option--selected');
		$('[data-rvs-payment-option]:has(input[type="radio"]:checked)').addClass('rvs-option--selected');
	}

	// The cart follows the choice through a request of its own, and the page
	// shows the new total only after WooCommerce's refresh. Until both are done
	// the order cannot be placed: it would charge an amount the page does not show.
	var savedType = null;   // What the cart was last told; null before the first answer.
	var wantedType = null;  // The customer's latest choice.
	var saving = false;
	var refreshing = false;
	var needsRefresh = false;
	var staleTotal = false;    // A refresh failed: the page may show an old total.
	var staleRetried = false;  // The one more refresh asked for since has been used.

	function refreshCheckout() {
		needsRefresh = false;
		refreshing = true;
		$(document.body).trigger('update_checkout');
	}

	// One request at a time, so the latest choice is also the last one saved.
	function savePaymentType(type) {
		wantedType = type;
		if (saving) {
			return;
		}
		saving = true;

		$.ajax({
			url: ajaxUrl(),
			type: 'POST',
			data: {
				action: 'mhmrentiva_update_booking_payment_type',
				payment_type: type,
				nonce: cfg.nonce
			},
			success: function(response) {
				if (!response || !response.success) {
					paymentTypeNotSaved(type, response);
					return;
				}
				// The first request after the page loads only confirms what the
				// page shows, unless the cart had to change for it.
				if (response.data && response.data.changed) {
					needsRefresh = true;
				}
				savedType = type;
				paymentTypeAnswered(type);
			},
			error: function(xhr, status, error) {
				paymentTypeNotSaved(type, error);
			}
		});
	}

	function paymentTypeNotSaved(type, reason) {
		console.error('MHM Rentiva: Payment type update failed', reason);
		// The cart still charges the previous choice: show that one again.
		if (null !== savedType && wantedType === type) {
			wantedType = savedType;
			$('input[name="mhmrentiva_booking_payment_type"]').prop('checked', false)
				.filter('[value="' + savedType + '"]').prop('checked', true);
			updateSelectedState();
		}
		saving = false;
		if (wantedType !== type && wantedType !== savedType) {
			savePaymentType(wantedType);
		} else if (needsRefresh) {
			refreshCheckout();
		}
	}

	function paymentTypeAnswered(type) {
		saving = false;
		if (wantedType !== type) {
			savePaymentType(wantedType);
		} else if (needsRefresh) {
			refreshCheckout();
		}
	}

	// WooCommerce asks this handler before it sends the order.
	$('form.checkout').on('checkout_place_order', function() {
		if (!saving && !refreshing) {
			if (!staleTotal || staleRetried) {
				return;
			}
			// The cart may charge another total than the page shows: ask for
			// the new one instead of placing the order, once.
			staleRetried = true;
			refreshCheckout();
			return false;
		}
		if (refreshing) {
			// The submission has just cancelled a refresh that was about to
			// start (reset_update_checkout_timer()): ask for it again.
			refreshCheckout();
		}
		return false;
	});

	// A refresh that failed shows nothing new, and must not hold the order back
	// for good: the next attempt asks for it once more.
	function refreshFailed() {
		refreshing = false;
		staleTotal = true;
		if ($.fn.unblock) {
			$(VEILED).unblock();
		}
	}

	$(document).on('ajaxError', function(event, xhr, settings) {
		if (settings && /update_order_review/.test(settings.url || '') && 'abort' !== xhr.statusText) {
			refreshFailed();
		}
	});

	// Initial visual state + one-time sync of the pre-selected type with the cart session.
	updateSelectedState();

	var $initialSelected = $('input[name="mhmrentiva_booking_payment_type"]:checked');
	if ($initialSelected.length) {
		savePaymentType($initialSelected.val());
	}

	// The element inside the block that has the focus, or had it when WooCommerce
	// removed it with the old block; null once the customer moved the focus away.
	var focusedInBlock = null;

	$(document).on('focusin', function(event) {
		focusedInBlock = $(event.target).closest('#mhm-booking-payment-type').length ? event.target : null;
	});

	$(document).on('focusout', '#mhm-booking-payment-type', function(event) {
		var left = event.target;
		// Some browsers fire this for a removed element too: look once it is settled.
		setTimeout(function() {
			if (focusedInBlock === left && document.contains(left) && document.activeElement !== left) {
				focusedInBlock = null;
			}
		}, 0);
	});

	// A keyboard user goes on from the new block, not from the top of the page.
	function restoreFocus() {
		if (!focusedInBlock || document.contains(focusedInBlock)) {
			return;
		}
		focusedInBlock = null;
		if (document.activeElement && document.activeElement !== document.body) {
			return;
		}
		var checked = document.querySelector('#mhm-booking-payment-type input[type="radio"]:checked');
		if (checked) {
			checked.focus({ preventScroll: true });
		}
	}

	// WooCommerce replaces the block on refresh; re-apply the visual state and the focus.
	$(document.body).on('updated_checkout', function(event, data) {
		// It says so for any answer: only one that carries the totals is new.
		if (data && data.fragments && data.fragments[TOTALS]) {
			refreshing = false;
			staleTotal = false;
			staleRetried = false;
		} else if (refreshing) {
			refreshFailed();
		}
		updateSelectedState();
		restoreFocus();
	});

	// Delegated so it keeps working after the order review is re-rendered.
	$(document).on('change', 'input[name="mhmrentiva_booking_payment_type"]', function() {
		// Update selected state immediately for better UX
		updateSelectedState();

		// The same veil WooCommerce puts there while it refreshes the totals,
		// and takes away with the new ones.
		if ($.fn.block) {
			$(VEILED).block({
				message: null,
				overlayCSS: { background: '#fff', opacity: 0.6 }
			});
		}
		needsRefresh = true;
		staleRetried = false;
		savePaymentType($(this).val());
	});
});
