# Craft Cloud

Runs Craft CMS 6 on [Craft Cloud](https://craftcms.com/cloud).

```bash
composer require craftcms/cloud
```

## Development

```bash
composer install
composer tests    # Pest, with Orchestra Testbench booting Craft
composer phpstan  # PHPStan with Larastan
composer ci       # Pint (fixes in place), PHPStan, then tests
```

## Releases

```bash
gh release create 5.0.0-beta.1 --target 5.x --draft --generate-notes --prerelease
```
