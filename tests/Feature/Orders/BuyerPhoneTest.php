<?php

use App\Models\Buyer;
use App\Services\BuyerPhone;
use Illuminate\Support\Facades\Cache;

/** The code a test "receives": read from the cache, where the code waits (docs/otp-and-short-lived-secrets.md). */
function codeFor(string $token): string
{
    return Cache::get("buyer-code:{$token}")['code'];
}

it('sends a code to a Ugandan number and confirms it once, giving a buyer token', function () {
    $start = $this->postJson('/api/v1/public/phone-codes', ['phone' => '0772 123456'])->assertCreated()->json('data');
    expect($start['sent_to'])->not->toContain('123456');

    $confirmed = $this->postJson("/api/v1/public/phone-codes/{$start['token']}/confirm", ['code' => codeFor($start['token'])])
        ->assertOk()->json('data');

    expect($confirmed['buyer']['phone'])->toBe('0772123456')
        ->and(Buyer::query()->where('phone', '256772123456')->value('phone_confirmed_at'))->not->toBeNull();

    $this->withHeader('X-Buyer-Token', $confirmed['buyer_token'])->getJson('/api/v1/public/buyer')
        ->assertOk()->assertJsonPath('data.phone', '0772123456');

    // A code works once.
    $this->postJson("/api/v1/public/phone-codes/{$start['token']}/confirm", ['code' => '123456'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
});

it('refuses numbers abroad, since the code comes by SMS', function () {
    $this->postJson('/api/v1/public/phone-codes', ['phone' => '+254 712 345678'])
        ->assertUnprocessable()->assertJsonValidationErrors('phone');
});

it('burns a code after five wrong tries', function () {
    $token = $this->postJson('/api/v1/public/phone-codes', ['phone' => '0772123456'])->json('data.token');
    $right = codeFor($token);
    $wrong = $right === '111111' ? '222222' : '111111';

    foreach (range(1, 4) as $try) {
        $this->postJson("/api/v1/public/phone-codes/{$token}/confirm", ['code' => $wrong])->assertJsonValidationErrors('code');
    }
    $this->postJson("/api/v1/public/phone-codes/{$token}/confirm", ['code' => $wrong])
        ->assertJsonPath('errors.code.0', 'Too many wrong codes. Ask for a new one.');
    $this->postJson("/api/v1/public/phone-codes/{$token}/confirm", ['code' => $right])
        ->assertJsonPath('errors.code.0', 'That code has run out. Ask for a new one.');
});

it('sends a new code only after a minute', function () {
    $token = $this->postJson('/api/v1/public/phone-codes', ['phone' => '0772123456'])->json('data.token');
    $this->postJson("/api/v1/public/phone-codes/{$token}/resend")->assertUnprocessable()->assertJsonValidationErrors('code');

    $this->travel(61)->seconds();
    $this->postJson("/api/v1/public/phone-codes/{$token}/resend")->assertOk();
});

it('trusts a token only while it is valid and unchanged', function () {
    $buyer = Buyer::query()->create(['phone' => '256772123456', 'phone_confirmed_at' => now()]);
    $phones = app(BuyerPhone::class);
    $token = $phones->issue($buyer);

    $middle = intdiv(strlen($token), 2);
    $tampered = substr_replace($token, $token[$middle] === 'A' ? 'B' : 'A', $middle, 1);

    expect($phones->buyerFrom($token)?->id)->toBe($buyer->id)
        ->and($phones->buyerFrom($tampered))->toBeNull()
        ->and($phones->buyerFrom(null))->toBeNull();

    // The number moved to someone else: the old token no longer speaks for them.
    $buyer->update(['phone' => '256772999999']);
    expect($phones->buyerFrom($token))->toBeNull();
    $buyer->update(['phone' => '256772123456']);

    $this->travel(BuyerPhone::TRUSTED_DAYS + 1)->days();
    expect($phones->buyerFrom($token))->toBeNull();

    $this->getJson('/api/v1/public/buyer')->assertUnauthorized();
});
