<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Stevebauman\Location\Facades\Location;
use Stevebauman\Location\Position;

/**
 * Where an IP is, from the DB-IP file on our own disk (docs/visitor-origin.md, D29). Private and reserved
 * addresses (development, a LAN) are never looked up. A hit is kept for a day per IP, a miss for ten minutes, so
 * one failed read does not blank places for a day. Used off the request thread (audit entries, orders).
 */
final class IpPlace
{
    public static function find(?string $ip): ?Position
    {
        if ($ip === null || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        $key = 'geoip:'.$ip;
        $cached = Cache::get($key);
        if ($cached instanceof Position) {
            return $cached;
        }
        if ($cached === 'unresolved') {
            return null;
        }

        $position = Location::get($ip) ?: null;
        Cache::put($key, $position ?: 'unresolved', $position ? now()->addDay() : now()->addMinutes(10));

        return $position instanceof Position ? $position : null;
    }
}
