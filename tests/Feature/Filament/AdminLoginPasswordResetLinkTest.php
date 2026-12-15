<?php

/*
 * The administration has no password reset of its own; its sign-in page
 * sends a user who forgot the password to the reset page of the frontend,
 * which serves the same accounts.
 */

it('links the forgotten password to the reset page of the frontend', function (string $frontendUrl): void {
    config()->set('app.frontend_url', $frontendUrl);

    $this->get(route('filament.admin.auth.login'))
        ->assertOk()
        ->assertSee('href="https://molmedb.test/reset-password"', escape: false)
        ->assertSee(__('filament-panels::auth/pages/login.actions.request_password_reset.label'));
})->with([
    'without a trailing slash' => ['https://molmedb.test'],
    'with a trailing slash' => ['https://molmedb.test/'],
]);

it('keeps the password reset of the administration itself switched off', function (): void {
    expect(filament()->getPanel('admin')->hasPasswordReset())->toBeFalse();
});
