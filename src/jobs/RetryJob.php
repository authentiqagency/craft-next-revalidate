<?php

namespace authentiqagency\nextrevalidate\jobs;

use authentiqagency\nextrevalidate\Plugin;
use craft\queue\BaseJob;

/**
 * Retries a failed call to the frontend. Always refreshes everything, so a
 * single waiting job covers every change made in the meantime.
 *
 * The token is not stored in the job (the queue table may end up in DB
 * dumps); it's read from the environment when the job runs.
 */
class RetryJob extends BaseJob
{
    /** 1 for the first retry */
    public int $retry = 1;

    public function execute($queue): void
    {
        // Failures are logged and rescheduled by the service, so the job
        // itself never fails (a failed job would just sit in the queue).
        Plugin::getInstance()->revalidator->retry($this->retry);
    }

    protected function defaultDescription(): ?string
    {
        return "Refreshing the Next.js cache (retry {$this->retry})";
    }
}
