<?php

use App\Domain\Catalog\CustomerCatalog;
use App\Domain\Orders\SubmitOrder;
use App\Domain\Orders\SubmissionConflict;
use App\Livewire\Concerns\RecoversOrderSubmissions;
use App\Domain\Orders\TransitionOrder;
use App\Models\Order;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    use RecoversOrderSubmissions;

    private const TERMINAL_STATUSES = ['completed', 'rejected', 'cancelled'];
    private const LOW_STOCK_THRESHOLD = 5;

    #[Locked]
    public string $deviceId = '';

    #[Locked]
    public ?int $linkedTableNumber = null;

    #[Locked]
    public ?int $submittedOrderId = null;

    public string $customerName = '';
    public string $customerPhone = '';
    public string $tableNumber = '';
    public string $search = '';
    public string $categoryId = '';
    public array $quantities = [];
    public string $message = '';
    public bool $showCart = false;
    public bool $showTracking = false;

    public function mount(): void
    {
        $this->resetSubmission();
        $stored = request()->cookie('pos_device');
        $this->deviceId = is_string($stored) && Str::isUuid($stored) ? $stored : (string) Str::uuid();
        Cookie::queue('pos_device', $this->deviceId, 1440);

        $table = request()->query('table');
        if (is_string($table) && preg_match('/^[1-9]\d*$/D', $table)) {
            $parsed = filter_var($table, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
            $this->linkedTableNumber = $parsed === false ? null : $parsed;
        }
    }

    #[On('customer-order-view-changed')]
    public function refreshOrders(): void {}

    public function resetFilters(): void
    {
        $this->reset('search', 'categoryId');
    }

    public function increment(int $productId, CustomerCatalog $catalog): void
    {
        $quantity = $this->validQuantity($this->quantities[$productId] ?? 0);

        if ($quantity === null) {
            return;
        }

        $info = $catalog->productLimit($productId);
        $limit = $info['limit'];

        if ($quantity < $limit) {
            $this->quantities[$productId] = $quantity + 1;
            $this->message = '';
            $this->resetValidation('cart');

            return;
        }

        $this->message = $limit === 0
            ? __('orders.errors.product_unavailable')
            : __('orders.messages.product_limit_reached', ['name' => $info['name'], 'limit' => $limit]);
    }

    public function decrement(int $productId): void
    {
        $quantity = $this->validQuantity($this->quantities[$productId] ?? 0);
        if ($quantity !== null && $quantity > 1) {
            $this->quantities[$productId] = $quantity - 1;
        } else {
            unset($this->quantities[$productId]);
        }
        $this->message = '';
        $this->resetValidation('cart');
    }

    public function remove(string $key): void
    {
        unset($this->quantities[$key]);
        $this->message = '';
        $this->resetValidation();
    }

    public function submit(SubmitOrder $orders): void
    {
        $this->resetValidation();
        $this->submissionNotice = '';

        try {
            if ($this->submissionKey === '') {
                throw ValidationException::withMessages(['cart' => __('orders.errors.submission_key_invalid')]);
            }
            $cart = [];
            foreach ($this->quantities as $id => $quantity) {
                $parsed = $this->validQuantity($quantity);
                if ($parsed === 0) {
                    continue;
                }
                if (! ctype_digit((string) $id) || (int) $id < 1 || $parsed === null || $parsed > 100) {
                    throw ValidationException::withMessages(['cart' => __('orders.errors.invalid_quantity')]);
                }
                $cart[] = ['id' => (int) $id, 'qty' => $parsed];
            }

            if ($cart === []) {
                throw ValidationException::withMessages(['cart' => __('orders.errors.empty_cart')]);
            }

            $data = Validator::make([
                'table_number' => $this->linkedTableNumber ?? $this->tableNumber,
                'customer_name' => $this->customerName,
                'customer_phone' => $this->customerPhone,
            ], [
                'table_number' => ['required', 'integer', 'min:1', 'max:2147483647'],
                'customer_name' => ['required', 'string', 'max:100'],
                'customer_phone' => ['nullable', 'string', 'max:20'],
            ])->validate();

            $order = $orders->handle($data + ['order_type' => 'dine_in', 'cart' => $cart], $this->submissionKey, deviceId: $this->deviceId);
        } catch (SubmissionConflict $exception) {
            $this->recoveryOrderId = $exception->orderId;
            $this->addError('cart', $exception->getMessage());
            $this->dispatch('customer-checkout-invalid');

            return;
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }
            $this->dispatch('customer-checkout-invalid');

            return;
        }

        $this->resetSubmission();
        $this->quantities = [];
        $this->submittedOrderId = $order->id;
        $this->showCart = false;
        $this->showTracking = true;
        $this->message = __('orders.messages.customer_submitted', ['number' => $order->order_number]);
        $this->dispatch('customer-order-submitted', orderId: $order->id);
    }

    protected function submissionActor(): array
    {
        return ['deviceId' => $this->deviceId];
    }

    protected function showPreviousSubmission(Order $order): void
    {
        $this->submittedOrderId = $order->id;
        $this->showCart = false;
        $this->showTracking = true;
    }

    protected function submissionInvalidEvent(): string
    {
        return 'customer-checkout-invalid';
    }

    public function cancel(int $orderId, TransitionOrder $orders): void
    {
        Order::query()->whereKey($orderId)->where('device_id', $this->deviceId)->firstOrFail();
        $this->resetValidation('order');

        try {
            $orders->cancel($orderId);
            $this->message = __('orders.messages.customer_cancelled');
        } catch (ValidationException $exception) {
            $this->addError('order', $exception->getMessage());
        }
    }

    private function validQuantity(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $quantity = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $quantity === false ? null : $quantity;
    }

    public function with(CustomerCatalog $catalog, SubmitOrder $orders): array
    {
        $selectedIds = [];
        foreach (array_keys($this->quantities) as $id) {
            if (ctype_digit((string) $id) && (int) $id > 0) {
                $selectedIds[] = (int) $id;
            }
        }

        $snapshot = $catalog->snapshot($selectedIds, self::LOW_STOCK_THRESHOLD);
        $available = $snapshot['availableProducts'];
        $categories = $snapshot['categories'];
        $selected = $snapshot['selectedProducts'];
        $catalogClientMap = $snapshot['catalogClientMap'];

        $needle = mb_strtolower(trim($this->search));
        $products = ($this->categoryId === '' && $needle === '')
            ? $available
            : $available->filter(fn (array $product): bool => ($this->categoryId === '' || (string) $product['category_id'] === $this->categoryId)
                && ($needle === '' || str_contains($product['lower_name'], $needle))
            )->values();

        $cartRows = collect($this->quantities)->map(function ($value, $id) use ($selected): ?array {
            $quantity = $this->validQuantity($value);
            if ($quantity === 0) {
                return null;
            }
            $product = ctype_digit((string) $id) ? ($selected[(int) $id] ?? null) : null;
            $portions = $product !== null && ! $product['trashed'] ? $product['portions'] : 0;
            $limit = min(100, $portions);
            $price = $product !== null ? $product['price'] : 0;

            return [
                'key' => (string) $id,
                'product_id' => $product['id'] ?? null,
                'has_product' => $product !== null,
                'image_path' => $product['image_path'] ?? null,
                'image_url' => $product['image_url'] ?? null,
                'name' => $product['name'] ?? 'Produk tidak tersedia',
                'quantity' => $quantity ?? 0,
                'limit' => $limit,
                'price' => $price,
                'subtotal' => $price * min($quantity ?? 0, 100),
                'invalid' => $quantity === null || $quantity > $limit,
            ];
        })->filter()->values();

        $activeSub = Order::query()
            ->select(['id', 'order_number', 'status', 'order_type', 'table_number', 'total_amount', 'created_at'])
            ->where('device_id', $this->deviceId)
            ->whereNotIn('status', self::TERMINAL_STATUSES);
        $historySub = Order::query()
            ->select(['id', 'order_number', 'status', 'order_type', 'table_number', 'total_amount', 'created_at'])
            ->where('device_id', $this->deviceId)
            ->whereIn('status', self::TERMINAL_STATUSES)
            ->latest()
            ->orderByDesc('id')
            ->limit(10);

        [$activeOrders, $historyOrders] = $activeSub
            ->unionAll($historySub)
            ->get()
            ->partition(fn (Order $order): bool => ! in_array($order->status, self::TERMINAL_STATUSES, true));

        $sortOrders = static fn (Order $a, Order $b): int => (($b->created_at?->getTimestamp() ?? 0) <=> ($a->created_at?->getTimestamp() ?? 0)) ?: ($b->id <=> $a->id);
        $activeOrders = $activeOrders->sort($sortOrders)->values();
        $historyOrders = $historyOrders->sort($sortOrders)->values();

        return [
            'recoveryOrder' => $this->submissionRecoveryOrder($orders),
            'products' => $products,
            'catalogClientMap' => $catalogClientMap,
            'categories' => $categories,
            'lowStockThreshold' => self::LOW_STOCK_THRESHOLD,
            'hasAvailableProducts' => $available->isNotEmpty(),
            'cartRows' => $cartRows,
            'cartQuantity' => $cartRows->sum('quantity'),
            'cartTotal' => $cartRows->sum('subtotal'),
            'cartBlocked' => $cartRows->isEmpty() || $cartRows->contains('invalid', true),
            'activeOrders' => $activeOrders,
            'historyOrders' => $historyOrders,
        ];
    }
};
?>

