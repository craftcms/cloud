# Craft Cloud Package

The Cloud package runs Craft CMS 6 on [Craft Cloud](https://craftcms.com/cloud).

```bash
composer require craftcms/cloud
```

## Asset storage

The `craft-cloud` disk driver stores files in the project's Craft Cloud bucket and serves them from Craft Cloud's CDN:

```php
// config/filesystems.php
'disks' => [
    'images' => ['driver' => 'craft-cloud', 'prefix' => 'images'],
],
```

Disks are in the environment's `assets` folder. Set `prefix` for a subfolder, and `asset_transformer` to choose the disk's transforms, as on any Laravel disk.

The driver reads the bucket and credentials from the `CRAFT_CLOUD_*` variables that Craft Cloud sets. To use your own bucket elsewhere, set `CRAFT_CLOUD_PROJECT_ID`, `CRAFT_CLOUD_ENVIRONMENT_ID` and `CRAFT_CLOUD_REGION`, plus `CRAFT_CLOUD_ACCESS_KEY` and `CRAFT_CLOUD_ACCESS_SECRET` or other AWS credentials. Set `CRAFT_CLOUD_STORAGE_ENDPOINT` for an S3-compatible service such as MinIO. Without these variables, using a `craft-cloud` disk throws an error.

To keep files on your own machine in local development, choose the disk per environment:

```php
'images' => env('CRAFT_CLOUD')
    ? ['driver' => 'craft-cloud', 'prefix' => 'images']
    : ['driver' => 'local', 'root' => public_path('uploads/images'), 'url' => '/uploads/images'],
```

Craft's upgrade from Craft CMS 5 needs a disk for each filesystem handle. For each Craft Cloud filesystem, add a `craft-cloud` disk with the same handle, and its subpath as the `prefix`.

## Development

```bash
composer install
composer tests    # Pest, with Orchestra Testbench booting Craft
composer phpstan  # PHPStan with Larastan
composer ci       # Pint (fixes in place), PHPStan, then tests
```
