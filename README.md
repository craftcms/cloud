# Craft Cloud Package

The Cloud package runs Craft CMS 6 on [Craft Cloud](https://craftcms.com/cloud).

```bash
composer require craftcms/cloud
```

## Static cache

On Craft Cloud, the gateway and CDN cache site pages. Cloud builds on [craftcms/http-cache](https://github.com/craftcms/http-cache): it registers the `cloud` client as the default and sends Craft's cache tags in `Cache-Tag`.

Craft's `CollectCacheDependencies` middleware collects tags and the earliest expiry on GET and HEAD requests. Routes in the `craft` group include it, and other routes can opt in with `->middleware(CollectCacheDependencies::class)`.

`CDN-Cache-Control` tells the CDN how long it may cache each response:

- A page's own `CDN-Cache-Control`, `s-maxage`, `max-age` or `Expires` (including `{% expires %}`) is used first.
- Pages on Craft's routes without a lifetime of their own get `cloud.static_cache.max_age` (a year) and `stale_while_revalidate` (an hour), queued with `ResponseHeaders::cacheControl(default: true)`. `Authorization` requests don't.
- Every lifetime is capped at the earliest collected expiry. The page's `Cache-Control` isn't changed.
- Responses a shared cache mustn't store, such as `no-store`, `no-cache`, `private` or cookie-setting responses, get `no-store`, as do responses with no lifetime.

Tags are hashed to `{shortEnvironmentId}{crc32}` and limited to Cloudflare's 1,000 tags and 16 KiB. Pages that hit the limit get `{environmentId}:overflow`, which every tag purge also purges.

When Craft invalidates tags, the package purges them through the signed gateway API once the request, command or queue job finishes. Cloud also purges saved pages by URL and has the gateway fetch them again. Failures, including a missing environment ID or signing key, are reported without failing anything. To mark tagged pages stale instead, set `'clients' => ['cloud' => ['soft_purge' => true]]` in `config/http-cache.php`.

The Caches utility has a “Craft Cloud static cache” option, and `php craft cloud:static-cache:purge` purges everything, or only what `--pages`, `--assets`, `--tag=*` and `--prefix=*` select.

Cloud reads `CRAFT_CLOUD_ENVIRONMENT_ID`, `CRAFT_CLOUD_SIGNING_KEY` and `CRAFT_CLOUD_GATEWAY_URL` in `config/cloud.php`.

## Development

```bash
composer install
composer tests    # Pest, with Orchestra Testbench booting Craft
composer phpstan  # PHPStan with Larastan
composer ci       # Pint (fixes in place), PHPStan, then tests
```
