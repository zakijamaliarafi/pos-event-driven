<?php

namespace App\Domain\Orders;

use App\Console\Commands\DispatchBroadcasts;
use App\Domain\Events\DomainEvent;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OrderProjectionConsumer
{
    public function handle(DomainEvent $event): void
    {
        if ($event->aggregateType !== Order::class) {
            return;
        }

        $order = DB::table('orders')
            ->select(['id', 'order_number', 'status', 'customer_name', 'table_number', 'total_amount', 'version', 'created_at'])
            ->where('id', $event->aggregateId)
            ->first();

        if (! $order) {
            return;
        }

        $current = DB::table('order_read_models')
            ->select(['version', 'paid_at'])
            ->where('order_id', $order->id)
            ->lockForUpdate()
            ->first();

        if ($current && $current->version >= $order->version) {
            return;
        }

        $paidAt = $current?->paid_at;
        if ($paidAt === null && ($order->status === 'completed' || $event->name === 'CashPaymentRecorded')) {
            $paidAt = DB::table('cash_payments')->where('order_id', $order->id)->value('created_at');
        }

        $now = now();
        $attributes = [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'customer_name' => $order->customer_name,
            'table_number' => $order->table_number,
            'total_amount' => $order->total_amount,
            'paid_at' => $paidAt,
            'version' => $order->version,
            'updated_at' => $now,
        ];

        if ($current === null) {
            DB::table('order_read_models')->insert($attributes + [
                'order_id' => $order->id,
                'created_at' => $order->created_at,
            ]);
        } else {
            DB::table('order_read_models')->where('order_id', $order->id)->update($attributes);
        }

        $channels = ['private-staff.orders', 'private-customer.order.'.$order->id];
        $intentId = (string) Str::uuid();

        DB::table('broadcast_outbox')->insert([
            'id' => $intentId,
            'source_event_id' => $event->id,
            'message_key' => 'order:'.$order->id.':'.$order->version,
            'event_name' => 'order.changed',
            'broadcast_connection' => config('broadcasting.default') ?? 'null',
            'channels' => json_encode($channels, JSON_THROW_ON_ERROR),
            'payload' => json_encode(['order_id' => $order->id, 'order_number' => $order->order_number, 'status' => $order->status], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        DispatchBroadcasts::nudge($intentId);
    }
}
