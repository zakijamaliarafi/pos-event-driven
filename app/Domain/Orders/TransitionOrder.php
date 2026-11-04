<?php

namespace App\Domain\Orders;

use App\Domain\Events\RecordDomainEvent;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TransitionOrder
{
    public function __construct(private RecordDomainEvent $events) {}

    public function startPreparation(int $orderId): Order
    {
        return $this->transition($orderId, 'pending', 'preparing', 'PreparationStarted');
    }

    public function markReady(int $orderId): Order
    {
        return DB::transaction(function () use ($orderId): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== 'preparing' || DB::table('stock_reservations')->where('order_id', $orderId)->where('status', 'reserved')->exists()) {
                throw ValidationException::withMessages(['order' => __('orders.errors.preparation_pending')]);
            }

            $order->status = 'ready';
            $this->events->record($order, 'OrderReady', ['order_id' => $order->id, 'order_number' => $order->order_number]);

            return $order;
        });
    }

    public function complete(int $orderId): Order
    {
        return DB::transaction(function () use ($orderId): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== 'ready') {
                throw ValidationException::withMessages(['order' => __('orders.errors.not_ready_to_serve')]);
            }

            $order->status = 'awaiting_payment';
            $this->events->record($order, 'OrderServed', ['order_id' => $order->id, 'order_number' => $order->order_number]);

            return $order;
        });
    }

    public function verify(int $orderId): Order
    {
        return DB::transaction(function () use ($orderId): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== 'awaiting_verification' || ! DB::table('stock_reservations')->where('order_id', $orderId)->where('status', 'reserved')->exists()) {
                throw ValidationException::withMessages(['order' => __('orders.errors.not_ready_to_verify')]);
            }

            $order->status = 'verifying';
            $this->events->record($order, 'OrderVerified', ['order_id' => $order->id, 'order_number' => $order->order_number]);

            return $order;
        });
    }

    public function reject(int $orderId): Order
    {
        return DB::transaction(function () use ($orderId): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== 'awaiting_verification') {
                throw ValidationException::withMessages(['order' => __('orders.errors.cannot_reject')]);
            }

            $order->status = 'rejected';
            $this->events->record($order, 'OrderRejected', ['order_id' => $order->id, 'reason' => 'Rejected by waiter.']);

            return $order;
        });
    }

    public function cancel(int $orderId): Order
    {
        return DB::transaction(function () use ($orderId): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            $cancellable = in_array($order->status, ['awaiting_inventory', 'awaiting_verification'], true);

            if (! $cancellable || DB::table('cash_payments')->where('order_id', $orderId)->exists()) {
                throw ValidationException::withMessages(['order' => __('orders.errors.cannot_cancel')]);
            }

            $order->status = 'cancelled';
            $this->events->record($order, 'OrderCancelled', ['order_id' => $order->id]);

            return $order;
        });
    }

    private function transition(int $orderId, string $from, string $to, string $eventName): Order
    {
        return DB::transaction(function () use ($orderId, $from, $to, $eventName): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== $from) {
                throw ValidationException::withMessages(['order' => __('orders.errors.invalid_transition', [
                    'from' => __('orders.status.'.$from),
                    'to' => __('orders.status.'.$to),
                ])]);
            }

            $order->status = $to;
            $this->events->record($order, $eventName, ['order_id' => $order->id, 'order_number' => $order->order_number]);

            return $order;
        });
    }
}
