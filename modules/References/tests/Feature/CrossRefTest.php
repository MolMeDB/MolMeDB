<?php

use App\Services\External\ExternalServiceUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Modules\References\CrossRef\CrossRef;
use Modules\References\Models\Record;

beforeEach(function () {
    config()->set('services.crossref.endpoint', 'https://crossref.test');
});

test('crossref work returns mapped record for valid response', function () {
    Http::fake([
        'https://crossref.test/works/*' => Http::response([
            'status' => 'ok',
            'message' => [
                'DOI' => '10.1000/test',
                'title' => ['Example article'],
                'container-title' => ['Journal of Testing'],
                'issue' => '2',
                'volume' => '10',
                'published' => [
                    'date-parts' => [[2024, 4, 11]],
                ],
                'ISSN' => ['1234-5678'],
                'author' => [
                    [
                        'given' => 'Jane',
                        'family' => 'Doe',
                        'affiliation' => [
                            ['name' => 'Test Lab'],
                        ],
                    ],
                ],
                'abstract' => 'Abstract body',
                'is-referenced-by-count' => 7,
                'reference-count' => 2,
            ],
        ], 200),
    ]);

    $record = app(CrossRef::class)->work('10.1000/test');

    expect($record)->toBeInstanceOf(Record::class)
        ->and($record->doi)->toBe('10.1000/test')
        ->and($record->title)->toBe('Example article')
        ->and($record->journal?->title)->toBe('Journal of Testing')
        ->and($record->journal?->yearOfPublication)->toBe('2024')
        ->and($record->authors)->toHaveCount(1)
        ->and($record->authors[0]->fullName)->toBe('Jane Doe')
        ->and($record->hasReferences)->toBeTrue();
});

test('crossref work returns null for invalid client response', function () {
    Http::fake([
        'https://crossref.test/works/*' => Http::response([], 404),
    ]);

    expect(app(CrossRef::class)->work('10.1000/missing'))->toBeNull();
});

test('crossref workOrThrow returns the work CrossRef knows', function () {
    Http::fake(['https://crossref.test/works/*' => Http::response([
        'status' => 'ok',
        'message' => ['DOI' => '10.1000/test', 'title' => ['Example article']],
    ])]);

    expect(app(CrossRef::class)->workOrThrow('10.1000/test')?->doi)->toBe('10.1000/test');
});

test('crossref workOrThrow returns null for a DOI CrossRef does not know', function () {
    Http::fake(['https://crossref.test/works/*' => Http::response('Resource not found.', 404)]);

    expect(app(CrossRef::class)->workOrThrow('10.1000/unknown'))->toBeNull();
});

test('crossref outage is thrown by workOrThrow and answered with null by work', function (Closure $response, string $message) {
    Http::fake(['https://crossref.test/*' => $response()]);
    $client = app(CrossRef::class);

    expect(fn () => $client->workOrThrow('10.1000/test'))
        ->toThrow(ExternalServiceUnavailableException::class, $message)
        ->and($client->work('10.1000/test'))->toBeNull();
})->with([
    'timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10002 milliseconds'), 'CrossRef did not answer.'],
    'server error (503)' => [fn () => Http::response('Service unavailable', 503), 'CrossRef answered with HTTP 503.'],
    'rate limited (429)' => [fn () => Http::response('', 429), 'CrossRef answered with HTTP 429.'],
    'a maintenance page' => [fn () => Http::response('<html>Maintenance</html>', 200), 'CrossRef answered with a body that is not JSON.'],
]);