<div class="min-h-screen bg-pos-canvas text-pos-ink" x-data="customerOrderApp()" data-customer-order>
    @php
        $customerPayload = [
            'catalog' => $catalogClientMap,
            'hasAvailableProducts' => $hasAvailableProducts,
            'lowStockThreshold' => $lowStockThreshold,
            'currency' => config('pos.currency'),
            'linkedTable' => $linkedTableNumber,
            'serverMessage' => $message,
            'messages' => [
                'unavailable' => __('orders.errors.product_unavailable'),
                'limitReached' => __('orders.messages.product_limit_reached', ['name' => ':name', 'limit' => ':limit']),
                'maxOrder' => __('orders.messages.max_order_quantity_reached'),
                'maxAvailable' => __('orders.messages.max_available_quantity_reached', ['limit' => ':limit']),
            ],
        ];
    @endphp
    <script type="application/json" x-ref="catalogPayload" data-payload-hash="{{ md5(json_encode($customerPayload)) }}">@json($customerPayload)</script>

    <x-pos-nav :customer-toolbar="true" :show-navigation="false">
        <x-slot:customerContext>
            @php
                $initialTableBadge = $linkedTableNumber !== null ? 'Meja '.$linkedTableNumber : ($tableNumber !== '' ? 'Meja '.$tableNumber : 'Pilih meja');
            @endphp
            <span class="inline-flex min-h-8 max-w-full items-center rounded-lg border border-pos-border-strong bg-pos-soft px-3 text-sm font-semibold text-pos-link" data-test="customer-table-badge" x-text="ready ? tableBadgeText : @js($initialTableBadge)">
                {{ $initialTableBadge }}
            </span>
        </x-slot:customerContext>
        <x-slot:customerActions>
            <flux:button x-on:click="$wire.showTracking = true" class="min-h-11 border-pos-border-strong bg-pos-surface text-pos-link" data-customer-open="tracking" aria-label="Pesanan aktif: {{ $activeOrders->count() }}">
                <flux:icon.clipboard-document-list class="size-5 shrink-0" />
                <span><span class="sr-only sm:not-sr-only">Pesanan </span><span class="tabular-nums">({{ $activeOrders->count() }})</span></span>
            </flux:button>
            <flux:button variant="primary" x-on:click="if (window.matchMedia('(min-width: 1024px)').matches) { document.getElementById('desktop-cart-heading').focus(); document.getElementById('desktop-cart').scrollIntoView({ block: 'nearest' }); } else { $wire.showCart = true; }" class="min-h-11" data-customer-open="cart" aria-label="Keranjang: {{ $cartQuantity }} produk" x-bind:aria-label="'Keranjang: ' + (ready ? cartQuantity : {{ $cartQuantity }}) + ' produk'">
                <flux:icon.shopping-cart class="size-5 shrink-0" />
                <span><span class="sr-only sm:not-sr-only">Keranjang </span><span class="tabular-nums">(<span x-text="ready ? cartQuantity : '{{ $cartQuantity }}'">{{ $cartQuantity }}</span>)</span></span>
            </flux:button>
        </x-slot:customerActions>
    </x-pos-nav>

    <main class="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6">
        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <section class="min-w-0 space-y-5" aria-label="Menu produk" wire:loading.attr="aria-busy" wire:target="refreshOrders">
                <h1 class="sr-only">Menu</h1>
                <p
                    role="status"
                    @if(! $message) x-cloak @endif
                    x-show="ready ? clientMessage !== '' : {{ $message !== '' ? 'true' : 'false' }}"
                    x-text="ready ? clientMessage : @js($message)"
                    class="rounded-xl border border-pos-border bg-pos-soft p-4 text-sm leading-relaxed"
                >{{ $message }}</p>
                <flux:input type="search" aria-label="Cari menu" placeholder="Cari nama menu…" wire:model="search" x-on:input="handleSearchInput()" class="min-h-11" />
                <div class="flex gap-2 overflow-x-auto pb-2" role="group" aria-label="Kategori menu">
                    <button
                        type="button"
                        x-on:click="setCategory('')"
                        aria-pressed="{{ $categoryId === '' ? 'true' : 'false' }}"
                        x-bind:aria-pressed="String($wire.categoryId ?? '') === '' ? 'true' : 'false'"
                        class="min-h-11 shrink-0 rounded-full border px-5 text-sm font-semibold {{ $categoryId === '' ? 'border-pos-action bg-pos-action text-pos-action-foreground' : 'border-pos-border bg-pos-surface text-pos-muted hover:border-pos-border-strong' }}"
                        x-bind:class="String($wire.categoryId ?? '') === '' ? 'border-pos-action bg-pos-action text-pos-action-foreground' : 'border-pos-border bg-pos-surface text-pos-muted hover:border-pos-border-strong'"
                    >Semua</button>
                    @foreach($categories as $category)
                        <button
                            type="button"
                            wire:key="customer-category-{{ $category['id'] }}"
                            x-on:click="setCategory('{{ $category['id'] }}')"
                            aria-pressed="{{ $categoryId === (string) $category['id'] ? 'true' : 'false' }}"
                            x-bind:aria-pressed="String($wire.categoryId ?? '') === '{{ $category['id'] }}' ? 'true' : 'false'"
                            class="min-h-11 max-w-64 shrink-0 break-words rounded-full border px-5 text-sm font-semibold {{ $categoryId === (string) $category['id'] ? 'border-pos-action bg-pos-action text-pos-action-foreground' : 'border-pos-border bg-pos-surface text-pos-muted hover:border-pos-border-strong' }}"
                            x-bind:class="String($wire.categoryId ?? '') === '{{ $category['id'] }}' ? 'border-pos-action bg-pos-action text-pos-action-foreground' : 'border-pos-border bg-pos-surface text-pos-muted hover:border-pos-border-strong'"
                        >{{ $category['name'] }}</button>
                    @endforeach
                </div>
                <p wire:loading.delay wire:target="refreshOrders" role="status" class="text-sm text-pos-muted">Memuat menu…</p>

                @if($hasAvailableProducts)
                    <div wire:key="customer-menu-available" class="space-y-5">
                        <div
                            wire:ignore
                            x-show="visibleProducts.length > 0"
                            class="grid grid-cols-1 gap-3 min-[360px]:grid-cols-2 sm:gap-4 md:grid-cols-3 lg:grid-cols-2 xl:grid-cols-3"
                        >
                            <template x-for="product in visibleProducts" :key="product.id">
                                <article
                                    x-bind:data-product-id="product.id"
                                    class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-pos-border bg-pos-surface shadow-sm"
                                >
                                    <div
                                        class="relative aspect-[6/5] w-full shrink-0 overflow-hidden bg-pos-soft"
                                        x-data="{ broken: false }"
                                        x-effect="product.imageUrl; broken = false"
                                    >
                                        <div
                                            class="absolute inset-0 flex flex-col items-center justify-center gap-1 text-pos-muted"
                                            x-show="!product.imageUrl || broken"
                                            data-customer-image-fallback
                                        >
                                            <svg class="size-8 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                                            </svg>
                                            <span class="px-2 text-center text-xs">Foto belum tersedia</span>
                                        </div>
                                        <template x-if="product.imageUrl">
                                            <img
                                                x-init="if ($el.complete && $el.naturalWidth === 0) broken = true"
                                                x-bind:src="product.imageUrl"
                                                alt=""
                                                loading="lazy"
                                                class="absolute inset-0 h-full w-full object-cover"
                                                x-show="!broken"
                                                x-on:error="broken = true"
                                                x-on:load="broken = false"
                                            />
                                        </template>
                                    </div>
                                    <div class="flex flex-1 flex-col gap-2 p-3 sm:p-4">
                                        <h2 class="break-words font-semibold leading-snug" x-text="product.name"></h2>
                                        <p class="break-words text-base font-bold text-pos-link" x-text="product.priceText"></p>
                                        <template x-if="product.lowStockText">
                                            <p class="inline-flex w-fit items-center rounded-full border border-pos-danger-border bg-pos-danger-soft px-2.5 py-0.5 text-xs font-semibold text-pos-danger" data-test="low-stock-badge" x-text="product.lowStockText"></p>
                                        </template>
                                        <div class="mt-auto space-y-1.5 pt-2">
                                            <div x-cloak x-show="qty(product.id) > 0" class="space-y-1.5">
                                                <div class="flex items-center justify-between gap-1" role="group" x-bind:aria-label="'Jumlah ' + product.name">
                                                    <button
                                                        type="button"
                                                        x-on:click="decrement(product.id)"
                                                        wire:loading.attr="disabled"
                                                        wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit"
                                                        class="inline-flex h-10 min-h-11 w-10 min-w-11 items-center justify-center rounded-lg border border-pos-border bg-pos-surface text-pos-ink shadow-xs transition hover:bg-pos-soft disabled:pointer-events-none disabled:opacity-75"
                                                        x-bind:aria-label="'Kurangi ' + product.name"
                                                    >
                                                        <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                            <path fill-rule="evenodd" d="M4 10a.75.75 0 0 1 .75-.75h10.5a.75.75 0 0 1 0 1.5H4.75A.75.75 0 0 1 4 10Z" clip-rule="evenodd" />
                                                        </svg>
                                                    </button>
                                                    <span class="min-w-5 text-center text-sm font-semibold tabular-nums" aria-live="polite" x-text="qty(product.id)"></span>
                                                    <button
                                                        type="button"
                                                        x-on:click="increment(product.id)"
                                                        wire:loading.attr="disabled"
                                                        wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit"
                                                        x-bind:disabled="qty(product.id) >= product.limit"
                                                        class="inline-flex h-10 min-h-11 w-10 min-w-11 items-center justify-center rounded-lg border border-pos-border bg-pos-surface text-pos-ink shadow-xs transition hover:bg-pos-soft disabled:pointer-events-none disabled:opacity-75"
                                                        x-bind:aria-label="'Tambah ' + product.name"
                                                    >
                                                        <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                            <path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z" />
                                                        </svg>
                                                    </button>
                                                </div>
                                                <p
                                                    x-cloak
                                                    x-show="qty(product.id) > 0 && qty(product.id) >= product.limit && product.limit > 0"
                                                    x-text="limitNotice(product.id, product.limit)"
                                                    class="text-center text-xs leading-snug text-pos-muted"
                                                    role="status"
                                                    data-test="customer-quantity-limit"
                                                ></p>
                                            </div>
                                            <div x-show="qty(product.id) === 0">
                                                <button
                                                    type="button"
                                                    x-on:click="increment(product.id)"
                                                    wire:loading.attr="disabled"
                                                    wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit"
                                                    class="inline-flex h-10 min-h-11 w-full items-center justify-center rounded-lg border border-pos-border bg-pos-surface px-4 text-sm font-medium text-pos-ink shadow-xs transition hover:bg-pos-soft disabled:pointer-events-none disabled:opacity-75"
                                                    x-bind:aria-label="'Tambah ' + product.name + ' ke keranjang'"
                                                >Tambah</button>
                                            </div>
                                        </div>
                                    </div>
                                </article>
                            </template>
                        </div>

                        <div
                            x-cloak
                            x-show="ready && remainingProductCount > 0"
                            class="flex flex-col items-center gap-2 pt-2 text-center"
                        >
                            <p class="text-xs tabular-nums text-pos-muted" x-text="'Menampilkan ' + visibleProducts.length + ' dari ' + filteredProducts.length + ' menu'"></p>
                            <button
                                type="button"
                                x-on:click="showMoreProducts()"
                                data-test="customer-load-more"
                                class="inline-flex h-10 min-h-11 items-center justify-center rounded-lg border border-pos-border-strong bg-pos-surface px-5 text-sm font-semibold text-pos-link shadow-xs transition hover:bg-pos-soft"
                            >
                                Tampilkan lebih banyak (<span class="tabular-nums" x-text="remainingProductCount"></span>)
                            </button>
                        </div>

                        <div
                            @if($products->isNotEmpty()) x-cloak @endif
                            x-show="ready ? filteredProducts.length === 0 : {{ $products->isEmpty() ? 'true' : 'false' }}"
                            class="rounded-2xl border border-dashed border-pos-border-strong bg-pos-surface p-8 text-center"
                        >
                            <svg class="mx-auto mb-3 size-9 shrink-0 text-pos-muted" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007ZM8.625 10.5a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm7.5 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                            </svg>
                            <h2 class="font-semibold">Menu tidak ditemukan</h2>
                            <p class="mt-2 text-sm text-pos-muted">Coba nama menu atau kategori lain.</p>
                            <button type="button" x-on:click="resetFilters()" class="mt-4 inline-flex h-10 min-h-11 items-center justify-center rounded-lg border border-pos-border bg-pos-surface px-4 text-sm font-medium text-pos-ink shadow-xs transition hover:bg-pos-soft">Reset pencarian</button>
                        </div>
                    </div>
                @else
                    <div wire:key="customer-menu-empty" class="rounded-2xl border border-dashed border-pos-border-strong bg-pos-surface p-8 text-center">
                        <svg class="mx-auto mb-3 size-9 shrink-0 text-pos-muted" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007ZM8.625 10.5a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm7.5 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                        </svg>
                        <h2 class="font-semibold">Belum ada produk yang tersedia.</h2>
                        <p class="mt-2 text-sm text-pos-muted">Silakan tanyakan ketersediaan menu kepada pramusaji.</p>
                    </div>
                @endif
            </section>

            <aside id="desktop-cart" class="sticky hidden min-w-0 overflow-hidden rounded-2xl border border-pos-border bg-pos-surface shadow-sm lg:block" aria-labelledby="desktop-cart-heading">
                <x-customer-cart :recovery-order="$recoveryOrder" context="desktop" :rows="$cartRows" :total="$cartTotal" :blocked="$cartBlocked" :linked-table="$linkedTableNumber" />
            </aside>
        </div>
    </main>

    <flux:modal name="customer-cart" wire:model.self="showCart" :closable="false" class="customer-sheet bg-pos-surface! p-0!" data-customer-cart aria-labelledby="mobile-cart-heading">
        <x-customer-cart :recovery-order="$recoveryOrder" context="mobile" :rows="$cartRows" :total="$cartTotal" :blocked="$cartBlocked" :linked-table="$linkedTableNumber" />
    </flux:modal>

    <flux:modal name="customer-tracking" wire:model.self="showTracking" :closable="false" class="customer-sheet customer-tracking bg-pos-surface! p-0!" data-customer-tracking aria-labelledby="customer-tracking-heading">
        <div class="flex max-h-[90dvh] flex-col">
            <div class="flex shrink-0 items-center justify-between gap-3 border-b border-pos-border p-5">
                <h2 id="customer-tracking-heading" class="text-xl font-bold" tabindex="-1" autofocus>Pesanan Anda</h2>
                <flux:modal.close><flux:button square variant="ghost" icon="x-mark" class="min-h-11 min-w-11" aria-label="Tutup pesanan" /></flux:modal.close>
            </div>
            <div class="min-h-0 space-y-5 overflow-y-auto p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:p-5" aria-live="polite">
                <x-order-submission-summary :order="$recoveryOrder" />
                @error('order')<p role="alert" class="rounded-xl border border-pos-danger-border bg-pos-danger-soft p-3 text-sm text-pos-danger">{{ $message }}</p>@enderror
                <h3 class="font-semibold">Pesanan aktif ({{ $activeOrders->count() }})</h3>
                @forelse($activeOrders as $order)
                    <x-customer-order-status :order="$order" :highlighted="$order->id === $submittedOrderId" wire:key="customer-active-order-{{ $order->id }}" />
                @empty
                    <p class="rounded-xl bg-pos-soft p-4 text-sm text-pos-muted">Belum ada pesanan aktif. Pilih menu untuk mulai memesan.</p>
                @endforelse
                <details class="group border-t border-pos-border pt-4" wire:key="customer-order-history" wire:ignore.self>
                    <summary class="min-h-11 cursor-pointer py-3 font-semibold">Riwayat terbaru ({{ $historyOrders->count() }})</summary>
                    <div class="mt-3 space-y-3">
                        @forelse($historyOrders as $order)
                            <x-customer-order-status :order="$order" :highlighted="$order->id === $submittedOrderId" wire:key="customer-history-order-{{ $order->id }}" />
                        @empty
                            <p class="text-sm text-pos-muted">Belum ada riwayat pesanan.</p>
                        @endforelse
                    </div>
                </details>
            </div>
        </div>
    </flux:modal>

    <div hidden aria-hidden="true" data-customer-subscriptions>
        @foreach($activeOrders->concat($historyOrders) as $order)
            <span data-pos-order-id="{{ $order->id }}" wire:key="customer-subscription-{{ $order->id }}"></span>
        @endforeach
    </div>
</div>
