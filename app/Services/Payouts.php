<?php

namespace App\Services;

use App\Enums\LedgerKind;
use App\Enums\PayoutDestinationStatus;
use App\Enums\PayoutStatus;
use App\Jobs\SendPayout;
use App\Jobs\SendSmsJob;
use App\Models\Payout;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\MoneyNotice;
use App\Payments\GatewayUnavailable;
use App\Payments\PaymentManager;
use App\Traits\LoggableTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Paying shops their money (D12, D22, D41; docs/payments.md).
 *
 * After a sale paid online, the shop's whole balance goes out at once when it reaches the minimum for its destination
 * and the destination is Verified. The payout fee and the payout are posted to the ledger as it is queued, so the
 * balance never pays out twice. Only one payout per shop is in flight at a time. A send is claimed under a lock
 * before the wallet is called, so a payout is sent at most once per try; after the last try fails, the money is
 * posted back (Payout returned) and the vendor and the Admin are told.
 */
class Payouts
{
    use LoggableTrait;

    public function __construct(
        private readonly ShopLedger $ledger,
        private readonly Fees $fees,
        private readonly PaymentManager $gateways,
        private readonly Notifier $notifier,
    ) {}

    /** What stops the shop being paid now, or null when a payout can go. */
    public function blocker(Shop $shop): ?string
    {
        $destination = $shop->payoutDestination;
        if ($destination === null) {
            return 'Choose where this shop is paid first (Payout destination).';
        }
        if ($destination->status !== PayoutDestinationStatus::Verified) {
            return 'The payout destination is not verified yet.';
        }
        if ($shop->payouts()->whereIn('status', [PayoutStatus::Queued, PayoutStatus::Sent])->exists()) {
            return 'A payout is already on its way.';
        }
        $balance = $this->ledger->balance($shop->id);
        $minimum = $this->fees->payoutMinimum($destination->method);
        if ($balance - $this->fees->payoutFee($destination->method, $balance) < $minimum) {
            return 'Nothing to pay out yet: the least it sends is UGX '.number_format($minimum).' after the payout fee.';
        }

        return null;
    }

    /** Queue a payout of the shop's whole balance if one can go; null when it cannot (blocker() says why). */
    public function queueFor(Shop $shop, ?User $by = null): ?Payout
    {
        $payout = DB::transaction(function () use ($shop) {
            /** @var Shop $locked */
            $locked = Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();
            if ($this->blocker($locked) !== null) {
                return null;
            }

            $destination = $locked->payoutDestination;
            $balance = $this->ledger->balance($locked->id);
            $fee = $this->fees->payoutFee($destination->method, $balance);
            $gateway = $this->gateways->payoutGateway($destination->method);

            $payout = Payout::query()->create([
                'shop_id' => $locked->id,
                'payout_destination_id' => $destination->id,
                'gateway' => $gateway,
                'is_sandbox' => $this->gateways->isSandbox(),
                'method' => $destination->method,
                'network' => $destination->network,
                'bank_name' => $destination->bank_name,
                'bank_code' => $destination->bank_code,
                'account_number' => $destination->account_number,
                'account_name' => $destination->checked_name ?? $destination->account_name,
                'amount' => $balance - $fee,
                'fee' => $fee,
                'status' => PayoutStatus::Queued,
            ]);
            $this->ledger->post($locked->id, LedgerKind::PayoutFee, -$fee, ['payout_id' => $payout->id]);
            $this->ledger->post($locked->id, LedgerKind::Payout, -$payout->amount, ['payout_id' => $payout->id], $payout->destinationLabel());

            return $payout;
        });

        if ($payout !== null) {
            SendPayout::dispatch($payout->id)->afterCommit();
            $this->logActivity('payout_queued', 'UGX '.number_format($payout->amount)." queued for {$shop->name} to {$payout->destinationLabel()}.", [
                'snapshot' => $this->buildModelSnapshot($payout),
            ], $payout, causer: $by);
        }

        return $payout;
    }

    /**
     * One try at sending a queued payout. True when it should be tried again later (it failed with tries left).
     */
    public function send(Payout $payout): bool
    {
        $claimed = DB::transaction(function () use ($payout) {
            /** @var Payout $locked */
            $locked = Payout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PayoutStatus::Queued) {
                return null;
            }
            $locked->forceFill(['status' => PayoutStatus::Sent, 'attempts' => $locked->attempts + 1, 'sent_at' => now()])->save();

            return $locked;
        });
        if ($claimed === null) {
            return false;
        }

        try {
            $result = $this->gateways->payoutSender($claimed->gateway, $claimed->is_sandbox)->sendPayout($claimed);
        } catch (GatewayUnavailable $e) {
            return $this->tryFailed($claimed, $e->getMessage());
        }

