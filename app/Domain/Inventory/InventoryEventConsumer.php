<?php

namespace App\Domain\Inventory;

use App\Domain\Catalog\ProductAvailability;
use App\Domain\Events\DomainEvent;
use App\Domain\Events\RecordDomainEvent;
use App\Models\InventoryItem;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

final class InventoryEventConsumer
{
    public function __construct(
        private RecordDomainEvent $events,
        private ReconcileIngredientStock $reconcile,
    ) {}

    public function handle(DomainEvent $event): void
    {
        match ($event->name) {
            'OrderSubmitted' => $this->reserve($event),
            'OrderVerified' => $this->finishReservation($event, 'consumed'),
            'OrderCancelled', 'OrderRejected' => $this->finishReservation($event, 'released'),
            default => null,
        };
    }

    private function reserve(DomainEvent $event): void
    {
        $order = Order::query()->lockForUpdate()->findOrFail($event->payload['order_id']);

        if ($order->status !== 'awaiting_inventory') {
            return;
        }

        $items = $order->items()->get(['quantity', 'recipe_snapshot']);
        $ingredientQuantities = [];
        $reason = $items->isEmpty() ? 'Recipe is unavailable.' : null;

        foreach ($items as $item) {
            if (empty($item->recipe_snapshot)) {
                $reason = 'Recipe is unavailable.';
                break;
            }

            foreach ($item->recipe_snapshot as $recipe) {
                $id = $recipe['inventory_item_id'];
                $quantity = ProductAvailability::hundredths($recipe['quantity_required']);

                if ($quantity <= 0) {
                    $reason = 'Recipe is unavailable.';
                    break 2;
                }

                $ingredientQuantities[$id] = ($ingredientQuantities[$id] ?? 0) + $quantity * $item->quantity;
            }
        }

        $ingredients = collect();

        if ($reason === null) {
            ksort($ingredientQuantities);
            $ingredients = InventoryItem::whereIn('id', array_keys($ingredientQuantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($ingredientQuantities as $id => $quantity) {
                $ingredient = $ingredients->get($id);

                if (! $ingredient || ProductAvailability::hundredths($ingredient->current_stock) - ProductAvailability::hundredths($ingredient->reserved_stock) < $quantity) {
                    $reason = 'Ingredient stock is unavailable.';
                    break;
                }
            }
        }

        if ($reason !== null) {
            $this->events->record($order, 'InventoryRejected', ['order_id' => $order->id, 'reason' => $reason], $event->correlationId);

            return;
        }

        $now = now();
        $reservationRows = [];
        $outboxRows = [];

        foreach ($ingredientQuantities as $id => $quantity) {
            $ingredient = $ingredients->get($id);
            $ingredient->reserved_stock = (ProductAvailability::hundredths($ingredient->reserved_stock) + $quantity) / 100;
            $eventRow = $this->reconcile->prepare($ingredient);
            if ($eventRow !== null) {
                $outboxRows[] = $eventRow;
            }
            $reservationRows[] = [
                'order_id' => $order->id,
                'inventory_item_id' => $id,
                'quantity' => $quantity / 100,
                'status' => 'reserved',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('stock_reservations')->insert($reservationRows);
        $outboxRows[] = $this->events->prepare($order, 'InventoryReserved', ['order_id' => $order->id], $event->correlationId);
        $this->events->insertRows($outboxRows);
    }

    private function finishReservation(DomainEvent $event, string $newStatus): void
    {
        $reservations = DB::table('stock_reservations')
            ->where('order_id', $event->payload['order_id'])
            ->where('status', 'reserved')
            ->orderBy('inventory_item_id')
            ->lockForUpdate()
            ->get();

        if ($reservations->isEmpty()) {
            return;
        }

        $ingredients = InventoryItem::withTrashed()
            ->whereIn('id', $reservations->pluck('inventory_item_id')->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $outboxRows = [];

        foreach ($reservations as $reservation) {
            $resource = $ingredients->get($reservation->inventory_item_id)
                ?? InventoryItem::withTrashed()->lockForUpdate()->findOrFail($reservation->inventory_item_id);

            $quantity = ProductAvailability::hundredths($reservation->quantity);
            $resource->reserved_stock = (ProductAvailability::hundredths($resource->reserved_stock) - $quantity) / 100;

            if ($newStatus === 'consumed') {
                $resource->current_stock = (ProductAvailability::hundredths($resource->current_stock) - $quantity) / 100;
            }

            $eventRow = $this->reconcile->prepare($resource);
            if ($eventRow !== null) {
                $outboxRows[] = $eventRow;
            }
        }

        DB::table('stock_reservations')
            ->whereIn('id', $reservations->pluck('id')->all())
            ->update(['status' => $newStatus, 'updated_at' => now()]);

        $order = Order::query()->lockForUpdate()->findOrFail($event->payload['order_id']);
        $outboxRows[] = $this->events->prepare(
            $order,
            $newStatus === 'consumed' ? 'InventoryConsumed' : 'InventoryReleased',
            ['order_id' => $order->id],
            $event->correlationId,
        );
        $this->events->insertRows($outboxRows);
    }
}
