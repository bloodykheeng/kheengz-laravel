<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Fails every prompt nobody answered within the timeout, after asking the gateway once, so "waiting" on the buyer's
 * screen means a prompt really is on a phone and they may try again. A success the gateway reports later still lands
 * (PaymentService::TIMED_OUT). Every five minutes (routes/console.php). docs/payments.md.
 */
#[Signature('payments:expire-stale')]
#[Description('Fail payment prompts that were never answered')]
class ExpireStalePayments extends Command
{
    public function handle(PaymentService $payments): int
    {
        $expired = 0;
        $settled = 0;

        Payment::query()
            ->where('status', PaymentStatus::Pending)
            ->where('created_at', '<', now()->subMinutes((int) config('payments.pending_timeout_minutes')))
            ->chunkById(200, function ($stale) use ($payments, &$expired, &$settled) {
                foreach ($stale as $payment) {
                    // The callback may simply have been lost: ask the gateway before giving up.
                    if ($payments->reconcile($payment)) {
                        $settled++;

                        continue;
                    }
                    $payments->markFailed($payment, PaymentService::TIMED_OUT);
                    $expired++;
                }
            });

        $this->info("Expired {$expired} unanswered payment(s); {$settled} settled by asking the gateway.");

        return self::SUCCESS;
    }
}
