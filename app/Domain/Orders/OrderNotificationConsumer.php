<?php

namespace App\Domain\Orders;

use App\Domain\Events\DomainEvent;
use App\Models\Order;
use App\Models\User;
use App\Notifications\PosOrderNotification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

final class OrderNotificationConsumer
{
    public function handle(DomainEvent $event): void
    {
        [$role, $message] = match ($event->name) {
            'OrderAwaitingVerification' => ['waiter', __('orders.notifications.waiter_verification')],
            'OrderQueuedForKitchen' => ['kitchen', __('orders.notifications.kitchen_verified')],
            'OrderServed' => ['cashier', __('orders.notifications.cashier_after_service')],
            'OrderReady' => ['waiter', __('orders.notifications.waiter_ready')],
            'InventoryRejected' => ['manager', __('orders.notifications.stock_unavailable')],
            default => [null, null],
        };

        if ($role === null) {
            return;
        }

        $order = DB::table('orders')
            ->select(['id', 'order_number'])
            ->where('id', $event->payload['order_id'])
            ->first();

        if (! $order) {
            throw (new ModelNotFoundException)->setModel(Order::class, [$event->payload['order_id']]);
        }
        $recipientIds = User::idsWithRole($role);

        if ($recipientIds === []) {
            return;
        }

        $now = now();
        $morphClass = (new User)->getMorphClass();
        $encodedData = json_encode([
            'title' => __('orders.notifications.title', ['number' => $order->order_number]),
            'message' => $message,
            'order_id' => $order->id,
        ], JSON_THROW_ON_ERROR);

        $rows = [];
        foreach ($recipientIds as $recipientId) {
            $rows[] = [
                'id' => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'pos:order:'.$event->id.':'.$recipientId),
                'type' => PosOrderNotification::class,
                'notifiable_type' => $morphClass,
                'notifiable_id' => $recipientId,
                'data' => $encodedData,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('notifications')->insertOrIgnore($rows);
    }
}
