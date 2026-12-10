<?php

namespace App\Payments;

use App\Enums\Gateway;
use App\Enums\PayoutMethod;
use App\Models\Payment;
use App\Payments\Contracts\PaymentGateway;
use App\Payments\Contracts\SendsPayouts;
use App\Payments\Gateways\MarzPayGateway;
use App\Payments\Gateways\OlyCashGateway;
use App\Payments\Gateways\SandboxGateway;

/**
 * Picks the gateway (docs/payments.md). A new prompt goes through the gateway the buyer chose, or the sandbox
 * standing in for it (PAYMENT_DRIVER=sandbox). An existing payment is always read by what made it, so a callback
 * lands right even after the driver changes.
 */
class PaymentManager
{
    public function isSandbox(): bool
    {
        return config('payments.driver') !== 'live';
    }

    /** For a new prompt through this gateway. */
    public function collector(Gateway $gateway): PaymentGateway
    {
        return $this->isSandbox() ? app(SandboxGateway::class) : $this->gateway($gateway);
    }

    /** What made this payment. */
    public function for(Payment $payment): PaymentGateway
    {
        return $payment->is_sandbox ? app(SandboxGateway::class) : $this->gateway($payment->gateway);
    }

    /** The wallet that pays this kind of destination: banks through MarzPay; Mobile Money from PAYOUT_GATEWAY. */
    public function payoutGateway(PayoutMethod $method): Gateway
    {
        return $method === PayoutMethod::Bank ? Gateway::MarzPay : (Gateway::tryFrom(match ((string) config('payments.payouts.gateway')) {
            'olycash' => Gateway::OlyCash->value,
            default => Gateway::MarzPay->value,
        }) ?? Gateway::MarzPay);
    }

    public function payoutSender(Gateway $gateway, bool $sandbox): SendsPayouts
    {
        return $sandbox ? app(SandboxGateway::class) : $this->gateway($gateway);
    }

    private function gateway(Gateway $gateway): MarzPayGateway|OlyCashGateway
    {
        return match ($gateway) {
            Gateway::MarzPay => app(MarzPayGateway::class),
            Gateway::OlyCash => app(OlyCashGateway::class),
        };
    }
}
