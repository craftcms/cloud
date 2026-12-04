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

Releases are drafted by hand with the [GitHub CLI](https://cli.github.com). This drafts a release from `5.x` with generated notes; publishing it creates the tag:

```bash
gh release create 5.0.0-beta.1 --target 5.x --draft --generate-notes --prerelease
```

Leave out `--prerelease` for stable releases.
