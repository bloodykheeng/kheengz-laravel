<?php

/**
 * Lists whose order a person chooses (coding-notes laravel/sort-order-move-up-down.md): a new row goes last, Up and
 * Down swap it with its neighbour across the whole list, a child moves only among its siblings, and every read of
 * the list follows the order.
 */

use App\Models\Category;
use Database\Seeders\RolesAndPermissionsSeeder;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('puts new units last, and moves one up and down across the whole list', function () {
    actingAsAdmin();
    foreach (['piece', 'dozen', 'kg'] as $name) {
        $this->postJson('/api/v1/units', ['name' => $name, 'plural' => "{$name}s"])->assertCreated();
    }
    $kg = $this->getJson('/api/v1/units')->json('data.2.id');

    $this->postJson("/api/v1/units/{$kg}/move", ['direction' => 'up'])->assertOk();
    $this->getJson('/api/v1/units')->assertJsonPath('data.*.name', ['piece', 'kg', 'dozen']);
    $this->getJson('/api/v1/units?page=1&per_page=5')->assertJsonPath('data.*.name', ['piece', 'kg', 'dozen']);

    $first = $this->getJson('/api/v1/units')->json('data.0.id');
    $this->postJson("/api/v1/units/{$first}/move", ['direction' => 'up'])->assertOk();
    $this->getJson('/api/v1/units')->assertJsonPath('data.0.id', $first);
    $this->postJson("/api/v1/units/{$first}/move", ['direction' => 'left'])->assertUnprocessable();
});

it('moves a category only among its siblings, and the tree reads in that order', function () {
    actingAsAdmin();
    $household = Category::factory()->create(['name' => 'Household']);
    $garden = Category::factory()->create(['name' => 'Garden']);
    $kitchen = Category::factory()->under($household)->create(['name' => 'Kitchen']);
    $bathroom = Category::factory()->under($household)->create(['name' => 'Bathroom']);

    expect($bathroom->sort_order)->toBe(2)->and($garden->sort_order)->toBe(2);

    $this->postJson("/api/v1/categories/{$bathroom->id}/move", ['direction' => 'up'])->assertOk();
    $this->getJson('/api/v1/categories')->assertJsonPath('data.*.name', ['Household', 'Bathroom', 'Kitchen', 'Garden']);

    // Already last among the top categories: nothing moves.
    $this->postJson("/api/v1/categories/{$garden->id}/move", ['direction' => 'down'])->assertOk();
    $this->getJson('/api/v1/categories')->assertJsonPath('data.3.name', 'Garden');
    expect($kitchen->fresh()->sort_order)->toBe(2);
});
