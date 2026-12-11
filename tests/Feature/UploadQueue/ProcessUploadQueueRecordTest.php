<?php

require_once __DIR__.'/upload_pipeline_helpers.php';

use App\Jobs\ProcessUploadQueueRecord;
use App\Models\InteractionActive;
use App\Models\InteractionPassive;
use App\Models\Publication;
use App\Models\QueuedNotification;
use App\Models\Structure;
use App\Models\UploadQueue;
use App\Models\User;
use App\Services\LabUploadAdminDigestQueue;
use App\Services\PublicationReferenceResolver;
use App\Services\UploadQueueDetailedValidator;
use App\Services\UploadQueueDuplicateInteractionChecker;
use App\ValueObjects\UploadQueueConfig;
use Modules\References\EuropePMC\Enums\Sources;

/*
 * The upload worker end to end: detailed validation, the stop for the
 * administrators' review, the import and the error paths, with the chemistry
 * services faked (see fakeUploadChemistryServices()).
 */

beforeEach(function () {
    fakePublicStorageForTests();
    fakeUploadChemistryServices(invalidSmiles: ['not-a-smiles']);
});

const PASSIVE_UPLOAD_CSV = "SMILES,Gpen,+/- Gpen,LogK,Temperature\nCCO,-12.345,0.2,1.5,25\nc1ccccc1,-8.1,,0.9,25\n";

const PASSIVE_UPLOAD_COLUMNS = ['smiles', 'g_pen', 'g_pen_acc', 'logk', 'temperature'];

/**
 * @return array<string, true>
 */
function approvedUploadConfig(): array
{
    return [
        UploadQueueConfig::DETAILED_VALIDATION_OK => true,
        UploadQueueConfig::ADMIN_REVIEW_APPROVED => true,
    ];
}

/**
 * Every log message of the record, since a status update log entry follows
 * the error that changed the state.
 */
function uploadLogMessages(UploadQueue $record): string
{
    return $record->logs->pluck('message')->implode("\n");
}

test('a valid passive upload passes detailed validation and waits for the administrators', function () {
    $record = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_REVIEW_REQUIRED)
        ->and($record->config->detailedValidationPassed())->toBeTrue()
        ->and(InteractionPassive::query()->count())->toBe(0)
        ->and(QueuedNotification::query()
            ->where('group_key', LabUploadAdminDigestQueue::GROUP)
            ->where('event', LabUploadAdminDigestQueue::EVENT_REVIEW_REQUIRED)
            ->where('notifiable_id', $record->id)
            ->exists())->toBeTrue();
});

test('an approved passive upload imports every row into its dataset', function () {
    $record = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, config: approvedUploadConfig());

    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->state)->toBe(UploadQueue::STATE_DONE);

    $interactions = InteractionPassive::query()->where('dataset_id', $record->dataset_id)->with('structure')->get();

    expect($interactions)->toHaveCount(2)
        ->and($interactions->pluck('structure.canonical_smiles')->sort()->values()->all())
        ->toBe(['canon:CCO', 'canon:c1ccccc1']);

    $ethanol = $interactions->firstWhere('structure.canonical_smiles', 'canon:CCO');

    expect((float) $ethanol->gpen)->toBe(-12.35)
        ->and((float) $ethanol->gpen_accuracy)->toBe(0.2)
        ->and((float) $ethanol->temperature)->toBe(25.0);
});

test('the same molecule in another atom order is stored once and joins its converted record', function () {
    // RDKit writes one form for every atom order of benzyl alcohol, and the
    // stored record was converted to that form from its old aromatic one.
    fakeUploadChemistryServices(canonicalForms: [
        'OCc1ccccc1' => 'OCC1=CC=CC=C1',
        'c1ccc(CO)cc1' => 'OCC1=CC=CC=C1',
    ]);
    $stored = createApiStructure(['canonical_smiles' => 'OCC1=CC=CC=C1', 'identifier' => 'MM00099']);
    $record = createConfiguredUpload(
        "SMILES,Gpen,+/- Gpen,LogK,Temperature\nOCc1ccccc1,-1.1,0.2,1.5,25\nc1ccc(CO)cc1,-2.2,0.2,1.5,30\n",
        PASSIVE_UPLOAD_COLUMNS,
        config: approvedUploadConfig(),
    );

    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->state)->toBe(UploadQueue::STATE_DONE)
        ->and(Structure::withTrashed()->count())->toBe(1)
        ->and(InteractionPassive::query()->where('dataset_id', $record->dataset_id)->pluck('structure_id')->unique()->all())
        ->toBe([$stored->id]);
});

