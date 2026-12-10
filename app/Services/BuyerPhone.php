<?php

namespace App\Services;

use App\Models\Buyer;
use App\Support\Phone;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A buyer proves their phone once (D40): a 6-digit code by SMS, then the browser is trusted for 90 days. From
 * GiftNest's PledgeConfirmation: the code waits in the cache, never a table (docs/otp-and-short-lived-secrets.md),
 * five wrong tries burn it, a new one may be asked for once a minute, and a number gets at most five an hour.
 *
 * The browser keeps a buyer token: the buyer and phone, encrypted and signed with the app key, so it cannot be
 * made or changed outside the API. It is what checkout, "my orders" and cancelling ask for. docs/orders.md.
 */
class BuyerPhone
{
    public const CODE_TTL_MINUTES = 10;

    public const MAX_TRIES = 5;

    public const RESEND_AFTER_SECONDS = 60;

    public const CODES_PER_NUMBER_PER_HOUR = 5;

    public const TRUSTED_DAYS = 90;

    public function __construct(private readonly SmsSender $sms) {}

    /**
     * Send a code to the number. Kheengz's SMS reaches Ugandan numbers only, so a number abroad is refused here.
     *
     * @return array{token: string, sent_to: string, expires_at: string}
     */
    public function start(string $input): array
    {
        $phone = Phone::international($input);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => ['Enter your phone number, like 0772 123456.']]);
        }
        if (! Phone::isUgandan($phone)) {
            throw ValidationException::withMessages(['phone' => ['Use a Ugandan number: the code comes by SMS.']]);
        }

        $token = Str::random(40);
        $pending = ['phone' => $phone, 'code' => '', 'tries' => 0, 'sent_at' => 0];

        return $this->send($token, $pending, 'phone');
    }

    /** @return array{token: string, sent_to: string, expires_at: string} */
    public function resend(string $token): array
    {
        $pending = $this->pending($token);
        $wait = self::RESEND_AFTER_SECONDS - (now()->getTimestamp() - (int) $pending['sent_at']);
        if ($wait > 0) {
            throw ValidationException::withMessages(['code' => ["Wait {$wait} seconds before asking for another code."]]);
        }

        return $this->send($token, $pending, 'code');
    }

    /**
     * The right code makes (or finds) the buyer and returns the token the browser keeps. Under a lock on the code's
     * token, so a double tap cannot use one code twice.
     *
     * @return array{buyer: Buyer, buyer_token: string}
     */
    public function confirm(string $token, string $code): array
    {
        return Cache::lock($this->key($token).':lock', 10)->block(5, function () use ($token, $code) {
            $pending = $this->pending($token);

            if (! hash_equals((string) $pending['code'], $code)) {
                $tries = (int) $pending['tries'] + 1;
                if ($tries >= self::MAX_TRIES) {
                    Cache::forget($this->key($token));
                    throw ValidationException::withMessages(['code' => ['Too many wrong codes. Ask for a new one.']]);
                }
                Cache::put($this->key($token), [...$pending, 'tries' => $tries], now()->addMinutes(self::CODE_TTL_MINUTES));
                $left = self::MAX_TRIES - $tries;
                throw ValidationException::withMessages(['code' => ["That code is not right. {$left} ".($left === 1 ? 'try' : 'tries').' left.']]);
            }

            Cache::forget($this->key($token));
            $buyer = Buyer::query()->firstOrCreate(['phone' => $pending['phone']]);
            $buyer->forceFill(['phone_confirmed_at' => now(), 'last_seen_at' => now()])->save();

            return ['buyer' => $buyer, 'buyer_token' => $this->issue($buyer)];
        });
    }

    /** The buyer a token names, while it is valid and its phone is still theirs; null otherwise. */
    public function buyerFrom(?string $buyerToken): ?Buyer
    {
        if (! is_string($buyerToken) || $buyerToken === '') {
            return null;
        }
        try {
            $claims = json_decode(Crypt::decryptString($buyerToken), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }
        if (! is_array($claims) || (int) ($claims['exp'] ?? 0) < now()->getTimestamp()) {
            return null;
        }
        $buyer = Buyer::query()->find($claims['b'] ?? null);

        return $buyer !== null && $buyer->phone === ($claims['p'] ?? null) && $buyer->phone_confirmed_at !== null ? $buyer : null;
    }

    public function issue(Buyer $buyer): string
    {
        return Crypt::encryptString((string) json_encode(['b' => $buyer->id, 'p' => $buyer->phone, 'exp' => now()->addDays(self::TRUSTED_DAYS)->getTimestamp()]));
    }

    /**
     * @param  array{phone: string, code: string, tries: int, sent_at: int}  $pending
     * @return array{token: string, sent_to: string, expires_at: string}
     */
    private function send(string $token, array $pending, string $field): array
    {
        $limit = "buyer-codes:{$pending['phone']}";
        if (RateLimiter::tooManyAttempts($limit, self::CODES_PER_NUMBER_PER_HOUR)) {
            $minutes = (int) ceil(RateLimiter::availableIn($limit) / 60);
            throw ValidationException::withMessages([$field => ["Too many codes for this number. Try again in {$minutes} minutes."]]);
        }

        $code = (string) random_int(100000, 999999);
        $sent = $this->sms->send($pending['phone'], "Your Kheengz code is {$code}. It works for ".self::CODE_TTL_MINUTES.' minutes. Do not share it.');
        if (! $sent['ok']) {
            throw ValidationException::withMessages([$field => ['We could not send the code just now. Try again in a minute.']]);
        }

        RateLimiter::hit($limit, 3600);
        Cache::put($this->key($token), [...$pending, 'code' => $code, 'tries' => 0, 'sent_at' => now()->getTimestamp()], now()->addMinutes(self::CODE_TTL_MINUTES));

        return [
            'token' => $token,
            'sent_to' => (string) Phone::mask($pending['phone']),
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES)->toISOString(),
        ];
    }

    /** @return array{phone: string, code: string, tries: int, sent_at: int} */
    private function pending(string $token): array
    {
        $pending = Cache::get($this->key($token));
        if (! is_array($pending)) {
            throw ValidationException::withMessages(['code' => ['That code has run out. Ask for a new one.']]);
        }

        /** @var array{phone: string, code: string, tries: int, sent_at: int} $pending */
        return $pending;
    }

    private function key(string $token): string
    {
        return "buyer-code:{$token}";
    }
}
