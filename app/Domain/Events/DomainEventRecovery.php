<?php

namespace App\Domain\Events;

use App\Jobs\DeliverDomainEvent;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class DomainEventRecovery
{
    public function validateConfiguration(): void
    {
        $cycles = config('pos.domain_max_delivery_cycles');
        $delays = config('pos.domain_recovery_delays');

        if (! is_int($cycles) || $cycles < 1 || $cycles > 100 || ! is_array($delays)
            || ! array_is_list($delays) || count($delays) !== $cycles - 1) {
            throw new InvalidArgumentException('Invalid domain delivery cycle configuration.');
        }

        $previous = 60;
        foreach ($delays as $delay) {
            if (! is_int($delay) || $delay < $previous || $delay > 86400) {
                throw new InvalidArgumentException('Domain recovery delays must be increasing integers between 60 and 86400 seconds.');
            }
            $previous = $delay;
        }

        if ((int) config('queue.connections.redis.retry_after') <= 30) {
            throw new InvalidArgumentException('Redis retry_after must exceed the 30-second domain job timeout.');
        }
    }

    public function eligible(): Builder
    {
        return DB::table('domain_outbox')
            ->whereNull('processed_at')
            ->whereNull('quarantined_at')
            ->where(fn (Builder $query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinute()))
            ->where(function (Builder $query): void {
                $query->whereNull('blocked_event_id')->orWhereExists(function (Builder $receipts): void {
                    $receipts->selectRaw('1')->from('domain_event_receipts')
                        ->whereColumn('domain_event_receipts.event_id', 'domain_outbox.blocked_event_id')
                        ->whereColumn('domain_event_receipts.consumer', 'domain_outbox.blocked_consumer');
                });
            });
    }

    public function isRowEligible(?object $row): bool
    {
        $now = now();

        return $this->isRowEligibleAt($row, $now, $now->copy()->subMinute());
    }

    public function dispatchEvent(string $id): int
    {
        return $this->dispatchEvents([$id]);
    }

    /**
     * Dispatch multiple eligible domain events in a single transaction, preserving caller order.
     *
     * @param  list<string>  $ids
     */
    public function dispatchEvents(array $ids): int
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return 0;
        }

        return DB::transaction(function () use ($ids): int {
            $rows = DB::table('domain_outbox')
                ->select([
                    'id',
                    'event_name',
                    'processed_at',
                    'quarantined_at',
                    'next_attempt_at',
                    'dispatched_at',
                    'blocked_event_id',
                    'blocked_consumer',
                    'active_delivery_id',
                ])
                ->whereIn('id', $ids)
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($rows->isEmpty()) {
                return 0;
            }

            $blockedEventIds = $rows->pluck('blocked_event_id')->filter()->unique()->values()->all();
            $readyBlockedReceipts = [];
            if ($blockedEventIds !== []) {
                foreach (DB::table('domain_event_receipts')
                    ->select(['event_id', 'consumer'])
                    ->whereIn('event_id', $blockedEventIds)
                    ->get() as $receipt) {
                    $readyBlockedReceipts[$receipt->event_id.'|'.$receipt->consumer] = true;
                }
            }

            $now = now();
            $staleBefore = $now->copy()->subMinute();
            $dispatched = 0;

            foreach ($ids as $id) {
                $row = $rows->get($id);
                if (! $this->isRowEligibleAt($row, $now, $staleBefore, $readyBlockedReceipts)) {
                    continue;
                }

                $deliveryId = $row->active_delivery_id ?? (string) Str::uuid();
                $queue = $this->queueForEvent($row->event_name);
                $job = new DeliverDomainEvent($id, $deliveryId, $queue);
                $job->onConnection('redis')->beforeCommit();
                Queue::connection('redis')->push($job, '', $queue);

                DB::table('domain_outbox')->where('id', $id)->update([
                    'active_delivery_id' => $deliveryId,
                    'dispatched_at' => $now,
                    'attempts' => DB::raw('attempts + 1'),
                    'next_attempt_at' => null,
                    'blocked_event_id' => null,
                    'blocked_consumer' => null,
                ]);

                $dispatched++;
            }

            return $dispatched;
        });
    }

    /**
     * @param  array<string, true>|null  $readyBlockedReceipts
     */
    private function isRowEligibleAt(?object $row, CarbonInterface $now, CarbonInterface $staleBefore, ?array $readyBlockedReceipts = null): bool
    {
        if ($row === null || $row->processed_at !== null || $row->quarantined_at !== null) {
            return false;
        }

        if ($row->next_attempt_at !== null && ! Carbon::parse($row->next_attempt_at)->lessThanOrEqualTo($now)) {
            return false;
        }

        if ($row->dispatched_at !== null && ! Carbon::parse($row->dispatched_at)->lessThan($staleBefore)) {
            return false;
        }

        if ($row->blocked_event_id !== null) {
            if ($readyBlockedReceipts !== null) {
                return isset($readyBlockedReceipts[$row->blocked_event_id.'|'.$row->blocked_consumer]);
            }

            return DB::table('domain_event_receipts')
                ->where('event_id', $row->blocked_event_id)
                ->where('consumer', $row->blocked_consumer)
                ->exists();
        }

        return true;
    }

    public function queueForEvent(string $eventName): string
    {
        if ($eventName === 'IngredientStockChanged') {
            $inventoryQueue = config('pos.domain_inventory_queue');
            if (is_string($inventoryQueue) && $inventoryQueue !== '') {
                return $inventoryQueue;
            }
        }

        return (string) config('pos.domain_queue', 'domain');
    }

    public function canProcess(?object $row, ?string $deliveryId): bool
    {
        return $row !== null && $row->processed_at === null && $row->quarantined_at === null
            && ($row->next_attempt_at === null || Carbon::parse($row->next_attempt_at)->lessThanOrEqualTo(now()))
            && $row->active_delivery_id === $deliveryId;
    }

    public function recordError(string $eventId, ?string $deliveryId, Throwable $error, ?string $consumer): void
    {
        DB::transaction(function () use ($eventId, $deliveryId, $error, $consumer): void {
            $row = DB::table('domain_outbox')
                ->select(['id', 'processed_at', 'quarantined_at', 'next_attempt_at', 'active_delivery_id'])
                ->where('id', $eventId)
                ->lockForUpdate()
                ->first();
            if (! $this->canProcess($row, $deliveryId)) {
                return;
            }

            DB::table('domain_outbox')->where('id', $eventId)->update([
                'last_error' => $error->getMessage(), 'last_failed_at' => now(), 'last_failed_consumer' => $consumer,
            ]);
        });
    }

    public function block(string $eventId, string $deliveryId, AggregateEventNotReady $error): void
    {
        $unblockedImmediately = DB::transaction(function () use ($eventId, $deliveryId, $error): bool {
            $row = DB::table('domain_outbox')
                ->select(['id', 'processed_at', 'quarantined_at', 'next_attempt_at', 'active_delivery_id'])
                ->where('id', $eventId)
                ->lockForUpdate()
                ->first();
            if (! $this->canProcess($row, $deliveryId)) {
                return false;
            }

            DB::table('domain_outbox')->where('id', $eventId)->update([
                'blocked_event_id' => $error->previousEventId, 'blocked_consumer' => $error->consumer,
                'active_delivery_id' => null, 'dispatched_at' => null,
            ]);

            if (! config('pos.fast_outbox_dispatch', false)) {
                return false;
            }

            return DB::table('domain_outbox')
                ->where('id', $error->previousEventId)
                ->whereNotNull('processed_at')
                ->sharedLock()
                ->exists()
                && DB::table('domain_event_receipts')
                    ->where('event_id', $error->previousEventId)
                    ->where('consumer', $error->consumer)
                    ->exists();
        });

        if ($unblockedImmediately) {
            DB::afterCommit(function () use ($eventId): void {
                try {
                    $this->dispatchEvent($eventId);
                } catch (Throwable) {
                    // Best-effort fast path; domain:dispatch-outbox recovers eligible rows.
                }
            });
        }
    }

    public function complete(string $eventId, ?string $deliveryId): bool
    {
        return DB::transaction(function () use ($eventId, $deliveryId): bool {
            $row = DB::table('domain_outbox')
                ->select(['id', 'processed_at', 'quarantined_at', 'next_attempt_at', 'active_delivery_id'])
                ->where('id', $eventId)
                ->lockForUpdate()
                ->first();
            if ($this->canProcess($row, $deliveryId) && $this->hasAllReceipts($eventId)) {
                $this->markProcessed($eventId);

                return true;
            }

            return false;
        });
    }

    public function dispatchUnblockedDependents(string $eventId): void
    {
        if (! config('pos.fast_outbox_dispatch', false)) {
            return;
        }

        DB::afterCommit(function () use ($eventId): void {
            try {
                $dependents = DB::table('domain_outbox')
                    ->select(['id', 'event_name'])
                    ->where('blocked_event_id', $eventId)
                    ->whereNull('processed_at')
                    ->whereNull('quarantined_at')
                    ->where(fn (Builder $query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                    ->where(fn (Builder $query) => $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinute()))
                    ->whereExists(function (Builder $receipts): void {
                        $receipts->selectRaw('1')->from('domain_event_receipts')
                            ->whereColumn('domain_event_receipts.event_id', 'domain_outbox.blocked_event_id')
                            ->whereColumn('domain_event_receipts.consumer', 'domain_outbox.blocked_consumer');
                    })
                    ->orderBy('sequence')
                    ->get();

                if ($dependents->isEmpty()) {
                    return;
                }

                [$priority, $stock] = $dependents->partition(
                    static fn (object $row): bool => $row->event_name !== 'IngredientStockChanged',
                );

                $orderedIds = $priority->merge($stock)->pluck('id')->all();
                if ($orderedIds !== []) {
                    $this->dispatchEvents($orderedIds);
                }
            } catch (Throwable) {
                // Best-effort fast path; domain:dispatch-outbox recovers eligible rows.
            }
        });
    }

    public function exhausted(string $eventId, string $deliveryId, ?Throwable $error): void
    {
        $this->validateConfiguration();

        $finalized = DB::transaction(function () use ($eventId, $deliveryId, $error): bool {
            $row = DB::table('domain_outbox')->where('id', $eventId)->lockForUpdate()->first();
            if (! $this->canProcess($row, $deliveryId)) {
                return false;
            }
            if ($this->hasAllReceipts($eventId)) {
                $this->markProcessed($eventId);

                return true;
            }

            $failedCycles = (int) $row->failed_cycles + 1;
            $quarantined = $failedCycles >= config('pos.domain_max_delivery_cycles');
            $nextAttempt = $quarantined ? null : now()->addSeconds(config('pos.domain_recovery_delays')[$failedCycles - 1]);
            $consumer = $row->last_failed_consumer ?? $this->missingConsumers($eventId)[0] ?? null;

            DB::table('domain_outbox')->where('id', $eventId)->update([
                'failed_cycles' => $failedCycles, 'active_delivery_id' => null,
                'next_attempt_at' => $nextAttempt, 'quarantined_at' => $quarantined ? now() : null,
                'dispatched_at' => null, 'last_error' => $error?->getMessage() ?? 'Domain event delivery failed.',
                'last_failed_at' => now(), 'last_failed_consumer' => $consumer,
            ]);

            Log::warning('Domain event delivery cycle exhausted.', $this->context($row) + [
                'consumer' => $consumer, 'delivery_id' => $deliveryId, 'failed_cycles' => $failedCycles,
                'next_attempt_at' => $nextAttempt?->toIso8601String(), 'quarantined' => $quarantined,
            ]);
            if ($quarantined) {
                Log::error('Domain event quarantined; operator intervention required.', $this->context($row) + [
                    'consumer' => $consumer, 'failed_cycles' => $failedCycles, 'quarantined' => true,
                ]);
            }

            return false;
        });

        if ($finalized) {
            $this->dispatchUnblockedDependents($eventId);
        }
    }

    public function retry(string $eventId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan pengulangan wajib diisi.');
        }

        DB::transaction(function () use ($eventId, $reason): void {
            $row = DB::table('domain_outbox')->where('id', $eventId)->lockForUpdate()->first();
            if ($row === null || $row->processed_at !== null || $row->quarantined_at === null) {
                throw new InvalidArgumentException('Event tidak ditemukan, sudah diproses, atau tidak dikarantina.');
            }

            DB::table('domain_outbox')->where('id', $eventId)->update([
                'failed_cycles' => 0, 'quarantined_at' => null, 'active_delivery_id' => null,
                'next_attempt_at' => now(), 'dispatched_at' => null,
            ]);

            Log::notice('Domain event manually scheduled for retry.', $this->context($row) + [
                'consumer' => $row->last_failed_consumer, 'reason' => trim($reason),
                'previous_failed_cycles' => $row->failed_cycles, 'failed_cycles' => 0, 'quarantined' => false,
            ]);
        });
    }

    /** @return list<string> */
    public function missingConsumers(string $eventId): array
    {
        $completed = DB::table('domain_event_receipts')->where('event_id', $eventId)->pluck('consumer')->all();

        return array_values(array_diff(DomainEventConsumers::NAMES, $completed));
    }

    private function hasAllReceipts(string $eventId): bool
    {
        return $this->missingConsumers($eventId) === [];
    }

    private function markProcessed(string $eventId): void
    {
        DB::table('domain_outbox')->where('id', $eventId)->update([
            'processed_at' => now(), 'last_error' => null, 'last_failed_at' => null, 'last_failed_consumer' => null,
            'active_delivery_id' => null, 'next_attempt_at' => null, 'blocked_event_id' => null, 'blocked_consumer' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function context(object $row): array
    {
        return [
            'event_id' => $row->id, 'event_name' => $row->event_name,
            'aggregate_type' => $row->aggregate_type, 'aggregate_id' => $row->aggregate_id,
            'aggregate_version' => $row->aggregate_version, 'correlation_id' => $row->correlation_id,
        ];
    }
}
