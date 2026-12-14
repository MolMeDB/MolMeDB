<?php

require_once __DIR__.'/../Api/api_test_helpers.php';

use App\Exceptions\PublicationReferenceNotFoundException;
use App\Models\Publication;
use App\Services\External\ExternalServiceUnavailableException;
use App\Services\PublicationReferenceResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\References\EuropePMC\Enums\Sources;

/*
 * Upload rows and publication forms name a publication by DOI or PubMed ID.
 * The resolver finds it in the database, or looks it up in CrossRef (DOI) and
 * EuropePMC (PubMed ID, or DOI when CrossRef has nothing) and stores it.
 */

beforeEach(function () {
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');
    config()->set('services.crossref.endpoint', 'https://crossref.test');
});

function uniqueDoi(): string
{
    return '10.5555/'.Str::lower(Str::random(10));
}

function crossRefWork(string $doi): array
{
    return [
        'status' => 'ok',
        'message' => [
            'DOI' => $doi,
            'title' => ['Permeation of caffeine through lipid bilayers'],
            'container-title' => ['Journal of Membrane Science'],
            'volume' => '12',
            'issue' => '3',
            'published' => ['date-parts' => [[2024, 4, 11]]],
            'author' => [['given' => 'Jane', 'family' => 'Doe', 'affiliation' => [['name' => 'Test Lab']]]],
        ],
    ];
}

function europePmcArticle(string $pmid, ?string $doi = null): array
{
    return [
        'result' => [
            'id' => $pmid,
            'source' => 'MED',
            'pmid' => $pmid,
            'doi' => $doi,
            'title' => 'Passive transport of small molecules',
            'authorString' => 'Roe R.',
            'journalInfo' => ['journal' => ['title' => 'Biophysical Journal'], 'yearOfPublication' => 2023],
        ],
    ];
}

test('references are normalised from DOI links and prefixes', function (string $input, string $expected) {
    expect(app(PublicationReferenceResolver::class)->normalizeReference($input))->toBe($expected);
})->with([
    'doi.org link' => ['https://doi.org/10.1000/ABC', '10.1000/ABC'],
    'dx.doi.org link' => ['http://dx.doi.org/10.1000/abc', '10.1000/abc'],
    'doi: prefix' => ['doi: 10.1000/abc', '10.1000/abc'],
    'PubMed ID' => [' 12345 ', '12345'],
]);

test('a publication already stored is found without asking any service', function () {
    $doi = uniqueDoi();
    createApiPublication(['doi' => strtoupper($doi)]);
    Http::fake();

    expect(app(PublicationReferenceResolver::class)->referenceExists($doi))->toBeTrue();
    Http::assertNothingSent();
});

test('an unknown DOI is looked up in CrossRef and stored with its authors', function () {
    $doi = uniqueDoi();
    Http::fake(['https://crossref.test/works/*' => Http::response(crossRefWork($doi))]);

    $resolver = app(PublicationReferenceResolver::class);
    $publication = $resolver->resolveOrCreatePublication("https://doi.org/{$doi}");

    expect($publication->doi)->toBe($doi)
        ->and($publication->title)->toBe('Permeation of caffeine through lipid bilayers')
        ->and($publication->journal)->toBe('Journal of Membrane Science')
        ->and($publication->year)->toBe(2024)
        ->and($publication->authors->pluck('full_name')->all())->toBe(['Jane Doe'])
        ->and($resolver->resolveOrCreatePublication($doi)->id)->toBe($publication->id)
        ->and(Publication::query()->where('doi', $doi)->count())->toBe(1);
});

