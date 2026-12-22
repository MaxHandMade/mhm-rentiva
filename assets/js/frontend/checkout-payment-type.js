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

	function ajaxUrl() {
		return (window.wc_checkout_params && wc_checkout_params.ajax_url) || cfg.ajaxUrl || '';
	}

	function updateSelectedState() {
		$('[data-rvs-payment-option]').removeClass('rvs-option--selected');
		$('[data-rvs-payment-option]:has(input[type="radio"]:checked)').addClass('rvs-option--selected');
	}

	// Initial visual state + one-time sync of the pre-selected type with the cart session.
	updateSelectedState();

	var $initialSelected = $('input[name="mhmrentiva_booking_payment_type"]:checked');
	if ($initialSelected.length) {
		$.post(ajaxUrl(), {
			action: 'mhmrentiva_update_booking_payment_type',
			payment_type: $initialSelected.val(),
			nonce: cfg.nonce
		});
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
	$(document.body).on('updated_checkout', function() {
		updateSelectedState();
		restoreFocus();
	});

	// Delegated so it keeps working after the order review is re-rendered.
	$(document).on('change', 'input[name="mhmrentiva_booking_payment_type"]', function() {
		var paymentType = $(this).val();

		// Update selected state immediately for better UX
		updateSelectedState();

		// Update cart price via AJAX
		$.ajax({
			url: ajaxUrl(),
			type: 'POST',
			data: {
				action: 'mhmrentiva_update_booking_payment_type',
				payment_type: paymentType,
				nonce: cfg.nonce
			},
			success: function(response) {
				if (response.success) {
					// Trigger cart update
					$('body').trigger('update_checkout');
				} else {
					console.error('MHM Rentiva: Payment type update failed', response);
				}
			},
			error: function(xhr, status, error) {
				console.error('MHM Rentiva: AJAX error', error);
			}
		});
	});
});
