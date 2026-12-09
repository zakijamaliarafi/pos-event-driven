<?php

namespace App\Domain\Inventory;

use App\Console\Commands\DispatchBroadcasts;
use App\Domain\Events\DomainEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

final class IngredientNotificationConsumer
{
    public function handle(DomainEvent $event): void
    {
        if ($event->name !== 'IngredientStockChanged') {
            return;
        }
        $data = $event->payload;
        $now = now();
        if ($data['episode_started']) {
            $managerIds = User::idsWithRole('manager');

            if ($managerIds !== []) {
                $morphClass = (new User)->getMorphClass();
                $encodedData = json_encode($data + [
                    'title' => 'Stok bahan rendah',
                    'message' => $data['name'].': tersedia '.$data['available'].' '.$data['unit'].' (batas '.$data['threshold'].').',
                    'url' => '/ingredient',
                ], JSON_THROW_ON_ERROR);

                $rows = [];
                foreach ($managerIds as $managerId) {
                    $rows[] = [
                        'id' => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'pos:ingredient:'.$data['episode_id'].':'.$managerId),
                        'type' => 'ingredient.low-stock',
                        'notifiable_type' => $morphClass,
                        'notifiable_id' => $managerId,
                        'data' => $encodedData,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('notifications')->insertOrIgnore($rows);
            }
        }
        $intentId = (string) Str::uuid();
        DB::table('broadcast_outbox')->insert([
            'id' => $intentId, 'source_event_id' => $event->id,
            'message_key' => 'inventory:'.$event->id, 'event_name' => 'inventory.changed',
            'broadcast_connection' => config('broadcasting.default') ?? 'null',
            'channels' => json_encode(['private-manager.inventory']),
            'payload' => json_encode(['ingredient_id' => $data['ingredient_id']]), 'created_at' => $now,
        ]);
        DispatchBroadcasts::nudge($intentId);
    }
}