test('an approved active upload imports IC50 values with their accuracy', function () {
    $protein = createApiProtein(['uniprot_id' => 'P08183']);
    $record = createConfiguredUpload(
        "SMILES,Target,Ic50,+/- Ic50\nCCO,P08183,0.5,0.1\n",
        ['smiles', 'active_target', 'Ic50', 'ic50_acc'],
        UploadQueue::TYPE_ACTIVE_DATASET,
        config: approvedUploadConfig(),
    );

    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->state)->toBe(UploadQueue::STATE_DONE);

    $interaction = InteractionActive::query()->where('dataset_id', $record->dataset_id)->sole();

    expect($interaction->protein_id)->toBe($protein->id)
        ->and((float) $interaction->ic50)->toBe(0.5)
        ->and((float) $interaction->ic50_accuracy)->toBe(0.1);
});

test('rows with invalid values fail the upload and name the offending lines', function () {
    $record = createConfiguredUpload(
        "SMILES,Gpen\nCCO,-12.3\nnot-a-smiles,-8.1\nCCN,low\n",
        ['smiles', 'g_pen'],
    );

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();
    $message = uploadLogMessages($record);

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and($message)->toContain('Line 3: Column SMILES contains invalid SMILES string.')
        ->and($message)->toContain('Line 4: Column Gpen must be a number.')
        ->and(InteractionPassive::query()->count())->toBe(0);
});

test('an upload whose every row is invalid reports the line errors', function () {
    $record = createConfiguredUpload("SMILES,Gpen\nnot-a-smiles,-8.1\nCCN,low\n", ['smiles', 'g_pen']);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($record))->toContain('Line 2: Column SMILES contains invalid SMILES string.')
        ->and(uploadLogMessages($record))->toContain('Line 3: Column Gpen must be a number.')
        ->and(uploadLogMessages($record))->not->toContain('File does not contain rows for validation.');
});

test('an upload without data rows fails', function () {
    $record = createConfiguredUpload("SMILES,Gpen\n", ['smiles', 'g_pen']);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($record))->toContain('File does not contain rows for validation.');
});

test('an upload without any interaction value column fails', function () {
    $record = createConfiguredUpload("SMILES,Temperature\nCCO,25\n", ['smiles', 'temperature']);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($record))->toContain('At least one passive interaction value column is required');
});

test('rows whose column count differs from the header fail the upload', function () {
    $record = createConfiguredUpload("SMILES,Gpen\nCCO,-12.3,extra\n", ['smiles', 'g_pen']);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($record))->toContain('Line 2: number of values does not match header column count.');
});

test('an upload that only repeats interactions already in the dataset fails with nothing to import', function () {
    $first = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, config: approvedUploadConfig());
    ProcessUploadQueueRecord::dispatchSync($first->id);

    $repeat = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, dataset: $first->dataset);
    ProcessUploadQueueRecord::dispatchSync($repeat->id);

    $repeat->refresh();

    expect($repeat->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($repeat))->toContain('There is nothing to import.')
        ->and(InteractionPassive::query()->where('dataset_id', $first->dataset_id)->count())->toBe(2);
});

test('records that are not pending or running are left alone', function (int $state) {
    $record = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, attributes: ['state' => $state]);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->state)->toBe($state);
})->with([
    'review required' => UploadQueue::STATE_REVIEW_REQUIRED,
    'done' => UploadQueue::STATE_DONE,
    'canceled' => UploadQueue::STATE_CANCELED,
]);

test('an upload with UniChem identifiers waits while UniChem is unreachable', function () {
    fakeUploadChemistryServices(knownUnichemIds: ['702'], unichemReachable: false);
    $record = createConfiguredUpload("SMILES,PubChem,Gpen\nCCO,702,-12.3\n", ['smiles', 'pubchem', 'g_pen']);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and($record->config->detailedValidationPassed())->toBeFalse()
        ->and(uploadLogMessages($record))->toContain('UniChem API is not reachable');
});

test('reverting an imported upload removes the interactions of its dataset', function () {
    $record = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, config: approvedUploadConfig());
    ProcessUploadQueueRecord::dispatchSync($record->id);

    $this->actingAs(User::factory()->create());
    $record->refresh()->revert();

    expect($record->refresh()->state)->toBe(UploadQueue::STATE_CONFIGURED)
        ->and(InteractionPassive::withTrashed()->where('dataset_id', $record->dataset_id)->count())->toBe(0)
        ->and(Structure::query()->where('canonical_smiles', 'canon:CCO')->exists())->toBeTrue();
});

