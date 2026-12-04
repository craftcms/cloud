# craftcms/cloud

- Run `composer ci` (Pint, PHPStan, Pest) before committing.
- `composer install` and `composer dump-autoload` purge Testbench's skeleton, including the workbench database. In an orb, run `amp orb service restart workbench` afterwards.