        if ($result->status === PayoutStatus::Failed) {
            return $this->tryFailed($claimed, $result->failureReason ?? 'The wallet refused it.', $result->payload);
        }
        if ($result->status === PayoutStatus::Paid) {
            $this->markPaid($claimed, $result->providerReference, $result->payload);

            return false;
        }

        // Sent: the wallet's callback says how it ended.
        $claimed->forceFill(['provider_reference' => $result->providerReference, 'callback_payload' => $result->payload ?: null])->save();

        return false;
    }

    /**
     * The wallet says the money arrived. True when this changed it.
     *
     * @param  array<string, mixed>  $payload
     */
    public function markPaid(Payout $payout, ?string $providerReference = null, array $payload = []): bool
    {
        $changed = DB::transaction(function () use ($payout, $providerReference, $payload) {
            /** @var Payout $locked */
            $locked = Payout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, [PayoutStatus::Paid, PayoutStatus::Failed], true)) {
                return false;
            }
            $locked->forceFill([
                'status' => PayoutStatus::Paid,
                'paid_at' => now(),
                'failure_reason' => null,
                'provider_reference' => $providerReference ?? $locked->provider_reference,
                'callback_payload' => $payload ?: $locked->callback_payload,
            ])->save();

            return true;
        });

        if ($changed) {
            $payout->refresh()->loadMissing('shop.vendor');
            $shop = $payout->shop;
            $text = 'UGX '.number_format($payout->amount)." sent to {$payout->destinationLabel()}.";
            Notification::send($shop->people(), new MoneyNotice('payout', "{$shop->name} was paid", $text, "/dashboard/shops/{$shop->id}/money", $shop->vendor_id));
            if (filled($shop->phone)) {
                SendSmsJob::dispatch((string) $shop->phone, "Kheengz: {$text} Ref {$payout->reference}.");
            }
            $this->logActivity('payout_paid', "{$shop->name}: {$text}", ['snapshot' => $this->buildModelSnapshot($payout)], $payout);
        }

        return $changed;
    }

    /**
     * A try failed. With tries left the payout waits to be sent again (true); after the last one it fails for good.
     *
     * @param  array<string, mixed>  $payload
     */
    public function tryFailed(Payout $payout, string $reason, array $payload = []): bool
    {
        $retry = DB::transaction(function () use ($payout, $reason, $payload) {
            /** @var Payout $locked */
            $locked = Payout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PayoutStatus::Sent) {
                return false;
            }
            if ($locked->attempts < (int) config('payments.payouts.max_attempts')) {
                $locked->forceFill(['status' => PayoutStatus::Queued, 'failure_reason' => mb_substr($reason, 0, 250), 'callback_payload' => $payload ?: $locked->callback_payload])->save();

                return true;
            }
            $locked->forceFill(['status' => PayoutStatus::Failed, 'failed_at' => now(), 'failure_reason' => mb_substr($reason, 0, 250), 'callback_payload' => $payload ?: $locked->callback_payload])->save();
            $this->ledger->post($locked->shop_id, LedgerKind::PayoutReturned, $locked->amount + $locked->fee, ['payout_id' => $locked->id], 'Not sent: '.$reason);

            return false;
        });

        $payout->refresh();
        if ($payout->status === PayoutStatus::Failed && ! $retry) {
            $this->failedForGood($payout);
        }

        return $retry;
    }

    /** The Admin sends a failed payout's money again: a new payout of the shop's balance, which includes it. */
    public function retry(Payout $failed, User $by): ?Payout
    {
        $failed->forceFill(['retried_by' => $by->id])->save();

        return $this->queueFor($failed->shop, $by);
    }

    private function failedForGood(Payout $payout): void
    {
        $payout->loadMissing('shop.vendor');
        $shop = $payout->shop;
        $text = 'UGX '.number_format($payout->amount)." to {$payout->destinationLabel()} did not go through: {$payout->failure_reason}";
        Notification::send($shop->people(), new MoneyNotice('warning', "Payout to {$shop->name} failed", "{$text} The money is back on the shop's balance; check the payout destination.", "/dashboard/shops/{$shop->id}/money", $shop->vendor_id));
        $this->notifier->admins(new MoneyNotice('warning', "Payout to {$shop->name} failed", $text, '/dashboard/payouts?status=Failed'));
        $this->notifier->smsAdmins("Kheengz: a payout to {$shop->name} failed after ".$payout->attempts.' tries (UGX '.number_format($payout->amount).'). Retry it on Payouts.');
        $this->logActivity('payout_failed', "Payout to {$shop->name} failed: {$text}", ['snapshot' => $this->buildModelSnapshot($payout)], $payout);
    }
}
