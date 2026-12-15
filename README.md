# Craft Cloud Package

The Cloud package runs Craft CMS 6 on [Craft Cloud](https://craftcms.com/cloud).

```bash
composer require craftcms/cloud
```

## Static cache

Cloud registers `cloud` as the default client for `craftcms/http-cache` and configures its `Cache-Tag` formatter.

On GET and HEAD requests outside the control panel, Craft's `CollectCacheDependencies` middleware collects element dependencies and custom tags added with `CacheDependencyCollector::addTags()`. Routes in the `craft` group include it by default. Other routes can opt in with `->middleware(CollectCacheDependencies::class)`.

Cloud also sets the package's `shared_cache_control` header to `CDN-Cache-Control`, with a default of one year and an hour of `stale-while-revalidate` for pages that set no lifetime of their own. A page's own `CDN-Cache-Control`, `s-maxage`, `max-age` or `Expires` (including `{% expires %}` and `ResponseHeaders::setCache()`) is used instead. Every lifetime is capped at the earliest collected expiry, and the page's `Cache-Control` header isn't changed. Responses a shared cache mustn't store, such as `no-store`, `no-cache`, `private` or cookie-setting responses, get `CDN-Cache-Control: no-store`. Actions and requests with `Authorization` don't get the default. To change the default, set `shared_cache_control.default_max_age` and `default_stale_while_revalidate` in `config/http-cache.php`.

`Cache-Tag` holds each tag hashed to `{shortEnvironmentId}{crc32}`, limited to Cloudflare's 1,000 tags and 16 KiB, with `{environmentId}:overflow` added when tags are dropped. Purges hash tags the same way, and every tag purge also purges `{environmentId}:overflow`.

The `craftcms/http-cache` package invalidates element tags (other than for drafts and revisions) on the default client, which is `cloud`, and Cloud purges saved elements with URIs by URL and has the gateway fetch them again. Purges are sent through the signed gateway API once the request, command or queue job finishes, and failures, including a missing environment ID or signing key, are reported without failing it. To mark tagged pages stale instead of removing them, set `'clients' => ['cloud' => ['soft_purge' => true]]` in `config/http-cache.php`.

The Caches utility has a “Craft Cloud static cache” option, and these commands purge directly:

- `php craft cloud:static-cache:purge-all`
- `php craft cloud:static-cache:purge-origin`
- `php craft cloud:static-cache:purge-cdn`
- `php craft cloud:static-cache:purge-tags {tags*}`
- `php craft cloud:static-cache:purge-prefixes {prefixes*}`

Cloud reads `CRAFT_CLOUD_ENVIRONMENT_ID` and `CRAFT_CLOUD_SIGNING_KEY`. `config/cloud.php` can set `environment_id`, `signing_key` and `gateway_base_url`.

## Development

```bash
composer install
composer tests    # Pest, with Orchestra Testbench booting Craft
composer phpstan  # PHPStan with Larastan
composer ci       # Pint (fixes in place), PHPStan, then tests
```
