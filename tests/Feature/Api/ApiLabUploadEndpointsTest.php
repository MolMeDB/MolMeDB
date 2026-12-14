<?php

require_once __DIR__.'/api_test_helpers.php';

use App\Enums\PermissionEnums;
use App\Models\Dataset;
use App\Models\File;
use App\Models\Permission;
use App\Models\Publication;
use App\Models\UploadQueue;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    prepareApiEndpointTestEnvironment();
});

afterEach(function () {
    resetApiRouteCdkDepictState();
    resetApiRouteRdkitState();
});

test('lab upload selects endpoint returns filtered membranes methods and publications', function () {
    createApiMembrane([
        'name' => 'Dipalmitoyl phosphatidylcholine',
        'abbreviation' => 'DPPC',
    ]);
    createApiMethod([
        'name' => 'Parallel artificial membrane permeation assay',
        'abbreviation' => 'PAMPA',
    ]);
    createApiPublication([
        'citation' => 'Doe et al. Lipid transport.',
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson(apiRoutePath('api/lab/upload/membranes').'?query=dppc')
        ->assertOk()
        ->assertJsonFragment(['abbreviation' => 'DPPC']);

    $this->actingAs($user)
        ->getJson(apiRoutePath('api/lab/upload/methods').'?query=pampa')
        ->assertOk()
        ->assertJsonFragment(['abbreviation' => 'PAMPA']);

    $this->actingAs($user)
        ->getJson(apiRoutePath('api/lab/upload/publications').'?query=lipid')
        ->assertOk()
        ->assertJsonFragment(['citation' => 'Doe et al. Lipid transport.']);
});

test('lab upload publication lookup endpoint returns europe pmc PMID records', function () {
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');

    Http::fake([
        'https://europepmc.test/search*' => Http::response([
            'hitCount' => 1,
            'resultList' => [
                'result' => [[
                    'id' => '4001',
                    'source' => 'MED',
                    'title' => 'EuropePMC membrane paper',
                    'doi' => '10.1000/eupmc',
                    'authorString' => 'Alpha B',
                    'journalInfo' => [
                        'journal' => ['title' => 'Membrane Journal'],
                        'yearOfPublication' => 2024,
                    ],
                ]],
            ],
        ], 200),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson(apiRoutePath('api/lab/upload/publications/lookup').'?query=membrane')
        ->assertOk()
        ->assertJsonFragment(['provider' => 'europe_pmc'])
        ->assertJsonFragment(['pmid' => '4001']);
});

test('lab upload endpoint stores dataset and upload queue and can create publication from pmid lookup', function () {
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');

    Http::fake([
        'https://europepmc.test/article/MED/4001*' => Http::response([
            'result' => [
                'id' => '4001',
                'source' => 'MED',
                'title' => 'EuropePMC upload paper',
                'doi' => '10.1093/database/baz078',
                'authorString' => 'Alpha B',
                'journalInfo' => [
                    'journal' => ['title' => 'Europe Journal'],
                    'yearOfPublication' => 2024,
                ],
            ],
        ], 200),
    ]);

    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');

    $user = User::factory()->create();
    $membrane = createApiMembrane();
    $method = createApiMethod();

    $response = $this->actingAs($user)
        ->post(apiRoutePath('api/lab/upload'), [
            'dataset_type' => Dataset::TYPE_PASSIVE,
            'method_id' => $method->id,
            'membrane_id' => $membrane->id,
            'publication_reference' => '4001',
            'publication_lookup_provider' => 'europe_pmc',
            'publication_lookup_source' => 'MED',
            'turnstile_token' => 'test-token',
            'file' => UploadedFile::fake()->create('interactions.csv', 100, 'text/csv'),
        ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.publication_id', Publication::query()->first()->id);

    $record = UploadQueue::query()->first();
    // Storing the record logs the upload itself, and — since a
    // KEY_UPLOAD_RECEIVED notification template exists — a second log entry
    // for the "upload received" notification sent to the uploader.
    expect($record->logs)->toHaveCount(2)
        ->and($record->logs->first()->type->value)->toBe('UPLOAD')
        ->and($record->logs->first()->state)->toBe(UploadQueue::STATE_UPLOADED)
        ->and($record->logs->last()->type->value)->toBe('NOTIFICATION');

    expect(Dataset::query()->count())->toBe(1)
        ->and(File::query()->count())->toBe(1)
        ->and(UploadQueue::query()->count())->toBe(1)
        ->and(Publication::query()->where('identifier', '4001')->where('identifier_source', 'MED')->exists())->toBeTrue();
});

test('lab upload publication lookup offers publications without PMID by their DOI', function () {
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');

    Http::fake([
        'https://europepmc.test/search*' => Http::response([
            'hitCount' => 2,
            'resultList' => [
                'result' => [
                    ['id' => 'PPR900001', 'source' => 'PPR', 'doi' => '10.26434/chemrxiv-2026-remote', 'title' => 'Remote membrane preprint'],
                    ['id' => 'PPR900002', 'source' => 'PPR', 'title' => 'Membrane preprint without DOI'],
                ],
            ],
        ], 200),
    ]);
    createApiPublication([
        'citation' => 'Novak et al. Membrane preprint.',
        'title' => 'Local membrane preprint',
        'doi' => '10.26434/chemrxiv-2026-local',
        'identifier' => null,
        'identifier_source' => null,
    ]);

    $response = $this->actingAs(User::factory()->create())
        ->getJson(apiRoutePath('api/lab/upload/publications/lookup').'?query=membrane')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    expect($response->json('data.0'))->toMatchArray([
        'reference' => '10.26434/chemrxiv-2026-local',
        'pmid' => null,
        'doi' => '10.26434/chemrxiv-2026-local',
        'is_local' => true,
    ])
        ->and($response->json('data.1'))->toMatchArray([
            'reference' => '10.26434/chemrxiv-2026-remote',
            'pmid' => null,
            'is_local' => false,
        ]);
});

test('lab upload publication lookup lists a paper once and normalises stored DOIs', function () {
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');

    Http::fake([
        'https://europepmc.test/search*' => Http::response([
            'hitCount' => 1,
            'resultList' => [
                'result' => [['id' => '4003', 'source' => 'MED', 'doi' => '10.1000/SHARED', 'title' => 'Shared membrane paper']],
            ],
        ], 200),
    ]);
    createApiPublication(['title' => 'Shared membrane paper', 'doi' => 'https://doi.org/10.1000/shared']);
    createApiPublication(['title' => 'Membrane paper without PMID or DOI']);

    $response = $this->actingAs(User::factory()->create())
        ->getJson(apiRoutePath('api/lab/upload/publications/lookup').'?query=membrane')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect($response->json('data.0'))->toMatchArray([
        'reference' => '10.1000/shared',
        'doi' => '10.1000/shared',
        'is_local' => true,
    ]);
});

test('lab upload endpoint does not report a failure to store the publication as not found', function () {
    config()->set('services.turnstile.enabled', false);
    config()->set('services.crossref.endpoint', 'https://crossref.test');
    Storage::fake('public');
    Http::fake(['https://crossref.test/works/*' => Http::response([
        'status' => 'ok',
        'message' => ['DOI' => '10.5555/new-preprint', 'title' => ['New preprint']],
    ])]);
    Publication::creating(fn () => throw new RuntimeException('Database unavailable.'));

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs(User::factory()->create())
        ->post(apiRoutePath('api/lab/upload'), [
            'dataset_type' => Dataset::TYPE_PASSIVE,
            'method_id' => createApiMethod()->id,
            'membrane_id' => createApiMembrane()->id,
            'publication_reference' => '10.5555/new-preprint',
            'turnstile_token' => 'test-token',
            'file' => UploadedFile::fake()->create('interactions.csv', 100, 'text/csv'),
        ], ['Accept' => 'application/json']))->toThrow(RuntimeException::class, 'Database unavailable.');
});

test('lab upload endpoint links a stored preprint picked by its DOI', function () {
    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');
    Http::fake();

    $preprint = createApiPublication([
        'doi' => '10.26434/chemrxiv-2026-abcde',
        'identifier' => null,
        'identifier_source' => null,
    ]);

    $this->actingAs(User::factory()->create())
        ->post(apiRoutePath('api/lab/upload'), [
            'dataset_type' => Dataset::TYPE_PASSIVE,
            'method_id' => createApiMethod()->id,
            'membrane_id' => createApiMembrane()->id,
            'publication_reference' => 'https://doi.org/10.26434/ChemRxiv-2026-ABCDE',
            'turnstile_token' => 'test-token',
            'file' => UploadedFile::fake()->create('interactions.csv', 100, 'text/csv'),
        ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.publication_id', $preprint->id);

    expect(Dataset::query()->first()->publications->pluck('id')->all())->toBe([$preprint->id])
        ->and(UploadQueue::query()->first()->logs->first()->payload['publication_reference'] ?? null)->toBe('10.26434/ChemRxiv-2026-ABCDE');
    Http::assertNothingSent();
});

test('lab upload endpoint still accepts the PMID field of forms opened before DOI support', function () {
    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');
    Http::fake();

    $publication = createApiPublication(['identifier' => '4002', 'identifier_source' => 'MED']);

    $this->actingAs(User::factory()->create())
        ->post(apiRoutePath('api/lab/upload'), [
            'dataset_type' => Dataset::TYPE_PASSIVE,
            'method_id' => createApiMethod()->id,
            'membrane_id' => createApiMembrane()->id,
            'publication_pmid' => '4002',
            'turnstile_token' => 'test-token',
            'file' => UploadedFile::fake()->create('interactions.csv', 100, 'text/csv'),
        ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.publication_id', $publication->id);
});

test('lab upload endpoint rejects a reference that is neither a PMID nor a DOI or that nobody knows', function (string $reference) {
    config()->set('services.turnstile.enabled', false);
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');
    config()->set('services.crossref.endpoint', 'https://crossref.test');
    Storage::fake('public');
    Http::fake([
        'https://crossref.test/*' => Http::response(['status' => 'error'], 404),
        'https://europepmc.test/*' => Http::response(['hitCount' => 0, 'resultList' => ['result' => []]]),
    ]);

    $this->actingAs(User::factory()->create())
        ->post(apiRoutePath('api/lab/upload'), [
            'dataset_type' => Dataset::TYPE_PASSIVE,
            'method_id' => createApiMethod()->id,
            'membrane_id' => createApiMembrane()->id,
            'publication_reference' => $reference,
            'turnstile_token' => 'test-token',
            'file' => UploadedFile::fake()->create('interactions.csv', 100, 'text/csv'),
        ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('publication_reference');

    expect(Dataset::query()->count())->toBe(0);
})->with([
    'free text' => ['membrane paper'],
    'unknown DOI' => ['10.5555/unknown-preprint'],
]);

test('lab upload says Europe PMC or CrossRef could not be reached instead of that the publication was not found', function (string $reference, Closure $response, string $message) {
    config()->set('services.europe_pmc.endpoint', 'https://europepmc.test');
    config()->set('services.crossref.endpoint', 'https://crossref.test');
    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');
    Http::fake([
        'https://europepmc.test/*' => $response(),
        'https://crossref.test/*' => $response(),
    ]);

    $this->actingAs(User::factory()->create())
        ->post(apiRoutePath('api/lab/upload'), [
            'dataset_type' => Dataset::TYPE_PASSIVE,
            'method_id' => createApiMethod()->id,
            'membrane_id' => createApiMembrane()->id,
            'publication_reference' => $reference,
            'turnstile_token' => 'test-token',
            'file' => UploadedFile::fake()->create('interactions.csv', 100, 'text/csv'),
        ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.publication_reference.0', $message);

    expect(UploadQueue::query()->count())->toBe(0)
        ->and(Publication::query()->count())->toBe(0);
})->with([
    'PMID, timeout' => ['4001', fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'Europe PMC could not be reached, so the publication could not be verified. Please try again in a few minutes.'],
    'PMID, server error (503)' => ['4001', fn () => Http::response('Service unavailable', 503), 'Europe PMC could not be reached, so the publication could not be verified. Please try again in a few minutes.'],
    'PMID, not found (404)' => ['4001', fn () => Http::response(['errMsg' => 'not found'], 404), 'Publication was not found in Europe PMC or CrossRef.'],
    'DOI, server error (503)' => ['10.5555/outage', fn () => Http::response('Service unavailable', 503), 'CrossRef and Europe PMC could not be reached, so the publication could not be verified. Please try again in a few minutes.'],
]);

test('lab upload my-uploads endpoint returns only authenticated user records', function () {
    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');

    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $membrane = createApiMembrane();
    $method = createApiMethod();
    $publication = createApiPublication();

    $datasetA = createApiDataset([
        'owner' => $userA,
        'membrane' => $membrane,
        'method' => $method,
        'publication' => $publication,
    ]);
    $datasetB = createApiDataset([
        'owner' => $userB,
        'membrane' => $membrane,
        'method' => $method,
        'publication' => $publication,
    ]);

    $fileA = File::query()->create([
        'path' => 'upload_queue/passive/a.csv',
        'name' => 'a.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('a'),
    ]);
    $fileB = File::query()->create([
        'path' => 'upload_queue/passive/b.csv',
        'name' => 'b.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('b'),
    ]);

    UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_PENDING,
        'file_id' => $fileA->id,
        'dataset_id' => $datasetA->id,
        'user_id' => $userA->id,
        'config' => [],
    ]);
    UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_ERROR,
        'file_id' => $fileB->id,
        'dataset_id' => $datasetB->id,
        'user_id' => $userB->id,
        'config' => [],
    ]);

    $this->actingAs($userA)
        ->getJson(apiRoutePath('api/lab/upload/my-uploads'))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.state_label', 'Pending upload')
        ->assertJsonStructure([
            'data' => [
                [
                    'logs' => [
                        '*' => ['message', 'context', 'type', 'state', 'timestamp'],
                    ],
                ],
            ],
        ]);
});

test('lab upload my-uploads endpoint limits pagination size to twenty records', function () {
    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');

    $user = User::factory()->create();
    $dataset = createApiDataset([
        'owner' => $user,
    ]);

    foreach (range(1, 25) as $index) {
        $file = File::query()->create([
            'path' => "upload_queue/passive/page-{$index}.csv",
            'name' => "page-{$index}.csv",
            'type' => File::TYPE_UPLOAD_PASSIVE,
            'storage' => 'public',
            'mime' => 'text/csv',
            'hash' => md5("page-{$index}"),
        ]);

        UploadQueue::query()->create([
            'type' => Dataset::TYPE_PASSIVE,
            'state' => UploadQueue::STATE_UPLOADED,
            'file_id' => $file->id,
            'dataset_id' => $dataset->id,
            'user_id' => $user->id,
            'config' => [],
        ]);
    }

    $this->actingAs($user)
        ->getJson(apiRoutePath('api/lab/upload/my-uploads').'?per_page=50')
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('meta.per_page', 20)
        ->assertJsonPath('meta.total', 25)
        ->assertJsonPath('meta.last_page', 2);

    $this->actingAs($user)
        ->getJson(apiRoutePath('api/lab/upload/my-uploads').'?per_page=50&page=2')
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.current_page', 2);
});

test('lab upload my-uploads endpoint handles legacy scalar log buckets', function () {
    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');

    $user = User::factory()->create();
    $dataset = createApiDataset([
        'owner' => $user,
    ]);

    $file = File::query()->create([
        'path' => 'upload_queue/passive/legacy.csv',
        'name' => 'legacy.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('legacy'),
    ]);

    $record = UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_ERROR,
        'file_id' => $file->id,
        'dataset_id' => $dataset->id,
        'user_id' => $user->id,
        'config' => [],
    ]);

    DB::table('upload_queue')
        ->where('id', $record->id)
        ->update([
            'logs' => json_encode([
                'error' => 'Legacy validation failed.',
                'warning' => 'Legacy warning.',
            ]),
        ]);

    $this->actingAs($user)
        ->getJson(apiRoutePath('api/lab/upload/my-uploads'))
        ->assertOk()
        ->assertJsonPath('data.0.logs.0.message', 'Legacy validation failed.')
        ->assertJsonPath('data.0.logs.0.state_label', null)
        ->assertJsonPath('data.0.logs.1.message', 'Legacy warning.');
});

test('lab upload reupload endpoint accepts replacement only for own error record', function () {
    config()->set('services.turnstile.enabled', false);
    Storage::fake('public');

    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $dataset = createApiDataset([
        'owner' => $user,
    ]);

    $oldFile = File::query()->create([
        'path' => 'upload_queue/passive/old.csv',
        'name' => 'old.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('old'),
    ]);

    $record = UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_ERROR,
        'file_id' => $oldFile->id,
        'dataset_id' => $dataset->id,
        'user_id' => $user->id,
        'config' => [
            'validated_rows' => 15,
        ],
    ]);

    $this->actingAs($otherUser)
        ->post(apiRoutePath("api/lab/upload/{$record->id}/reupload"), [
            'file' => UploadedFile::fake()->create('other.csv', 40, 'text/csv'),
        ])
        ->assertForbidden();

    $this->actingAs($user)
        ->post(apiRoutePath("api/lab/upload/{$record->id}/reupload"), [
            'file' => UploadedFile::fake()->create('fixed.csv', 40, 'text/csv'),
        ])
        ->assertOk()
        ->assertJsonPath('data.state', UploadQueue::STATE_UPLOADED);

    $record->refresh();
    expect($record->state)->toBe(UploadQueue::STATE_UPLOADED)
        ->and($record->file_id)->not->toBe($oldFile->id);
});

test('lab upload configure preview and validate endpoints work for uploaded record', function () {
    fakePublicStorageForTests();

    $user = User::factory()->create();
    $dataset = createApiDataset(['owner' => $user, 'type' => Dataset::TYPE_PASSIVE]);

    Storage::disk('public')->put('upload_queue/passive/config.csv', "SMILES,Gpen\nCCO,1.25\n");

    $file = File::query()->create([
        'path' => 'upload_queue/passive/config.csv',
        'name' => 'config.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('config'),
    ]);

    $record = UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_UPLOADED,
        'file_id' => $file->id,
        'dataset_id' => $dataset->id,
        'user_id' => $user->id,
        'config' => [],
    ]);

    $this->actingAs($user)
        ->getJson(apiRoutePath("api/lab/upload/{$record->id}/configure/preview").'?separator=,&skip_first_row=1')
        ->assertOk()
        ->assertJsonPath('data.ok', true)
        ->assertJsonPath('data.preview_rows.0.0', 'CCO');

    $this->actingAs($user)
        ->postJson(apiRoutePath("api/lab/upload/{$record->id}/configure/validate"), [
            'separator' => ',',
            'skip_first_row' => 1,
            'attributes' => ['smiles', 'g_pen'],
        ])
        ->assertOk()
        ->assertJsonPath('data.config.quick_validation_ok', true);
});

test('lab upload enqueue endpoint moves configured record to pending state', function () {
    fakePublicStorageForTests();

    $user = User::factory()->create();
    $dataset = createApiDataset(['owner' => $user, 'type' => Dataset::TYPE_PASSIVE]);

    Storage::disk('public')->put('upload_queue/passive/queued.csv', "SMILES,Gpen\nCCO,1.25\n");

    $file = File::query()->create([
        'path' => 'upload_queue/passive/queued.csv',
        'name' => 'queued.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('queued'),
    ]);

    $record = UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_CONFIGURED,
        'file_id' => $file->id,
        'dataset_id' => $dataset->id,
        'user_id' => $user->id,
        'config' => [
            'separator' => ',',
            'skip_first_row' => 1,
            'attributes' => ['smiles', 'g_pen'],
            'quick_validation_ok' => true,
        ],
    ]);

    $this->actingAs($user)
        ->postJson(apiRoutePath("api/lab/upload/{$record->id}/enqueue"))
        ->assertOk()
        ->assertJsonPath('data.state', UploadQueue::STATE_PENDING);

    // QUEUE_CONNECTION=sync means ProcessUploadQueueRecord runs inline as
    // part of the request above, not later — by the time we refresh, a
    // valid upload has already been fully auto-validated and is correctly
    // sitting at STATE_REVIEW_REQUIRED (every upload needs admin review
    // before import), not still at the PENDING state the endpoint response
    // reported immediately after enqueueing.
    $record->refresh();
    expect($record->state)->toBe(UploadQueue::STATE_REVIEW_REQUIRED);
});

test('lab upload cancel endpoint removes uploaded file and marks own record as canceled', function () {
    Storage::fake('public');

    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $dataset = createApiDataset(['owner' => $user, 'type' => Dataset::TYPE_PASSIVE]);
    Storage::disk('public')->put('upload_queue/passive/cancel.csv', "SMILES,Gpen\nCCO,1.23\n");

    $file = File::query()->create([
        'path' => 'upload_queue/passive/cancel.csv',
        'name' => 'cancel.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('cancel'),
    ]);

    $record = UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_UPLOADED,
        'file_id' => $file->id,
        'dataset_id' => $dataset->id,
        'user_id' => $user->id,
        'config' => [],
    ]);

    $this->actingAs($otherUser)
        ->postJson(apiRoutePath("api/lab/upload/{$record->id}/cancel"))
        ->assertForbidden();

    $this->actingAs($user)
        ->postJson(apiRoutePath("api/lab/upload/{$record->id}/cancel"))
        ->assertOk()
        ->assertJsonPath('data.state', UploadQueue::STATE_CANCELED);

    $record->refresh();
    expect($record->state)->toBe(UploadQueue::STATE_CANCELED)
        ->and(Storage::disk('public')->exists('upload_queue/passive/cancel.csv'))->toBeFalse()
        ->and($record->config['uploaded_file_deleted'] ?? false)->toBeTrue()
        ->and($record->logs->last()->message)->toBe('Record was canceled by user and uploaded file was deleted.');
});

