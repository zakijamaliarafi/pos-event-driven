<?php

namespace App\Domain\Events;

use App\Console\Commands\DispatchBroadcasts;
use App\Domain\Inventory\IngredientNotificationConsumer;
use App\Domain\Inventory\InventoryEventConsumer;
use App\Domain\Orders\OrderEventConsumer;
use App\Domain\Orders\OrderNotificationConsumer;
use App\Domain\Orders\OrderProjectionConsumer;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessDomainEvent
{
    public function __construct(
        private InventoryEventConsumer $inventory,
        private OrderEventConsumer $orders,
        private OrderProjectionConsumer $projections,
        private OrderNotificationConsumer $notifications,
        private DomainEventRecovery $recovery,
        private IngredientNotificationConsumer $ingredientNotifications,
    ) {}

    public function process(string $eventId, ?string $deliveryId = null): void
    {
        $consumerName = null;
        $completed = false;
        $event = null;
        $previousEventId = null;
        $readyPredecessors = [];
        $consumers = [
            $this->inventory,
            $this->orders,
            $this->projections,
            $this->notifications,
            $this->ingredientNotifications,
        ];

        RecordDomainEvent::beginFastDispatchDeferral();
        DispatchBroadcasts::beginDeferral();

        try {
            foreach ($consumers as $index => $consumer) {
                $consumerName = $consumer::class;
                $continue = DB::transaction(function () use (
                    $index,
                    $consumer,
                    $eventId,
                    $deliveryId,
                    &$event,
                    &$previousEventId,
                    &$readyPredecessors,
                ): bool {
                    $query = DB::table('domain_outbox')->where('id', $eventId);
                    if ($index > 0) {
                        $query->select(['processed_at', 'quarantined_at', 'next_attempt_at', 'active_delivery_id']);
                    }

                    $current = $query->lockForUpdate()->first();
                    if (! $this->recovery->canProcess($current, $deliveryId)) {
                        return false;
                    }

                    if ($index === 0) {
                        $event = DomainEvent::fromRow($current);

                        if ($event->aggregateVersion > 1) {
                            $previousEventId = DB::table('domain_outbox')
                                ->where('aggregate_type', $event->aggregateType)
                                ->where('aggregate_id', $event->aggregateId)
                                ->where('aggregate_version', $event->aggregateVersion - 1)
                                ->value('id');

                            if ($previousEventId !== null) {
                                $readyPredecessors = array_fill_keys(
                                    DB::table('domain_event_receipts')->where('event_id', $previousEventId)->pluck('consumer')->all(),
                                    true,
                                );
                            }
                        }
                    }

                    $name = $consumer::class;

                    if (DB::table('domain_event_receipts')->where('event_id', $event->id)->where('consumer', $name)->exists()) {
                        return true;
                    }

                    if ($previousEventId !== null && ! isset($readyPredecessors[$name])) {
                        if (! DB::table('domain_event_receipts')
                            ->where('event_id', $previousEventId)
                            ->where('consumer', $name)
                            ->exists()) {
                            throw new AggregateEventNotReady($previousEventId, $name);
                        }

                        $readyPredecessors[$name] = true;
                    }

                    $consumer->handle($event);
                    DB::table('domain_event_receipts')->insert([
                        'event_id' => $event->id, 'consumer' => $name, 'processed_at' => now(),
                    ]);

                    return true;
                });

                if (! $continue) {
                    return;
                }
            }

            $completed = $this->recovery->complete($eventId, $deliveryId);
        } catch (AggregateEventNotReady $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->recovery->recordError($eventId, $deliveryId, $exception, $consumerName);

            throw $exception;
        } finally {
            if ($completed) {
                RecordDomainEvent::flushFastDispatchDeferral();
                DispatchBroadcasts::flushDeferral();
                $this->recovery->dispatchUnblockedDependents($eventId);
            } else {
                RecordDomainEvent::discardFastDispatchDeferral();
                DispatchBroadcasts::discardDeferral();
            }
        }
    }
}
