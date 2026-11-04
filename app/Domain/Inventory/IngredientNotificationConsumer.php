<?php

namespace App\Domain\Inventory;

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
        if ($data['episode_started']) {
            foreach (User::query()->whereHas('roles', fn ($query) => $query->where('name', 'manager')->where('guard_name', 'web'))->get() as $manager) {
                $id = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'pos:ingredient:'.$data['episode_id'].':'.$manager->id);
                DB::table('notifications')->insertOrIgnore([
                    'id' => $id, 'type' => 'ingredient.low-stock',
                    'notifiable_type' => $manager->getMorphClass(), 'notifiable_id' => $manager->id,
                    'data' => json_encode($data + ['title' => 'Stok bahan rendah', 'message' => $data['name'].': tersedia '.$data['available'].' '.$data['unit'].' (batas '.$data['threshold'].').', 'url' => '/ingredient'], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        DB::table('broadcast_outbox')->insert([
            'id' => (string) Str::uuid(), 'source_event_id' => $event->id,
            'message_key' => 'inventory:'.$event->id, 'event_name' => 'inventory.changed',
            'broadcast_connection' => config('broadcasting.default') ?? 'null',
            'channels' => json_encode(['private-manager.inventory']),
            'payload' => json_encode(['ingredient_id' => $data['ingredient_id']]), 'created_at' => now(),
        ]);
    }
}
