<?php

declare(strict_types=1);

it('leaves the project config alone outside Lambda', function (): void {
    $this->boot(['LOG_CHANNEL' => 'daily', 'SESSION_DRIVER' => 'file']);

    expect(config('logging.default'))->toBe('daily')
        ->and(config('session.driver'))->toBe('file')
        ->and(config('cache.stores'))->not->toHaveKey('craft-cloud-failover');
});

it('sends logs to stderr, whatever the project chose', function (): void {
    $this->boot(['AWS_LAMBDA_RUNTIME_API' => '127.0.0.1:9001', 'LOG_CHANNEL' => 'daily']);

    expect(config('logging.default'))->toBe('stderr');
});

it('uses database sessions, whatever the project chose', function (): void {
    $this->boot(['AWS_LAMBDA_RUNTIME_API' => '127.0.0.1:9001', 'SESSION_DRIVER' => 'file']);

    expect(config('session.driver'))->toBe('database');
});

it('falls back from the database cache to memory', function (): void {
    $this->boot(['AWS_LAMBDA_RUNTIME_API' => '127.0.0.1:9001']);

    expect(config('cache.default'))
        ->toBe('craft-cloud-failover')
        ->and(config('cache.stores.craft-cloud-failover'))
        ->toBe([
            'driver' => 'failover',
            'stores' => ['database', 'array'],
        ]);
});
