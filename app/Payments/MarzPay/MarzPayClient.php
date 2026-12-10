<?php

namespace App\Payments\MarzPay;

use App\Payments\GatewayUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Our own thin client for MarzPay's Merchant API (D6; workspace docs/marzpay.md): bank checks, collections,
 * payouts and the balance. App\Payments\Gateways\MarzPayGateway translates its answers. Every MarzPay call in the
 * app goes through this class.
 *
 * Auth is HTTP Basic with the key and secret on every endpoint, bank transfers included: their OpenAPI
 * spec sets `security: BasicAuth` globally with no exception, as does their main docs page. One example on
 * their bank-transfer page shows an `X-API-Key` header; the spec wins (docs/marzpay.md §1).
 * `php artisan marzpay:check` proves the keys and the server's IP with one read.
 */
class MarzPayClient
{
    /**
     * The banks MarzPay can validate and pay into, each `{code, name, aliases}`. Cached for a day:
     * the list changes rarely and the bank picker reads it on every open.
     *
     * @return list<array{code: string, name: string, aliases: list<string>}>
     *
     * @throws GatewayUnavailable
     */
    public function banks(): array
    {
        return Cache::remember('marzpay:banks', now()->addDay(), function () {
            $banks = $this->send(fn (PendingRequest $http) => $http->get('/bank-transfer/banks'))->json('data.banks');

            if (! is_array($banks)) {
                throw new GatewayUnavailable('MarzPay answered the bank list without one.');
            }

            return array_values(array_map(fn (array $bank) => [
                'code' => (string) ($bank['code'] ?? ''),
                'name' => (string) ($bank['name'] ?? ''),
                'aliases' => array_values(array_map('strval', $bank['aliases'] ?? [])),
            ], $banks));
        });
    }

    /**
     * Ask MarzPay whose account this is. Valid only when MarzPay says so (status 0 and the account
     * active); a refused account comes back as an answer, not an exception. Only MarzPay being
     * unreachable, misconfigured or not offering bank transfers throws.
     *
     * @throws GatewayUnavailable
     */
    public function validateBankAccount(string $bankName, string $accountNumber): BankAccountCheck
    {
        $response = $this->send(
            fn (PendingRequest $http) => $http->post('/bank-transfer/validate', ['bank_name' => $bankName, 'account_number' => $accountNumber]),
            acceptClientErrors: true,
        );

        $data = (array) $response->json('data', []);
        $errorCode = (string) $response->json('error_code', '');

        if (in_array($errorCode, ['SERVICE_NOT_AVAILABLE', 'BANK_NOT_SUPPORTED'], true) || $response->status() === 401 || $response->status() === 403) {
            throw new GatewayUnavailable("MarzPay could not check bank accounts ({$response->status()} {$errorCode}).");
        }

        $valid = ($data['valid'] ?? false) === true;

        return new BankAccountCheck(
            valid: $valid,
            accountName: $valid ? trim((string) ($data['account_name'] ?? '')) : null,
            bankCode: isset($data['bank_code']) ? (string) $data['bank_code'] : null,
            reason: $valid ? null : (string) ($data['status_description'] ?? $response->json('message', 'The bank did not recognise this account.')),
        );
    }

    /**
     * Ask for a collection (POST /collect-money): a Mobile Money prompt, or the card page. A refusal (a number
     * MarzPay will not prompt, an amount out of range) comes back as the response, for the gateway to explain.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws GatewayUnavailable
     */
    public function collect(array $body): Response
    {
        return $this->send(fn (PendingRequest $http) => $http->post('/collect-money', $body), acceptClientErrors: true);
    }

    /**
     * One collection as MarzPay holds it (GET /collect-money/{uuid}), or null when it does not know it.
     *
     * @return array<string, mixed>|null
     *
     * @throws GatewayUnavailable
     */
    public function collection(string $uuid): ?array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('/collect-money/'.rawurlencode($uuid)), acceptClientErrors: true);

        return $response->successful() ? (array) $response->json('data', []) : null;
    }

    /**
     * Pay a Mobile Money number (POST /send-money).
     *
     * @param  array<string, mixed>  $body
     *
     * @throws GatewayUnavailable
     */
    public function sendMoney(array $body): Response
    {
        return $this->send(fn (PendingRequest $http) => $http->post('/send-money', $body), acceptClientErrors: true);
    }

    /**
     * Pay a bank account (POST /bank-transfer). Only one may be pending at a time on the account.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws GatewayUnavailable
     */
    public function bankTransfer(array $body): Response
    {
        return $this->send(fn (PendingRequest $http) => $http->post('/bank-transfer', $body), acceptClientErrors: true);
    }

    /**
     * What the Kheengz wallet holds (GET /balance), for the Admin's money overview.
     *
     * @throws GatewayUnavailable
     */
    public function balance(): int
    {
        $data = (array) $this->send(fn (PendingRequest $http) => $http->get('/balance'))->json('data', []);
        $raw = data_get($data, 'balance.raw') ?? data_get($data, 'available_balance.raw') ?? data_get($data, 'balance') ?? data_get($data, 'available_balance');

        if (! is_numeric($raw)) {
            throw new GatewayUnavailable('MarzPay answered the balance without one.');
        }

        return (int) round((float) $raw);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws GatewayUnavailable
     */
    private function send(callable $call, bool $acceptClientErrors = false): Response
    {
        $key = (string) config('services.marzpay.api_key');
        $secret = (string) config('services.marzpay.api_secret');

        if ($key === '' || $secret === '') {
            throw new GatewayUnavailable('MarzPay is not set up: MARZPAY_API_KEY and MARZPAY_API_SECRET are empty.');
        }

        $http = Http::baseUrl((string) config('services.marzpay.base_url'))
            ->withBasicAuth($key, $secret)
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.marzpay.timeout', 20));

        try {
            $response = $call($http);
        } catch (ConnectionException $e) {
            throw new GatewayUnavailable('MarzPay could not be reached: '.$e->getMessage(), previous: $e);
        }

        if ($response->serverError() || ($response->clientError() && ! $acceptClientErrors)) {
            throw new GatewayUnavailable("MarzPay answered {$response->status()}.");
        }

        return $response;
    }
}
