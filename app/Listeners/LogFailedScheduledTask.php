<?php

namespace App\Listeners;

use App\Enums\PermissionEnums;
use App\Models\NotificationTemplate;
use App\Services\ApplicationErrorRecorder;
use App\Services\NotificationService;
use App\Services\SystemActivityLogger;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Support\Str;

class LogFailedScheduledTask
{
    public function __construct(
        private readonly SystemActivityLogger $logger,
        private readonly NotificationService $notificationService,
    ) {}

    public function handle(ScheduledTaskFailed $event): void
    {
        $task = $event->task->getSummaryForDisplay();
        $error = Str::limit($event->exception->getMessage(), 1000, '...');

        $this->logger->logThrottled(
            event: 'scheduled_task_failed',
            description: 'Scheduled task failed: '.$task.'.',
            properties: [
                'task' => $task,
                'exit_code' => $event->task->exitCode,
                'exception' => $event->exception::class,
                'error' => $error,
            ],
            throttleKey: $task,
        );

        $this->notificationService->sendToPermission(
            PermissionEnums::SYSTEM_MONITOR->value,
            NotificationTemplate::KEY_SYSTEM_ADMIN_JOB_FAILED,
            $this->notificationData($event, $task),
        );
    }

    /**
     * What the system monitors are told: the task, the error without what
     * may be private (see ApplicationErrorRecorder::summarize()), its exit
     * code and when it failed. Never the stack trace: it goes out by e-mail.
     *
     * @return array{label: string, error: string, details: array<string, string>}
     */
    private function notificationData(ScheduledTaskFailed $event, string $task): array
    {
        $error = class_basename($event->exception).': '.ApplicationErrorRecorder::summarize($event->exception);
        $details = [
            'Error' => $error,
            'Failed at' => now()->format('Y-m-d H:i:s T'),
        ];

        if ($event->task->exitCode !== null) {
            $details['Exit code'] = (string) $event->task->exitCode;
        }

        return [
            'label' => 'Scheduled task: '.$task,
            'error' => $error,
            'details' => $details,
        ];
    }
}
