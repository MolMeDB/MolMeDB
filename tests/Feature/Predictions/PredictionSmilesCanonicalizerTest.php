<?php

use App\Services\External\ExternalServiceUnavailableException;
use App\Services\PredictionSmilesCanonicalizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/*
 * The SMILES of a prediction request are validated by the RDKit service. An
 * outage of it is told apart from a SMILES it refuses.
 */

beforeEach(function () {
    config()->set('services.rdkit.url', 'https://rdkit.test');
});

test('an RDKit outage is reported as such, not as an invalid SMILES', function (Closure $response) {
    Http::fake(['https://rdkit.test/structure/predictions/validate*' => $response()]);

    expect(fn () => app(PredictionSmilesCanonicalizer::class)->canonicalize(['CCO']))
        ->toThrow(ExternalServiceUnavailableException::class, 'SMILES validation service is temporarily unavailable.');
})->with([
    'timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
    'server error (503)' => [fn () => Http::response(['detail' => 'down'], 503)],
    'rate limited (429)' => [fn () => Http::response(['data' => ['valid' => false, 'errors' => ['Too many requests.']]], 429)],
]);

test('a SMILES RDKit refuses fails the validation', function () {
    Http::fake(['https://rdkit.test/structure/predictions/validate*' => Http::response([
        'data' => ['valid' => false, 'canonical_smiles' => null, 'errors' => ['Molecule has too many atoms.']],
    ], 422)]);

    try {
        app(PredictionSmilesCanonicalizer::class)->canonicalize(['CCO']);
        $this->fail('The SMILES was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['smiles'])->toBe(['SMILES on line 1: Molecule has too many atoms.']);
    }
});

test('the SMILES check of the predictions page answers a validation error, not a server error, while RDKit is down', function () {
    Http::fake(['https://rdkit.test/structure/predictions/validate*' => Http::response(['detail' => 'down'], 503)]);

    $this->postJson('/api/predictions/validate-smiles', ['smiles' => ['CCO']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['smiles' => 'SMILES validation service is temporarily unavailable.']);
});
