<?php

use App\Models\User;

test('guests are sent to the site login page', function () {
    $this->get(route('filament.admin.pages.dashboard'))
        ->assertRedirect(route('login'));
});

test('the panel has no login page of its own, so the two-factor challenge cannot be skipped', function () {
    $this->get('/admin/login')->assertNotFound();
});

test('customers are refused', function () {
    $customer = User::factory()->withTwoFactor()->create();

    $this->actingAs($customer)
        ->get(route('filament.admin.pages.dashboard'))
        ->assertForbidden();
});

test('admins with an unverified email address are sent to verify it', function () {
    $admin = User::factory()->admin()->unverified()->create();

    $this->actingAs($admin)
        ->get(route('filament.admin.pages.dashboard'))
        ->assertRedirect(route('verification.notice'));
});

test('admins can open the panel without two-factor authentication', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->get(route('filament.admin.pages.dashboard'))
        ->assertOk();
});
