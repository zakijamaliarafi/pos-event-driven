<?php

namespace App\Models;

use App\Domain\Catalog\CustomerCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Recipe extends Model
{
    protected static function booted(): void
    {
        static::saved(static fn () => CustomerCatalog::invalidate());
        static::deleted(static fn () => CustomerCatalog::invalidate());
    }

    protected $fillable = [
        'product_id',
        'inventory_item_id',
        'quantity_required',
    ];

    protected function casts(): array
    {
        return [
            'quantity_required' => 'decimal:2',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
