<?php

namespace App\Jobs;

use App\Domain\Events\AggregateEventNotReady;
use App\Domain\Events\DomainEventRecovery;
use App\Domain\Events\ProcessDomainEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class DeliverDomainEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [1, 5, 15, 30];

    public function __construct(public string $eventId, public string $deliveryId, ?string $queue = null)
    {
        $this->onQueue($queue ?? config('pos.domain_queue', 'domain'));
    }

    public function handle(ProcessDomainEvent $processor, DomainEventRecovery $recovery): void
    {
        $recovery->validateConfiguration();

        try {
            $processor->process($this->eventId, $this->deliveryId);
        } catch (AggregateEventNotReady $exception) {
            $recovery->block($this->eventId, $this->deliveryId, $exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(DomainEventRecovery::class)->exhausted($this->eventId, $this->deliveryId, $exception);
    }
}