test('a validation resumed from a checkpoint keeps the errors found before it', function () {
    $record = createConfiguredUpload("SMILES,Gpen\nCCN,low\nCCO,-12.3\nCCC,-1\n", ['smiles', 'g_pen']);
    $validator = app(UploadQueueDetailedValidator::class);

    $first = $validator->validate($record, now()->subSecond());

    expect($first['deferred'] ?? false)->toBeTrue();

    $resumed = $validator->validate($record->refresh());

    expect($resumed['ok'])->toBeFalse()
        ->and($resumed['errors'])->toContain('Line 2: Column Gpen must be a number.');
});

test('the same compound in another membrane is not a duplicate', function () {
    $first = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, config: approvedUploadConfig());
    ProcessUploadQueueRecord::dispatchSync($first->id);

    $publication = $first->dataset->publications()->first();
    $otherMembrane = createApiDataset(['publication' => $publication, 'method' => $first->dataset->method]);
    $sameMembraneAndMethod = createApiDataset([
        'publication' => $publication,
        'membrane' => $first->dataset->membrane,
        'method' => $first->dataset->method,
    ]);

    $intoOtherMembrane = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, dataset: $otherMembrane);
    ProcessUploadQueueRecord::dispatchSync($intoOtherMembrane->id);

    $intoSameMembrane = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, dataset: $sameMembraneAndMethod);
    ProcessUploadQueueRecord::dispatchSync($intoSameMembrane->id);

    expect($intoOtherMembrane->refresh()->state)->toBe(UploadQueue::STATE_REVIEW_REQUIRED)
        ->and($intoSameMembrane->refresh()->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($intoSameMembrane))->toContain('There is nothing to import.');
});

test('a row whose publication is not in the database yet is never a duplicate', function () {
    $first = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS, config: approvedUploadConfig());
    ProcessUploadQueueRecord::dispatchSync($first->id);

    $existing = InteractionPassive::query()->where('dataset_id', $first->dataset_id)->firstOrFail();

    $duplicate = app(UploadQueueDuplicateInteractionChecker::class)->check($first->refresh(), [
        'structure_id' => $existing->structure_id,
        'publication_id' => -1,
        'temperature' => $existing->temperature,
        'gpen' => 1.0,
    ], ['gpen']);

    expect($duplicate)->toBeNull();
});

/**
 * A passive upload naming a publication by PubMed ID in every row. The IDs
 * are random: a PubMed ID found once stays known to the worker process (see
 * PublicationReferenceResolver::referenceExists()).
 *
 * @return array{0: string, 1: array<int, string>, 2: array<int, string>}
 */
function referencedUploadCsv(int $rows = 2): array
{
    $pmids = array_map(fn (): string => (string) random_int(10_000_000, 99_999_999), range(1, $rows));
    $smiles = ['CCO', 'c1ccccc1', 'CCN', 'CCC'];
    $lines = array_map(fn (string $pmid, int $index): string => "{$smiles[$index]},-12.3,{$pmid}", $pmids, array_keys($pmids));

    return ["SMILES,Gpen,Primary ref.\n".implode("\n", $lines)."\n", ['smiles', 'g_pen', 'primaryReference'], $pmids];
}

test('an upload waits for EuropePMC instead of calling its references unknown, and finishes once it answers', function (string $outage) {
    fakeUploadChemistryServices(europePmc: $outage);
    [$csv, $columns, $pmids] = referencedUploadCsv();
    $record = createConfiguredUpload($csv, $columns);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and($record->config->detailedValidationPassed())->toBeFalse()
        ->and($record->config->externalServiceRetries())->toBe(1)
        ->and(uploadLogMessages($record))->toContain('EuropePMC could not be reached. Upload processing will be retried in 10 minutes.')
        ->and(uploadLogMessages($record))->toContain("Line 2: Publication reference '{$pmids[0]}' could not be verified because EuropePMC could not be reached")
        ->and(uploadLogMessages($record))->not->toContain('unknown publication reference');

    fakeUploadChemistryServices(europePmc: 'up');
    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_REVIEW_REQUIRED)
        ->and($record->config->detailedValidationPassed())->toBeTrue()
        ->and($record->config->externalServiceRetries())->toBe(0);
})->with([
    'server error (503)' => 'down',
    'timeout' => 'timeout',
]);

