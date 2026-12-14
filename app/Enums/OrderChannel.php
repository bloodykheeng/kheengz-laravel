<?php

namespace App\Enums;

/**
 * How an order came (D49): through the marketplace, or recorded by the shop itself on the phone app for a buyer who
 * walked in, called or wrote on WhatsApp.
 */
enum OrderChannel: string
{
    case Marketplace = 'Marketplace';
    case WalkIn = 'Walk-in';
    case PhoneCall = 'Phone call';
    case WhatsApp = 'WhatsApp';

    /** Recorded by the shop rather than placed by a buyer. */
    public function isRecorded(): bool
    {
        return $this !== self::Marketplace;
    }

    /** Kheengz's commission is charged (D49: walk-ins are counter sales, D27). */
    public function chargesCommission(): bool
    {
        return $this !== self::WalkIn;
    }

    /** Kheengz's per-order service fee: only when Kheengz brought the buyer. */
    public function chargesServiceFee(): bool
    {
        return $this === self::Marketplace;
    }

    /** @return list<string> */
    public static function recordedValues(): array
    {
        return [self::WalkIn->value, self::PhoneCall->value, self::WhatsApp->value];
    }
}
