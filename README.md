# Craft Cloud

Runs Craft CMS 6 on [Craft Cloud](https://craftcms.com/cloud).

```bash
composer require craftcms/cloud
```

## Development

```bash
composer install
composer test   # Pest, with Orchestra Testbench booting Craft
composer lint   # Mago
composer fix
```

Releases are tagged by hand with [release-it](https://github.com/release-it/release-it), which drafts a GitHub release:

```bash
npm run release -- 5.0.0-beta.1
```
