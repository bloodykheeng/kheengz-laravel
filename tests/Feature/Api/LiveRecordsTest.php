<?php

/**
 * Live updates never carry a record (coding-notes laravel/reverb-never-broadcast-records-publicly.md): the Reverb
 * app key is public, so anyone can listen on a public channel. Every broadcast is a signal (resource, id) on the
 * private channel of someone allowed to see it; screens refetch through the API with their own permissions.
 */

use App\Events\RecordsChanged;
use App\Models\User;
use Illuminate\Support\Facades\Event;

it('signals a changed account privately, to those who may see users, without the account', function () {
    Event::fake([RecordsChanged::class]);
    $admin = actingAsAdmin();
    $vendor = User::factory()->create();
    $vendor->assignRole('Vendor');

    $id = $this->postJson('/api/v1/users', [
        'name' => 'Grace Achieng', 'email' => 'grace@example.com', 'phone' => '0772 555 111', 'role' => 'Staff', 'status' => 'Active', 'password' => 'Secret2026',
    ])->assertCreated()->json('data.id');

    Event::assertDispatched(RecordsChanged::class, function (RecordsChanged $event) use ($admin, $vendor, $id) {
        $channels = collect($event->broadcastOn())->map(fn ($c) => $c->name);

        return $event->resource === RecordsChanged::USERS && $event->id === $id
            && $channels->every(fn (string $name) => str_starts_with($name, 'private-'))
            && $channels->contains("private-App.Models.User.{$admin->id}")
            && ! $channels->contains("private-App.Models.User.{$vendor->id}")
            && array_keys($event->broadcastWith()) === ['resource', 'id', 'vendor_id'];
    });
});

it('has no event that broadcasts on a public channel', function () {
    $public = collect(glob(app_path('Events/*.php')))
        ->filter(fn (string $file) => str_contains((string) file_get_contents($file), 'new Channel('))
        ->map(fn (string $file) => basename($file))
        ->values()
        ->all();

    expect($public)->toBe([]);
});
