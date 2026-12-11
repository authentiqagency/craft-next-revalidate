<?php

namespace authentiqagency\nextrevalidate\services;

use authentiqagency\nextrevalidate\ChangeSet;
use authentiqagency\nextrevalidate\jobs\RetryJob;
use authentiqagency\nextrevalidate\models\Settings;
use authentiqagency\nextrevalidate\Plugin;
use authentiqagency\nextrevalidate\records\LogRecord;
use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\User;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use Throwable;
use yii\base\Application;

/**
 * Collects content changes during a request and tells the frontend once, at
 * the end of the request.
 *
 * Why not webhooks: craftcms/webhooks sends through the queue. On hosting
 * without a queue cron (or when the queue only runs on CP page loads) changes
 * like navigation saves sit "pending" until someone loads another CP page.
 * This service calls the frontend directly and only falls back to the queue
 * when the frontend can't be reached.
 */
class Revalidator extends Component
{
    public const SOURCE_REQUEST = 'request';
    public const SOURCE_QUEUE = 'queue';
    public const SOURCE_MANUAL = 'manual';

    // Only one retry job at a time: it always refreshes everything, so later
    // failures don't need a job of their own.
    private const RETRY_PENDING_KEY = 'next-revalidate:retry-pending';

    // Seconds before retry 1, 2, 3 … (later retries reuse the last value)
    private const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    private ChangeSet $changes;
    private bool $flushScheduled = false;

    public function init(): void
    {
        parent::init();
        $this->changes = new ChangeSet();
    }

    private function settings(): Settings
    {
        return Plugin::getInstance()->getSettings();
    }

    public function isConfigured(): bool
    {
        return $this->settings()->isConfigured();
    }

    /**
     * Remembers a changed element. Ignored:
     * - drafts, revisions and users: they don't affect the public site
     * - propagation to other sites: part of saving the element itself, which
     *   is already collected (the frontend expires its whole Craft cache and
     *   re-renders all language versions of the saved page)
     */
    public function collect(?ElementInterface $element): void
    {
        if (!$element || !$this->isConfigured()) {
            return;
        }

        try {
            if (
                $element instanceof User ||
                $element->propagating ||
                ElementHelper::isDraftOrRevision($element)
            ) {
                return;
            }

            // Nested entries (Matrix blocks in Craft 5) are saved together with
            // the page they belong to: count them as a change of that page.
            $root = ElementHelper::rootElement($element);

            [$type, $group] = $this->describe($root);
            $siteId = $root->siteId !== null ? (int) $root->siteId : null;

            $this->changes->add($siteId, $root->uri ?? null, $type, $group);
            $this->collectLocalized($root, $siteId, $type, $group);
        } catch (Throwable $e) {
            // Unknown element state: refresh everything rather than miss it.
            $this->changes->addEverything();
        }

        $this->scheduleFlush();
    }

    /**
     * Adds the URIs of the element's other sites, so the frontend can refresh
     * every language version of a changed page. Propagation to other sites is
     * ignored in collect(), so this is the only place they are seen.
     */
    private function collectLocalized(ElementInterface $root, ?int $siteId, ?string $type, ?string $group): void
    {
        if (!$root->id || ($root->uri ?? null) === null) {
            return;
        }

        try {
            $versions = $root::find()
                ->id($root->id)
                ->siteId('*')
                ->status(null)
                ->trashed(null)
                ->all();
        } catch (Throwable $e) {
            return;
        }

        foreach ($versions as $version) {
            if ((int) $version->siteId === $siteId) {
                continue;
            }

            $this->changes->addLocalized((int) $version->siteId, $version->uri ?? null, $type, $group);
        }
    }

    /**
     * Element type and group for the payload, e.g. ["entry", "news"],
     * ["asset", "images"] or ["node", null] (Navigation plugin).
     *
     * @return array{0: string, 1: string|null}
     */
    private function describe(ElementInterface $element): array
    {
        $type = $element::refHandle() ?? (new \ReflectionClass($element))->getShortName();
        $group = null;

        try {
            $group = match (true) {
                $element instanceof Entry => $element->getSection()?->handle,
                $element instanceof Category => $element->getGroup()->handle,
                $element instanceof GlobalSet => $element->handle,
                $element instanceof Asset => $element->getVolume()->handle,
                default => null,
            };
        } catch (Throwable $e) {
            // Group is optional information
        }

        return [strtolower($type), $group];
    }

    /**
     * Something changed that may affect every page (e.g. project config).
     */
    public function collectEverything(): void
    {
        if (!$this->isConfigured()) {
            return;
        }

        $this->changes->addEverything();
        $this->scheduleFlush();
    }

