<?php

namespace App\Payments\Gateways;

use App\Enums\PaymentMethod;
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
use App\Payments\MarzPay\MarzPayClient;
use App\Payments\PaymentGatewayException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Mobile Money (MTN, Airtel) and cards through Kheengz's MarzPay account, and payouts to Mobile Money and banks
 * (workspace docs/marzpay.md; docs/payments.md).
 *
 *   POST /collect-money   {amount, reference (our UUID), country, phone_number "+256...", method, callback_url}
 *                         -> data.transaction {uuid, status: processing}; card: data.redirect_url
 *   ... MarzPay POSTs the final result to callback_url, signed (X-MarzPay-Signature: t=..,v1=..), event_type
 *       collection.completed | failed | cancelled, transaction {reference, status, charge, ...}
 *   GET  /collect-money/{uuid}   the same transaction, when the callback never came
 *   POST /send-money, /bank-transfer   payouts; their result comes the same way (disbursement.*)
 */
class MarzPayGateway implements ChecksPaymentStatus, PaymentGateway, SendsPayouts
{
    private const PAID = ['completed', 'complete', 'successful', 'success', 'paid'];

    private const FAILED = ['failed', 'fail', 'cancelled', 'canceled', 'declined', 'rejected', 'reversed', 'expired'];

    /** A signed callback older than this is refused, so a captured one cannot be replayed later. */
    private const SIGNATURE_TOLERANCE_SECONDS = 300;

    public function __construct(private readonly MarzPayClient $client) {}

    public function initiate(Payment $payment): InitiationResult
    {
        $payment->loadMissing('order', 'shop');
        $card = $payment->method === PaymentMethod::Card;
        $body = array_filter([
            'amount' => $payment->amount,
            'reference' => $payment->reference,
            'country' => 'UG',
            'currency' => config('payments.currency'),
            'method' => $card ? 'card' : 'mobile_money',
            'phone_number' => $card ? null : '+'.$payment->phone,
            'description' => $this->description($payment),
            'callback_url' => self::callbackUrl(),
            // Up to ten one-key objects (docs/marzpay.md §2): our own number, to find it in MarzPay's dashboard.
            'metadata' => [['kheengz' => $payment->order->number ?? 'debt '.$payment->shop?->slug]],
        ], fn ($value) => $value !== null);

        try {
            $response = $this->client->collect($body);
        } catch (GatewayUnavailable $e) {
            throw new PaymentGatewayException('We could not reach MarzPay. Try again in a moment, or pay another way.', ['error' => $e->getMessage()], $e);
        }

        $uuid = $response->json('data.transaction.uuid');
        if (! $response->successful() || ! is_string($uuid) || $uuid === '') {
            Log::warning('MarzPay refused a collection', ['payment' => $payment->id, 'status' => $response->status(), 'body' => $response->json()]);

            throw new PaymentGatewayException(
                'MarzPay did not accept it: '.rtrim((string) ($response->json('message') ?: 'no reason given'), '.').'. Check the number and try again.',
                ['status' => $response->status(), 'body' => $response->json()],
            );
        }

        $redirect = $response->json('data.redirect_url');
        if ($card && (! is_string($redirect) || $redirect === '')) {
            throw new PaymentGatewayException('Card payments are not available just now. Pay with Mobile Money instead.', ['body' => $response->json()]);
        }

        return new InitiationResult(
            providerReference: $uuid,
            request: $body,
            response: (array) $response->json(),
            redirectUrl: $card ? (string) $redirect : null,
        );
    }

    public function parseCallback(Request $request): CallbackResult
    {
        return $this->resultFrom((array) ($request->input('data.transaction') ?? $request->input('transaction', [])), $request->all(), (string) $request->input('event_type', ''));
    }

