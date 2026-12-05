<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Bref\Context\Context;
use Bref\Event\Sqs\SqsEvent;
use Bref\LaravelBridge\Queue\QueueHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

const QUEUE_URL = 'https://sqs.us-east-1.amazonaws.com/123456789012/jobs';

final class RecordingJob implements ShouldQueue
{
    use Dispatchable;

    /** @var list<string> */
    public static array $handled = [];

    public function __construct(public string $value) {}

    public function handle(): void
    {
        self::$handled[] = $this->value;
    }
}

beforeEach(function (): void {
    // Set by Lambda, and by Craft Cloud on every function
    $_SERVER['LAMBDA_TASK_ROOT'] = base_path();
    $_SERVER['QUEUE_CONNECTION'] = 'sqs';
    $_SERVER['SQS_QUEUE'] = QUEUE_URL;
    $this->refreshApplication();

    RecordingJob::$handled = [];
    $this->sqsCalls = [];
    $sqs = new MockHandler;
    foreach (['SendMessage' => ['MessageId' => 'message-1'], 'DeleteMessage' => []] as $result) {
        $sqs->append(function (CommandInterface $command) use ($result): Result {
            $this->sqsCalls[] = $command;

            return new Result($result);
        });
    }

    config([
        'queue.connections.sqs.key' => 'key',
        'queue.connections.sqs.secret' => 'secret',
        'queue.connections.sqs.handler' => $sqs,
        'queue.failed.driver' => 'null',
        'bref.log_jobs' => false,
    ]);
});

afterEach(function (): void {
    unset($_SERVER['LAMBDA_TASK_ROOT'], $_SERVER['QUEUE_CONNECTION'], $_SERVER['SQS_QUEUE']);
});

it("runs Craft's queued jobs with Bref's QueueHandler on Craft Cloud", function (): void {
    $this->registerCloud(onCloud: true);

    RecordingJob::dispatch('hello');

    // SQS invokes the worker function with the message it was sent
    $this->app->make(QueueHandler::class)->handleSqs(new SqsEvent(['Records' => [[
        'eventSource' => 'aws:sqs',
        'eventSourceARN' => 'arn:aws:sqs:us-east-1:123456789012:jobs',
        'messageId' => 'message-1',
        'receiptHandle' => 'receipt-1',
        'body' => $this->sqsCalls[0]['MessageBody'],
        'attributes' => ['ApproximateReceiveCount' => '1'],
        'messageAttributes' => [],
    ]]]), new Context('request-1', (time() + 60) * 1000, 'arn', 'trace'));

    expect(RecordingJob::$handled)->toBe(['hello'])
        ->and($this->sqsCalls[0]['QueueUrl'])->toBe(QUEUE_URL)
        ->and($this->sqsCalls[1]->getName())->toBe('DeleteMessage');
});
