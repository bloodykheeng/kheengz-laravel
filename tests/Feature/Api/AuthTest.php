<?php

/**
 * Sign in by email, phone or username; an unconfirmed email is confirmed with a 6-digit code.
 * Vendor self sign-up arrives with the vendors module (Phase 1) and brings its own tests.
 */

use App\Models\Activity;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

it('signs in by email and by phone, however the phone is typed', function () {
    $user = User::factory()->create([
        'email' => 'fahim@example.com',
        'phone' => '256701234567',
        'password' => Hash::make('secret123'),
        'status' => 'Active',
    ]);

    foreach (['fahim@example.com', '256701234567', '+256 701 234 567', '0701 234 567'] as $credential) {
        $this->postJson('/api/v1/auth/login', ['email' => $credential, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure(['token']);
    }
});

it('refuses a wrong password with the same message as an unknown account', function () {
    User::factory()->create(['email' => 'fahim@example.com', 'password' => Hash::make('secret123')]);

    $wrong = $this->postJson('/api/v1/auth/login', ['email' => 'fahim@example.com', 'password' => 'nope'])->assertUnprocessable();
    $unknown = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'nope'])->assertUnprocessable();

    expect($wrong->json('errors.email.0'))->toBe($unknown->json('errors.email.0'));
});

it('lets only vendors\' people into the shop app, refusing others before any token exists', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create(['email' => 'admin@example.com', 'password' => Hash::make('secret123'), 'status' => 'Active']);
    $owner = User::factory()->create(['email' => 'owner@example.com', 'password' => Hash::make('secret123'), 'status' => 'Active']);
    Vendor::factory()->ownedBy($owner)->create();

    $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'secret123', 'app' => 'shops'])
        ->assertForbidden()
        ->assertJsonPath('code', 'role_not_on_app')
        ->assertJsonMissingPath('token');
    expect($admin->tokens()->count())->toBe(0);

    $this->postJson('/api/v1/auth/login', ['email' => 'owner@example.com', 'password' => 'secret123', 'app' => 'shops'])
        ->assertOk()->assertJsonStructure(['token']);
    // The website asks for no app and is unchanged.
    $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'secret123'])->assertOk();
    $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'secret123', 'app' => 'other'])
        ->assertUnprocessable()->assertJsonValidationErrors('app');
});

it('refuses an inactive account', function () {
    User::factory()->create(['email' => 'off@example.com', 'password' => Hash::make('secret123'), 'status' => 'Inactive']);

    $this->postJson('/api/v1/auth/login', ['email' => 'off@example.com', 'password' => 'secret123'])->assertForbidden();
});

it('asks an unconfirmed email for its code, and the code works once', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->unverified()->create(['email' => 'staff@example.com', 'password' => Hash::make('Kampala2026'), 'status' => 'Active']);
    $user->assignRole('Staff');

    $this->postJson('/api/v1/auth/login', ['email' => 'staff@example.com', 'password' => 'Kampala2026'])
        ->assertForbidden()->assertJsonPath('code', 'email_unverified');

    $this->postJson('/api/v1/auth/email/verify', ['email' => 'staff@example.com', 'code' => '000000'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');

    $code = Cache::get("email-verification:{$user->id}");
    $this->postJson('/api/v1/auth/email/verify', ['email' => 'staff@example.com', 'code' => $code])
        ->assertOk()
        ->assertJsonPath('user.role', 'Staff')
        ->assertJsonStructure(['token']);

    expect($user->fresh()->email_verified_at)->not->toBeNull();
    $this->postJson('/api/v1/auth/email/verify', ['email' => 'staff@example.com', 'code' => $code])->assertUnprocessable();
    $this->postJson('/api/v1/auth/login', ['email' => 'staff@example.com', 'password' => 'Kampala2026'])->assertOk();
});

/*
 * The business calendar comes from the server's setting (BUSINESS_TIMEZONE), never a zone written in the web or the
 * phone app: they read it from the sign-in, the confirmed email, the profile and the app's status check (MRDRS's
 * note in coding-notes project-inbox/kheengz/done/, 16 Dec 2026).
 */
it('tells the web and the phone app the business zone at sign-in, in the profile and in the status check', function () {
    config(['app.business_timezone' => 'Africa/Nairobi']);
    User::factory()->create(['email' => 'fahim@example.com', 'password' => Hash::make('secret123'), 'status' => 'Active']);
    $waiting = User::factory()->unverified()->create(['email' => 'staff@example.com', 'password' => Hash::make('secret123'), 'status' => 'Active']);

    $token = $this->postJson('/api/v1/auth/login', ['email' => 'fahim@example.com', 'password' => 'secret123'])
        ->assertOk()
        ->assertJsonPath('business_timezone', 'Africa/Nairobi')
        ->json('token');

    $this->postJson('/api/v1/auth/login', ['email' => 'staff@example.com', 'password' => 'secret123'])->assertForbidden();
    $this->postJson('/api/v1/auth/email/verify', ['email' => 'staff@example.com', 'code' => Cache::get("email-verification:{$waiting->id}")])
        ->assertOk()
        ->assertJsonPath('business_timezone', 'Africa/Nairobi');

    $this->withToken($token)->getJson('/api/v1/auth/profile')->assertOk()
        ->assertJsonPath('business_timezone', 'Africa/Nairobi');
    $this->withToken($token)->getJson('/api/v1/auth/check-app-status')->assertOk()
        ->assertJsonPath('business_timezone', 'Africa/Nairobi');
});

it('sends a new code on request without saying whether an account exists', function () {
    User::factory()->unverified()->create(['email' => 'waiting@example.com']);

    $known = $this->postJson('/api/v1/auth/email/resend', ['email' => 'waiting@example.com'])->assertOk();
    $unknown = $this->postJson('/api/v1/auth/email/resend', ['email' => 'nobody@example.com'])->assertOk();

    expect($known->json('message'))->toBe($unknown->json('message'));
});

it('records each sign-in in the audit trail with where it came from', function () {
    User::factory()->create(['email' => 'fahim@example.com', 'password' => Hash::make('secret123')]);

    $this->withServerVariables(['REMOTE_ADDR' => '41.210.145.10'])
        ->postJson('/api/v1/auth/login', ['email' => 'fahim@example.com', 'password' => 'secret123'], ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/126.0 Mobile Safari/537.36'])
        ->assertOk();

    $entry = Activity::query()->where('event', 'user_logged_in')->sole();

    expect($entry->properties['ip'])->toBe('41.210.145.10')
        ->and($entry->properties)->toHaveKeys(['country', 'region', 'city', 'device', 'platform', 'browser'])
        ->and($entry->properties['platform'])->toBe('AndroidOS');
});
