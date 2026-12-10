<?php

namespace App\Jobs;

use App\Models\Order;
use App\Support\IpPlace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fills an order's country, region and city from its IP, off the request thread (D29). Places are never guessed:
 * when the IP cannot be placed the columns stay empty.
 */
class LocateOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $orderId)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        $order = Order::query()->find($this->orderId);
        $place = IpPlace::find($order?->ip);
        if ($order === null || $place === null) {
            return;
        }

        $order->forceFill([
            'country' => $place->countryName ? mb_substr($place->countryName, 0, 80) : null,
            'region' => $place->regionName ? mb_substr($place->regionName, 0, 80) : null,
            'city' => $place->cityName ? mb_substr($place->cityName, 0, 80) : null,
        ])->saveQuietly();
    }
}
