# Craft Cloud Package

The Cloud package runs Craft CMS 6 on [Craft Cloud](https://craftcms.com/cloud).

```bash
composer require craftcms/cloud
```

## Static cache

Cloud registers `cloud` as the default client for `craftcms/http-cache` and configures its `Cache-Tag` formatter.

On GET and HEAD requests outside the control panel, Craft's `CollectCacheDependencies` middleware collects element dependencies and custom tags added with `CacheDependencyCollector::addTags()`. Routes in the `craft` group include it by default. Other routes can opt in with `->middleware(CollectCacheDependencies::class)`.

Cloud's global `CacheResponse` middleware reads the final response and uses the first available policy for `CDN-Cache-Control`:

- a `CDN-Cache-Control` header the page set itself, or
- the page's `s-maxage`, `max-age` or `Expires` lifetime (including `{% expires %}` and `ResponseHeaders::setCache()`), with `stale-while-revalidate` and `stale-if-error`, or
- for pages that set no cache policy of their own, Cloud's default of one year with an hour of `stale-while-revalidate`.

Cloud caps the lifetime, including one from the page's own `CDN-Cache-Control`, at the earliest collected expiry. It leaves the page's `Cache-Control` header alone.

Cloud checks `ResponseCacheability::isCacheable()` before sending a CDN policy. Responses with `no-store`, `no-cache`, `private`, or cookies get `CDN-Cache-Control: no-store`, so the CDN doesn't fall back to their `Cache-Control`. Actions and requests with `Authorization` don't get the default lifetime.

`Cache-Tag` holds each tag hashed to `{shortEnvironmentId}{crc32}`, limited to Cloudflare's 1,000 tags and 16 KiB, with `{environmentId}:overflow` added when tags are dropped. Purges hash tags the same way, and every tag purge also purges `{environmentId}:overflow`.

The `craftcms/http-cache` package invalidates element tags (other than for drafts and revisions) on the default client, which is `cloud`, and Cloud purges saved and deleted elements with URIs by URL. Purges are sent through the signed gateway API once the request, command or queue job finishes, and failures, including a missing environment ID or signing key, are reported without failing it. To mark tagged pages stale instead of removing them, set `'clients' => ['cloud' => ['soft_purge' => true]]` in `config/http-cache.php`.

The Caches utility has a “Craft Cloud static cache” option, and these commands purge directly:

- `php craft cloud:static-cache:purge-all`
- `php craft cloud:static-cache:purge-origin`
- `php craft cloud:static-cache:purge-cdn`
- `php craft cloud:static-cache:purge-tags {tags*}`
- `php craft cloud:static-cache:purge-prefixes {prefixes*}`

Cloud reads `CRAFT_CLOUD_ENVIRONMENT_ID` and `CRAFT_CLOUD_SIGNING_KEY`. `config/cloud.php` can set `environment_id`, `signing_key`, `gateway_base_url`, `static_cache_duration` and `static_cache_stale_while_revalidate_duration`.

## Development

```bash
composer install
composer tests    # Pest, with Orchestra Testbench booting Craft
composer phpstan  # PHPStan with Larastan
composer ci       # Pint (fixes in place), PHPStan, then tests
```
