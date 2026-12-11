# Next.js Revalidate for Craft CMS

Tells a Next.js frontend to refresh its ISR cache whenever content changes in Craft.
Replaces the per-element-type webhooks of `craftcms/webhooks`.

## Why not webhooks

| | Webhooks plugin | This plugin |
|---|---|---|
| Change live right away, without queue cron | ❌ sent through the queue | ✅ sent at the end of the request |
| Retry when the frontend is down | ✅ | ✅ queue job, up to 5 retries (1, 5, 15, 30, 60 min) |
| Log in the Control Panel | ✅ | ✅ Utilities → Next.js Revalidate |
| All element types covered | ❌ one webhook per type and event | ✅ automatically |
| Moving in structures (page tree, navigation) | ⚠️ `Structures::afterMoveElement` no longer fires since Craft 5.9 | ✅ element event, works in all Craft 5 versions |
| Configuration | in the database | `.env` + Composer, nothing in the DB |
| Calls per save | one per webhook (several) | one |

## What triggers a refresh

- Saving, deleting, restoring any element: entries, navigation nodes, assets, categories, globals …
- Moving an element in a structure (page tree, navigation order)
- URI changes of child pages when a parent's slug changes
- Project config changes (sections, sites, settings)

Ignored: drafts, revisions, autosaves, users and propagation to other sites (part of the save itself).
Nested entries (Matrix blocks) count as a change of the page they belong to.
All changes of one request are sent as a single call.

## Installation

1. In the Craft project's `composer.json`:

   ```json
   "repositories": [
     { "type": "vcs", "url": "https://github.com/authentiqagency/craft-next-revalidate" }
   ]
   ```

   ```
   composer require authentiqagency/craft-next-revalidate:^1.0
   php craft plugin/install next-revalidate
   ```

   Commit `composer.json`, `composer.lock` and `config/project/project.yaml`.

2. In the `.env` of every environment that should refresh the frontend (not local development):

   ```
   REVALIDATE_URL=https://example.ch/api/revalidate
   CRAFT_REVALIDATE_TOKEN=<same value as CRAFT_REVALIDATE_TOKEN in Vercel>
   ```

   Without both variables the plugin does nothing.

3. Check: `php craft next-revalidate/send`, then `php craft next-revalidate/status`,
   or Utilities → Next.js Revalidate in the Control Panel.

4. Remove the old webhooks (Webhooks plugin) once a test save shows up in the log.

## Frontend contract

`POST` to `REVALIDATE_URL`, JSON:

```json
{
  "token": "…",
  "sender": { "siteId": 1, "uri": "news/post" },
  "changes": 1,
  "everything": false,
  "elements": [
    { "type": "entry", "group": "news", "siteId": 1, "uri": "news/post" },
    { "type": "entry", "group": "news", "siteId": 2, "uri": "actualites/article" },
    { "type": "asset", "group": "uploads", "siteId": 1, "uri": null }
  ]
}
```

- `token`: compare with `CRAFT_REVALIDATE_TOKEN`, answer 401 if it doesn't match.
- `sender`: the one changed page, if exactly one page (element with URI) changed. Empty otherwise.
- `everything` (1.1+): `true` when every page has to be refreshed (project config, retries,
  "refresh everything"). `elements` is empty then.
- `elements` (1.1+): every changed element with `type` (`entry`, `asset`, `category`,
  `globalset`, `node` …), `group` (section, category group, global set or volume handle) and
  its URI. For a changed page the URIs of all its sites are listed, so every language version
  can be refreshed.
- Simple frontends expire the whole Craft data cache on every call (e.g.
  `revalidateTag('craft-revalidate')`). Frontends with finer cache tags can use `everything`
  and `elements` to expire only what a change affects, e.g. a news entry: its pages and the
  lists; a page, navigation or global set: everything. Unknown types should refresh everything.
- Answer 2xx on success. Anything else (or no answer within 3 s) is logged and retried.

## Options

Optional `config/next-revalidate.php`:

```php
return [
    'url' => '$REVALIDATE_URL',
    'token' => '$CRAFT_REVALIDATE_TOKEN',
    'timeout' => 3,      // seconds before handing over to the retry job
    'maxRetries' => 5,
    'logLimit' => 500,   // log entries kept
];
```

## Console

```
php craft next-revalidate/status   configuration and latest calls
php craft next-revalidate/send     refresh every page now
```

## Notes

- Retries run through the Craft queue. Without a queue cron they run when someone uses the
  Control Panel, just like webhooks. Direct calls don't depend on the queue.
- Saving waits for the frontend's answer (usually < 200 ms, at most `timeout`).
- The token is never stored in the database, the queue or the log.
- The token is only sent over HTTPS (plain HTTP only in `devMode`) and redirects are not
  followed: a 3xx shows up as an error in the log, so point `REVALIDATE_URL` at the final
  address (e.g. without `www` if the frontend redirects there).
- The frontend route should compare the token in constant time and stay closed when its
  `CRAFT_REVALIDATE_TOKEN` is not set.

## Development

```
composer install
vendor/bin/phpunit
```
