<?php

namespace App\Payments\Gateways;

use App\Enums\PaymentPurpose;
use App\Enums\PayoutMethod;
use App\Enums\PayoutStatus;
use App\Models\Payment;
use App\Models\Payout;
use App\Payments\Contracts\ChecksPaymentStatus;
use App\Payments\Contracts\PaymentGateway;
use App\Payments\Contracts\SendsPayouts;
use App\Payments\Data\CallbackResult;
use App\Payments\Data\InitiationResult;
use App\Payments\Data\PayoutResult;
use App\Payments\GatewayUnavailable;
use App\Payments\PaymentGatewayException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Mobile Money through Kheengz's OlyCash account (MTN, Airtel), and Mobile Money payouts from it. Copied from
 * GiftNest's working integration (workspace docs/olycash.md; docs/payments.md):
 *
 *   POST {url}/authorize       { olycash_id, password }            -> { key }
 *   POST {url}/purchases/pay   Authorization: key, Account: id     -> { message: "OK", purchase_id }
 *   ... OlyCash POSTs form fields to post_response_url: purchase_id, message (initiated | success | fail), code
 *   GET  {url}/transactions/sales   the only lookup, when the callback never comes
 *   POST {url}/money/pay       { account_id, payee_contact, payment {amount, currency}, method, pin } -> { message }
 *
 * The callback is not signed, so its URL carries the payment's own secret token (PaymentWebhookController).
 */
class OlyCashGateway implements ChecksPaymentStatus, PaymentGateway, SendsPayouts
{
    private const PAID = ['success', 'successful', 'completed', 'complete', 'paid', 'approved', 'settled'];

    private const FAILED = ['fail', 'failed', 'cancelled', 'canceled', 'declined', 'rejected', 'reversed', 'expired'];

    public function initiate(Payment $payment): InitiationResult
    {
        $payment->loadMissing('order', 'shop');
        [$firstName, $lastName] = $this->splitName($payment->order->buyer_name ?? $payment->shop->name ?? 'Kheengz buyer');

        $body = [
            'account_id' => $this->accountId(),
            // OlyCash wants an item name of at least three words and six characters.
            'item_name' => $payment->purpose === PaymentPurpose::Debt
                ? 'Kheengz shop balance payment'
                : 'Kheengz order '.$payment->order?->number,
            'quantity' => 1,
            'price' => $payment->amount,
            'total' => $payment->amount,
            'currency' => config('payments.currency'),
            'buyer_first_name' => $firstName,
            'buyer_last_name' => $lastName,
            'buyer_email' => $payment->order->buyer_email ?? "{$payment->phone}@buyers.kheengz.com",
            'buyer_telephone' => $payment->phone,
            'method' => 'mobile_money',
            'post_response_url' => $this->callbackUrl($payment),
            'fee_paid_by' => config('payments.olycash.fee_paid_by', 'payee'),
        ];

        try {
            $response = Http::timeout((int) config('payments.olycash.timeout', 30))->acceptJson()
                ->withHeaders(['Authorization' => $this->key(), 'Account' => $this->accountId()])
                ->post($this->url('/purchases/pay'), $body);
        } catch (ConnectionException $e) {
            throw new PaymentGatewayException('We could not reach OlyCash. Try again in a moment, or pay another way.', ['error' => $e->getMessage()], $e);
        }

        $data = (array) $response->json();
        if ($response->status() === 401) {
            Cache::forget($this->keyCacheKey());
        }

        if (! $response->successful() || ($data['message'] ?? null) !== 'OK' || empty($data['purchase_id'])) {
            Log::warning('OlyCash refused a payment prompt', ['payment' => $payment->id, 'status' => $response->status(), 'body' => $data]);

            throw new PaymentGatewayException(
                'OlyCash did not accept it: '.rtrim((string) ($data['message'] ?? 'no reason given'), '.').'. Check the number and try again.',
                ['status' => $response->status(), 'body' => $data],
            );
        }

        return new InitiationResult(providerReference: (string) $data['purchase_id'], request: $body, response: $data);
    }

    public function parseCallback(Request $request): CallbackResult
    {
        $payload = $request->all();
        $outcome = match (strtolower((string) ($payload['message'] ?? ''))) {
            'success', 'successful', 'completed' => CallbackResult::SUCCESSFUL,
            'fail', 'failed', 'cancelled', 'rejected' => CallbackResult::FAILED,
            default => CallbackResult::PENDING,
        };

        return new CallbackResult(
            outcome: $outcome,
            providerReference: isset($payload['purchase_id']) ? (string) $payload['purchase_id'] : null,
            providerCode: isset($payload['code']) ? (string) $payload['code'] : null,
            failureReason: $outcome === CallbackResult::FAILED ? 'The payment was declined or cancelled on the phone.' : null,
            payload: $payload,
        );
    }

    /**
     * Find the purchase in OlyCash's sales list. Strict on purpose: the row must carry our purchase id, a success
     * must carry the exact amount, and only a status word we know counts; anything else waits as before.
     */
    public function checkStatus(Payment $payment): ?CallbackResult
    {
        $row = $this->findSale($payment);
        if ($row === null) {
            return null;
        }

        $status = strtolower(trim((string) ($row['status'] ?? '')));
        $amount = data_get($row, 'transaction_amount.amount') ?? data_get($row, 'transaction_amount');
        $fee = data_get($row, 'fee.amount') ?? data_get($row, 'fee');

        if (in_array($status, self::PAID, true)) {
            if (! is_numeric($amount) || (int) round((float) $amount) !== $payment->amount) {
                Log::warning('OlyCash sale found as paid but the amount differs', ['payment' => $payment->id, 'row' => $row]);

                return null;
            }

            return new CallbackResult(
                outcome: CallbackResult::SUCCESSFUL,
                providerReference: $payment->provider_reference,
                providerCode: isset($row['code']) ? (string) $row['code'] : null,
                payload: ['source' => 'olycash_sales_lookup', 'row' => $row],
                fee: is_numeric($fee) ? (int) round((float) $fee) : null,
            );
        }

        if (in_array($status, self::FAILED, true)) {
            return new CallbackResult(
                outcome: CallbackResult::FAILED,
                providerReference: $payment->provider_reference,
                failureReason: 'The payment was declined or cancelled on the phone.',
                payload: ['source' => 'olycash_sales_lookup', 'row' => $row],
            );
        }

        return null;
    }

