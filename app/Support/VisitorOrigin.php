<?php

namespace App\Support;

use Illuminate\Http\Request;
use Jenssegers\Agent\Agent;

/**
 * What a request says about where a buyer came from (D29; docs/visitor-origin.md): the IP, the kind of device and
 * browser, and how they arrived (the share link's `source`, the page that sent them). Read on the request, which is
 * cheap; the place (country, region, city) is looked up later on the queue (IpPlace).
 */
final class VisitorOrigin
{
    /** @return array{ip: string|null, device: string|null, platform: string|null, browser: string|null, source: string|null, referrer: string|null} */
    public static function from(Request $request): array
    {
        $agent = new Agent;
        $agent->setUserAgent((string) $request->userAgent());

        $device = match (true) {
            (string) $request->userAgent() === '' => null,
            $agent->isTablet() => 'tablet',
            $agent->isMobile() => 'phone',
            default => 'desktop',
        };
        $source = preg_replace('/[^a-z0-9_-]/', '', mb_strtolower((string) $request->input('source')));

        return [
            'ip' => $request->ip(),
            'device' => $device,
            'platform' => self::cut($agent->platform()),
            'browser' => self::cut($agent->browser()),
            'source' => $source === '' || $source === null ? null : mb_substr($source, 0, 40),
            'referrer' => self::cut($request->input('referrer'), 255),
        ];
    }

    private static function cut(mixed $value, int $length = 40): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, $length) : null;
    }
}
