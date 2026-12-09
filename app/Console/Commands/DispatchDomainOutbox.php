<?php

namespace App\Console\Commands;

use App\Domain\Events\DomainEventRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class DispatchDomainOutbox extends Command
{
    protected $signature = 'domain:dispatch-outbox {--limit=100}';

    protected $description = 'Send eligible domain events to Redis with bounded failure recovery';

    public function handle(DomainEventRecovery $recovery): int
    {
        $recovery->validateConfiguration();

        Cache::lock('domain-outbox-dispatch', 30)->block(5, function () use ($recovery): void {
            $ids = $recovery->eligible()->orderBy('sequence')
                ->limit(max(1, min(1000, (int) $this->option('limit'))))->pluck('id');
            $queued = 0;

            foreach (array_chunk($ids->all(), 100) as $chunk) {
                $queued += $recovery->dispatchEvents($chunk);
            }

            $this->components->info("Queued {$queued} domain events.");
        });

        return self::SUCCESS;
    }
}
