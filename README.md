# Craft Cloud

Runs Craft CMS 6 on [Craft Cloud](https://craftcms.com/cloud).

```bash
composer require craftcms/cloud
```

Laravel discovers `CraftCms\Cloud\CloudServiceProvider` automatically.

This is the baseline for the Craft 6 version of the package and isn't functional on Craft Cloud yet. The provider currently configures:

- **Queue:** the environment's SQS queue (`CRAFT_CLOUD_SQS_URL`), when set, as the default connection, dispatching after commit.
- **Cache:** Laravel's `failover` store: the database, then memory.
- **Logging:** the default channel goes to stderr.
- **Sessions:** the `database` driver.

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
