<?php

/*
 * How buyers pay and how shops are paid (D12, D15, D22, D41; docs/payments.md). Read from .env here so nothing
 * else calls env() (which returns null once the config is cached).
 *
 * `driver`:
 *   sandbox  no money moves. The buyer's waiting screen offers Approve and Decline, a queued job approves an
 *            unanswered prompt after `sandbox.auto_approve_after` seconds, and payouts are marked paid at once.
 *            The payment still records the gateway the buyer chose, with is_sandbox set.
 *   live     real prompts through MarzPay and OlyCash, and real payouts.
 */
return [

    'driver' => env('PAYMENT_DRIVER', 'sandbox'),

    // UGX has no minor unit: every amount is a whole number of shillings.
    'currency' => 'UGX',

    // What MarzPay accepts for one collection (docs/marzpay.md §2). An order outside it pays on delivery or is split.
    'min_amount' => 500,
    'max_amount' => 10_000_000,

    // A prompt nobody answers is failed after this long, so the buyer may try again. A success the gateway reports
    // later still lands (PaymentService::TIMED_OUT).
    'pending_timeout_minutes' => (int) env('PAYMENT_PENDING_TIMEOUT_MINUTES', 15),

    // Parts paid online that are still unpaid this long after the order are cancelled and their stock released.
    'unpaid_cancel_after_minutes' => (int) env('PAYMENT_UNPAID_CANCEL_AFTER_MINUTES', 60),

    // Where gateways send their results: this API's public address.
    'callback_url' => env('PAYMENT_CALLBACK_URL', env('APP_URL', 'http://localhost:8000')),

    'sandbox' => [
        'auto_approve_after' => (int) env('SANDBOX_AUTO_APPROVE_AFTER', 25),
    ],

    // The gateways' published fees, in basis points of the amount (docs/marzpay.md §5, docs/olycash.md). Used when
    // the gateway's own answer carries no fee (MarzPay's `charge` wins when it is there).
    'fees' => [
        'marzpay_mobile_money_bps' => 300,
        'marzpay_card_bps' => 500,
        'olycash_mobile_money_bps' => 300,
    ],

    // Payouts (D22, D41): the shop's whole balance at once, when it reaches the minimum for its destination.
    'payouts' => [
        // Which wallet sends Mobile Money payouts. Bank payouts always go through MarzPay (OlyCash's bank payout
        // needs a contact on OlyCash, not an account number).
        'gateway' => env('PAYOUT_GATEWAY', 'marzpay'),
        'min_mobile_money' => 500,
        'min_bank' => 2_500,
        'max_attempts' => 3,
        // Flat fee by amount, [up to, fee]: MarzPay's published Mobile Money bands (docs/marzpay.md §5). The last
        // band covers everything above. OlyCash payouts use the same until OlyCash gives its own.
        'mobile_money_fee_bands' => [
            [50_000, 1_000],
            [300_000, 1_500],
            [750_000, 2_800],
            [5_000_000, 5_000],
        ],
        // MarzPay publishes bank transfers as 5,000 to 16,500 by band without the band edges: these edges are ours
        // until MarzPay's table is in hand, and the fee MarzPay reports replaces the estimate on the ledger.
        'bank_fee_bands' => [
            [1_000_000, 5_000],
            [5_000_000, 10_000],
            [PHP_INT_MAX, 16_500],
        ],
    ],

    // Warn a shop this many days before its day limit, or past this share of its amount limit (D28, D41).
    'debt_warning' => [
        'days_before' => 3,
        'share_of_amount' => 0.8,
    ],

    'olycash' => [
        'url' => env('OLYCASH_API_URL', 'https://api.olycash.com/v2'),
        'id' => env('OLYCASH_ID'),
        'password' => env('OLYCASH_PASSWORD'),
        'pin' => env('OLYCASH_PIN'),
        // Kheengz carries OlyCash's fee and charges it to the shop on the ledger (D41), so the buyer pays the price.
        'fee_paid_by' => 'payee',
        'timeout' => (int) env('OLYCASH_TIMEOUT', 30),
    ],

];
