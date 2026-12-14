<?php

namespace App\Listeners;

use App\Enums\PermissionEnums;
use App\Jobs\DescribesFailure;
use App\Models\NotificationTemplate;
use App\Services\ApplicationErrorRecorder;
use App\Services\NotificationService;
use App\Services\SystemActivityLogger;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Str;
use Throwable;

class LogFailedQueueJob
{
    public function __construct(
        private readonly SystemActivityLogger $logger,
        private readonly NotificationService $notificationService,
    ) {}

    public function handle(JobFailed $event): void
    {
        $jobName = $event->job->resolveName();
        $error = Str::limit(mb_scrub($event->exception->getMessage(), 'UTF-8'), 1000, '...');

        $this->logger->logThrottled(
            event: 'queue_job_failed',
            description: 'Queue job failed: '.class_basename($jobName).'.',
            properties: [
                'job' => $jobName,
                'queue' => $event->job->getQueue(),
                'connection' => $event->connectionName,
                'job_uuid' => $event->job->uuid(),
                'exception' => $event->exception::class,
                'error' => $error,
            ],
            throttleKey: $jobName,
        );

        $this->notificationService->sendToPermission(
            PermissionEnums::SYSTEM_MONITOR->value,
            NotificationTemplate::KEY_SYSTEM_ADMIN_JOB_FAILED,
            $this->safeNotificationData($event, $jobName),
        );
    }

    /**
     * The details must not cost the notification: should gathering them
     * fail, the monitors are told at least which job failed.
     *
     * @return array<string, mixed>
     */
    private function safeNotificationData(JobFailed $event, string $jobName): array
    {
        try {
            return $this->notificationData($event, $jobName);
        } catch (Throwable) {
            return [
                'label' => 'Queue job: '.class_basename($jobName),
                'error' => class_basename($event->exception),
            ];
        }
    }

    /**
     * What the system monitors are told: the job, the error without what may
     * be private (see ApplicationErrorRecorder::summarize()), where and when
     * it failed and, for a job that describes itself, the record it worked
     * on with a link to it. Never the stack trace: it goes out by e-mail.
     *
     * @return array{label: string, error: string, details: array<string, string>, admin_url?: string}
     */
    private function notificationData(JobFailed $event, string $jobName): array
    {
        $error = class_basename($event->exception).': '.ApplicationErrorRecorder::summarize($event->exception);
        $context = $this->failureContext($event->job, $jobName);
        $subject = trim((string) ($context['subject'] ?? ''));
        $queue = (string) $event->job->getQueue();

        $data = [
            'label' => 'Queue job: '.class_basename($jobName).($subject !== '' ? ' ('.$subject.')' : ''),
            'error' => $error,
            'details' => [
                'Error' => $error,
                'Failed at' => now()->format('Y-m-d H:i:s T'),
                'Queue' => ($queue !== '' ? $queue : 'default').' (connection: '.$event->connectionName.')',
                'Attempts' => (string) $event->job->attempts(),
                ...$this->stringDetails($context['details'] ?? []),
                'Code' => ApplicationErrorRecorder::location($event->exception),
                'Job UUID' => (string) $event->job->uuid(),
            ],
        ];

        $adminUrl = $context['admin_url'] ?? null;

        if (is_string($adminUrl) && preg_match('#^https?://#i', $adminUrl) === 1) {
            $data['admin_url'] = $adminUrl;
        }

        return $data;
    }

    /**
     * Asks a job that implements DescribesFailure which record it worked on.
     * The job object is rebuilt from the payload the way the worker does it;
     * the notification goes out without this when that fails.
     *
     * @return array{subject?: string, details?: array<string, string>, admin_url?: string|null}
     */
    private function failureContext(Job $job, string $jobName): array
    {
        $payload = $job->payload();
        $class = $payload['data']['commandName'] ?? $jobName;

        if (! is_string($class) || ! is_a($class, DescribesFailure::class, true)) {
            return [];
        }

        try {
            $command = $payload['data']['command'] ?? null;

            if (! is_string($command)) {
                return [];
            }

            if (! str_starts_with($command, 'O:')) {
                $command = app(Encrypter::class)->decrypt($command);
            }

            $instance = unserialize($command);

            return $instance instanceof DescribesFailure ? $instance->failureContext() : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<mixed, mixed>  $details
     * @return array<string, string>
     */
    private function stringDetails(array $details): array
    {
        return collect($details)
            ->filter(fn (mixed $value, mixed $key): bool => is_string($key) && is_scalar($value))
            ->map(fn (mixed $value): string => (string) $value)
            ->all();
    }
}
