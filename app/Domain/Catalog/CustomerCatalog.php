<?php

namespace App\Domain\Catalog;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class CustomerCatalog
{
    public const CACHE_KEY = 'pos:customer_catalog_metadata:v1';

    private const CACHE_TTL_SECONDS = 3600;

    public static function invalidate(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array{exists: bool, name: string, limit: int}
     */
    public function productLimit(int $productId): array
    {
        $metadata = $this->metadata();
        $product = $metadata['products'][$productId] ?? null;

        if ($product === null) {
            return ['exists' => false, 'name' => '', 'limit' => 0];
        }

        if ($product['recipes'] === []) {
            return ['exists' => true, 'name' => $product['name'], 'limit' => 0];
        }

        $ingredientIds = array_column($product['recipes'], 'inventory_item_id');
        $ingredientRemaining = $this->loadIngredientRemaining($ingredientIds);
        $portions = $this->computePortions($product['recipes'], $ingredientRemaining);

        return [
            'exists' => true,
            'name' => $product['name'],
            'limit' => min(100, $portions),
        ];
    }

    /**
     * @param  array<int, int>  $selectedIds
     * @return array{
     *     availableProducts: Collection<int, array{
     *         id: int,
     *         category_id: int,
     *         name: string,
     *         lower_name: string,
     *         price: int,
     *         portions: int,
     *         limit: int,
     *         image_path: ?string,
     *         image_url: ?string,
     *         available: bool,
     *         trashed: bool,
     *         order: int
     *     }>,
     *     selectedProducts: array<int, array{
     *         id: int,
     *         category_id: int,
     *         name: string,
     *         lower_name: string,
     *         price: int,
     *         portions: int,
     *         limit: int,
     *         image_path: ?string,
     *         image_url: ?string,
     *         available: bool,
     *         trashed: bool,
     *         order: int
     *     }>,
     *     categories: Collection<int, array{id: int, name: string}>,
     *     catalogClientMap: array<string, array{
     *         id: int,
     *         name: string,
     *         categoryId: string,
     *         price: int,
     *         limit: int,
     *         portions: int,
     *         lowStockText: ?string,
     *         imageUrl: ?string,
     *         available: bool,
     *         order: int
     *     }>
     * }
     */
    public function snapshot(array $selectedIds = [], int $lowStockThreshold = 5): array
    {
        $metadata = $this->metadata();
        $ingredientRemaining = $this->loadIngredientRemaining();
        $validDiscounts = $this->resolveValidDiscounts($metadata['discounts']);
        $publicDisk = Storage::disk('public');

        $availableItems = [];
        $selectedProducts = [];
        $availableCategoryMap = [];
        $catalogClientMap = [];
        $selectedLookup = $selectedIds === [] ? [] : array_fill_keys($selectedIds, true);
        $orderIndex = 0;

        foreach ($metadata['products'] as $productId => $product) {
            $portions = $this->computePortions($product['recipes'], $ingredientRemaining);
            $isSelected = isset($selectedLookup[$productId]);

            if ($portions <= 0 && ! $isSelected) {
                continue;
            }

            $priceHundredths = $this->calculateActivePriceHundredths(
                $product['base_price'],
                $product['base_price_hundredths'],
                $product['discount_ids'],
                $validDiscounts,
            );
            $imageUrl = $product['image_path'] !== null ? $publicDisk->url($product['image_path']) : null;
            $limit = min(100, $portions);
            $available = $portions > 0;
            $currentOrder = $available ? $orderIndex++ : PHP_INT_MAX;

            $resolved = [
                'id' => $productId,
                'category_id' => $product['category_id'],
                'name' => $product['name'],
                'lower_name' => $product['lower_name'],
                'price' => $priceHundredths,
                'portions' => $portions,
                'limit' => $limit,
                'image_path' => $product['image_path'],
                'image_url' => $imageUrl,
                'available' => $available,
                'trashed' => false,
                'order' => $currentOrder,
            ];

            if ($available) {
                $availableItems[] = $resolved;
                $categoryId = $product['category_id'];
                if (isset($metadata['categories'][$categoryId])) {
                    $availableCategoryMap[$categoryId] = $metadata['categories'][$categoryId];
                }
            }

            if ($isSelected) {
                $selectedProducts[$productId] = $resolved;
            }

            $catalogClientMap[(string) $productId] = [
                'id' => $productId,
                'name' => $product['name'],
                'categoryId' => (string) $product['category_id'],
                'price' => $priceHundredths,
                'limit' => $limit,
                'portions' => $portions,
                'lowStockText' => $available && $portions <= $lowStockThreshold ? 'Tersisa '.$portions : null,
                'imageUrl' => $imageUrl,
                'available' => $available,
                'order' => $currentOrder,
            ];
        }

        if ($selectedIds !== []) {
            $missingIds = array_values(array_diff($selectedIds, array_keys($metadata['products'])));

            if ($missingIds !== []) {
                foreach ($this->loadMissingSelectedProducts($missingIds, $validDiscounts) as $productId => $trashedProduct) {
                    $selectedProducts[$productId] = $trashedProduct;
                    $catalogClientMap[(string) $productId] = [
                        'id' => $productId,
                        'name' => $trashedProduct['name'],
                        'categoryId' => (string) $trashedProduct['category_id'],
                        'price' => $trashedProduct['price'],
                        'limit' => 0,
                        'portions' => 0,
                        'lowStockText' => null,
                        'imageUrl' => $trashedProduct['image_url'],
                        'available' => false,
                        'order' => PHP_INT_MAX,
                    ];
                }
            }
        }

        $categories = collect($availableCategoryMap)
            ->sortBy(fn (array $category): string => $category['name'])
            ->values();

        return [
            'availableProducts' => collect($availableItems),
            'selectedProducts' => $selectedProducts,
            'categories' => $categories,
            'catalogClientMap' => $catalogClientMap,
        ];
    }

    /**
     * @return array{
     *     categories: array<int, array{id: int, name: string}>,
     *     products: array<int, array{
     *         id: int,
     *         category_id: int,
     *         name: string,
     *         lower_name: string,
     *         base_price: float,
     *         base_price_hundredths: int,
     *         image_path: ?string,
     *         recipes: list<array{inventory_item_id: int, required_hundredths: int}>,
     *         discount_ids: list<int>
     *     }>,
     *     discounts: array<int, array{
     *         id: int,
     *         discount_type: string,
     *         discount_value: float,
     *         schedule_type: string,
     *         start_date: ?string,
     *         end_date: ?string,
     *         routine_day: ?int,
     *         start_time: ?string,
     *         end_time: ?string
     *     }>
     * }
     */
    private function metadata(): array
    {
        /** @var array<string, mixed> $cached */
        $cached = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            $categories = [];
            $categoryRows = DB::table('categories')
                ->whereNull('deleted_at')
                ->select(['id', 'name'])
                ->orderBy('name')
                ->orderBy('id')
                ->get();

            foreach ($categoryRows as $row) {
                $id = (int) $row->id;
                $categories[$id] = [
                    'id' => $id,
                    'name' => (string) $row->name,
                ];
            }

            $products = [];
            $productRows = DB::table('products')
                ->whereNull('deleted_at')
                ->select(['id', 'category_id', 'name', 'price', 'image_url'])
                ->orderBy('name')
                ->orderBy('id')
                ->get();

            foreach ($productRows as $row) {
                $id = (int) $row->id;
                $name = (string) $row->name;
                $imagePath = $row->image_url !== null && $row->image_url !== '' ? (string) $row->image_url : null;

                $products[$id] = [
                    'id' => $id,
                    'category_id' => (int) $row->category_id,
                    'name' => $name,
                    'lower_name' => mb_strtolower($name),
                    'base_price' => (float) $row->price,
                    'base_price_hundredths' => ProductAvailability::hundredths($row->price),
                    'image_path' => $imagePath,
                    'recipes' => [],
                    'discount_ids' => [],
                ];
            }

            if ($products !== []) {
                $productIds = array_keys($products);

                $recipeRows = DB::table('recipes')
                    ->whereIn('product_id', $productIds)
                    ->select(['product_id', 'inventory_item_id', 'quantity_required'])
                    ->orderBy('id')
                    ->get();

                foreach ($recipeRows as $recipe) {
                    $productId = (int) $recipe->product_id;
                    if (isset($products[$productId])) {
                        $products[$productId]['recipes'][] = [
                            'inventory_item_id' => (int) $recipe->inventory_item_id,
                            'required_hundredths' => ProductAvailability::hundredths($recipe->quantity_required),
                        ];
                    }
                }
            }

            $discounts = [];
            $discountRows = DB::table('discounts')
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->select([
                    'id',
                    'discount_type',
                    'discount_value',
                    'schedule_type',
                    'start_date',
                    'end_date',
                    'routine_day',
                    'start_time',
                    'end_time',
                ])
                ->get();

            foreach ($discountRows as $discount) {
                $discountId = (int) $discount->id;
                $discounts[$discountId] = [
                    'id' => $discountId,
                    'discount_type' => (string) $discount->discount_type,
                    'discount_value' => (float) $discount->discount_value,
                    'schedule_type' => (string) $discount->schedule_type,
                    'start_date' => $discount->start_date !== null ? substr((string) $discount->start_date, 0, 10) : null,
                    'end_date' => $discount->end_date !== null ? substr((string) $discount->end_date, 0, 10) : null,
                    'routine_day' => $discount->routine_day !== null ? (int) $discount->routine_day : null,
                    'start_time' => $discount->start_time !== null ? (string) $discount->start_time : null,
                    'end_time' => $discount->end_time !== null ? (string) $discount->end_time : null,
                ];
            }

            if ($products !== [] && $discounts !== []) {
                $pivotRows = DB::table('discount_product')
                    ->whereIn('discount_id', array_keys($discounts))
                    ->whereIn('product_id', array_keys($products))
                    ->select(['product_id', 'discount_id'])
                    ->get();

                foreach ($pivotRows as $pivot) {
                    $productId = (int) $pivot->product_id;
                    $discountId = (int) $pivot->discount_id;
                    if (isset($products[$productId], $discounts[$discountId])) {
                        $products[$productId]['discount_ids'][] = $discountId;
                    }
                }
            }

            return [
                'categories' => $categories,
                'products' => $products,
                'discounts' => $discounts,
            ];
        });