test('lab upload cancel endpoint allows foreign record for user with upload_queue.manage.all permission', function () {
    Storage::fake('public');

    $owner = User::factory()->create();
    $manager = User::factory()->create();
    $dataset = createApiDataset(['owner' => $owner, 'type' => Dataset::TYPE_PASSIVE]);

    $permission = Permission::query()->firstOrCreate(
        [
            'name' => PermissionEnums::UPLOAD_QUEUE_MANAGE_ALL->value,
            'guard_name' => 'web',
        ],
        [
            'description' => PermissionEnums::UPLOAD_QUEUE_MANAGE_ALL->description(),
        ],
    );
    $manager->givePermissionTo($permission);

    Storage::disk('public')->put('upload_queue/passive/cancel-by-manager.csv', "SMILES,Gpen\nCCO,1.23\n");

    $file = File::query()->create([
        'path' => 'upload_queue/passive/cancel-by-manager.csv',
        'name' => 'cancel-by-manager.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('cancel-by-manager'),
    ]);

    $record = UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_UPLOADED,
        'file_id' => $file->id,
        'dataset_id' => $dataset->id,
        'user_id' => $owner->id,
        'config' => [],
    ]);

    $this->actingAs($manager)
        ->postJson(apiRoutePath("api/lab/upload/{$record->id}/cancel"))
        ->assertOk()
        ->assertJsonPath('data.state', UploadQueue::STATE_CANCELED);

    $record->refresh();
    expect($record->state)->toBe(UploadQueue::STATE_CANCELED)
        ->and(Storage::disk('public')->exists('upload_queue/passive/cancel-by-manager.csv'))->toBeFalse();
});

test('lab upload revert endpoint moves pending record back to configured state', function () {
    $user = User::factory()->create();
    $dataset = createApiDataset(['owner' => $user, 'type' => Dataset::TYPE_PASSIVE]);

    $file = File::query()->create([
        'path' => 'upload_queue/passive/revert.csv',
        'name' => 'revert.csv',
        'type' => File::TYPE_UPLOAD_PASSIVE,
        'storage' => 'public',
        'mime' => 'text/csv',
        'hash' => md5('revert'),
    ]);

    $record = UploadQueue::query()->create([
        'type' => Dataset::TYPE_PASSIVE,
        'state' => UploadQueue::STATE_PENDING,
        'file_id' => $file->id,
        'dataset_id' => $dataset->id,
        'user_id' => $user->id,
        'config' => [
            'quick_validation_ok' => true,
            'detailed_validation_ok' => false,
        ],
    ]);

    $this->actingAs($user)
        ->postJson(apiRoutePath("api/lab/upload/{$record->id}/revert"))
        ->assertOk()
        ->assertJsonPath('data.state', UploadQueue::STATE_CONFIGURED);

    $record->refresh();
    expect($record->state)->toBe(UploadQueue::STATE_CONFIGURED);
});
