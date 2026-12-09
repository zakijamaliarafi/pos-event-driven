<?php
use App\Domain\Catalog\ProductAvailability;
use App\Domain\Orders\RecordCashPayment;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    private const ACTIVE_STATUSES = ['awaiting_inventory', 'awaiting_verification', 'verifying', 'pending', 'preparing', 'ready', 'awaiting_payment'];

    public string $orderSearch = '';

    public string $orderFilter = 'payable';

    public bool $showConfirmation = false;

    #[Locked]
    public ?int $selectedOrderId = null;

    #[Locked]
    public string $message = '';

    #[Locked]
    public ?int $confirmationOrderId = null;

    #[Locked]
    public string $confirmationAction = 'pay';

    #[Locked]
    public string $confirmationOrderNumber = '';

    public function mount(): void
    {
        $this->authorizeCashier();
    }

    #[On('order-view-changed')]
    public function refreshOrders(): void
    {
        $this->authorizeCashier();

        if ($this->selectedOrderId !== null && ! $this->activeOrders()->whereKey($this->selectedOrderId)->exists()) {
            $this->selectedOrderId = null;
        }

        $lastPage = max(1, (int) ceil($this->filteredOrders()->count() / 10));
        if ($this->getPage('ordersPage') > $lastPage) {
            $this->setPage($lastPage, 'ordersPage');
        }
    }

    public function updatedOrderSearch(): void
    {
        $this->authorizeCashier();
        $this->resetPage('ordersPage');
    }

    public function updatedOrderFilter(): void
    {
        $this->authorizeCashier();
        if (! in_array($this->orderFilter, ['payable', 'all'], true)) {
            $this->orderFilter = 'payable';
        }
        $this->resetPage('ordersPage');
    }

    public function resetOrderFilters(): void
    {
        $this->authorizeCashier();
        $this->orderSearch = '';
        $this->orderFilter = 'payable';
        $this->resetPage('ordersPage');
    }

    public function selectOrder(int $orderId): void
    {
        $this->authorizeCashier();
        $order = $this->activeOrders()->select(['id'])->find($orderId);

        if (! $order) {
            $this->selectedOrderId = null;
            $this->message = 'Pesanan tidak lagi aktif. Daftar pesanan telah diperbarui.';
            $this->refreshOrders();

            return;
        }

        $this->selectedOrderId = $order->id;
        $this->message = '';
        $this->dispatch('cashier-order-selected', orderId: $order->id);
    }

    public function clearSelection(): void
    {
        $this->authorizeCashier();
        $this->selectedOrderId = null;
        $this->dispatch('cashier-selection-cleared');
    }

    public function openPayment(int $orderId): void
    {
        $this->openConfirmation($orderId, 'pay');
    }

    public function closeConfirmation(): void
    {
        $this->authorizeCashier();
        $this->reset('showConfirmation', 'confirmationOrderId', 'confirmationAction', 'confirmationOrderNumber');
        $this->resetValidation('confirmation');
        $this->dispatch('cashier-dialog-closed');
    }

    public function pay(int $orderId, RecordCashPayment $payments): void
    {
        $this->requireConfirmation($orderId, 'pay');
        $this->resetValidation('confirmation');

        try {
            $order = $payments->handle($orderId, (int) Auth::id(), "cash-order-{$orderId}");
            $this->message = __('orders.messages.cash_recorded_customer', ['number' => $order->order_number]);
            if ($this->selectedOrderId === $orderId) {
                $this->selectedOrderId = null;
            }
            $this->closeConfirmation();
            $this->refreshOrders();
        } catch (ValidationException $exception) {
            $this->addError('confirmation', collect($exception->errors())->flatten()->first());
            $this->dispatch('cashier-confirmation-invalid');
        } catch (ModelNotFoundException) {
            $this->addError('confirmation', 'Pesanan tidak ditemukan. Tutup dialog untuk melihat daftar terbaru.');
            $this->dispatch('cashier-confirmation-invalid');
        }
    }

    private function authorizeCashier(): void
    {
        abort_unless(Auth::user()?->hasRole('cashier'), 403);
    }

    private function requireConfirmation(int $orderId, string $action): void
    {
        $this->authorizeCashier();
        abort_unless($this->showConfirmation && $this->confirmationOrderId === $orderId && $this->confirmationAction === $action, 403);
    }

    private function openConfirmation(int $orderId, string $action): void
    {
        $this->authorizeCashier();
        $this->resetValidation('confirmation');

        try {
            $order = $this->activeOrders()->select(['id', 'order_number'])->findOrFail($orderId);
            $this->selectedOrderId = $order->id;
            $this->confirmationOrderId = $order->id;
            $this->confirmationOrderNumber = $order->order_number;
            $this->confirmationAction = $action;
            $this->showConfirmation = true;
            $this->dispatch('cashier-confirmation-opened');
        } catch (ModelNotFoundException) {
            $this->selectedOrderId = null;
            $this->message = 'Pesanan tidak lagi aktif. Daftar pesanan telah diperbarui.';
            $this->refreshOrders();
        }
    }

    private function filteredOrders(): Builder
    {
        $query = $this->activeOrders();
        $search = trim($this->orderSearch);

        if ($search !== '') {
            $pattern = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $query) => $query->whereLike('order_number', $pattern)->orWhereLike('customer_name', $pattern));
        }

        if ($this->orderFilter === 'payable') {
            $this->payableOrders($query);
        }

        return $query;
    }

    private function orderDetails(Builder $query): Builder
    {
        return $query
            ->select([
                'orders.id',
                'orders.order_number',
                'orders.table_number',
                'orders.status',
                'orders.order_type',
                'orders.total_amount',
                'orders.customer_name',
                'orders.customer_phone',
                'orders.created_at',
            ])
            ->selectSub(
                DB::table('cash_payments')->selectRaw('COUNT(*)')->whereColumn('cash_payments.order_id', 'orders.id'),
                'has_cash_payment'
            )
            ->with([
                'items' => fn ($query) => $query->select(['id', 'order_id', 'product_id', 'quantity', 'unit_price', 'subtotal', 'notes']),
                'items.product' => fn ($query) => $query->withTrashed()->select(['id', 'name', 'deleted_at']),
            ]);
    }

    private function activeOrders(): Builder
    {
        return Order::query()->whereIn('status', self::ACTIVE_STATUSES);
    }

    private function payableOrders(Builder $query): Builder
    {
        return $query->where('status', 'awaiting_payment')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cash_payments')->whereColumn('cash_payments.order_id', 'orders.id'));
    }

    private function canPay(Order $order): bool
    {
        return ! $order->has_cash_payment && $order->status === 'awaiting_payment';
    }

    private function formatCashierMoney(int $hundredths): string
    {
        return config('pos.currency').' '.number_format($hundredths / 100, $hundredths % 100 === 0 ? 0 : 2);
    }

    public function with(): array
    {
        $this->authorizeCashier();

        $counts = DB::table('orders')
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->selectRaw('COUNT(*) AS active_count')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'awaiting_payment' AND NOT EXISTS (SELECT 1 FROM cash_payments WHERE cash_payments.order_id = orders.id) THEN 1 ELSE 0 END), 0) AS payable_count")
            ->first();
        $activeCount = (int) ($counts->active_count ?? 0);
        $payableCount = (int) ($counts->payable_count ?? 0);

        $perPage = 10;
        if (trim($this->orderSearch) === '') {
            $unfilteredTotal = $this->orderFilter === 'payable' ? $payableCount : $activeCount;
            $page = $this->getPage('ordersPage');
            $items = $unfilteredTotal === 0
                ? new EloquentCollection
                : $this->orderDetails($this->filteredOrders())
                    ->latest()
                    ->orderByDesc('id')
                    ->forPage($page, $perPage)
                    ->get();

            $orderRows = new LengthAwarePaginator(
                $items,
                $unfilteredTotal,
                $perPage,
                $page,
                [
                    'path' => Paginator::resolveCurrentPath(),
                    'pageName' => 'ordersPage',
                ],
            );
        } else {
            $orderRows = $this->orderDetails($this->filteredOrders())
                ->latest()
                ->orderByDesc('id')
                ->paginate($perPage, pageName: 'ordersPage');
        }

        foreach ($orderRows as $order) {
            $order->setAttribute('can_pay', $this->canPay($order));
        }

        $selectedOrder = null;
        if ($this->selectedOrderId !== null) {
            $selectedOrder = $orderRows->getCollection()->firstWhere('id', $this->selectedOrderId)
                ?? $this->orderDetails($this->activeOrders())->find($this->selectedOrderId);

            if ($selectedOrder) {
                $selectedOrder->setAttribute('can_pay', $this->canPay($selectedOrder));
            }
        }

        $clientPool = $orderRows->getCollection()->keyBy('id');
        if ($selectedOrder && ! $clientPool->has($selectedOrder->id)) {
            $clientPool->put($selectedOrder->id, $selectedOrder);
        }

        $cashierClientOrders = $clientPool->mapWithKeys(function (Order $order): array {
            $orderedAt = $order->created_at->timezone(config('app.timezone'));
            $canPay = $this->canPay($order);

            return [(string) $order->id => [
                'id' => $order->id,
                'orderNumber' => $order->order_number,
                'customerName' => $order->customer_name ?: 'Pelanggan',
                'customerPhone' => filled($order->customer_phone) ? (string) $order->customer_phone : null,
                'tableDisplay' => $order->order_type === 'takeaway' ? '—' : (string) $order->table_number,
                'orderedAtIso' => $order->created_at->toIso8601String(),
                'orderedAtText' => $orderedAt->translatedFormat('d M Y H:i'),
                'status' => $order->status,
                'statusLabel' => $order->status === 'awaiting_payment' ? '' : __('orders.status.'.$order->status),
                'hasCashPayment' => (bool) $order->has_cash_payment,
                'canPay' => $canPay,
                'menuCount' => $order->items->count(),
                'unitCount' => (int) $order->items->sum('quantity'),
                'totalText' => $this->formatCashierMoney(ProductAvailability::hundredths($order->total_amount)),
                'items' => $order->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'name' => $item->product?->name ?? 'Produk tidak tersedia',
                    'quantity' => (int) $item->quantity,
                    'unitPriceText' => $this->formatCashierMoney(ProductAvailability::hundredths($item->unit_price)),
                    'subtotalText' => $this->formatCashierMoney(ProductAvailability::hundredths($item->subtotal)),
                    'notes' => filled($item->notes) ? (string) $item->notes : null,
                ])->values()->all(),
            ]];
        })->all();

        $confirmationOrder = $this->confirmationOrderId === null
            ? null
            : ($selectedOrder?->id === $this->confirmationOrderId ? $selectedOrder : $this->orderDetails(Order::query())->find($this->confirmationOrderId));

        return [
            'orderRows' => $orderRows,
            'cashierClientOrders' => $cashierClientOrders,
            'zeroMoneyText' => $this->formatCashierMoney(0),
            'activeCount' => $activeCount,
            'payableCount' => $payableCount,
            'selectedOrder' => $selectedOrder,
            'selectedOrderCanPay' => $selectedOrder !== null && $this->canPay($selectedOrder),
            'confirmationOrder' => $confirmationOrder,
            'confirmationEligible' => $confirmationOrder && $this->canPay($confirmationOrder),
        ];
    }
};
?>