        return $cached;
    }

    /**
     * @param  array<int, int>|null  $onlyIds
     * @return array<int, int>
     */
    private function loadIngredientRemaining(?array $onlyIds = null): array
    {
        $query = DB::table('inventory_items')
            ->whereNull('deleted_at')
            ->select(['id', 'current_stock', 'reserved_stock']);

        if ($onlyIds !== null) {
            $query->whereIn('id', $onlyIds);
        }

        $remaining = [];
        foreach ($query->get() as $row) {
            $remaining[(int) $row->id] = max(
                0,
                ProductAvailability::hundredths($row->current_stock) - ProductAvailability::hundredths($row->reserved_stock),
            );
        }

        return $remaining;
    }

    /**
     * @param  list<array{inventory_item_id: int, required_hundredths: int}>  $recipes
     * @param  array<int, int>  $ingredientRemaining
     */
    private function computePortions(array $recipes, array $ingredientRemaining): int
    {
        if ($recipes === []) {
            return 0;
        }

        $minPortions = PHP_INT_MAX;

        foreach ($recipes as $recipe) {
            $required = $recipe['required_hundredths'];
            $ingredientId = $recipe['inventory_item_id'];

            if ($required <= 0 || ! array_key_exists($ingredientId, $ingredientRemaining)) {
                return 0;
            }

            $portions = intdiv($ingredientRemaining[$ingredientId], $required);

            if ($portions < $minPortions) {
                $minPortions = $portions;
            }

            if ($minPortions === 0) {
                return 0;
            }
        }

        return $minPortions;
    }

    /**
     * @param  array<int, array{
     *     id: int,
     *     discount_type: string,
     *     discount_value: float,
     *     schedule_type: string,
     *     start_date: ?string,
     *     end_date: ?string,
     *     routine_day: ?int,
     *     start_time: ?string,
     *     end_time: ?string
     * }>  $discounts
     * @return array<int, array{discount_type: string, discount_value: float}>
     */
    private function resolveValidDiscounts(array $discounts): array
    {
        if ($discounts === []) {
            return [];
        }

        $now = Carbon::now();
        $todayDate = $now->toDateString();
        $currentDay = $now->dayOfWeek;
        $currentTime = $now->format('H:i:s');

        $valid = [];

        foreach ($discounts as $discountId => $discount) {
            $isValid = false;

            if ($discount['schedule_type'] === 'interval') {
                if ($discount['start_date'] !== null && $discount['end_date'] !== null) {
                    $isValid = $todayDate >= $discount['start_date'] && $todayDate <= $discount['end_date'];
                }
            } elseif ($discount['schedule_type'] === 'routine') {
                if ($discount['routine_day'] === $currentDay && $discount['start_time'] !== null && $discount['end_time'] !== null) {
                    $isValid = $currentTime >= $discount['start_time'] && $currentTime <= $discount['end_time'];
                }
            }

            if ($isValid) {
                $valid[$discountId] = [
                    'discount_type' => $discount['discount_type'],
                    'discount_value' => $discount['discount_value'],
                ];
            }
        }

        return $valid;
    }

    /**
     * @param  list<int>  $discountIds
     * @param  array<int, array{discount_type: string, discount_value: float}>  $validDiscounts
     */
    private function calculateActivePriceHundredths(
        float $basePrice,
        int $basePriceHundredths,
        array $discountIds,
        array $validDiscounts,
    ): int {
        if ($discountIds === [] || $validDiscounts === []) {
            return $basePriceHundredths;
        }

        $bestPrice = $basePrice;

        foreach ($discountIds as $discountId) {
            if (! isset($validDiscounts[$discountId])) {
                continue;
            }

            $discount = $validDiscounts[$discountId];
            $calculatedPrice = $basePrice;

            if ($discount['discount_type'] === 'percentage') {
                $calculatedPrice = $basePrice - ($basePrice * ($discount['discount_value'] / 100));
            } elseif ($discount['discount_type'] === 'fixed_amount') {
                $calculatedPrice = $basePrice - $discount['discount_value'];
            }

            $calculatedPrice = max(0, $calculatedPrice);

            if ($calculatedPrice < $bestPrice) {
                $bestPrice = $calculatedPrice;
            }
        }

        if ($bestPrice === $basePrice) {
            return $basePriceHundredths;
        }

        return ProductAvailability::hundredths(round($bestPrice, 2));
    }

    /**
     * @param  list<int>  $missingIds
     * @param  array<int, array{discount_type: string, discount_value: float}>  $validDiscounts
     * @return array<int, array{
     *     id: int,
     *     category_id: int,
     *     name: string,
     *     lower_name: string,
     *     price: int,
     *     portions: int,
     *     limit: int,
     *     image_path: ?string,
     *     image_url: ?string,
     *     available: bool,
     *     trashed: bool,
     *     order: int
     * }>
     */
    private function loadMissingSelectedProducts(array $missingIds, array $validDiscounts): array
    {
        $rows = DB::table('products')
            ->whereIn('id', $missingIds)
            ->select(['id', 'category_id', 'name', 'price', 'image_url', 'deleted_at'])
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $discountIdsByProduct = [];
        if ($validDiscounts !== []) {
            $pivots = DB::table('discount_product')
                ->whereIn('product_id', $rows->pluck('id')->map(fn ($id): int => (int) $id)->all())
                ->whereIn('discount_id', array_keys($validDiscounts))
                ->select(['product_id', 'discount_id'])
                ->get();

            foreach ($pivots as $pivot) {
                $discountIdsByProduct[(int) $pivot->product_id][] = (int) $pivot->discount_id;
            }
        }

        $publicDisk = Storage::disk('public');
        $resolved = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $name = (string) $row->name;
            $imagePath = $row->image_url !== null && $row->image_url !== '' ? (string) $row->image_url : null;
            $basePrice = (float) $row->price;
            $basePriceHundredths = ProductAvailability::hundredths($row->price);

            $resolved[$id] = [
                'id' => $id,
                'category_id' => (int) $row->category_id,
                'name' => $name,
                'lower_name' => mb_strtolower($name),
                'price' => $this->calculateActivePriceHundredths(
                    $basePrice,
                    $basePriceHundredths,
                    $discountIdsByProduct[$id] ?? [],
                    $validDiscounts,
                ),
                'portions' => 0,
                'limit' => 0,
                'image_path' => $imagePath,
                'image_url' => $imagePath !== null ? $publicDisk->url($imagePath) : null,
                'available' => false,
                'trashed' => $row->deleted_at !== null,
                'order' => PHP_INT_MAX,
            ];
        }

        return $resolved;
    }
}
