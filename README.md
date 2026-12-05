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

## On Craft Cloud

Craft Cloud sets `CRAFT_CLOUD=1` on every function. Without it, this package configures nothing. With it, the package:

- registers [bref/laravel-bridge](https://github.com/brefphp/laravel-bridge), which this package keeps out of Laravel's package discovery
- uses Laravel's `failover` cache (the database, then memory), `database` sessions and `stderr` logs
- turns off Craft settings that don't apply to a read-only image deployed by Craft Cloud: `allowUpdates`, `ideHelperEnabled`, `backups.command`, `backups.restoreCommand`, `backups.onUpdate`, `queue.runAutomatically` and project config's `writeYamlAutomatically`

Each project's image runs as three functions, [as Bref does](https://bref.sh/docs/deploy/docker):

| Function | `BREF_RUNTIME` | Handler (`CMD`) | Invoked by |
| --- | --- | --- | --- |
| Web | `fpm` | `public/index.php` | HTTP requests |
| Queue worker | `function` | `Bref\LaravelBridge\Queue\QueueHandler` | The SQS queue ([Bref's Laravel queues](https://bref.sh/docs/laravel/queues)) |
| Console | `console` | `artisan` | Craft Cloud, with the command as the event, such as `"craft:up --no-interaction"` |

Every function also needs `QUEUE_CONNECTION=sqs` and `SQS_QUEUE` set to the queue's URL, so jobs dispatched from any of them go to SQS. The console function returns `{"exitCode": 0, "output": "…"}`, and fails the invocation when the command exits with another code.