<div class="min-h-screen bg-pos-canvas text-pos-ink lg:grid lg:grid-cols-[minmax(0,1fr)_24rem] xl:grid-cols-[minmax(0,1fr)_27rem]" x-data="cashierWorkspace()" data-cashier-page data-cashier-filter="{{ $orderFilter }}">
    @php
        $cashierPayload = ['orders' => $cashierClientOrders, 'serverSelectedId' => $selectedOrder?->id, 'zeroMoney' => $zeroMoneyText];
    @endphp
    <script type="application/json" x-ref="cashierPayload" data-payload-hash="{{ md5(json_encode($cashierPayload)) }}">@json($cashierPayload)</script>
    <div class="flex min-h-0 min-w-0 flex-col">
        <x-pos-nav :show-navigation="false">
            <x-slot:brandMeta>
                <span class="inline-flex min-h-9 items-center gap-2 rounded-full border border-pos-border bg-pos-soft px-3.5 py-1 text-xs font-semibold text-pos-link sm:text-sm">
                    <span>Pembayaran kasir</span>
                    <span class="rounded-full bg-pos-action px-2 py-0.5 text-xs font-bold tabular-nums text-pos-action-foreground" data-test="cashier-active-count">{{ $activeCount }}</span>
                </span>
            </x-slot:brandMeta>
        </x-pos-nav>

        <main class="mx-auto flex w-full max-w-5xl flex-1 flex-col space-y-5 px-4 py-6 sm:px-6 lg:px-8">
            <section id="cashier-orders-panel" aria-labelledby="cashier-orders-heading" class="flex flex-1 flex-col space-y-5" wire:loading.attr="aria-busy" wire:target="orderSearch,orderFilter,resetOrderFilters,refreshOrders,previousPage,nextPage">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 space-y-1">
                        <h1 id="cashier-orders-heading" tabindex="-1" class="text-2xl font-bold tracking-tight">Pesanan aktif</h1>
                        <p class="text-sm text-pos-muted">Pilih pesanan pelanggan untuk melihat rincian harga dan mencatat pembayaran tunai.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-xs font-semibold">
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-pos-border bg-pos-surface px-3 py-1.5 tabular-nums text-pos-link">
                            <span>Siap bayar:</span>
                            <strong data-test="cashier-payable-count">{{ $payableCount }}</strong>
                        </span>
                    </div>
                </div>

                <p role="status" aria-live="polite" class="rounded-xl border border-pos-border bg-pos-soft px-4 py-3 text-sm font-medium text-pos-link empty:hidden">{{ $message }}</p>

                <div class="grid gap-4 rounded-2xl border border-pos-border bg-pos-surface p-4 shadow-xs sm:grid-cols-[minmax(0,1fr)_15rem]">
                    <flux:input
                        wire:model.live.debounce.300ms="orderSearch"
                        type="search"
                        label="Cari pesanan"
                        placeholder="Nomor pesanan atau nama pelanggan…"
                        class="min-h-11"
                    />
                    <flux:select wire:model.live="orderFilter" label="Tampilkan pesanan" class="min-h-11">
                        <option value="payable">Perlu pembayaran ({{ $payableCount }})</option>
                        <option value="all">Semua pesanan aktif ({{ $activeCount }})</option>
                    </flux:select>
                </div>

                <p wire:loading.delay wire:target="orderSearch,orderFilter,resetOrderFilters,refreshOrders,previousPage,nextPage" role="status" class="text-sm text-pos-muted">Memuat pesanan…</p>

                @if($orderRows->isEmpty())
                    <div class="flex flex-1 flex-col items-center justify-center rounded-2xl border border-dashed border-pos-border-strong bg-pos-surface px-6 py-14 text-center">
                        <div class="mb-4 flex size-14 items-center justify-center rounded-2xl bg-pos-soft text-pos-muted">
                            <flux:icon.clipboard-document-list class="size-8" />
                        </div>
                        <h2 class="text-base font-bold sm:text-lg">{{ $activeCount === 0 ? 'Tidak ada pesanan aktif.' : 'Tidak ada pesanan yang cocok.' }}</h2>
                        <p class="mt-1.5 max-w-md text-sm text-pos-muted">{{ $activeCount === 0 ? 'Pesanan pelanggan akan muncul di sini setelah dikirim.' : 'Ubah pencarian atau filter pembayaran untuk melihat pesanan lainnya.' }}</p>
                        @if($orderSearch !== '' || $orderFilter !== 'all')
                            <flux:button wire:click="resetOrderFilters" class="mt-5 min-h-11">Reset filter</flux:button>
                        @endif
                    </div>
                @else
                    <div class="grid grid-cols-1 gap-3.5 md:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2" role="list" aria-label="Daftar pesanan aktif">
                        @foreach($orderRows as $order)
                            @php
                                $isSelected = $selectedOrder?->id === $order->id;
                                $itemQuantity = $order->items->sum('quantity');
                                $orderedAt = $order->created_at->timezone(config('app.timezone'));
                            @endphp
                            <div wire:key="cashier-order-card-{{ $order->id }}" role="listitem" class="min-w-0">
                                <button
                                    type="button"
                                    x-on:click="selectOrder({{ $order->id }})"
                                    aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                    x-bind:aria-pressed="(ready ? isSelected({{ $order->id }}) : {{ $isSelected ? 'true' : 'false' }}) ? 'true' : 'false'"
                                    data-cashier-order="{{ $order->id }}"
                                    data-test="cashier-select-order-{{ $order->id }}"
                                    @class([
                                        'flex h-full min-h-11 w-full min-w-0 cursor-pointer flex-col justify-between rounded-2xl border p-4 text-left transition sm:p-5',
                                        'border-pos-action bg-pos-soft ring-2 ring-pos-action shadow-sm' => $isSelected,
                                        'border-pos-border bg-pos-surface shadow-xs hover:border-pos-border-strong hover:bg-pos-soft/50' => ! $isSelected,
                                    ])
                                    x-bind:class="(ready ? isSelected({{ $order->id }}) : {{ $isSelected ? 'true' : 'false' }}) ? 'border-pos-action bg-pos-soft ring-2 ring-pos-action shadow-sm' : 'border-pos-border bg-pos-surface shadow-xs hover:border-pos-border-strong hover:bg-pos-soft/50'"
                                >
                                    <div class="w-full min-w-0 space-y-2.5">
                                        <div class="flex flex-wrap items-start justify-between gap-2">
                                            <span class="inline-flex items-center rounded-lg border border-pos-border bg-pos-canvas px-2.5 py-1 text-xs font-bold text-pos-ink">
                                                {{ $order->order_type === 'takeaway' ? __('orders.type.takeaway') : 'Meja '.$order->table_number }}
                                            </span>
                                            @if($order->can_pay)
                                                <span class="inline-flex items-center rounded-full bg-pos-action px-2.5 py-0.5 text-xs font-semibold text-pos-action-foreground">
                                                    Siap bayar
                                                </span>
                                            @else
                                                <span class="inline-flex max-w-full items-center rounded-full border border-pos-border bg-pos-canvas px-2.5 py-0.5 text-xs font-medium text-pos-muted">
                                                    {{ __('orders.status.'.$order->status) }}
                                                </span>
                                            @endif
                                        </div>

                                        <div class="min-w-0">
                                            <p class="break-words text-base font-bold leading-snug">{{ $order->customer_name ?: 'Pelanggan' }}</p>
                                            <p class="mt-0.5 break-all text-xs text-pos-muted">{{ $order->order_number }}</p>
                                        </div>

                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-pos-muted">
                                            <time datetime="{{ $order->created_at->toIso8601String() }}" class="tabular-nums">{{ $orderedAt->translatedFormat('d M Y H:i') }}</time>
                                            <span aria-hidden="true">·</span>
                                            <span class="tabular-nums">{{ $itemQuantity }} item</span>
                                        </div>
                                    </div>

                                    <div class="mt-4 flex w-full flex-wrap items-end justify-between gap-2 border-t border-pos-border pt-3">
                                        <div class="min-w-0">
                                            @if($order->has_cash_payment && $order->status === 'awaiting_payment')
                                                <span class="text-xs font-medium text-pos-muted">Pembayaran sedang diproses</span>
                                            @else
                                                <span
                                                    class="text-xs text-pos-link {{ $isSelected ? 'font-semibold' : 'font-medium' }}"
                                                    x-bind:class="(ready ? isSelected({{ $order->id }}) : {{ $isSelected ? 'true' : 'false' }}) ? 'font-semibold' : 'font-medium'"
                                                    x-text="(ready ? isSelected({{ $order->id }}) : {{ $isSelected ? 'true' : 'false' }}) ? 'Sedang ditampilkan' : 'Pilih untuk rincian'"
                                                >{{ $isSelected ? 'Sedang ditampilkan' : 'Pilih untuk rincian' }}</span>
                                            @endif
                                        </div>
                                        <span class="break-words text-base font-bold tabular-nums text-pos-ink">
                                            <x-cashier-money :hundredths="ProductAvailability::hundredths($order->total_amount)" />
                                        </span>
                                    </div>
                                </button>
                            </div>
                        @endforeach
                    </div>
                @endif

                <div class="mt-auto flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-pos-border bg-pos-surface px-4 py-3.5 sm:px-5">
                    <p role="status" class="text-sm text-pos-muted">Menampilkan {{ $orderRows->firstItem() ?? 0 }} sampai {{ $orderRows->lastItem() ?? 0 }} dari {{ $orderRows->total() }} pesanan</p>
                    <nav aria-label="Halaman pesanan" class="flex gap-2">
                        <flux:button wire:click="previousPage('ordersPage')" wire:loading.attr="disabled" :disabled="$orderRows->onFirstPage()" class="min-h-11">Sebelumnya</flux:button>
                        <flux:button wire:click="nextPage('ordersPage')" wire:loading.attr="disabled" :disabled="! $orderRows->hasMorePages()" class="min-h-11">Berikutnya</flux:button>
                    </nav>
                </div>
            </section>
        </main>
    </div>

    <aside
        id="cashier-payment-panel"
        aria-labelledby="cashier-detail-heading"
        data-cashier-detail-panel
        class="flex flex-col border-t border-pos-border bg-pos-surface lg:sticky lg:top-0 lg:h-dvh lg:overflow-hidden lg:border-t-0 lg:border-l"
    >
        <div class="flex shrink-0 items-center justify-between gap-3 border-b border-pos-border px-5 py-4 sm:px-6">
            <h2 id="cashier-detail-heading" tabindex="-1" class="text-xl font-bold">Rincian pesanan</h2>
            <button
                type="button"
                @if(! $selectedOrder) x-cloak @endif
                x-show="ready ? selectedOrder !== null : {{ $selectedOrder ? 'true' : 'false' }}"
                x-on:click="clearSelection()"
                aria-label="Tutup rincian pesanan"
                data-test="cashier-clear-selection"
                class="inline-flex min-h-11 items-center rounded-lg px-2.5 text-xs font-bold tracking-wide text-pos-danger uppercase hover:bg-pos-danger-soft"
            >
                Tutup rincian
            </button>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto p-5 sm:p-6" data-cashier-detail-body>
            <div x-show="!ready" class="h-full">
                @if($selectedOrder)
                    @php
                        $selectedOrderedAt = $selectedOrder->created_at->timezone(config('app.timezone'));
                        $selectedTotalUnits = $selectedOrder->items->sum('quantity');
                    @endphp
                    <div class="space-y-5">
                        <dl class="space-y-3">
                            <div class="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-3">
                                <div>
                                    <dt class="text-[11px] font-bold tracking-wide text-pos-muted uppercase">No. meja</dt>
                                    <dd class="mt-1 rounded-xl border border-pos-border bg-pos-canvas px-3 py-2.5 text-sm font-bold tabular-nums">
                                        {{ $selectedOrder->order_type === 'takeaway' ? '—' : $selectedOrder->table_number }}
                                    </dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="text-[11px] font-bold tracking-wide text-pos-muted uppercase">Nama pelanggan</dt>
                                    <dd class="mt-1 break-words rounded-xl border border-pos-border bg-pos-canvas px-3 py-2.5 text-sm font-semibold">
                                        {{ $selectedOrder->customer_name ?: 'Pelanggan' }}
                                    </dd>
                                </div>
                            </div>

                            <div>
                                <dt class="text-[11px] font-bold tracking-wide text-pos-muted uppercase">Nomor pesanan & kontak</dt>
                                <dd class="mt-1 space-y-1 rounded-xl border border-pos-border bg-pos-canvas px-3.5 py-2.5 text-xs">
                                    <p class="break-all font-semibold text-pos-ink">{{ $selectedOrder->order_number }}</p>
                                    <p class="text-pos-muted">
                                        Dipesan <time datetime="{{ $selectedOrder->created_at->toIso8601String() }}" class="tabular-nums">{{ $selectedOrderedAt->translatedFormat('d M Y H:i') }}</time>
                                        @if(filled($selectedOrder->customer_phone))
                                            <span>· Telp {{ $selectedOrder->customer_phone }}</span>
                                        @endif
                                    </p>
                                </dd>
                            </div>

                            @if($selectedOrder->status !== 'awaiting_payment')
                                <div class="rounded-xl border border-pos-border bg-pos-soft/60 px-3.5 py-3">
                                    <dt class="sr-only">Status pesanan</dt>
                                    <dd><x-cashier-order-status :order="$selectedOrder" /></dd>
                                </div>
                            @endif
                        </dl>

                        <div class="space-y-3 border-t border-pos-border pt-4">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-sm font-bold">Rincian harga</h3>
                                <span class="text-xs font-medium tabular-nums text-pos-muted">{{ $selectedOrder->items->count() }} menu · {{ $selectedTotalUnits }} item</span>
                            </div>

                            <ul class="divide-y divide-pos-border rounded-xl border border-pos-border bg-pos-canvas/50 px-3.5" aria-label="Rincian item pesanan">
                                @foreach($selectedOrder->items as $item)
                                    <li wire:key="cashier-detail-item-{{ $selectedOrder->id }}-{{ $item->id }}" class="flex items-start justify-between gap-3 py-3 text-sm">
                                        <div class="min-w-0 flex-1">
                                            <p class="break-words font-semibold">{{ $item->product?->name ?? 'Produk tidak tersedia' }}</p>
                                            <p class="mt-0.5 text-xs tabular-nums text-pos-muted">
                                                {{ $item->quantity }} × <x-cashier-money :hundredths="ProductAvailability::hundredths($item->unit_price)" />
                                            </p>
                                            @if(filled($item->notes))
                                                <p class="mt-1 break-words text-xs text-pos-muted"><span class="font-semibold">Catatan:</span> {{ $item->notes }}</p>
                                            @endif
                                        </div>
                                        <span class="shrink-0 font-semibold tabular-nums">
                                            <x-cashier-money :hundredths="ProductAvailability::hundredths($item->subtotal)" />
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    </div>
                @else
                    <div class="flex min-h-60 h-full flex-col items-center justify-center py-8 text-center">
                        <div class="mb-3 flex size-12 items-center justify-center rounded-2xl bg-pos-soft text-pos-muted">
                            <flux:icon.banknotes class="size-6" />
                        </div>
                        <h3 class="text-sm font-bold">Belum ada pesanan dipilih</h3>
                        <p class="mt-1.5 max-w-xs text-xs leading-relaxed text-pos-muted">Pilih salah satu pesanan aktif di sebelah kiri untuk melihat rincian harga dan mencatat pembayaran tunai.</p>
                    </div>
                @endif
            </div>

            <div x-cloak x-show="ready" class="h-full">
                <template x-if="selectedOrder">
                    <div class="space-y-5">
                        <dl class="space-y-3">
                            <div class="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-3">
                                <div>
                                    <dt class="text-[11px] font-bold tracking-wide text-pos-muted uppercase">No. meja</dt>
                                    <dd class="mt-1 rounded-xl border border-pos-border bg-pos-canvas px-3 py-2.5 text-sm font-bold tabular-nums" x-text="selectedOrder.tableDisplay"></dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="text-[11px] font-bold tracking-wide text-pos-muted uppercase">Nama pelanggan</dt>
                                    <dd class="mt-1 break-words rounded-xl border border-pos-border bg-pos-canvas px-3 py-2.5 text-sm font-semibold" x-text="selectedOrder.customerName"></dd>
                                </div>
                            </div>

                            <div>
                                <dt class="text-[11px] font-bold tracking-wide text-pos-muted uppercase">Nomor pesanan & kontak</dt>
                                <dd class="mt-1 space-y-1 rounded-xl border border-pos-border bg-pos-canvas px-3.5 py-2.5 text-xs">
                                    <p class="break-all font-semibold text-pos-ink" x-text="selectedOrder.orderNumber"></p>
                                    <p class="text-pos-muted">
                                        Dipesan <time x-bind:datetime="selectedOrder.orderedAtIso" class="tabular-nums" x-text="selectedOrder.orderedAtText"></time>
                                        <template x-if="selectedOrder.customerPhone">
                                            <span x-text="'· Telp ' + selectedOrder.customerPhone"></span>
                                        </template>
                                    </p>
                                </dd>
                            </div>

                            <template x-if="selectedOrder.status !== 'awaiting_payment'">
                                <div class="rounded-xl border border-pos-border bg-pos-soft/60 px-3.5 py-3">
                                    <dt class="sr-only">Status pesanan</dt>
                                    <dd>
                                        <div>
                                            <p class="font-medium text-pos-link" x-text="selectedOrder.statusLabel"></p>
                                        </div>
                                    </dd>
                                </div>
                            </template>
                        </dl>

                        <div class="space-y-3 border-t border-pos-border pt-4">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-sm font-bold">Rincian harga</h3>
                                <span class="text-xs font-medium tabular-nums text-pos-muted" x-text="selectedOrder.menuCount + ' menu · ' + selectedOrder.unitCount + ' item'"></span>
                            </div>

                            <ul class="divide-y divide-pos-border rounded-xl border border-pos-border bg-pos-canvas/50 px-3.5" aria-label="Rincian item pesanan">
                                <template x-for="item in selectedOrder.items" :key="item.id">
                                    <li class="flex items-start justify-between gap-3 py-3 text-sm">
                                        <div class="min-w-0 flex-1">
                                            <p class="break-words font-semibold" x-text="item.name"></p>
                                            <p class="mt-0.5 text-xs tabular-nums text-pos-muted" x-text="item.quantity + ' × ' + item.unitPriceText"></p>
                                            <template x-if="item.notes">
                                                <p class="mt-1 break-words text-xs text-pos-muted"><span class="font-semibold">Catatan:</span> <span x-text="item.notes"></span></p>
                                            </template>
                                        </div>
                                        <span class="shrink-0 font-semibold tabular-nums" x-text="item.subtotalText"></span>
                                    </li>
                                </template>
                            </ul>
                        </div>
                    </div>
                </template>
                <template x-if="!selectedOrder">
                    <div class="flex min-h-60 h-full flex-col items-center justify-center py-8 text-center">
                        <div class="mb-3 flex size-12 items-center justify-center rounded-2xl bg-pos-soft text-pos-muted">
                            <flux:icon.banknotes class="size-6" />
                        </div>
                        <h3 class="text-sm font-bold">Belum ada pesanan dipilih</h3>
                        <p class="mt-1.5 max-w-xs text-xs leading-relaxed text-pos-muted">Pilih salah satu pesanan aktif di sebelah kiri untuk melihat rincian harga dan mencatat pembayaran tunai.</p>
                    </div>
                </template>
            </div>
        </div>

        <div class="shrink-0 space-y-3.5 border-t border-pos-border bg-pos-surface p-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:px-6">
            @php
                $initialSelectedTotal = $this->formatCashierMoney($selectedOrder ? ProductAvailability::hundredths($selectedOrder->total_amount) : 0);
                $initialHelperText = ! $selectedOrder
                    ? 'Pilih pesanan berstatus siap bayar untuk mencatat pembayaran tunai.'
                    : ($selectedOrderCanPay
                        ? 'Pesanan telah disajikan. Pastikan uang tunai diterima sebelum konfirmasi.'
                        : ($selectedOrder->has_cash_payment && $selectedOrder->status === 'awaiting_payment'
                            ? 'Pembayaran tunai sudah dicatat dan sedang diproses.'
                            : 'Tidak ada tindakan kasir saat ini. Pembayaran dibuka setelah pesanan disajikan pramusaji.'));
            @endphp
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <span class="text-lg font-bold">Total</span>
                <span class="break-words text-xl font-bold tabular-nums text-pos-link" data-test="cashier-selected-total" x-text="ready ? (selectedOrder ? selectedOrder.totalText : zeroMoneyText) : @js($initialSelectedTotal)">
                    <x-cashier-money :hundredths="$selectedOrder ? ProductAvailability::hundredths($selectedOrder->total_amount) : 0" />
                </span>
            </div>

            <p class="text-xs leading-relaxed text-pos-muted" x-text="ready ? footerHelperText : @js($initialHelperText)">
                {{ $initialHelperText }}
            </p>

            <div x-show="!ready">
                @if($selectedOrder && $selectedOrderCanPay)
                    <flux:button
                        type="button"
                        variant="primary"
                        icon="banknotes"
                        icon:variant="outline"
                        icon:class="size-5 shrink-0"
                        wire:click="openPayment({{ $selectedOrder->id }})"
                        wire:loading.attr="disabled"
                        wire:target="openPayment,pay"
                        data-cashier-open="pay-{{ $selectedOrder->id }}"
                        wire:key="cashier-pay-panel-{{ $selectedOrder->id }}-ready"
                        class="min-h-12 w-full whitespace-normal font-semibold"
                        aria-label="Catat tunai {{ $selectedOrder->order_number }}"
                    >
                        <span wire:loading.remove wire:target="openPayment({{ $selectedOrder->id }})">Catat tunai</span>
                        <span wire:loading wire:target="openPayment({{ $selectedOrder->id }})">Membuka konfirmasi…</span>
                    </flux:button>
                @else
                    <flux:button
                        type="button"
                        variant="primary"
                        icon="banknotes"
                        icon:variant="outline"
                        icon:class="size-5 shrink-0"
                        disabled
                        wire:key="cashier-pay-panel-{{ $selectedOrder?->id ?? 'none' }}-blocked"
                        class="min-h-12 w-full whitespace-normal font-semibold"
                    >
                        Catat tunai
                    </flux:button>
                @endif
            </div>

            <div x-cloak x-show="ready">
                <flux:button
                    type="button"
                    variant="primary"
                    icon="banknotes"
                    icon:variant="outline"
                    icon:class="size-5 shrink-0"
                    x-on:click="if (selectedOrder && selectedOrder.canPay) { $wire.openPayment(selectedOrder.id) }"
                    x-bind:disabled="!selectedOrder || !selectedOrder.canPay"
                    x-bind:data-cashier-open="selectedOrder ? ('pay-' + selectedOrder.id) : null"
                    x-bind:aria-label="selectedOrder && selectedOrder.canPay ? ('Catat tunai ' + selectedOrder.orderNumber) : 'Catat tunai'"
                    wire:loading.attr="disabled"
                    wire:target="openPayment,pay"
                    class="min-h-12 w-full whitespace-normal font-semibold"
                >
                    <span wire:loading.remove wire:target="openPayment">Catat tunai</span>
                    <span wire:loading wire:target="openPayment">Membuka konfirmasi…</span>
                </flux:button>
            </div>
        </div>
    </aside>

    <flux:modal name="cashier-confirmation" wire:model.self="showConfirmation" :dismissible="false" :closable="false" data-cashier-confirmation class="max-h-[calc(100dvh-2rem)] w-[calc(100vw-2rem)] max-w-lg overflow-hidden rounded-2xl border border-pos-border bg-pos-surface! p-0! text-pos-ink">
        <form wire:submit="pay({{ $confirmationOrderId ?? 0 }})" class="flex max-h-[calc(100dvh-2rem)] flex-col" data-cashier-confirmation-form>
            <div class="shrink-0 border-b border-pos-border p-5">
                <h2 id="cashier-confirmation-heading" tabindex="-1" class="text-xl font-bold">Catat pembayaran tunai?</h2>
                <p id="cashier-confirmation-description" class="mt-2 break-all text-sm text-pos-muted">{{ $confirmationOrderNumber }}</p>
            </div>
            <div class="min-h-0 space-y-4 overflow-y-auto p-5">
                @error('confirmation')
                    <p role="alert" tabindex="-1" data-cashier-confirmation-error class="rounded-xl border border-pos-danger-border bg-pos-danger-soft p-3 text-sm text-pos-danger">{{ $message }}</p>
                @enderror
                @if($confirmationOrder)
                    <x-cashier-order-identity :order="$confirmationOrder" />
                    @if($confirmationOrder->status !== 'awaiting_payment')
                        <x-cashier-order-status :order="$confirmationOrder" />
                    @endif
                    <ul class="space-y-3" aria-label="Rincian pembayaran">
                        @foreach($confirmationOrder->items as $item)
                            <li wire:key="cashier-confirm-item-{{ $item->id }}" class="flex items-start justify-between gap-3 text-sm">
                                <span class="min-w-0 break-words">
                                    {{ $item->quantity }} × {{ $item->product?->name ?? 'Produk tidak tersedia' }}
                                    <span class="mt-1 block text-xs text-pos-muted"><x-cashier-money :hundredths="ProductAvailability::hundredths($item->unit_price)" /> / produk</span>
                                </span>
                                <span class="shrink-0 font-medium"><x-cashier-money :hundredths="ProductAvailability::hundredths($item->subtotal)" /></span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex flex-wrap justify-between gap-2 border-t border-pos-border pt-3 text-lg font-bold">
                        <span>Total tunai</span>
                        <span><x-cashier-money :hundredths="ProductAvailability::hundredths($confirmationOrder->total_amount)" /></span>
                    </div>
                    <p class="text-sm text-pos-muted">Pastikan uang tunai telah diterima sebelum mencatat pembayaran.</p>
                @endif
                @if(! $confirmationEligible)
                    <p role="status" class="rounded-xl bg-pos-soft p-3 text-sm">{{ $confirmationOrder ? 'Status pesanan berubah atau tindakan ini belum tersedia. Tutup dialog untuk melihat daftar terbaru.' : 'Pesanan tidak ditemukan. Tutup dialog untuk melihat daftar terbaru.' }}</p>
                @endif
            </div>
            <div class="flex shrink-0 flex-wrap justify-end gap-3 border-t border-pos-border p-5">
                <flux:button type="button" wire:click="closeConfirmation" wire:loading.attr="disabled" wire:target="pay" class="min-h-11">Kembali</flux:button>
                <flux:button type="submit" variant="primary" :disabled="! $confirmationEligible" wire:loading.attr="disabled" wire:target="pay" wire:key="cashier-confirm-{{ $confirmationOrderId }}-{{ $confirmationAction }}-{{ $confirmationEligible ? 'ready' : 'blocked' }}" class="min-h-11">
                    <span wire:loading.remove wire:target="pay">Catat tunai</span>
                    <span wire:loading wire:target="pay">Menyimpan…</span>
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
