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

it('configures the Craft Cloud SQS queue connection', function (): void {
    $this->boot(['CRAFT_CLOUD_SQS_URL' => 'https://sqs.us-east-1.amazonaws.com/123456789012/craft-cloud']);

    expect(config('queue.default'))
        ->toBe('craft-cloud-sqs')
        ->and(config('queue.connections.craft-cloud-sqs'))
        ->toBe([
            'driver' => 'sqs',
            'prefix' => '',
            'queue' => 'https://sqs.us-east-1.amazonaws.com/123456789012/craft-cloud',
            'suffix' => '',
            'after_commit' => true,
        ]);
});

it('leaves the queue alone without an SQS URL', function (): void {
    $this->boot();

    expect(config('queue.connections.craft-cloud-sqs'))->toBeNull();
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