test('a PubMed ID EuropePMC does not know still fails the upload as unknown', function () {
    fakeUploadChemistryServices(europePmc: 'missing');
    [$csv, $columns, $pmids] = referencedUploadCsv(1);
    $record = createConfiguredUpload($csv, $columns);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and($record->config->externalServiceRetries())->toBe(0)
        ->and(uploadLogMessages($record))->toContain("Line 2: Column Primary ref. contains unknown publication reference '{$pmids[0]}'.")
        ->and(uploadLogMessages($record))->not->toContain('could not be reached');
});

test('an upload fails naming the unreachable service once the retries are used up', function () {
    fakeUploadChemistryServices(europePmc: 'down');
    [$csv, $columns, $pmids] = referencedUploadCsv(1);
    $record = createConfiguredUpload($csv, $columns, config: [
        UploadQueueConfig::EXTERNAL_SERVICE_RETRIES => 12,
        UploadQueueConfig::EXTERNAL_SERVICE_RETRY_POSITION => 'detailed_validation:2',
    ]);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($record))->toContain('Upload processing stopped because EuropePMC could not be reached, not even after 12 retries over 2 hours.')
        ->and(uploadLogMessages($record))->toContain("Line 2: Publication reference '{$pmids[0]}' could not be verified because EuropePMC could not be reached (EuropePMC answered with HTTP 503).")
        ->and(uploadLogMessages($record))->not->toContain('unknown publication reference')
        ->and(QueuedNotification::query()
            ->where('group_key', LabUploadAdminDigestQueue::GROUP)
            ->where('event', LabUploadAdminDigestQueue::EVENT_PROCESSING_ERROR)
            ->where('notifiable_id', $record->id)
            ->exists())->toBeTrue();
});

test('retries count the outages at one row, so an outage at a later row starts again from one', function () {
    [$csv, $columns, $pmids] = referencedUploadCsv();
    expect(app(PublicationReferenceResolver::class)->referenceExists($pmids[0]))->toBeTrue();
    fakeUploadChemistryServices(europePmc: 'down');
    // Eleven retries were spent at line 2 earlier; line 2 has been checked since.
    $record = createConfiguredUpload($csv, $columns, config: [
        UploadQueueConfig::EXTERNAL_SERVICE_RETRIES => 11,
        UploadQueueConfig::EXTERNAL_SERVICE_RETRY_POSITION => 'detailed_validation:2',
    ]);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and($record->config->externalServiceRetries())->toBe(1)
        ->and($record->config->externalServiceRetryPosition())->toBe('detailed_validation:3');

    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->config->externalServiceRetries())->toBe(2)
        ->and($record->config->externalServiceRetryPosition())->toBe('detailed_validation:3');
});

test('an import interrupted after some rows keeps them, gives their structures identifiers and imports the rest later', function () {
    [$csv, $columns, $pmids] = referencedUploadCsv();
    // The first row's publication is in the database, so only the second row asks EuropePMC.
    Publication::factory()->create(['identifier' => $pmids[0], 'identifier_source' => Sources::MED->value, 'doi' => null]);
    fakeUploadChemistryServices(europePmc: 'down');
    $record = createConfiguredUpload($csv, $columns, config: approvedUploadConfig());

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();
    $imported = InteractionPassive::query()->where('dataset_id', $record->dataset_id)->get();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and($record->config->processingProgress()['phase'])->toBe('import')
        ->and($record->config->processingProgress()['next_line'])->toBe(3)
        ->and($imported)->toHaveCount(1)
        ->and(Structure::query()->find($imported->first()->structure_id)->identifier)->not->toBeNull()
        ->and(uploadLogMessages($record))->toContain("Line 3: Publication reference '{$pmids[1]}' could not be verified");

    fakeUploadChemistryServices(europePmc: 'up');
    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->state)->toBe(UploadQueue::STATE_DONE)
        ->and(InteractionPassive::query()->where('dataset_id', $record->dataset_id)->count())->toBe(2);
});

