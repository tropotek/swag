<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('creates the first admin with a generated password', function () {
    config()->set('swag.first_admin.email', ' Ada@Example.COM ');

    $this->artisan('swag:first-admin')
        ->expectsOutputToContain('password (shown once)')
        ->assertSuccessful();

    $user = User::sole();
    expect($user->email)->toBe('ada@example.com')
        ->and($user->is_admin)->toBeTrue()
        ->and($user->must_change_password)->toBeTrue();
});

it('uses a given password without forcing a change', function () {
    config()->set('swag.first_admin.email', 'ada@example.com');
    config()->set('swag.first_admin.password', 'correct-horse-battery');

    $this->artisan('swag:first-admin')
        ->doesntExpectOutputToContain('shown once')
        ->assertSuccessful();

    $user = User::sole();
    expect(Hash::check('correct-horse-battery', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeFalse();
});

it('does nothing when an admin already exists', function () {
    User::factory()->admin()->create();
    config()->set('swag.first_admin.email', 'ada@example.com');

    $this->artisan('swag:first-admin')->doesntExpectOutputToContain('shown once')->assertSuccessful();

    expect(User::count())->toBe(1);
});

it('warns and succeeds when no email is configured', function () {
    $this->artisan('swag:first-admin')->expectsOutputToContain('SWAG_ADMIN_EMAIL')->assertSuccessful();

    expect(User::count())->toBe(0);
});

it('rejects an invalid email without failing startup', function () {
    config()->set('swag.first_admin.email', 'not-an-email');

    $this->artisan('swag:first-admin')->assertSuccessful();

    expect(User::count())->toBe(0);
});