    private function scheduleFlush(): void
    {
        if ($this->flushScheduled) {
            return;
        }

        $this->flushScheduled = true;

        // Fires at the end of web and console requests alike. Queue workers
        // that run many jobs in one process are flushed after each job by the
        // plugin (Queue::EVENT_AFTER_EXEC).
        Craft::$app->on(Application::EVENT_AFTER_REQUEST, function() {
            $this->flush(self::SOURCE_REQUEST);
        });
    }

    /**
     * Sends the collected changes, if any. Never throws.
     */
    public function flush(string $source): void
    {
        if ($this->changes->isEmpty()) {
            return;
        }

        $changes = $this->changes;
        $this->changes = new ChangeSet();

        try {
            if (!$this->send($changes, $source)) {
                $this->scheduleRetry(1);
            }
        } catch (Throwable $e) {
            Craft::error('next-revalidate: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Refreshes every page right away (utility button, console command).
     */
    public function sendEverything(string $source): bool
    {
        $changes = new ChangeSet();
        $changes->addEverything();

        return $this->send($changes, $source);
    }

    /**
     * Calls the frontend and logs the result. Returns true on a 2xx answer.
     */
    public function send(ChangeSet $changes, string $source, int $attempt = 1): bool
    {
        $settings = $this->settings();

        if (!$settings->isConfigured()) {
            return false;
        }

        $start = microtime(true);
        $statusCode = null;
        $message = null;

        try {
            $response = Craft::createGuzzleClient()->post($settings->getUrl(), [
                'json' => $changes->payload($settings->getToken()),
                'timeout' => $settings->timeout,
                'connect_timeout' => min(2, $settings->timeout),
                'http_errors' => false,
                // A redirect (e.g. www -> apex) would resend the body, token
                // included, to wherever it points. Fail instead, so the log
                // shows the 3xx and REVALIDATE_URL can be corrected.
                'allow_redirects' => false,
            ]);

            $statusCode = $response->getStatusCode();
            $message = mb_substr(trim((string) $response->getBody()), 0, 500);
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }

        $success = $statusCode !== null && $statusCode >= 200 && $statusCode < 300;

        $this->log(
            $success,
            $statusCode,
            $source,
            $attempt,
            $changes->summary(),
            $message,
            (int) round((microtime(true) - $start) * 1000),
        );

        if (!$success) {
            Craft::warning(
                "next-revalidate: {$settings->getUrl()} answered " . ($statusCode ?? 'nothing') . ": {$message}",
                __METHOD__,
            );
        }

        return $success;
    }

    /**
     * Pushes a retry job unless one is already waiting.
     *
     * @param int $retry 1 for the first retry
     */
    public function scheduleRetry(int $retry): void
    {
        $settings = $this->settings();

        if ($retry > $settings->maxRetries) {
            Craft::error("next-revalidate: giving up after {$settings->maxRetries} retries", __METHOD__);

            return;
        }

        $cache = Craft::$app->getCache();

        if ($retry === 1 && $cache->get(self::RETRY_PENDING_KEY)) {
            return;
        }

        $delay = self::RETRY_DELAYS[min($retry, count(self::RETRY_DELAYS)) - 1];

        Queue::push(new RetryJob(['retry' => $retry]), null, $delay);

        // Expires on its own in case the job is lost.
        $cache->set(self::RETRY_PENDING_KEY, true, $delay + 3600);
    }

    /**
     * Called by the retry job.
     */
    public function retry(int $retry): void
    {
        Craft::$app->getCache()->delete(self::RETRY_PENDING_KEY);

        $changes = new ChangeSet();
        $changes->addEverything();

        if (!$this->send($changes, self::SOURCE_QUEUE, $retry + 1)) {
            $this->scheduleRetry($retry + 1);
        }
    }

    private function log(
        bool $success,
        ?int $statusCode,
        string $source,
        int $attempt,
        string $summary,
        ?string $message,
        int $duration,
    ): void {
        try {
            $record = new LogRecord();
            $record->success = $success;
            $record->statusCode = $statusCode;
            $record->source = $source;
            $record->attempt = $attempt;
            $record->summary = mb_substr($summary, 0, 255);
            $record->message = $message;
            $record->duration = $duration;
            $record->save(false);

            // Keep the table small
            $limit = $this->settings()->logLimit;
            $cutoff = LogRecord::find()->select('id')->orderBy(['id' => SORT_DESC])->offset($limit)->limit(1)->scalar();

            if ($cutoff) {
                LogRecord::deleteAll(['<=', 'id', $cutoff]);
            }
        } catch (Throwable $e) {
            // Logging must never break a save (e.g. table missing before the
            // install migration ran).
            Craft::warning('next-revalidate: could not write log: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * @return LogRecord[]
     */
    public function getLog(int $limit = 50): array
    {
        try {
            return LogRecord::find()->orderBy(['id' => SORT_DESC])->limit($limit)->all();
        } catch (Throwable) {
            return [];
        }
    }
}