test('an import that runs out of retries says which rows were imported', function () {
    [$csv, $columns, $pmids] = referencedUploadCsv();
    Publication::factory()->create(['identifier' => $pmids[0], 'identifier_source' => Sources::MED->value, 'doi' => null]);
    fakeUploadChemistryServices(europePmc: 'down');
    $record = createConfiguredUpload($csv, $columns, config: [
        ...approvedUploadConfig(),
        UploadQueueConfig::EXTERNAL_SERVICE_RETRIES => 12,
        UploadQueueConfig::EXTERNAL_SERVICE_RETRY_POSITION => 'import:3',
    ]);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($record))->toContain('The rows before line 3 were imported, the others were not.')
        ->and(InteractionPassive::query()->where('dataset_id', $record->dataset_id)->count())->toBe(1);
});

test('an upload that runs out of job attempts during an outage says which service it waited for', function () {
    fakeUploadChemistryServices(europePmc: 'down');
    [$csv, $columns, $pmids] = referencedUploadCsv(1);
    $record = createConfiguredUpload($csv, $columns);
    $job = new ProcessUploadQueueRecord($record->id);
    // This run is the job's last attempt.
    $job->tries = 1;

    dispatch_sync($job);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_ERROR)
        ->and(uploadLogMessages($record))->toContain('Upload processing stopped because EuropePMC could not be reached and the upload has used all 1 attempts of its processing.')
        ->and(uploadLogMessages($record))->toContain("Line 2: Publication reference '{$pmids[0]}' could not be verified")
        ->and(uploadLogMessages($record))->not->toContain('attempted too many times');
});

test('a validation interrupted by an outage resumes at the row it could not check', function () {
    [$csv, $columns, $pmids] = referencedUploadCsv();
    // The first reference was found before EuropePMC went down.
    expect(app(PublicationReferenceResolver::class)->referenceExists($pmids[0]))->toBeTrue();
    fakeUploadChemistryServices(europePmc: 'down');
    $record = createConfiguredUpload($csv, $columns);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $progress = $record->refresh()->config->processingProgress();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and($progress['phase'])->toBe('detailed_validation')
        ->and($progress['next_line'])->toBe(3)
        ->and($progress['validated_rows'])->toBe(1)
        ->and(uploadLogMessages($record))->toContain("Line 3: Publication reference '{$pmids[1]}' could not be verified");
});

test('an approved upload waits for EuropePMC during the import and imports every row once it answers', function () {
    fakeUploadChemistryServices(europePmc: 'down');
    [$csv, $columns] = referencedUploadCsv();
    $record = createConfiguredUpload($csv, $columns, config: approvedUploadConfig());

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and($record->config->processingProgress()['phase'])->toBe('import')
        ->and($record->config->processingProgress()['next_line'])->toBe(2)
        ->and(InteractionPassive::query()->where('dataset_id', $record->dataset_id)->count())->toBe(0)
        ->and(uploadLogMessages($record))->toContain('EuropePMC could not be reached. Upload processing will be retried in 10 minutes.');

    fakeUploadChemistryServices(europePmc: 'up');
    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->state)->toBe(UploadQueue::STATE_DONE)
        ->and(InteractionPassive::query()->where('dataset_id', $record->dataset_id)->count())->toBe(2);
});

test('an upload waits for ChEBI instead of calling its identifiers unknown', function () {
    fakeUploadChemistryServices(chebi: 'down');
    $chebiId = 'CHEBI:'.random_int(100_000, 999_999);
    $record = createConfiguredUpload("SMILES,ChEBI,Gpen\nCCO,{$chebiId},-12.3\n", ['smiles', 'chebi', 'g_pen']);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and(uploadLogMessages($record))->toContain("Line 2: ChEBI ID '{$chebiId}' could not be verified because ChEBI could not be reached (ChEBI answered with HTTP 503).")
        ->and(uploadLogMessages($record))->not->toContain('unknown ID');

    fakeUploadChemistryServices(chebi: 'up');
    ProcessUploadQueueRecord::dispatchSync($record->id);

    expect($record->refresh()->state)->toBe(UploadQueue::STATE_REVIEW_REQUIRED);
});

test('an upload waits for RDKit instead of calling its SMILES invalid', function () {
    fakeUploadChemistryServices(rdkit: 'down');
    $record = createConfiguredUpload(PASSIVE_UPLOAD_CSV, PASSIVE_UPLOAD_COLUMNS);

    ProcessUploadQueueRecord::dispatchSync($record->id);

    $record->refresh();

    expect($record->state)->toBe(UploadQueue::STATE_RUNNING)
        ->and(uploadLogMessages($record))->toContain("Line 2: SMILES 'CCO' could not be verified because RDKit could not be reached (RDKit answered with HTTP 503).")
        ->and(uploadLogMessages($record))->not->toContain('invalid SMILES');
});
