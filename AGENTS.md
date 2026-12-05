# craftcms/cloud

- Run `composer ci` (Pint, PHPStan, Pest) before committing.
- `composer install` and `composer dump-autoload` purge Testbench's skeleton, including the workbench database. In an orb, run `amp orb service restart workbench` afterwards.
- `composer serve` builds and serves the workbench: Craft 6 with this package, on SQLite, logged in as admin / password. In an orb, `amp orb services ensure` starts it behind a portal. The workbench doesn't set `CRAFT_CLOUD`, so the provider configures nothing there.
