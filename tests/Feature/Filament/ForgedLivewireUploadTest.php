<?php

use App\Models\ApplicationError;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;

/*
 * The sign-in page of the admin panel carries the snapshot of the Filament
 * notifications component, so anyone can send a call to it. A file upload
 * started on it is a forged request, not an error of the application.
 */

/**
 * The snapshot of the notifications component, as the sign-in page gives it
 * to anyone.
 */
function notificationsSnapshotOfSignInPage(): string
{
    $html = test()->get(route('filament.admin.auth.login'))->assertOk()->getContent();

    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    $snapshot = collect($matches[1])
        ->map(fn (string $escaped): string => html_entity_decode($escaped, ENT_QUOTES | ENT_HTML5))
        // Only the notifications component has this property.
        ->first(fn (string $snapshot): bool => array_key_exists('isFilamentNotificationsComponent', json_decode($snapshot, true)['data']));

    expect($snapshot)->not->toBeNull();

    return $snapshot;
}

it('refuses an upload started on the notifications component without counting an error', function (): void {
    $snapshot = notificationsSnapshotOfSignInPage();

    $response = $this->postJson('/'.EndpointResolver::updatePath(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [[
                'path' => '',
                'method' => '_startUpload',
                'params' => ['file', [['name' => 'shell.php', 'size' => 10, 'type' => 'text/plain']], false],
            ]],
        ]],
    ], ['X-Livewire' => '1']);

    $response->assertBadRequest();
    expect(ApplicationError::query()->count())->toBe(0);
});
