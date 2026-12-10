<?php

namespace App\Console\Commands;

use App\Enums\NotificationDeliveryMode;
use App\Enums\NotificationType;
use App\Models\QueuedNotification;
use App\Models\User;
use App\Services\NotificationBatcher;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Drains batched NotificationType queues (see NotificationBatcher::queue()):
 * for every recipient with pending events of a batched type whose oldest
 * event is older than that type's batch window, sends one notification —
 * the original single-event payload when there's only one, or an aggregated
 * "N events" version with a generic per-item list when there are several.
 */
class FlushQueuedNotifications extends Command
{
    private const LABEL_LIMIT = 120;

    private const DETAIL_LIMIT = 400;

    protected $signature = 'notifications:flush-queued';

    protected $description = 'Sends batched notifications whose window has elapsed, clustering same-type events for the same recipient into one message.';

    public function handle(NotificationService $notificationService): int
    {
        $batchedTypes = collect(NotificationType::cases())
            ->filter(fn (NotificationType $type): bool => $type->deliveryMode() === NotificationDeliveryMode::BATCHED);

        foreach ($batchedTypes as $type) {
            $this->flushType($type, $notificationService);
        }

        return self::SUCCESS;
    }

    private function flushType(NotificationType $type, NotificationService $notificationService): void
    {
        $groupKey = NotificationBatcher::groupKey($type);
        $userMorphClass = (new User)->getMorphClass();
        $cutoff = now()->subMinutes($type->batchWindowMinutes());

        $recipientIds = QueuedNotification::query()
            ->forGroup($groupKey)
            ->pending()
            ->where('notifiable_type', $userMorphClass)
            ->where('created_at', '<=', $cutoff)
            ->distinct()
            ->pluck('notifiable_id');

        foreach ($recipientIds as $recipientId) {
            $this->flushRecipient($type, $groupKey, (int) $recipientId, $userMorphClass, $notificationService);
        }
    }

    private function flushRecipient(NotificationType $type, string $groupKey, int $recipientId, string $userMorphClass, NotificationService $notificationService): void
    {
        $items = QueuedNotification::query()
            ->forGroup($groupKey)
            ->pending()
            ->where('notifiable_type', $userMorphClass)
            ->where('notifiable_id', $recipientId)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return;
        }

        $user = User::find($recipientId);

        if ($user) {
            // Always add count/items alongside the latest item's own fields —
            // even for a single queued event — so a template can rely on
            // either the per-item fields (older, singular-only templates)
            // or {{ count }}/{{ items }} (templates written to summarize a
            // cluster) regardless of how many events ended up batched.
            $data = [
                ...$items->last()->data ?? [],
                'count' => $items->count(),
                'items' => self::formatItemsList($items),
            ];

            $notificationService->send($user, $type->value, $data, skipBatching: true);
        }

        QueuedNotification::query()->whereIn('id', $items->pluck('id'))->update(['notified_at' => now()]);
    }

    /**
     * Generic one-line-per-event summary for the aggregated case, since a
     * batched type can be triggered by many different kinds of records.
     *
     * @param  Collection<int, QueuedNotification>  $items
     */
    public static function formatItemsList(Collection $items): HtmlString
    {
        $rows = $items
            ->map(function (QueuedNotification $item): string {
                $data = $item->data ?? [];
                // notifiable_id is the recipient, so it cannot label the event.
                $label = collect([$data['dataset_name'] ?? null, $data['comment'] ?? null, $data['label'] ?? null])->first(fn (mixed $value): bool => filled($value))
                    ?? (isset($data['record_id']) ? '#'.$data['record_id'] : (NotificationType::tryFrom((string) $item->event)?->label() ?? (string) $item->event));
                $url = $data['manage_url'] ?? $data['dataset_url'] ?? $data['admin_url'] ?? null;
                $label = self::escapeLabel((string) $label);

                $content = is_string($url) && preg_match('#^https?://#i', $url) === 1
                    ? sprintf('<a href="%s">%s</a>', e($url), $label)
                    : $label;

                return '<li>'.$content.self::formatDetails($data['details'] ?? null).'</li>';
            })
            ->implode("\n");

        return new HtmlString("<ul style=\"padding-left:20px;margin:8px 0;\">\n".$rows."\n</ul>");
    }

    /**
     * The lines an event adds under its label (the job-failure notification
     * puts the error, the time and the record there), as label: value, both
     * escaped like the label. On one line of HTML, so the row stays one
     * block in the Markdown mail.
     */
    private static function formatDetails(mixed $details): string
    {
        if (! is_array($details)) {
            return '';
        }

        return collect($details)
            ->filter(fn (mixed $value, mixed $key): bool => is_string($key) && is_scalar($value) && filled((string) $value))
            ->map(fn (mixed $value, string $key): string => '<br><small><strong>'
                .self::escapeLabel($key).':</strong> '
                .self::escapeLabel((string) $value, self::DETAIL_LIMIT).'</small>')
            ->implode('');
    }

    /**
     * Labels come from user input (dataset names, comments) and the e-mail is
     * rendered as Markdown: without line breaks and with the Markdown
     * characters as entities a label cannot leave its list row or become a
     * link or an image.
     */
    private static function escapeLabel(string $label, int $limit = self::LABEL_LIMIT): string
    {
        $escaped = e(Str::limit(Str::squish($label), $limit));

        return preg_replace_callback('/[\\\\`*_\\[\\]()!]/', fn (array $match): string => '&#'.ord($match[0]).';', $escaped) ?? '';
    }
}