test('authors with a single name or no name at all do not stop a publication from being stored', function () {
    $doi = uniqueDoi();
    $work = crossRefWork($doi);
    $work['message']['author'] = [
        ['family' => 'Mehr-un-Nisa', 'affiliation' => []],
        ['name' => 'Membrane Permeability Consortium'],
        ['affiliation' => [['name' => 'Nameless Lab']]],
        ['given' => 'Jane', 'family' => 'Doe', 'affiliation' => [['name' => str_repeat('a', 600)]]],
    ];
    Http::fake(['https://crossref.test/works/*' => Http::response($work)]);

    $publication = app(PublicationReferenceResolver::class)->resolveOrCreatePublication($doi);
    $authors = $publication->authors->sortBy('id')->values();

    expect($authors->map->only(['first_name', 'last_name', 'full_name'])->all())->toBe([
        ['first_name' => null, 'last_name' => 'Mehr-un-Nisa', 'full_name' => 'Mehr-un-Nisa'],
        ['first_name' => null, 'last_name' => null, 'full_name' => 'Membrane Permeability Consortium'],
        ['first_name' => 'Jane', 'last_name' => 'Doe', 'full_name' => 'Jane Doe'],
    ])
        ->and(Str::length($authors[2]->affiliation))->toBe(503)
        ->and($publication->citation)->toStartWith('Mehr-un-Nisa, Membrane Permeability Consortium, Doe J.: ');
});

test('a DOI is sent to CrossRef with its special characters encoded', function () {
    $doi = '10.5555/abc#def?x';
    Http::fake(['https://crossref.test/works/*' => Http::response(crossRefWork($doi))]);

    app(PublicationReferenceResolver::class)->resolveOrCreatePublication($doi);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://crossref.test/works/10.5555/abc%23def%3Fx');
});

test('a DOI unknown to CrossRef is searched for in EuropePMC', function () {
    $doi = uniqueDoi();
    Http::fake([
        'https://crossref.test/*' => Http::response(['status' => 'error'], 404),
        'https://europepmc.test/search*' => Http::response([
            'hitCount' => 1,
            'resultList' => ['result' => [['id' => '99887766', 'source' => 'MED', 'doi' => $doi, 'title' => 'Found in EuropePMC']]],
        ]),
    ]);

    $publication = app(PublicationReferenceResolver::class)->resolveOrCreatePublication($doi);

    expect($publication->title)->toBe('Found in EuropePMC')
        ->and($publication->identifier)->toBe('99887766')
        ->and($publication->identifier_source)->toBe(Sources::MED->value);
});

test('quotes in a DOI do not break the EuropePMC DOI query', function () {
    Http::fake([
        'https://crossref.test/*' => Http::response(['status' => 'error'], 404),
        'https://europepmc.test/*' => Http::response(['hitCount' => 0, 'resultList' => ['result' => []]]),
    ]);

    expect(app(PublicationReferenceResolver::class)->referenceExists('10.5555/ab"c'))->toBeFalse();

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://europepmc.test/search')
        && $request['query'] === 'DOI:"10.5555/abc"');
});

test('a PubMed ID is looked up in EuropePMC', function () {
    $pmid = (string) random_int(10_000_000, 99_999_999);
    Http::fake(["https://europepmc.test/article/MED/{$pmid}*" => Http::response(europePmcArticle($pmid))]);

    $publication = app(PublicationReferenceResolver::class)->resolveOrCreatePublication($pmid);

    expect($publication->identifier)->toBe($pmid)
        ->and($publication->identifier_source)->toBe(Sources::MED->value)
        ->and($publication->title)->toBe('Passive transport of small molecules');
});

test('a reference that no service knows does not exist and cannot be created', function () {
    $doi = uniqueDoi();
    Http::fake([
        'https://crossref.test/*' => Http::response(['status' => 'error'], 404),
        'https://europepmc.test/*' => Http::response(['hitCount' => 0, 'resultList' => ['result' => []]]),
    ]);

    $resolver = app(PublicationReferenceResolver::class);

    expect($resolver->referenceExists($doi))->toBeFalse()
        ->and(fn () => $resolver->resolveOrCreatePublication($doi))->toThrow(PublicationReferenceNotFoundException::class, "Unable to resolve publication reference '{$doi}'.");
});

