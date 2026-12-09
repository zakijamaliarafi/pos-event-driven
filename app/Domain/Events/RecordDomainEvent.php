<?php

namespace App\Domain\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class RecordDomainEvent
{
    /** @var list<list<array{id: string, event_name: string}>> */
    private static array $deferredFrames = [];

    public static function beginFastDispatchDeferral(): void
    {
        self::$deferredFrames[] = [];
    }

    public static function flushFastDispatchDeferral(): void
    {
        $entries = array_pop(self::$deferredFrames);

        if ($entries === null || $entries === []) {
            return;
        }

        $ordered = array_merge(
            array_values(array_filter($entries, static fn (array $entry): bool => $entry['event_name'] !== 'IngredientStockChanged')),
            array_values(array_filter($entries, static fn (array $entry): bool => $entry['event_name'] === 'IngredientStockChanged')),
        );

        self::dispatchAfterCommit(array_column($ordered, 'id'));
    }

    public static function discardFastDispatchDeferral(): void
    {
        array_pop(self::$deferredFrames);
    }

    /**
     * Call within the same database transaction as the aggregate change.
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(Model $aggregate, string $name, array $payload, ?string $correlationId = null): string
    {
        $row = $this->prepare($aggregate, $name, $payload, $correlationId);
        $this->insertRows([$row]);

        return $row['id'];
    }

    /**
     * Record the initial version-1 event for an aggregate created with version = 1 in the same transaction.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordCreated(Model $aggregate, string $name, array $payload, ?string $correlationId = null): string
    {
        if (! $aggregate->exists || (int) $aggregate->version !== 1) {
            return $this->record($aggregate, $name, $payload, $correlationId);
        }

        $row = $this->buildRow($aggregate, $name, $payload, $correlationId);
        $this->insertRows([$row]);

        return $row['id'];
    }

    /**
     * Increment and save the aggregate version, returning an outbox row for batch insertion.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function prepare(Model $aggregate, string $name, array $payload, ?string $correlationId = null): array
    {
        $aggregate->version = (int) $aggregate->version + 1;
        $aggregate->save();

        return $this->buildRow($aggregate, $name, $payload, $correlationId);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function insertRows(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        DB::table('domain_outbox')->insert($rows);

        if (! config('pos.fast_outbox_dispatch', false)) {
            return;
        }

        if (self::$deferredFrames !== []) {
            $frameIndex = array_key_last(self::$deferredFrames);
            foreach ($rows as $row) {
                self::$deferredFrames[$frameIndex][] = [
                    'id' => $row['id'],
                    'event_name' => $row['event_name'],
                ];
            }

            return;
        }

        self::dispatchAfterCommit(array_column($rows, 'id'));
    }

    /**
     * @param  list<string>  $ids
     */
    private static function dispatchAfterCommit(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        DB::afterCommit(function () use ($ids): void {
            try {
                $recovery = app(DomainEventRecovery::class);
                foreach ($ids as $id) {
                    $recovery->dispatchEvent($id);
                }
            } catch (Throwable) {
                // Best-effort fast path; domain:dispatch-outbox recovers pending rows.
            }
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildRow(Model $aggregate, string $name, array $payload, ?string $correlationId = null): array
    {
        $id = (string) Str::uuid();

        return [
            'id' => $id,
            'event_name' => $name,
            'schema_version' => 1,
            'aggregate_type' => $aggregate->getMorphClass(),
            'aggregate_id' => $aggregate->getKey(),
            'aggregate_version' => $aggregate->version,
            'correlation_id' => $correlationId ?? $id,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ];
    }
}
