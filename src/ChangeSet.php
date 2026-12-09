<?php

namespace authentiqagency\nextrevalidate;

/**
 * Collects the content changes of one request and turns them into the payload
 * for the frontend's /api/revalidate route.
 *
 * Plain PHP without Craft dependencies, so the decision logic is unit tested.
 *
 * Payload:
 *   { "token": "…", "sender": { "siteId": 1, "uri": "blog/post" }, "changes": 1 }
 *
 * - Exactly one changed page (element with URI): sender names that page, so
 *   the frontend can also re-render it right away. Elements without URI in
 *   the same request (e.g. the page's navigation nodes) don't change that.
 *   The frontend still expires its whole Craft cache, because navigation,
 *   teasers etc. on other pages may show the page too.
 * - Several pages, only elements without URI (navigation, globals, assets) or
 *   "everything" (project config, retries): sender is empty.
 */
final class ChangeSet
{
    /** @var array<string, array{siteId: int|null, uri: string|null}> */
    private array $changes = [];

    public function add(?int $siteId, ?string $uri): void
    {
        $uri = $uri === null || $uri === '' ? null : $uri;
        $this->changes["{$siteId}:{$uri}"] = ['siteId' => $siteId, 'uri' => $uri];
    }

    /**
     * A change that affects every page (e.g. project config, manual refresh).
     */
    public function addEverything(): void
    {
        $this->changes['*'] = ['siteId' => null, 'uri' => null];
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function count(): int
    {
        return count($this->changes);
    }

    public function clear(): void
    {
        $this->changes = [];
    }

    /**
     * @return array{siteId?: int, uri?: string}
     */
    public function sender(): array
    {
        if (isset($this->changes['*'])) {
            return [];
        }

        // Changes without URI (navigation nodes, assets, globals) don't block
        // naming the page: the frontend expires its whole Craft cache on every
        // call anyway, sender only lets it re-render that page right away.
        // E.g. saving a page also saves its linked navigation nodes.
        $pages = array_values(array_filter(
            $this->changes,
            fn(array $change) => $change['uri'] !== null && $change['siteId'] !== null,
        ));

        if (count($pages) !== 1) {
            return [];
        }

        return ['siteId' => $pages[0]['siteId'], 'uri' => $pages[0]['uri']];
    }

    /**
     * Short human readable description for the log, e.g. "site 1: blog/post"
     * or "3 changes".
     */
    public function summary(): string
    {
        if (isset($this->changes['*'])) {
            return 'everything';
        }

        $sender = $this->sender();

        if ($sender) {
            $others = $this->count() - 1;

            return "site {$sender['siteId']}: {$sender['uri']}" . ($others ? " (+{$others} without URL)" : '');
        }

        return $this->count() === 1 ? '1 change without URL' : "{$this->count()} changes";
    }

    /**
     * @return array{token: string, sender: array, changes: int}
     */
    public function payload(string $token): array
    {
        return [
            'token' => $token,
            'sender' => $this->sender(),
            'changes' => $this->count(),
        ];
    }
}
