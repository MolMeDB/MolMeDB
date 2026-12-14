<?php

namespace App\Jobs;

/**
 * A queued job that can say which record it worked on, so that the system
 * monitors' job-failure notification names it and links its page in the
 * administration (see LogFailedQueueJob).
 */
interface DescribesFailure
{
    /**
     * What the failure notification shows about the job: a short subject
     * appended to the job's name, lines of details (label => value, shown
     * escaped) and the administration page of the record. Nothing secret:
     * the notification goes out by e-mail.
     *
     * @return array{subject?: string, details?: array<string, string>, admin_url?: string|null}
     */
    public function failureContext(): array;
}