test('a reference that could not be checked during an outage is found once the services answer again', function () {
    $doi = uniqueDoi();
    $servicesUp = false;
    Http::fake(function (Request $request) use (&$servicesUp, $doi) {
        if (! $servicesUp) {
            return Http::response('Service unavailable', 503);
        }

        return str_starts_with($request->url(), 'https://crossref.test/')
            ? Http::response(crossRefWork($doi))
            : Http::response(['hitCount' => 0, 'resultList' => ['result' => []]]);
    });

    expect(fn () => app(PublicationReferenceResolver::class)->referenceExists($doi))
        ->toThrow(ExternalServiceUnavailableException::class, "Publication reference '{$doi}' could not be verified because CrossRef and EuropePMC could not be reached (CrossRef answered with HTTP 503; EuropePMC answered with HTTP 503).");

    // Nothing was cached, so the next lookup asks again at once.
    $servicesUp = true;

    expect(app(PublicationReferenceResolver::class)->referenceExists($doi))->toBeTrue();
});

test('a PubMed ID is not called unknown while EuropePMC cannot be reached', function (Closure $response, string $reason) {
    $pmid = (string) random_int(10_000_000, 99_999_999);
    Http::fake(["https://europepmc.test/article/MED/{$pmid}*" => $response()]);

    $resolver = app(PublicationReferenceResolver::class);

    expect(fn () => $resolver->referenceExists($pmid))
        ->toThrow(ExternalServiceUnavailableException::class, "Publication reference '{$pmid}' could not be verified because EuropePMC could not be reached ({$reason}).")
        ->and(fn () => $resolver->resolveOrCreatePublication($pmid))
        ->toThrow(ExternalServiceUnavailableException::class, 'EuropePMC could not be reached')
        ->and(Publication::query()->where('identifier', $pmid)->exists())->toBeFalse();
})->with([
    'timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10002 milliseconds'), 'EuropePMC did not answer'],
    'server error (503)' => [fn () => Http::response('Service unavailable', 503), 'EuropePMC answered with HTTP 503'],
    'rate limited (429)' => [fn () => Http::response('', 429), 'EuropePMC answered with HTTP 429'],
    'a maintenance page' => [fn () => Http::response('<html>Maintenance</html>', 200), 'EuropePMC answered with a body that is not JSON'],
]);

test('a PubMed ID EuropePMC does not know does not exist, and the answer is cached', function () {
    $pmid = (string) random_int(10_000_000, 99_999_999);
    Http::fake(["https://europepmc.test/article/MED/{$pmid}*" => Http::response(['errCode' => 404, 'errMsg' => 'not found'], 404)]);

    expect(app(PublicationReferenceResolver::class)->referenceExists($pmid))->toBeFalse()
        ->and(app(PublicationReferenceResolver::class)->referenceExists($pmid))->toBeFalse();

    Http::assertSentCount(1);
});

test('a DOI is not called unknown while CrossRef cannot be reached, though EuropePMC does not know it', function () {
    $doi = uniqueDoi();
    Http::fake([
        'https://crossref.test/*' => Http::response('Service unavailable', 503),
        'https://europepmc.test/search*' => Http::response(['hitCount' => 0, 'resultList' => ['result' => []]]),
    ]);

    expect(fn () => app(PublicationReferenceResolver::class)->referenceExists($doi))
        ->toThrow(ExternalServiceUnavailableException::class, "Publication reference '{$doi}' could not be verified because CrossRef could not be reached (CrossRef answered with HTTP 503).");
});

test('a DOI CrossRef does not know is not called unknown while EuropePMC cannot be reached', function () {
    $doi = uniqueDoi();
    Http::fake([
        'https://crossref.test/*' => Http::response('Resource not found.', 404),
        'https://europepmc.test/search*' => fn () => throw new ConnectionException('Connection timed out'),
    ]);

    expect(fn () => app(PublicationReferenceResolver::class)->referenceExists($doi))
        ->toThrow(ExternalServiceUnavailableException::class, 'because EuropePMC could not be reached (EuropePMC did not answer).');
});

test('a DOI EuropePMC knows is found while CrossRef cannot be reached', function () {
    $doi = uniqueDoi();
    Http::fake([
        'https://crossref.test/*' => fn () => throw new ConnectionException('Connection timed out'),
        'https://europepmc.test/search*' => Http::response([
            'hitCount' => 1,
            'resultList' => ['result' => [['id' => '99887766', 'source' => 'MED', 'doi' => $doi, 'title' => 'Found in EuropePMC']]],
        ]),
    ]);

    expect(app(PublicationReferenceResolver::class)->referenceExists($doi))->toBeTrue();
});
