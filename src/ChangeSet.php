<?php

namespace authentiqagency\nextrevalidate;

/**
 * Collects the content changes of one request and turns them into the payload
 * for the frontend's /api/revalidate route.
 *
 * Plain PHP without Craft dependencies, so the decision logic is unit tested.
 *
 * Payload:
 *   {
 *     "token": "…",
 *     "sender": { "siteId": 1, "uri": "blog/post" },
 *     "changes": 1,
 *     "everything": false,
 *     "elements": [
 *       { "type": "entry", "group": "news", "siteId": 1, "uri": "blog/post" },
 *       { "type": "entry", "group": "news", "siteId": 2, "uri": "fr/blog/article" }
 *     ]
 *   }
 *
 * sender / changes (since 1.0):
 * - Exactly one changed page (element with URI): sender names that page, so
 *   the frontend can also re-render it right away. Elements without URI in
 *   the same request (e.g. the page's navigation nodes) don't change that.
 * - Several pages, only elements without URI (navigation, globals, assets) or
 *   "everything" (project config, retries): sender is empty.
 *
 * everything / elements (since 1.1), for frontends that refresh selectively:
 * - everything: true when every page has to be refreshed; elements is empty.
 * - elements: every changed element with its type (entry, asset, category,
 *   globalset, node …), its group (section, category group, global set or
 *   volume handle) and its URI. For changed pages the URIs of all their
 *   sites are listed, so the frontend can refresh every language version.
 */
final class ChangeSet
{
    /** @var array<string, array{siteId: int|null, uri: string|null, type: string|null, group: string|null}> */
    private array $changes = [];

    /**
     * Other site versions of changed elements. Listed in elements, but not
     * counted as changes and never named as sender.
     *
     * @var array<string, array{siteId: int|null, uri: string|null, type: string|null, group: string|null}>
     */
    private array $localized = [];

    public function add(?int $siteId, ?string $uri, ?string $type = null, ?string $group = null): void
    {
        $uri = self::normalizeUri($uri);
        $this->changes[self::key($siteId, $uri, $type, $group)] = self::change($siteId, $uri, $type, $group);
    }

    /**
     * Another site version of an element that was added with add().
     */
    public function addLocalized(?int $siteId, ?string $uri, ?string $type = null, ?string $group = null): void
    {
        $uri = self::normalizeUri($uri);
        $this->localized[self::key($siteId, $uri, $type, $group)] = self::change($siteId, $uri, $type, $group);
    }

    /**
     * A change that affects every page (e.g. project config, manual refresh).
     */
    public function addEverything(): void
    {
        $this->changes['*'] = self::change(null, null, null, null);
    }

    public function isEverything(): bool
    {
        return isset($this->changes['*']);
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
        $this->localized = [];
    }

    /**
     * @return array{siteId?: int, uri?: string}
     */
    public function sender(): array
    {
        if ($this->isEverything()) {
            return [];
        }

        // Changes without URI (navigation nodes, assets, globals) don't block
        // naming the page. E.g. saving a page also saves its linked
        // navigation nodes.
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
     * All changed elements including the other site versions of changed
     * pages, without duplicates. Empty when everything changed.
     *
     * @return list<array{type: string|null, group: string|null, siteId: int|null, uri: string|null}>
     */
    public function elements(): array
    {
        if ($this->isEverything()) {
            return [];
        }

        $elements = [];

        foreach ($this->changes + $this->localized as $change) {
            $elements[] = [
                'type' => $change['type'],
                'group' => $change['group'],
                'siteId' => $change['siteId'],
                'uri' => $change['uri'],
            ];
        }

        return $elements;
    }

    /**
     * Short human readable description for the log, e.g.
     * "site 1: blog/post (news)" or "3 changes (asset, entry:news)".
     */
    public function summary(): string
    {
        if ($this->isEverything()) {
            return 'everything';
        }

        $sender = $this->sender();

        if ($sender) {
            $others = $this->count() - 1;
            $group = $this->senderGroup();

            return "site {$sender['siteId']}: {$sender['uri']}"
                . ($group !== null ? " ({$group})" : '')
                . ($others ? " (+{$others} without URL)" : '');
        }

        $base = $this->count() === 1 ? '1 change without URL' : "{$this->count()} changes";
        $kinds = $this->kinds();

        return $kinds ? "{$base} (" . implode(', ', $kinds) . ')' : $base;
    }

    /**
     * @return array{token: string, sender: array, changes: int, everything: bool, elements: list<array>}
     */
    public function payload(string $token): array
    {
        return [
            'token' => $token,
            'sender' => $this->sender(),
            'changes' => $this->count(),
            'everything' => $this->isEverything(),
            'elements' => $this->elements(),
        ];
    }

    private function senderGroup(): ?string
    {
        foreach ($this->changes as $change) {
            if ($change['uri'] !== null && $change['siteId'] !== null) {
                return $change['group'];
            }
        }

        return null;
    }

    /**
     * Distinct "type:group" labels of the changes, e.g. ["asset:images", "node"].
     *
     * @return list<string>
     */
    private function kinds(): array
    {
        $kinds = [];

        foreach ($this->changes as $change) {
            if ($change['type'] === null) {
                continue;
            }

            $kinds[] = $change['group'] !== null ? "{$change['type']}:{$change['group']}" : $change['type'];
        }

        $kinds = array_values(array_unique($kinds));
        sort($kinds);

        return $kinds;
    }

    private static function normalizeUri(?string $uri): ?string
    {
        return $uri === null || $uri === '' ? null : $uri;
    }

    private static function key(?int $siteId, ?string $uri, ?string $type, ?string $group): string
    {
        // Elements without URI are told apart by type and group, so an asset
        // and a global set in the same request are listed separately.
        return $uri !== null ? "{$siteId}:{$uri}" : "{$siteId}:{$type}:{$group}";
    }

    /**
     * @return array{siteId: int|null, uri: string|null, type: string|null, group: string|null}
     */
    private static function change(?int $siteId, ?string $uri, ?string $type, ?string $group): array
    {
        return ['siteId' => $siteId, 'uri' => $uri, 'type' => $type, 'group' => $group];
    }
}
