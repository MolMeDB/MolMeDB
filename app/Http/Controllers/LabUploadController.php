<?php

namespace App\Http\Controllers;

use App\Enums\UploadQueueLogContextEnums;
use App\Enums\UploadQueueLogTypeEnums;
use App\Exceptions\PublicationReferenceNotFoundException;
use App\Http\Requests\Feedback\RequestFeedbackEmailVerificationRequest;
use App\Http\Requests\Feedback\VerifyFeedbackEmailRequest;
use App\Http\Requests\Lab\LookupPublicationRequest;
use App\Http\Requests\Lab\PreviewLabUploadConfigRequest;
use App\Http\Requests\Lab\ReuploadLabUploadRequest;
use App\Http\Requests\Lab\StoreLabUploadRequest;
use App\Http\Requests\Lab\ValidateLabUploadConfigRequest;
use App\Http\Resources\UploadQueueResource;
use App\Http\Resources\UserResource;
use App\Mail\UploadEmailVerificationMail;
use App\Models\Dataset;
use App\Models\FeedbackEmailVerification;
use App\Models\File;
use App\Models\Filesystem;
use App\Models\Membrane;
use App\Models\Method;
use App\Models\NotificationTemplate;
use App\Models\Publication;
use App\Models\UploadQueue;
use App\Services\EmailLoginService;
use App\Services\External\ExternalServiceUnavailableException;
use App\Services\LabUploadAdminDigestQueue;
use App\Services\NotificationService;
use App\Services\PublicationReferenceResolver;
use App\Services\UploadQueueFrontendConfigurator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\References\EuropePMC\Enums\Query\SortBy;
use Modules\References\EuropePMC\Enums\Query\SortOrder;
use Modules\References\EuropePMC\Enums\Sources;
use Modules\References\EuropePMC\EuropePMC;
use Modules\References\Models\Record;
use Throwable;

class LabUploadController extends Controller
{
    private const CODE_ATTEMPTS_LIMIT = 5;

