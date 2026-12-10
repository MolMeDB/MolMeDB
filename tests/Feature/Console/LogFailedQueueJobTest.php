<?php

require_once __DIR__.'/../UploadQueue/upload_pipeline_helpers.php';

use App\Console\Commands\FlushQueuedNotifications;
use App\Enums\PermissionEnums;
use App\Jobs\ProcessUploadQueueRecord;
use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use App\Models\Permission;
use App\Models\QueuedNotification;
use App\Models\Role;
use App\Models\UploadQueue;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\TemplatedNotification;
use App\Services\AdminUrlGenerator;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
 * A failed queue job is written to the system activity log and reported to
 * the holders of the system monitor permission. The report says what failed
 * (the error without private values, when, on which queue, where in the
 * code) and, for an upload, which upload with a link to it, never the stack
 * trace.
 */

beforeEach(function () {
    Notification::fake();
    fakePublicStorageForTests();
});

function createQueueJobMonitor(): User
{
    Permission::query()->firstOrCreate(
        ['name' => PermissionEnums::SYSTEM_MONITOR->value, 'guard_name' => 'web'],
        ['description' => PermissionEnums::SYSTEM_MONITOR->description()],
    );
    $role = Role::query()->create(['name' => 'Monitor '.Str::random(8), 'guard_name' => 'web']);
    $role->givePermissionTo(PermissionEnums::SYSTEM_MONITOR->value);
    $user = User::factory()->create();
    $user->syncRoles([$role]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user->refresh();
}

/**
 * Fires the event the worker fires when a job fails, for a job queued the
 * way the worker sees it (the serialized command in the payload).
 */
function failQueueJob(object $command, Throwable $exception, string $queue = 'upload', string $uuid = '6c1f4f2e-0d3a-4b8e-9a51-2f0c6b7d9e10'): void
{
    $payload = json_encode([
        'uuid' => $uuid,
        'displayName' => $command::class,
        'job' => 'Illuminate\Queue\CallQueuedHandler@call',
        'data' => [
            'commandName' => $command::class,
            'command' => serialize(clone $command),
        ],
    ], JSON_THROW_ON_ERROR);

    $job = new class($payload, $queue) extends Job implements JobContract
    {
        public function __construct(private readonly string $payload, string $queue)
        {
            $this->container = app();
            $this->connectionName = 'redis';
            $this->queue = $queue;
        }

        public function getJobId(): string
        {
            return '42';
        }

        public function getRawBody(): string
        {
            return $this->payload;
        }

        public function attempts(): int
        {
            return 3;
        }
    };

    event(new JobFailed('redis', $job, $exception));
}

test('a failed upload job is reported with the error, the time, the queue and the upload with its link', function () {
    $this->travelTo(now()->setDateTime(2026, 12, 10, 14, 35, 12));
    $monitor = createQueueJobMonitor();
    $upload = createConfiguredUpload("SMILES\nCCO\n", ['smiles']);
    $upload->update(['state' => UploadQueue::STATE_ERROR]);

    failQueueJob(new ProcessUploadQueueRecord($upload->id), new RuntimeException('Detailed validation failed: row 2 has no membrane.'));

    $data = QueuedNotification::query()->where('notifiable_id', $monitor->id)->sole()->data;

    expect($data['label'])->toBe('Queue job: ProcessUploadQueueRecord (upload #'.$upload->id.')')
        ->and($data['error'])->toBe('RuntimeException: Detailed validation failed: row 2 has no membrane.')
        ->and($data['admin_url'])->toBe(app(AdminUrlGenerator::class)->uploadQueueEditUrl($upload))
        ->and($data['details'])->toMatchArray([
            'Error' => 'RuntimeException: Detailed validation failed: row 2 has no membrane.',
            'Failed at' => '2026-12-10 14:35:12 '.now()->format('T'),
            'Queue' => 'upload (connection: redis)',
            'Attempts' => '3',
            'Upload' => '#'.$upload->id,
            'File' => $upload->file->name,
            'Dataset' => $upload->dataset->name.' (#'.$upload->dataset->id.')',
            'Upload state' => UploadQueue::enumState(UploadQueue::STATE_ERROR),
            'Job UUID' => '6c1f4f2e-0d3a-4b8e-9a51-2f0c6b7d9e10',
        ])
        ->and($data['details']['Code'])->toStartWith('tests/Feature/Console/LogFailedQueueJobTest.php:')
        ->and(Activity::query()->where('event', 'queue_job_failed')->sole()->properties['job_uuid'])->toBe('6c1f4f2e-0d3a-4b8e-9a51-2f0c6b7d9e10');
});

test('an upload that no longer exists is named without a link', function () {
    createQueueJobMonitor();

    failQueueJob(new ProcessUploadQueueRecord(987654), new RuntimeException('Gone.'));

    $data = QueuedNotification::query()->sole()->data;

    expect($data['label'])->toBe('Queue job: ProcessUploadQueueRecord (upload #987654)')
        ->and($data['details']['Upload'])->toBe('#987654 (the record no longer exists)')
        ->and($data)->not->toHaveKey('admin_url');
});

test('a job that does not describe itself is reported with the general details only', function () {
    createQueueJobMonitor();

    failQueueJob(new TemplatedNotification('Title', 'Body'), new LogicException('Mailer unavailable.'), queue: '');

    $data = QueuedNotification::query()->sole()->data;

    expect($data['label'])->toBe('Queue job: TemplatedNotification')
        ->and($data['details'])->toHaveKeys(['Error', 'Failed at', 'Queue', 'Attempts', 'Code', 'Job UUID'])
        ->and($data['details'])->not->toHaveKey('Upload')
        ->and($data['details']['Queue'])->toBe('default (connection: redis)')
        ->and($data)->not->toHaveKey('admin_url');
});

test('passwords, tokens and e-mail addresses in the error do not reach the notification', function () {
    createQueueJobMonitor();
    $message = 'cURL error for https://molmedb:s3cretPass@api.example.org/v1?api_key=k3yValue&id=4 '
        .'(Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.payload) from someone@example.org';

    failQueueJob(new ProcessUploadQueueRecord(1), new RuntimeException($message));

    $data = QueuedNotification::query()->sole()->data;

    expect($data['error'])->not->toContain('s3cretPass')
        ->and($data['error'])->not->toContain('k3yValue')
        ->and($data['error'])->not->toContain('eyJhbGciOiJIUzI1NiJ9')
        ->and($data['error'])->not->toContain('someone@example.org')
        ->and($data['error'])->toContain('api_key=[hidden]&id=4')
        ->and($data['details']['Error'])->toBe($data['error']);
});

test('an error that is not UTF-8 still reaches the monitors', function () {
    createQueueJobMonitor();

    failQueueJob(new ProcessUploadQueueRecord(1), new RuntimeException("Invalid cell \xC3\x28 on row 2"));

    expect(QueuedNotification::query()->sole()->data['error'])->toBe('RuntimeException: Invalid cell ?( on row 2');
});

test('the upload of an encrypted job is named too', function () {
    createQueueJobMonitor();
    $command = new ProcessUploadQueueRecord(987654);
    $payload = json_encode([
        'uuid' => '6c1f4f2e-0d3a-4b8e-9a51-2f0c6b7d9e10',
        'displayName' => ProcessUploadQueueRecord::class,
        'job' => 'Illuminate\Queue\CallQueuedHandler@call',
        'data' => ['commandName' => ProcessUploadQueueRecord::class, 'command' => encrypt(serialize($command))],
    ], JSON_THROW_ON_ERROR);

    event(new JobFailed('redis', new SyncJob(app(), $payload, 'redis', 'upload'), new RuntimeException('Failed.')));

    expect(QueuedNotification::query()->sole()->data['label'])->toBe('Queue job: ProcessUploadQueueRecord (upload #987654)');
});

test('a push about many failed jobs stays within what a push can carry', function () {
    $monitor = createQueueJobMonitor();

    foreach (range(1, 12) as $number) {
        failQueueJob(new ProcessUploadQueueRecord($number), new RuntimeException(str_repeat('Import failed. ', 40)));
    }

    $this->travel(11)->minutes();
    $this->artisan(FlushQueuedNotifications::class)->assertSuccessful();

    $notification = UserNotification::query()->where('user_id', $monitor->id)->sole();
    $push = (new TemplatedNotification($notification->title, $notification->body))->toWebPush($monitor);

    expect(strlen($notification->body))->toBeGreaterThan(4078)
        ->and(mb_strlen($push->body))->toBeLessThanOrEqual(501)
        ->and($push->body)->toContain('ProcessUploadQueueRecord (upload #1) Error: RuntimeException');
});

test('the e-mail and the in-app message list the details of every failed job, escaped and without the stack trace', function () {
    $monitor = createQueueJobMonitor();
    // Job failures are not e-mailed unless the monitor asks for it.
    NotificationPreference::query()->create([
        'user_id' => $monitor->id,
        'notification_key' => NotificationTemplate::KEY_SYSTEM_ADMIN_JOB_FAILED,
        'email_enabled' => true,
        'push_enabled' => false,
    ]);
    $upload = createConfiguredUpload("SMILES\nCCO\n", ['smiles']);
    $upload->dataset->update(['name' => 'Dataset <b>bold</b> [x](https://evil.example)']);

    failQueueJob(new ProcessUploadQueueRecord($upload->id), new RuntimeException('Import failed at line 3.'));
    failQueueJob(new TemplatedNotification('Title', 'Body'), new LogicException('Mailer unavailable.'), queue: 'default', uuid: '11111111-2222-3333-4444-555555555555');

    $this->travel(11)->minutes();
    $this->artisan(FlushQueuedNotifications::class)->assertSuccessful();

    Notification::assertSentTo($monitor, TemplatedNotification::class, function (TemplatedNotification $notification) use ($monitor, $upload): bool {
        $mail = (string) $notification->toMail($monitor)->render();

        expect($notification->notificationBody)->toStartWith('2 background job(s)/scheduled task(s) failed recently.')
            ->and($notification->notificationBody)->toContain('RuntimeException: Import failed at line 3.')
            ->and($notification->emailMessage)->toContain('<strong>Error:</strong> RuntimeException: Import failed at line 3.')
            ->and($notification->emailMessage)->toContain('<strong>Error:</strong> LogicException: Mailer unavailable.')
            ->and($notification->emailMessage)->toContain('<strong>Job UUID:</strong> 11111111-2222-3333-4444-555555555555')
            ->and($notification->emailMessage)->toContain('<strong>Upload:</strong> #'.$upload->id)
            ->and($mail)->toContain('href="'.e(app(AdminUrlGenerator::class)->uploadQueueEditUrl($upload)).'"')
            ->and($mail)->toContain('Import failed at line 3.')
            ->and($mail)->not->toContain('<b>bold</b>')
            ->and($mail)->not->toContain('evil.example"')
            ->and($mail)->not->toContain('#0 ')
            ->and($mail)->not->toContain('Stack trace');

        return true;
    });
});
