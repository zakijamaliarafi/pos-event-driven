<?php

namespace App\Console\Commands;

use App\Jobs\DeliverBroadcast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class DispatchBroadcasts extends Command
{
    protected $signature = 'broadcasts:dispatch {--limit=100}';

    protected $description = 'Queue pending order and inventory broadcasts for recoverable delivery';

    public function handle(): int
    {
        Cache::lock('broadcast-outbox-dispatch', 30)->block(5, function (): void {
            $rows = DB::table('broadcast_outbox')
                ->whereNull('sent_at')
                ->where(function ($query): void {
                    $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinute());
                })
                ->orderBy('sequence')
                ->limit(max(1, min(1000, (int) $this->option('limit'))))
                ->get();

            foreach ($rows as $row) {
                DeliverBroadcast::dispatch($row->id)->onConnection('redis');
                DB::table('broadcast_outbox')->where('id', $row->id)->update([
                    'dispatched_at' => now(),
                    'attempts' => DB::raw('attempts + 1'),
                ]);
            }

            $this->components->info("Queued {$rows->count()} broadcasts.");
        });

        return self::SUCCESS;
    }
}