    public function requestEmailVerification(RequestFeedbackEmailVerificationRequest $request): JsonResponse
    {
        $email = Str::lower($request->validated('email'));

        $code = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes(15);

        FeedbackEmailVerification::query()->create([
            'email' => $email,
            'code_hash' => Hash::make($code),
            'expires_at' => $expiresAt,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        Mail::to($email)->queue(new UploadEmailVerificationMail($code, $expiresAt));

        return response()->json([
            'message' => 'Verification code has been sent.',
            'expires_at' => $expiresAt->toISOString(),
        ]);
    }

    public function verifyEmail(VerifyFeedbackEmailRequest $request): JsonResponse
    {
        $data = $request->validated();
        $email = Str::lower($data['email']);

        $verification = FeedbackEmailVerification::query()
            ->where('email', $email)
            ->whereNull('verified_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest()
            ->first();

        if (! $verification) {
            throw ValidationException::withMessages([
                'code' => ['Verification code is invalid or has expired.'],
            ]);
        }

        if ($verification->attempts >= self::CODE_ATTEMPTS_LIMIT) {
            throw ValidationException::withMessages([
                'code' => ['Too many invalid attempts. Please request a new code.'],
            ]);
        }

        if (! Hash::check($data['code'], $verification->code_hash)) {
            $verification->increment('attempts');

            throw ValidationException::withMessages([
                'code' => ['Verification code is invalid or has expired.'],
            ]);
        }

        $user = app(EmailLoginService::class)->authenticate($request, $verification, $email);

        return response()->json([
            'data' => UserResource::make($user)->resolve($request),
            'meta' => [
                'session_expires_at' => now()
                    ->addMinutes((int) config('session.lifetime'))
                    ->toISOString(),
            ],
        ]);
    }

    public function membranes(Request $request): JsonResponse
    {
        $query = trim($request->string('query')->toString());

        $records = Membrane::query()
            ->select(['id', 'abbreviation', 'name'])
            ->when($query !== '', function ($builder) use ($query) {
                $search = mb_strtolower($query);

                return $builder->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(abbreviation) LIKE ?', ['%'.$search.'%']);
            })
            ->orderBy('abbreviation')
            ->limit(25)
            ->get();

        return response()->json(['data' => $records]);
    }

    public function methods(Request $request): JsonResponse
    {
        $query = trim($request->string('query')->toString());

        $records = Method::query()
            ->select(['id', 'abbreviation', 'name'])
            ->when($query !== '', function ($builder) use ($query) {
                $search = mb_strtolower($query);

                return $builder->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(abbreviation) LIKE ?', ['%'.$search.'%']);
            })
            ->orderBy('abbreviation')
            ->limit(25)
            ->get();

        return response()->json(['data' => $records]);
    }

    public function publications(Request $request): JsonResponse
    {
        $query = trim($request->string('query')->toString());

        $records = Publication::query()
            ->select(['id', 'citation', 'title', 'doi', 'identifier', 'identifier_source'])
            ->when($query !== '', function ($builder) use ($query) {
                $search = mb_strtolower($query);

                return $builder->whereRaw('LOWER(citation) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(title) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(doi) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(identifier) LIKE ?', ['%'.$search.'%']);
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return response()->json(['data' => $records]);
    }

    /**
     * Publications the uploader can pick, named by PubMed ID or, when they have
     * none (preprints such as ChemRxiv), by DOI: those stored in MolMeDB first,
     * then Europe PMC hits.
     */
    public function lookupPublications(LookupPublicationRequest $request): JsonResponse
    {
        $query = trim($request->string('query')->toString());
        $search = mb_strtolower($query);
        $options = [];

        $localRecords = Publication::query()
            ->select(['identifier', 'identifier_source', 'doi', 'citation', 'title', 'journal', 'year'])
            ->where(function ($builder) {
                return $builder
                    ->whereNotNull('doi')
                    ->orWhere('identifier_source', Sources::MED->value);
            })
            ->where(function ($builder) use ($search) {
                return $builder
                    ->whereRaw('LOWER(identifier) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(doi) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(citation) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(title) LIKE ?', ['%'.$search.'%']);
            })
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($localRecords as $record) {
            $pmid = $record->identifier_source === Sources::MED->value ? $record->identifier : null;
            $option = $this->publicationLookupOption($pmid, $record->doi, [
                'identifier_source' => $record->identifier_source,
                'citation' => $record->citation,
                'title' => $record->title,
                'journal' => $record->journal,
                'year' => $record->year,
                'is_local' => true,
            ]);

            $this->addPublicationLookupOption($options, $option);
        }

        try {
            $europePmc = new EuropePMC;
            $result = $europePmc->search($query, SortBy::SCORE, SortOrder::DESC, 1, 10);

            foreach (($result['records'] ?? []) as $record) {
                $option = $this->mapEuropePmcRecord($record);

                $this->addPublicationLookupOption($options, $option);
            }
        } catch (Throwable) {
            // Best effort lookup only.
        }

        return response()->json([
            'data' => $options,
        ]);
    }

    public function store(StoreLabUploadRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        abort_unless($user, 401);

        // Before the transaction: it may wait for Europe PMC and CrossRef.
        $publication = $this->resolvePublication($validated);

        $result = DB::transaction(function () use ($request, $validated, $user, $publication): array {
            $datasetName = isset($validated['dataset_name']) && trim($validated['dataset_name']) !== ''
                ? trim($validated['dataset_name'])
                : sprintf('User upload [%s] by %s', now()->format('Y-m-d H:i'), $user->name);

            $comment = trim((string) ($validated['comment'] ?? ''));

            $dataset = Dataset::query()->create([
                'type' => (int) $validated['dataset_type'],
                'name' => $datasetName,
                'comment' => $comment !== '' ? $comment : null,
                'membrane_id' => $validated['dataset_type'] == Dataset::TYPE_PASSIVE ? (int) $validated['membrane_id'] : null,
                'method_id' => $validated['dataset_type'] == Dataset::TYPE_PASSIVE ? (int) $validated['method_id'] : null,
                'created_by' => $user->id,
            ]);

            $dataset->publications()->syncWithPivotValues(
                [$publication->id],
                ['model_type' => Dataset::class]
            );

            $uploadedFile = $request->file('file');
            $uploadDisk = $this->resolveUploadDisk();
            $uploadDirectory = UploadQueue::typeFolder((int) $validated['dataset_type']) ?? UploadQueue::typeFolder(Dataset::TYPE_PASSIVE);

            $storedFileName = sprintf(
                '[Dataset:%d]-%s-%s.%s',
                $dataset->id,
                Str::slug(pathinfo($uploadedFile->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'uploaded-data',
                Str::lower(Str::random(10)),
                $uploadedFile->getClientOriginalExtension() ?: 'dat',
            );

            $storedPath = $uploadedFile->storeAs($uploadDirectory, $storedFileName, $uploadDisk);

            if (! $storedPath) {
                throw ValidationException::withMessages([
                    'file' => 'Unable to save uploaded file. Try again.',
                ]);
            }

            $fileRecord = File::query()->create([
                'path' => $storedPath,
                'name' => basename($storedPath),
                'type' => (int) $validated['dataset_type'] === Dataset::TYPE_ACTIVE ? File::TYPE_UPLOAD_ACTIVE : File::TYPE_UPLOAD_PASSIVE,
                'storage' => $uploadDisk,
                'hash' => md5_file($uploadedFile->getRealPath()),
                'mime' => $uploadedFile->getMimeType(),
            ]);

            $uploadQueue = UploadQueue::query()->create([
                'type' => (int) $validated['dataset_type'],
                'state' => UploadQueue::STATE_UPLOADED,
                'file_id' => $fileRecord->id,
                'dataset_id' => $dataset->id,
                'user_id' => $user->id,
                'guest_email' => null,
                'guest_token' => null,
                'config' => [
                    'source_publication_id' => $publication->id,
                    'uploaded_file_name' => $uploadedFile->getClientOriginalName(),
                    'uploaded_at' => now()->toISOString(),
                ],
            ]);

            $uploadQueue->addStructuredLog(
                'Upload request created from frontend laboratory form.',
                UploadQueueLogContextEnums::INFO,
                UploadQueueLogTypeEnums::UPLOAD,
                UploadQueue::STATE_UPLOADED,
                [
                    'dataset_type' => $validated['dataset_type'],
                    'dataset_name' => $datasetName,
                    'method_id' => $validated['method_id'],
                    'membrane_id' => $validated['membrane_id'],
                    'publication_id' => $publication->id,
                    'publication_reference' => $validated['publication_reference'],
                    'comment' => $validated['comment'] ?? null,
                    'file_name' => $uploadedFile->getClientOriginalName(),
                    'file_size' => $uploadedFile->getSize(),
                    'file_mime' => $uploadedFile->getMimeType(),
                ],
                $user->id,
            );

            return [
                'dataset' => $dataset,
                'file' => $fileRecord,
                'upload_queue' => $uploadQueue,
                'publication' => $publication,
            ];
        });

        $uploadQueue = $result['upload_queue'];
        $notificationService = app(NotificationService::class);

        $receivedData = [
            'record_id' => $uploadQueue->id,
            'dataset_name' => $result['dataset']->name,
            'manage_url' => $uploadQueue->trackingUrl(),
        ];

        $notificationSent = $notificationService->send(
            $user,
            NotificationTemplate::KEY_UPLOAD_RECEIVED,
            $receivedData,
        ) !== null;

        if ($notificationSent) {
            $uploadQueue->addStructuredLog(
                'Upload received notification sent to uploader.',
                UploadQueueLogContextEnums::INFO,
                UploadQueueLogTypeEnums::NOTIFICATION,
                $uploadQueue->state,
                null,
                $user->id,
            );
        }

        app(LabUploadAdminDigestQueue::class)->push(LabUploadAdminDigestQueue::EVENT_NEW_SUBMISSION, $uploadQueue);

        return response()->json([
            'message' => 'Upload request has been accepted and queued for configuration.',
            'data' => [
                'dataset_id' => $result['dataset']->id,
                'upload_queue_id' => $result['upload_queue']->id,
                'publication_id' => $result['publication']->id,
            ],
        ], 201);
    }

    public function myUploads(Request $request)
    {
        abort_unless(Auth::check(), 401);

        $perPage = min(max((int) $request->integer('per_page', 20), 1), 20);

        $records = UploadQueue::query()
            ->with(['file', 'dataset.membrane', 'dataset.method', 'dataset.publications'])
            ->where('user_id', Auth::id())
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return UploadQueueResource::collection($records);
    }

    public function track(string $token): UploadQueueResource
    {
        $record = UploadQueue::query()
            ->with(['file', 'dataset.membrane', 'dataset.method', 'dataset.publications'])
            ->where('guest_token', $token)
            ->firstOrFail();

        return UploadQueueResource::make($record);
    }

    public function reupload(ReuploadLabUploadRequest $request, UploadQueue $record): JsonResponse
    {
        if (! $record->isAccessibleBy($request->user(), $this->guestTokenFrom($request))) {
            abort(403);
        }

        if (! $record->canBeReuploaded()) {
            throw ValidationException::withMessages([
                'record' => 'Only records in error state can be reuploaded.',
            ]);
        }

        $uploadedFile = $request->file('file');
        $uploadDisk = $this->resolveUploadDisk();
        $uploadDirectory = UploadQueue::typeFolder((int) $record->type) ?? UploadQueue::typeFolder(Dataset::TYPE_PASSIVE);

        $storedFileName = sprintf(
            '[Dataset:%d]-reupload-%s-%s.%s',
            $record->dataset_id,
            Str::slug(pathinfo($uploadedFile->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'uploaded-data',
            Str::lower(Str::random(10)),
            $uploadedFile->getClientOriginalExtension() ?: 'dat',
        );

        $storedPath = $uploadedFile->storeAs($uploadDirectory, $storedFileName, $uploadDisk);
        if (! $storedPath) {
            throw ValidationException::withMessages([
                'file' => 'Unable to save reuploaded file.',
            ]);
        }

        $newFileRecord = File::query()->create([
            'path' => $storedPath,
            'name' => basename($storedPath),
            'type' => (int) $record->type === Dataset::TYPE_ACTIVE ? File::TYPE_UPLOAD_ACTIVE : File::TYPE_UPLOAD_PASSIVE,
            'storage' => $uploadDisk,
            'hash' => md5_file($uploadedFile->getRealPath()),
            'mime' => $uploadedFile->getMimeType(),
        ]);

        $oldFile = $record->file;
        $record->file_id = $newFileRecord->id;
        $record->config = $record->config->withoutConfiguration();
        $record->save();

        $record->transitionToState(
            UploadQueue::STATE_UPLOADED,
            'File was reuploaded. Record returned to validation queue.',
            UploadQueueLogContextEnums::INFO,
            UploadQueueLogTypeEnums::REUPLOAD,
            [
                'new_file_name' => $newFileRecord->name,
                'new_file_id' => $newFileRecord->id,
                'old_file_id' => $oldFile?->id,
            ],
            $request->user()?->id,
        );

        if ($oldFile) {
            $oldFile->delete();
        }

        return response()->json([
            'message' => 'File reuploaded successfully. Validation will run automatically.',
            'data' => [
                'id' => $record->id,
                'state' => $record->state,
                'state_label' => UploadQueue::$ui_enum_states[$record->state] ?? UploadQueue::enumState($record->state),
            ],
        ]);
    }

    public function configurePreview(
        PreviewLabUploadConfigRequest $request,
        UploadQueue $record,
        UploadQueueFrontendConfigurator $configurator,
    ): JsonResponse {
        if (! $record->isAccessibleBy($request->user(), $this->guestTokenFrom($request))) {
            abort(403);
        }

        if (! $record->canBeConfigured()) {
            throw ValidationException::withMessages([
                'record' => 'Configuration can be loaded only for uploaded, configured or error records.',
            ]);
        }

        $separator = (string) $request->input('separator', $record->config->separator());
        $skipFirstRow = (int) $request->integer('skip_first_row', $record->config->skipFirstRow());
        $startLine = (int) $request->integer('start_line', 1);
        $limit = (int) $request->integer('limit', 5);

        $preview = $configurator->preview($record, $separator, $skipFirstRow, $startLine, $limit);
        if (! ($preview['ok'] ?? false)) {
            return response()->json([
                'message' => 'Unable to load file preview.',
                'errors' => $preview['errors'] ?? ['Unknown preview error.'],
            ], 422);
        }

        return response()->json([
            'data' => $preview,
        ]);
    }

    public function validateConfiguration(
        ValidateLabUploadConfigRequest $request,
        UploadQueue $record,
        UploadQueueFrontendConfigurator $configurator,
    ): JsonResponse {
        if (! $record->isAccessibleBy($request->user(), $this->guestTokenFrom($request))) {
            abort(403);
        }

        if (! $record->canBeConfigured()) {
            throw ValidationException::withMessages([
                'record' => 'Configuration can be updated only for uploaded, configured or error records.',
            ]);
        }

        $result = $configurator->validateConfiguration(
            $record,
            (string) $request->string('separator')->toString(),
            (int) $request->integer('skip_first_row'),
            $request->input('attributes', []),
        );

        if (! ($result['ok'] ?? false)) {
            $record->addStructuredLog(
                'Quick frontend validation failed.',
                UploadQueueLogContextEnums::ERROR,
                UploadQueueLogTypeEnums::VALIDATION_RUN,
                $record->state,
                ['errors' => $result['errors'] ?? []],
                $record->user_id,
            );

            return response()->json([
                'message' => 'Validation failed. Please adjust configuration.',
                'errors' => ['config' => $result['errors'] ?? ['Unknown validation error.']],
                'warnings' => $result['warnings'] ?? [],
            ], 422);
        }

        $record->config = $record->config
            ->merge($result['config'] ?? [])
            ->markDetailedValidationPending();
        $record->save();

        if ((int) $record->state !== UploadQueue::STATE_CONFIGURED) {
            $record->transitionToState(
                UploadQueue::STATE_CONFIGURED,
                'Configuration was saved. Record is ready to be started by user.',
                UploadQueueLogContextEnums::INFO,
                UploadQueueLogTypeEnums::STATE_CHANGE,
                null,
                $record->user_id
            );
        }

        $record->addStructuredLog(
            'Quick frontend validation passed and configuration was saved.',
            UploadQueueLogContextEnums::SUCCESS,
            UploadQueueLogTypeEnums::VALIDATION_RUN,
            UploadQueue::STATE_CONFIGURED,
            [
                'validated_rows' => $record->config->validatedRows(),
            ],
            $record->user_id,
        );

        return response()->json([
            'message' => 'Configuration validated and saved successfully.',
            'data' => [
                'config' => $record->config,
                'warnings' => $result['warnings'] ?? [],
            ],
        ]);
    }

    public function enqueue(Request $request, UploadQueue $record): JsonResponse
    {
        if (! $record->isAccessibleBy($request->user(), $this->guestTokenFrom($request))) {
            abort(403);
        }

        if (! $record->canBeEnqueued()) {
            throw ValidationException::withMessages([
                'config' => 'Configuration must be validated before sending record to queue.',
            ]);
        }

        $record->config = $record->config->markDetailedValidationPending();
        $record->save();

        $record->transitionToState(
            UploadQueue::STATE_PENDING,
            'Record was sent to pending upload queue by user.',
            UploadQueueLogContextEnums::WARNING,
            UploadQueueLogTypeEnums::STATE_CHANGE,
            [
                'irreversible_notice' => true,
            ],
            $record->user_id
        );

        return response()->json([
            'message' => 'Record moved to pending queue. Detailed validation will run in scheduler.',
            'data' => [
                'id' => $record->id,
                'state' => $record->state,
                'state_label' => UploadQueue::$ui_enum_states[$record->state] ?? UploadQueue::enumState($record->state),
            ],
        ]);
    }

    public function cancel(Request $request, UploadQueue $record): JsonResponse
    {
        $guestToken = $this->guestTokenFrom($request);

        if (! $record->isAccessibleBy($request->user(), $guestToken)) {
            abort(403);
        }

        $record->deleteUploadedFileAndCancel($request->user(), $guestToken);

        return response()->json([
            'message' => 'Record canceled. Uploaded file was removed. This action cannot be reverted.',
            'data' => [
                'id' => $record->id,
                'state' => $record->state,
                'state_label' => UploadQueue::$ui_enum_states[$record->state] ?? UploadQueue::enumState($record->state),
            ],
        ]);
    }

    public function revert(Request $request, UploadQueue $record): JsonResponse
    {
        if (! $record->isAccessibleBy($request->user(), $this->guestTokenFrom($request))) {
            abort(403);
        }

        if (! $record->canBeRevertedToConfigState()) {
            throw ValidationException::withMessages([
                'record' => 'Only pending or review-required records can be reverted to configuration state.',
            ]);
        }

        $record->transitionToState(
            UploadQueue::STATE_CONFIGURED,
            'Record was reverted from pending to configuration state by user.',
            UploadQueueLogContextEnums::WARNING,
            UploadQueueLogTypeEnums::STATE_CHANGE,
            null,
            $record->user_id
        );

        return response()->json([
            'message' => 'Record reverted to configuration state.',
            'data' => [
                'id' => $record->id,
                'state' => $record->state,
                'state_label' => UploadQueue::$ui_enum_states[$record->state] ?? UploadQueue::enumState($record->state),
            ],
        ]);
    }

    private function resolveUploadDisk(): string
    {
        $disk = UploadQueue::disk();

        if (! is_string($disk) || $disk === '' || ! is_array(config('filesystems.disks.'.$disk))) {
            $publicFilesystemExists = Filesystem::query()
                ->where('type', Filesystem::TYPE_PUBLIC)
                ->exists();
            if (! $publicFilesystemExists) {
                return 'public';
            }

            return 'public';
        }

        return $disk;
    }

    private function guestTokenFrom(Request $request): ?string
    {
        $token = $request->input('guest_token') ?? $request->query('guest_token');

        return is_string($token) && trim($token) !== '' ? trim($token) : null;
    }

    // private function statePhase(int $state): string
    // {
    //     return match ($state) {
    //         UploadQueue::STATE_UPLOADED => 'configuration',
    //         UploadQueue::STATE_CONFIGURED => 'validating',
    //         UploadQueue::STATE_PENDING => 'pending',
    //         UploadQueue::STATE_RUNNING => 'processing',
    //         UploadQueue::STATE_DONE => 'done',
    //         UploadQueue::STATE_ERROR => 'error',
    //         UploadQueue::STATE_CANCELED => 'canceled',
    //         default => 'unknown',
    //     };
    // }

    /**
     * The publication named by the uploader's PubMed ID or DOI, stored from
     * Europe PMC or CrossRef when MolMeDB does not have it yet.
     *
     * @param  array{publication_reference: string}  $validated
     */
    private function resolvePublication(array $validated): Publication
    {
        try {
            return app(PublicationReferenceResolver::class)->resolveOrCreatePublication($validated['publication_reference']);
        } catch (ExternalServiceUnavailableException $exception) {
            throw ValidationException::withMessages([
                'publication_reference' => str_replace('EuropePMC', 'Europe PMC', $exception->service).' could not be reached, so the publication could not be verified. Please try again in a few minutes.',
            ]);
        } catch (PublicationReferenceNotFoundException) {
            throw ValidationException::withMessages([
                'publication_reference' => 'Publication was not found in Europe PMC or CrossRef.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mapEuropePmcRecord(Record $record): ?array
    {
        $identifier = is_string($record->id) ? trim($record->id) : '';
        $pmid = $record->source === Sources::MED ? $identifier : $record->pmid;

        return $this->publicationLookupOption($pmid, $record->doi, [
            'identifier_source' => $record->source?->value,
            'citation' => $record->citation(),
            'title' => $record->title,
            'journal' => $record->journal?->title,
            'year' => $record->journal?->yearOfPublication,
            'is_local' => false,
        ]);
    }

    /**
     * A lookup option named by its PubMed ID, or by its DOI when it has none;
     * null for a publication with neither.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>|null
     */
    private function publicationLookupOption(?string $pmid, ?string $doi, array $details): ?array
    {
        $pmid = trim((string) $pmid);
        $pmid = ctype_digit($pmid) ? $pmid : null;
        $doi = app(PublicationReferenceResolver::class)->normalizeReference((string) $doi);
        $doi = preg_match(StoreLabUploadRequest::DOI_PATTERN, $doi) ? $doi : null;
        $reference = $pmid ?? $doi;

        if ($reference === null) {
            return null;
        }

        return [
            'provider' => 'europe_pmc',
            'reference' => $reference,
            'pmid' => $pmid,
            'doi' => $doi,
            ...$details,
        ];
    }

    /**
     * Adds the option unless one for the same paper, by PubMed ID or DOI, is listed already.
     *
     * @param  array<int, array<string, mixed>>  $options
     * @param  array<string, mixed>|null  $option
     */
    private function addPublicationLookupOption(array &$options, ?array $option): void
    {
        if ($option === null) {
            return;
        }

        foreach ($options as $listed) {
            if (($option['pmid'] !== null && $option['pmid'] === $listed['pmid'])
                || ($option['doi'] !== null && $listed['doi'] !== null && mb_strtolower($option['doi']) === mb_strtolower($listed['doi']))) {
                return;
            }
        }

        $options[] = $option;
    }
}
