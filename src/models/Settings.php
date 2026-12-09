<?php

namespace authentiqagency\nextrevalidate\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Configured through environment variables by default. To override, create
 * config/next-revalidate.php in the Craft project, e.g.:
 *
 *   return ['url' => '$REVALIDATE_URL', 'timeout' => 3];
 *
 * Nothing is stored in the database or project config, so the token never
 * ends up in Git or a DB dump.
 */
class Settings extends Model
{
    /** Frontend route, e.g. https://example.ch/api/revalidate */
    public string $url = '$REVALIDATE_URL';

    /** Same value as CRAFT_REVALIDATE_TOKEN in Vercel */
    public string $token = '$CRAFT_REVALIDATE_TOKEN';

    /** Seconds to wait for the frontend before handing over to the retry job */
    public int $timeout = 3;

    /** Retries through the queue after the direct call failed */
    public int $maxRetries = 5;

    /** Log entries kept in the database */
    public int $logLimit = 500;

    public function getUrl(): string
    {
        return trim((string) App::parseEnv($this->url));
    }

    public function getToken(): string
    {
        return trim((string) App::parseEnv($this->token));
    }

    public function isConfigured(): bool
    {
        return $this->getProblem() === null;
    }

    /**
     * Why nothing is sent, or null when everything is in place. Unresolved
     * variables stay as "$NAME", so those count as missing.
     *
     * The token travels in the request body, so it is only sent over HTTPS
     * (plain HTTP is allowed in devMode, for local frontends).
     */
    public function getProblem(): ?string
    {
        $url = $this->getUrl();
        $token = $this->getToken();

        if ($url === '' || str_starts_with($url, '$') || $token === '' || str_starts_with($token, '$')) {
            return 'Not configured: set REVALIDATE_URL and CRAFT_REVALIDATE_TOKEN.';
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $devMode = Craft::$app->getConfig()->getGeneral()->devMode;

        if ($scheme !== 'https' && !($scheme === 'http' && $devMode)) {
            return 'REVALIDATE_URL must start with https:// (the token is sent with every call).';
        }

        return null;
    }

    protected function defineRules(): array
    {
        return [
            [['url', 'token'], 'string'],
            [['timeout'], 'integer', 'min' => 1, 'max' => 30],
            [['maxRetries'], 'integer', 'min' => 0, 'max' => 20],
            [['logLimit'], 'integer', 'min' => 10],
        ];
    }
}