    /**
     * Mobile Money only: OlyCash's bank payout pays an OlyCash contact, not an account number, so banks go through
     * MarzPay (PaymentManager). The answer is final: OlyCash sends no payout callback.
     */
    public function sendPayout(Payout $payout): PayoutResult
    {
        if ($payout->method !== PayoutMethod::MobileMoney) {
            return new PayoutResult(PayoutStatus::Failed, failureReason: 'OlyCash pays out to Mobile Money only.');
        }
        $pin = (string) config('payments.olycash.pin');
        if ($pin === '') {
            throw new GatewayUnavailable('OlyCash payouts are not set up: OLYCASH_PIN is empty.');
        }

        try {
            $key = $this->key();
            $response = Http::timeout((int) config('payments.olycash.timeout', 30))->acceptJson()
                ->withHeaders(['Authorization' => $key, 'Account' => $this->accountId()])
                ->post($this->url('/money/pay'), [
                    'account_id' => $this->accountId(),
                    'payee_contact' => $payout->account_number,
                    'payment' => ['amount' => $payout->amount, 'currency' => config('payments.currency')],
                    'method' => 'mobile_money',
                    'pin' => $pin,
                ]);
        } catch (ConnectionException $e) {
            throw new GatewayUnavailable('OlyCash could not be reached: '.$e->getMessage(), previous: $e);
        } catch (PaymentGatewayException $e) {
            throw new GatewayUnavailable($e->getMessage(), previous: $e);
        }

        if ($response->status() === 401) {
            Cache::forget($this->keyCacheKey());
        }
        if ($response->serverError()) {
            throw new GatewayUnavailable("OlyCash answered {$response->status()}.");
        }
        $data = (array) $response->json();
        $ok = $response->successful() && in_array(strtolower((string) ($data['message'] ?? '')), ['ok', 'success', 'successful'], true);

        return new PayoutResult(
            status: $ok ? PayoutStatus::Paid : PayoutStatus::Failed,
            providerReference: isset($data['transaction_id']) ? (string) $data['transaction_id'] : null,
            failureReason: $ok ? null : (string) ($data['message'] ?? "OlyCash answered {$response->status()}."),
            payload: $data,
        );
    }

    /**
     * The sales-list row for this payment's purchase, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findSale(Payment $payment): ?array
    {
        $reference = (string) $payment->provider_reference;
        if ($reference === '') {
            return null;
        }

        try {
            $response = Http::timeout(15)->acceptJson()
                ->withHeaders(['Authorization' => $this->key(), 'Account' => $this->accountId()])
                ->get($this->url('/transactions/sales'), ['account_id' => $this->accountId(), 'phrase' => $reference, 'limit' => 20]);
        } catch (ConnectionException|RequestException|PaymentGatewayException $e) {
            Log::warning('OlyCash sales lookup failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);

            return null;
        }

        if ($response->status() === 401) {
            Cache::forget($this->keyCacheKey());
        }
        if (! $response->successful()) {
            return null;
        }

        foreach ((array) $response->json('data', []) as $row) {
            if (is_array($row) && ((string) ($row['order_id'] ?? '') === $reference || (string) ($row['code'] ?? '') === $reference)) {
                return $row;
            }
        }

        return null;
    }

    /** The session key OlyCash issues, cached for a few minutes so each prompt is one call, not two. */
    private function key(): string
    {
        return Cache::remember($this->keyCacheKey(), now()->addMinutes(10), function () {
            try {
                $response = Http::timeout((int) config('payments.olycash.timeout', 30))->acceptJson()
                    ->post($this->url('/authorize'), ['olycash_id' => $this->accountId(), 'password' => config('payments.olycash.password')]);
            } catch (ConnectionException $e) {
                throw new PaymentGatewayException('We could not reach OlyCash. Try again in a moment, or pay another way.', ['error' => $e->getMessage()], $e);
            }

            $key = $response->json('key');
            if (! $response->successful() || ! is_string($key) || $key === '') {
                Log::error('OlyCash authorisation failed', ['status' => $response->status()]);

                throw new PaymentGatewayException('OlyCash payments are unavailable right now. Pay another way, or try again later.');
            }

            return $key;
        });
    }

    private function keyCacheKey(): string
    {
        return 'olycash:key:'.md5((string) config('payments.olycash.id'));
    }

    private function accountId(): string
    {
        $id = (string) config('payments.olycash.id');
        if ($id === '' || blank(config('payments.olycash.password'))) {
            throw new PaymentGatewayException('OlyCash payments are not set up yet. Pay another way.');
        }

        return $id;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('payments.olycash.url'), '/').$path;
    }

    private function callbackUrl(Payment $payment): string
    {
        return rtrim((string) config('payments.callback_url'), '/')."/api/v1/webhooks/olycash/{$payment->id}/{$payment->callback_token}";
    }

    /** @return array{0: string, 1: string} */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? 'Kheengz';
        $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : 'Buyer';

        return [Str::limit($first, 50, ''), Str::limit($last, 50, '')];
    }
}
