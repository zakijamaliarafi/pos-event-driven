<?php

namespace App\Domain\Catalog;

use App\Models\Product;

final class ProductAvailability
{
    public function hasValidRecipe(Product $product): bool
    {
        return $this->portionsIfValid($product) !== null;
    }

    public function availableQuantity(Product $product): int
    {
        return $this->portionsIfValid($product) ?? 0;
    }

    public function portionsIfValid(Product $product): ?int
    {
        if ($product->recipes->isEmpty()) {
            return null;
        }

        $minPortions = PHP_INT_MAX;

        foreach ($product->recipes as $recipe) {
            $ingredient = $recipe->inventoryItem;
            $required = self::hundredths($recipe->quantity_required);

            if ($ingredient === null || $required <= 0) {
                return null;
            }

            $remaining = max(0, self::hundredths($ingredient->current_stock) - self::hundredths($ingredient->reserved_stock));
            $portions = intdiv($remaining, $required);

            if ($portions < $minPortions) {
                $minPortions = $portions;
            }
        }

        return $minPortions;
    }

    public static function hundredths(string|int|float $quantity): int
    {
        return (int) round((float) $quantity * 100);
    }
}
