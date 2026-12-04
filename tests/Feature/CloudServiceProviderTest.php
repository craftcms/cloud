<?php

declare(strict_types=1);

it('sends logs to stderr, whatever the project chose', function (): void {
    $this->boot(['LOG_CHANNEL' => 'daily']);

    expect(config('logging.default'))->toBe('stderr');
});

it('uses database sessions, whatever the project chose', function (): void {
    $this->boot(['SESSION_DRIVER' => 'file']);

    expect(config('session.driver'))->toBe('database');
});

it('falls back from the database cache to memory', function (): void {
    $this->boot();

    expect(config('cache.default'))
        ->toBe('craft-cloud-failover')
        ->and(config('cache.stores.craft-cloud-failover'))
        ->toBe([
            'driver' => 'failover',
            'stores' => ['database', 'array'],
        ]);
});
