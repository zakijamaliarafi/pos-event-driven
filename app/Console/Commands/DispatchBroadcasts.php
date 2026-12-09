<?php

namespace App\Console\Commands;

use App\Jobs\DeliverBroadcast;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DispatchBroadcasts extends Command
{
    /** @var list<list<string>> */
    private static array $deferredFrames = [];

    protected $signature = 'broadcasts:dispatch {--limit=100}';

    protected $description = 'Queue pending order and inventory broadcasts for recoverable delivery';

    public static function beginDeferral(): void
    {
        self::$deferredFrames[] = [];
    }

    public static function flushDeferral(): void
    {
        $ids = array_pop(self::$deferredFrames);

        if ($ids === null || $ids === []) {
            return;
        }

        self::nudgeMany(array_values(array_unique($ids)));
    }

    public static function discardDeferral(): void
    {
        array_pop(self::$deferredFrames);
    }

    public static function nudge(string $id): void
    {
        if (! config('pos.fast_outbox_dispatch', false)) {
            return;
        }

        if (self::$deferredFrames !== []) {
            $frameIndex = array_key_last(self::$deferredFrames);
            self::$deferredFrames[$frameIndex][] = $id;

            return;
        }

        self::nudgeMany([$id]);
    }

    /**
     * @param  list<string>  $ids
     */
    private static function nudgeMany(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        DB::afterCommit(function () use ($ids): void {
            try {
                foreach ($ids as $id) {
                    self::dispatchIntent($id);
                }
            } catch (Throwable) {
                // Best-effort fast path; broadcasts:dispatch recovers unsent intents.
            }
        });
    }

    public static function queueForEvent(string $eventName): string
    {
        if ($eventName === 'inventory.changed') {
            $inventoryQueue = config('pos.broadcast_inventory_queue');
            if (is_string($inventoryQueue) && $inventoryQueue !== '') {
                return $inventoryQueue;
            }
        }

        return (string) config('pos.broadcast_queue', 'default');
    }

    public static function dispatchIntent(string $id): int
    {
        return DB::transaction(function () use ($id): int {
            $row = DB::table('broadcast_outbox')
                ->select(['id', 'event_name', 'sent_at', 'dispatched_at'])
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->sent_at !== null) {
                return 0;
            }

            if ($row->dispatched_at !== null && ! Carbon::parse($row->dispatched_at)->lessThan(now()->subMinute())) {
                return 0;
            }

            DeliverBroadcast::dispatch($row->id, self::queueForEvent($row->event_name))->onConnection('redis');
            DB::table('broadcast_outbox')->where('id', $row->id)->update([
                'dispatched_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
            ]);

            return 1;
        });
    }

    public function handle(): int
    {
        Cache::lock('broadcast-outbox-dispatch', 30)->block(5, function (): void {
            $ids = DB::table('broadcast_outbox')
                ->whereNull('sent_at')
                ->where(function ($query): void {
                    $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinute());
                })
                ->orderBy('sequence')
                ->limit(max(1, min(1000, (int) $this->option('limit'))))
                ->pluck('id');

            $queued = 0;

            foreach ($ids as $id) {
                $queued += self::dispatchIntent($id);
            }

            $this->components->info("Queued {$queued} broadcasts.");
        });

        return self::SUCCESS;
    }
}
