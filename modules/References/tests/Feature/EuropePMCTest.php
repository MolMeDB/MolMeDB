<?php

use App\Services\External\ExternalServiceUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Modules\References\EuropePMC\Enums\Sources;
use Modules\References\EuropePMC\EuropePMC;
use Modules\References\Models\Record;

beforeEach(function () {
    // EuropePMC's constructor reads config('services.europe_pmc.endpoint')
    // — point it at a fake host so these tests never depend on real network
    // access to the actual EuropePMC API.
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');
});

test('europe pmc search returns mapped records and total', function () {
    Http::fake([
        'https://europepmc.test/search*' => Http::response([
            'hitCount' => 1,
            'resultList' => [
                'result' => [
                    [
                        'id' => '12345',
                        'source' => 'MED',
                        'title' => 'Membrane transport study',
                        'authorString' => 'Doe J.',
                        'doi' => '10.1000/test',
                        'journalTitle' => 'Journal of Testing',
                        'pubYear' => '2025',
                        'isOpenAccess' => 'Y',
                    ],
                ],
            ],
        ], 200),
    ]);

    $result = app(EuropePMC::class)->search('membrane transport');

    expect($result['total'])->toBe(1)
        ->and($result['records'])->toHaveCount(1)
        ->and($result['records'][0])->toBeInstanceOf(Record::class)
        ->and($result['records'][0]->source)->toBe(Sources::MED)
        ->and($result['records'][0]->title)->toBe('Membrane transport study')
        ->and($result['records'][0]->journal?->title)->toBe('Journal of Testing')
        ->and($result['records'][0]->isOpenAccess)->toBeTrue();
});

test('europe pmc detail returns null when id or source is missing', function () {
    $client = app(EuropePMC::class);

    expect($client->detail(null, Sources::MED))->toBeNull()
        ->and($client->detail('12345', null))->toBeNull();
});

test('europe pmc detailOrThrow returns the article EuropePMC knows', function () {
    Http::fake([
        'https://europepmc.test/article/MED/9688051*' => Http::response([
            'result' => ['id' => '9688051', 'source' => 'MED', 'pmid' => '9688051', 'title' => 'Membrane transport study'],
        ]),
    ]);

    $record = app(EuropePMC::class)->detailOrThrow('9688051', Sources::MED);

    expect($record)->toBeInstanceOf(Record::class)
        ->and($record->id)->toBe('9688051')
        ->and($record->title)->toBe('Membrane transport study');
});

test('europe pmc detailOrThrow returns null for an article EuropePMC does not know', function (Closure $response) {
    Http::fake(['https://europepmc.test/*' => $response()]);

    expect(app(EuropePMC::class)->detailOrThrow('9688051', Sources::MED))->toBeNull();
})->with([
    'not found (404)' => [fn () => Http::response(['errMsg' => 'not found'], 404)],
    'no result in the answer' => [fn () => Http::response(['hitCount' => 0], 200)],
]);

test('europe pmc outage is thrown by the OrThrow lookups and answered with null by the others', function (Closure $response, string $message) {
    Http::fake(['https://europepmc.test/*' => $response()]);
    $client = app(EuropePMC::class);

    expect(fn () => $client->detailOrThrow('9688051', Sources::MED))
        ->toThrow(ExternalServiceUnavailableException::class, $message)
        ->and(fn () => $client->searchOrThrow('DOI:"10.1000/test"', pageSize: 1))
        ->toThrow(ExternalServiceUnavailableException::class, $message)
        ->and($client->detail('9688051', Sources::MED))->toBeNull()
        ->and($client->search('DOI:"10.1000/test"'))->toBeNull();
})->with([
    'timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10002 milliseconds'), 'EuropePMC did not answer.'],
    'server error (503)' => [fn () => Http::response('Service unavailable', 503), 'EuropePMC answered with HTTP 503.'],
    'rate limited (429)' => [fn () => Http::response('', 429), 'EuropePMC answered with HTTP 429.'],
    'a maintenance page' => [fn () => Http::response('<html>Maintenance</html>', 200), 'EuropePMC answered with a body that is not JSON.'],
]);
