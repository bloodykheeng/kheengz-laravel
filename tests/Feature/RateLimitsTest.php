<?php

/*
 * Each inline limit counts on its own (routes/api.php names every one). Laravel keys an unnamed `throttle:N,1` on the
 * user, or on the IP when signed out, so the limits used to share one counter: a vendor who had browsed more than 10
 * requests in a minute could not send a debt prompt, and storefront reads used up the sign-in's 20.
 */

it('lets a vendor who has been browsing still send a debt prompt', function () {
    [$shop] = signedInShopOwner(['status' => 'Active']);

    foreach (range(1, 15) as $_) {
        $this->getJson('/api/v1/auth/profile')->assertOk();
    }

    // Past the limit's own 10 only by its own count: the answer is the shop's, not "too many requests".
    $this->postJson("/api/v1/shops/{$shop->id}/pay-debt", ['gateway' => 'MarzPay', 'phone' => '0772999000'])
        ->assertJsonValidationErrors('payment');
});

it('keeps storefront reads from using up the sign-in limit', function () {
    foreach (range(1, 25) as $_) {
        $this->getJson('/api/v1/public/home')->assertOk();
    }

    $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])
        ->assertStatus(422);
});

it('still stops a flood of sign-in attempts', function () {
    foreach (range(1, 20) as $_) {
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password']);
    }

    $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])->assertTooManyRequests();
});
