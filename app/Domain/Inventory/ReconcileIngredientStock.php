<?php

namespace App\Domain\Inventory;

use App\Domain\Catalog\ProductAvailability;
use App\Domain\Events\RecordDomainEvent;
use App\Models\InventoryItem;
use Illuminate\Support\Str;

final class ReconcileIngredientStock
{
    public function __construct(private RecordDomainEvent $events) {}

    // Caller holds the ingredient lock and owns the surrounding transaction.
    public function handle(InventoryItem $ingredient): void
    {
        if (! $ingredient->trashed() && ! $ingredient->wasRecentlyCreated && ! $ingredient->wasChanged(['name', 'unit', 'current_stock', 'reserved_stock', 'low_stock_threshold', 'deleted_at'])) {
            return;
        }
        $available = ProductAvailability::hundredths($ingredient->current_stock) - ProductAvailability::hundredths($ingredient->reserved_stock);
        $low = ! $ingredient->trashed() && $available <= ProductAvailability::hundredths($ingredient->low_stock_threshold);
        $started = $low && $ingredient->low_stock_episode_id === null;
        $ingredient->low_stock_episode_id = $low ? ($ingredient->low_stock_episode_id ?? (string) Str::uuid()) : null;
        $ingredient->save();
        $this->events->record($ingredient, 'IngredientStockChanged', [
            'ingredient_id' => $ingredient->id,
            'name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'current_stock' => (string) $ingredient->current_stock,
            'reserved_stock' => (string) $ingredient->reserved_stock,
            'available' => number_format($available / 100, 2, '.', ''),
            'threshold' => (string) $ingredient->low_stock_threshold,
            'episode_id' => $ingredient->low_stock_episode_id,
            'episode_started' => $started,
            'occurred_at' => now()->toIso8601String(),
        ]);
    }
}