    public function checkStatus(Payment $payment): ?CallbackResult
    {
        if (blank($payment->provider_reference)) {
            return null;
        }

        try {
            $data = $this->client->collection((string) $payment->provider_reference);
        } catch (GatewayUnavailable $e) {
            Log::warning('MarzPay status check failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);

            return null;
        }
        if ($data === null) {
            return null;
        }

        $transaction = (array) ($data['transaction'] ?? $data);
        if ((string) ($transaction['reference'] ?? '') !== $payment->reference) {
            Log::warning('MarzPay status check answered another reference', ['payment' => $payment->id, 'data' => $data]);

            return null;
        }
        $result = $this->resultFrom($transaction, ['source' => 'marzpay_status_check', 'data' => $data]);

        return $result->isFinal() ? $result : null;
    }

    public function sendPayout(Payout $payout): PayoutResult
    {
        $bank = $payout->method === PayoutMethod::Bank;
        $body = $bank
            ? ['amount' => $payout->amount, 'reference' => $payout->reference, 'description' => 'Kheengz payout', 'bank_name' => $payout->bank_name, 'bank_account_number' => $payout->account_number, 'callback_url' => self::callbackUrl()]
            : ['amount' => $payout->amount, 'reference' => $payout->reference, 'country' => 'UG', 'phone_number' => '+'.$payout->account_number, 'description' => 'Kheengz payout', 'callback_url' => self::callbackUrl()];

        $response = $bank ? $this->client->bankTransfer($body) : $this->client->sendMoney($body);
        $data = (array) $response->json();

        if (! $response->successful()) {
            return new PayoutResult(PayoutStatus::Failed, failureReason: (string) ($data['message'] ?? "MarzPay answered {$response->status()}."), payload: $data);
        }

        $transaction = (array) (data_get($data, 'data.transaction') ?? data_get($data, 'data.withdrawal') ?? data_get($data, 'data.disbursement') ?? []);
        $status = strtolower((string) ($transaction['status'] ?? ''));

        return new PayoutResult(
            status: in_array($status, self::PAID, true) ? PayoutStatus::Paid : (in_array($status, self::FAILED, true) ? PayoutStatus::Failed : PayoutStatus::Sent),
            providerReference: isset($transaction['uuid']) ? (string) $transaction['uuid'] : null,
            failureReason: in_array($status, self::FAILED, true) ? 'MarzPay refused the payout.' : null,
            payload: $data,
        );
    }

    /**
     * True when the callback carries a valid, fresh signature: HMAC-SHA256 of "<timestamp>.<raw body>" with the
     * signing secret (docs/marzpay.md §4). No secret set means nothing is trusted.
     */
    public function hasValidSignature(Request $request): bool
    {
        $secret = (string) config('services.marzpay.webhook_secret');
        $header = (string) $request->header('X-MarzPay-Signature', '');
        if ($secret === '' || $header === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$key] = $value;
        }
        $timestamp = $parts['t'] ?? (string) $request->header('X-MarzPay-Timestamp', '');
        $signature = $parts['v1'] ?? '';
        if (! ctype_digit($timestamp) || $signature === '' || abs(time() - (int) $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret), $signature);
    }

    /** Our reference in a callback: the UUID we sent, which finds the payment or the payout. */
    public function referenceIn(Request $request): ?string
    {
        $reference = $request->input('data.transaction.reference') ?? $request->input('transaction.reference');

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    public static function callbackUrl(): string
    {
        return rtrim((string) config('payments.callback_url'), '/').'/api/v1/webhooks/marzpay';
    }

    /**
     * @param  array<string, mixed>  $transaction
     * @param  array<string, mixed>  $payload
     */
    private function resultFrom(array $transaction, array $payload, string $event = ''): CallbackResult
    {
        $status = strtolower((string) ($transaction['status'] ?? ''));
        $outcome = match (true) {
            in_array($status, self::PAID, true), str_ends_with($event, '.completed') => CallbackResult::SUCCESSFUL,
            in_array($status, self::FAILED, true), str_ends_with($event, '.failed'), str_ends_with($event, '.cancelled') => CallbackResult::FAILED,
            default => CallbackResult::PENDING,
        };
        $charge = data_get($transaction, 'charge.raw') ?? data_get($transaction, 'charge');

        return new CallbackResult(
            outcome: $outcome,
            providerReference: isset($transaction['uuid']) ? (string) $transaction['uuid'] : null,
            providerCode: ($code = data_get($payload, 'collection.provider_transaction_id') ?? data_get($payload, 'data.collection.provider_transaction_id')) === null ? null : (string) $code,
            failureReason: $outcome === CallbackResult::FAILED ? 'The payment was declined or cancelled.' : null,
            payload: $payload,
            fee: is_numeric($charge) ? (int) round((float) $charge) : null,
        );
    }

    private function description(Payment $payment): string
    {
        return $payment->purpose === PaymentPurpose::Debt
            ? 'Kheengz: what '.$payment->shop?->name.' owes'
            : 'Kheengz order '.$payment->order?->number;
    }
}
