<?php

namespace App\Jobs;

use App\Enums\PayoutMethod;
use App\Models\Payout;
use App\Services\Payouts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Sends one queued payout (Payouts::send), and tries again later while it has tries left. Bank transfers go one at a
 * time: MarzPay allows only one pending on the account (docs/marzpay.md §3).
 */
class SendPayout implements ShouldQueue
{
    use Queueable;

    /**
     * Room for being put back while another bank transfer is going out. The payout's own tries are counted by
     * Payouts::send, and each later try is a new job.
     */
    public int $tries = 10;

    /** Minutes to wait before each next try. */
    private const BACKOFF_MINUTES = [5, 30, 120];

    public function __construct(public readonly string $payoutId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        $payout = Payout::query()->find($this->payoutId);

        return $payout?->method === PayoutMethod::Bank ? [(new WithoutOverlapping('marzpay-bank-transfer'))->releaseAfter(60)->expireAfter(300)] : [];
    }

    public function handle(Payouts $payouts): void
    {
        $payout = Payout::query()->find($this->payoutId);
        if ($payout === null) {
            return;
        }

        if ($payouts->send($payout)) {
            $wait = self::BACKOFF_MINUTES[min($payout->refresh()->attempts, count(self::BACKOFF_MINUTES)) - 1];
            self::dispatch($payout->id)->delay(now()->addMinutes($wait));
        }
    }
}
