/**
 * Depozito Yönetimi JavaScript
 * Admin paneli depozito sistemi için JavaScript işlemleri
 */

(function ($) {
    'use strict';

    class DepositManagement {
        constructor() {
            this.init();
        }

        init() {
            this.bindEvents();
        }

        bindEvents() {
            // Kalan tutar ödeme işlemi
            $(document).on('click', '#process-remaining-payment', (e) => this.handleRemainingPayment(e));

            // Ödeme onaylama
            $(document).on('click', '#approve-payment', (e) => this.handleApprovePayment(e));

            // Paid at pickup: take back the mark that the payment was received
            $(document).on('click', '#withdraw-pickup-payment', (e) => this.handleWithdrawPickupPayment(e));

            // Paid at pickup: answer the request that waits
            $(document).on('click', '#approve-request', (e) => this.answerRequest(e, 'mhmrentiva_approve_booking', mhmDepositManagement.approveNonce, mhmDepositManagement.strings.requestApproved));
            $(document).on('click', '#reject-request', (e) => this.answerRequest(e, 'mhmrentiva_reject_request', mhmDepositManagement.rejectNonce, mhmDepositManagement.strings.requestRejected));

            // Rezervasyon iptal etme
            $(document).on('click', '#cancel-booking', (e) => this.handleCancelBooking(e));

            // Unpaid online remainder: cancel and keep what was paid
            $(document).on('click', '#cancel-without-refund', (e) => this.handleCancelWithoutRefund(e));

            // İade işleme
            $(document).on('click', '#process-refund', (e) => this.handleProcessRefund(e));

            // Elden teslim edilen (manual_pending) iadeyi kapama
            $(document).on('click', '#close-manual-refund', (e) => this.handleCloseManualRefund(e));

            // needs_review: iptal et ve iadeyi başlat
            $(document).on('click', '#review-cancel-and-refund', (e) => this.handleReviewCancelAndRefund(e));

            // needs_review: iade gerekmiyor
            $(document).on('click', '#review-dismiss', (e) => this.handleReviewDismiss(e));

            // A payment that arrived after the cancellation: refund it, or reopen the booking
            $(document).on('click', '#late-payment-refund', (e) => this.handleLatePaymentRefund(e));
            $(document).on('click', '#late-payment-reopen', (e) => this.handleLatePaymentReopen(e));

            // Durum güncelleme

            // Kalan tutar için ödeme linki gönder
            $(document).on('click', '#send-remaining-payment-link', (e) => this.handleSendPaymentLink(e));
        }

        handleRemainingPayment(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');

            if (!this.confirmAction(mhmDepositManagement.strings.confirmRemainingPayment)) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_process_remaining_payment',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleSendPaymentLink(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_send_remaining_payment_link',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.showPaymentLink(response.data.payment_url);
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        showPaymentLink(url) {
            const copyLabel = mhmDepositManagement.strings.copyLink;
            const copiedLabel = mhmDepositManagement.strings.linkCopied;

            const $box = $(`
                <div class="notice notice-info">
                    <p>
                        <input type="text" readonly value="${url}" style="width: 70%;" onclick="this.select();" />
                        <button type="button" class="button mhm-copy-payment-link">${copyLabel}</button>
                    </p>
                </div>
            `);

            $box.find('.mhm-copy-payment-link').on('click', () => {
                // navigator.clipboard is undefined outside secure contexts (plain
                // http admin) - guard and fall back, and only confirm on success.
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(url).then(
                        () => this.showMessage('success', copiedLabel),
                        () => {}
                    );
                } else {
                    $box.find('input').trigger('focus').trigger('select');
                    if (document.execCommand('copy')) {
                        this.showMessage('success', copiedLabel);
                    }
                }
            });

            $('.deposit-management-metabox').prepend($box);
        }

        handleApprovePayment(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');

            // Paid at pickup, the button carries the question: it names the amount.
            if (!this.confirmAction($button.data('confirm') || mhmDepositManagement.strings.confirmApprovePayment)) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_approve_payment',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleWithdrawPickupPayment(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);

            // The button carries the question: it names the amount.
            if (!this.confirmAction($button.data('confirm'))) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_withdraw_pickup_payment',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: $button.data('booking-id')
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success && response.data.level === 'warning') {
                        // The order still has to be set right by hand: the
                        // operator reads this before anything reloads.
                        this.showMessage('warning', response.data.message, $button);
                    } else if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        answerRequest(e, action, nonce, done) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const question = $button.data('confirm');

            if (question && !this.confirmAction(question)) {
                return;
            }

            this.showLoading($button);

            // The endpoint's own reason: the dates may be somebody else's by now.
            const refused = (response) => {
                this.hideLoading($button);
                this.showMessage('error', (response && response.data && response.data.message) || mhmDepositManagement.strings.error, $button, true);
            };

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: { action: action, nonce: nonce, booking_id: $button.data('booking-id') },
                success: (response) => {
                    if (!response.success) {
                        refused(response);
                        return;
                    }
                    this.hideLoading($button);
                    if (response.data.level === 'warning') {
                        // Something is left to do by hand: read before anything reloads.
                        this.showMessage('warning', response.data.message, $button);
                        $button.closest('.deposit-actions').find('button').prop('disabled', true);
                    } else {
                        this.showMessage('success', done, $button);
                        this.refreshPage();
                    }
                },
                error: (xhr) => refused(xhr && xhr.responseJSON)
            });
        }

        handleCancelBooking(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');

            if (!this.confirmAction(mhmDepositManagement.strings.confirmCancelBooking)) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_deposit_cancel_booking',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleCancelWithoutRefund(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');
            // The reason is typed in the box beside the button and is required.
            const $reason = $('#cancel-without-refund-reason');
            const reason = String($reason.val() || '').trim();

            if (reason === '') {
                this.showMessage('error', mhmDepositManagement.strings.cancelReasonRequired, $button);
                $reason.trigger('focus');
                return;
            }

            if (!this.confirmAction(mhmDepositManagement.strings.confirmCancelWithoutRefund)) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_cancel_without_refund',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId,
                    reason: reason
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleProcessRefund(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');

            if (!this.confirmAction(mhmDepositManagement.strings.confirmRefund)) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_deposit_process_refund',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success && response.data.level === 'warning') {
                        // Part of the money went back, part did not: the
                        // operator reads this before anything reloads.
                        this.showMessage('warning', response.data.message, $button);
                    } else if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleCloseManualRefund(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');
            const reference = $('#manual-refund-reference').val() || '';

            if (!this.confirmAction(mhmDepositManagement.strings.confirmCloseManualRefund)) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_close_manual_refund',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId,
                    reference: reference
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleReviewCancelAndRefund(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');

            if (!this.confirmAction(mhmDepositManagement.strings.confirmReviewCancelAndRefund)) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_review_cancel_and_refund',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleReviewDismiss(e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');
            const reason = $('#refund-review-dismiss-reason').val() || '';

            // The box words the question: is no refund due, or is the money back?
            if (!this.confirmAction($button.data('confirm'))) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'mhmrentiva_review_dismiss',
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId,
                    reason: reason
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        handleLatePaymentRefund(e) {
            this.postLatePaymentAction('mhmrentiva_late_payment_refund', 'confirmLatePaymentRefund', e);
        }

        handleLatePaymentReopen(e) {
            this.postLatePaymentAction('mhmrentiva_late_payment_reopen', 'confirmLatePaymentReopen', e);
        }

        postLatePaymentAction(action, confirmKey, e) {
            e.preventDefault();

            const $button = $(e.currentTarget);
            const bookingId = $button.data('booking-id');

            if (!this.confirmAction(mhmDepositManagement.strings[confirmKey])) {
                return;
            }

            this.showLoading($button);

            $.ajax({
                url: mhmDepositManagement.ajaxUrl,
                type: 'POST',
                data: {
                    action: action,
                    nonce: mhmDepositManagement.nonce,
                    booking_id: bookingId
                },
                success: (response) => {
                    this.hideLoading($button);
                    if (response.success) {
                        this.showMessage('success', response.data.message, $button);
                        this.refreshPage();
                    } else {
                        this.showMessage('error', response.data.message || mhmDepositManagement.strings.error, $button);
                    }
                },
                error: () => {
                    this.hideLoading($button);
                    this.showMessage('error', mhmDepositManagement.strings.error, $button);
                }
            });
        }

        confirmAction(message) {
            return confirm(message || mhmDepositManagement.strings.confirmRefund);
        }

        showLoading($button) {
            $button.prop('disabled', true);
            $button.find('.dashicons').removeClass().addClass('dashicons dashicons-update');
            $button.find('.dashicons').css('animation', 'spin 1s linear infinite');
        }

        hideLoading($button) {
            $button.prop('disabled', false);
            $button.find('.dashicons').css('animation', '');
        }

        // The notice lands in the box of the button that asked: the cancel
        // button sits in Booking Status and the refund button in Refund,
        // not in the deposit box any more.
        // `stay` keeps an error on the screen: its reason is a sentence to act on.
        showMessage(type, message, $from, stay) {
            const dismissText = (mhmDepositManagement.strings && mhmDepositManagement.strings.dismiss) || 'Dismiss this notice';
            // Text, never markup: the message can carry a payment gateway's
            // own error text.
            const $notice = $('<div class="is-dismissible"></div>').addClass(`notice notice-${type}`);
            $('<p></p>').text(String(message || '')).appendTo($notice);
            const $dismiss = $('<button type="button" class="notice-dismiss"></button>').appendTo($notice);
            $('<span class="screen-reader-text"></span>').text(dismissText).appendTo($dismiss);

            const $home = $from && $from.length ? $from.closest('.postbox').find('.inside').first() : $();
            ($home.length ? $home : $('.deposit-management-metabox')).prepend($notice);

            // Otomatik kapatma -- not a warning, which waits to be read.
            if (type !== 'warning' && !stay) {
                setTimeout(() => {
                    $notice.fadeOut();
                }, 5000);
            }
        }

        refreshPage() {
            setTimeout(() => {
                window.location.reload();
            }, 2000);
        }
    }

    // CSS animasyonu
    const style = document.createElement('style');
    style.textContent = `
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        
        .deposit-action-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        
        .notice {
            margin: 10px 0;
            padding: 10px;
            border-left: 4px solid #00a0d2;
        }
        
        .notice.notice-success {
            border-left-color: #46b450;
            background: #ecf7ed;
        }
        
        .notice.notice-error {
            border-left-color: #dc3232;
            background: #fbeaea;
        }
        
        .notice.notice-warning {
            border-left-color: #ffb900;
            background: #fff8e5;
        }
        
        .notice-dismiss {
            position: absolute;
            top: 0;
            right: 1px;
            border: none;
            margin: 0;
            padding: 9px;
            background: none;
            color: #787c82;
            cursor: pointer;
        }
        
        .notice-dismiss:before {
            background: none;
            color: #787c82;
            content: "\f153";
            display: block;
            font: normal 16px/20px dashicons;
            speak: none;
            height: 20px;
            text-align: center;
            width: 20px;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }
    `;
    document.head.appendChild(style);

    // Initialize
    $(document).ready(() => {
        new DepositManagement();
    });

})(jQuery);
