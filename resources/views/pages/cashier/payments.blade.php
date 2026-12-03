<?php
use App\Domain\Orders\RecordCashPayment;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
    #[Locked] public string $message = '';
    #[Locked] public ?int $confirmationOrderId = null;
    #[Locked] public string $confirmationAction = 'pay';
    #[Locked] public string $confirmationOrderNumber = '';
    public function mount(): void { $this->authorizeCashier(); }
    #[On('order-view-changed')]
    public function refreshOrders(): void
    {
        $this->authorizeCashier();
        $lastPage = max(1, (int) ceil($this->filteredOrders()->count() / 10));
        if ($this->getPage('ordersPage') > $lastPage) {
            $this->setPage($lastPage, 'ordersPage');
        }
    }

    public function updatedOrderSearch(): void
    {
        $this->resetPage('ordersPage');
    }

    public function updatedOrderFilter(): void
    {
        $this->resetPage('ordersPage');
    }

    public function resetOrderFilters(): void
    {
        $this->authorizeCashier();
        $this->orderSearch = '';
        $this->orderFilter = 'payable';
        $this->resetPage('ordersPage');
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
            $order = $this->activeOrders()->findOrFail($orderId);
            $this->confirmationOrderId = $order->id;
            $this->confirmationOrderNumber = $order->order_number;
            $this->confirmationAction = $action;
            $this->showConfirmation = true;
            $this->dispatch('cashier-confirmation-opened');
        } catch (ModelNotFoundException) {
            $this->message = 'Pesanan tidak lagi aktif. Daftar pesanan telah diperbarui.';
            $this->refreshOrders();
        }
    }

    private function filteredOrders(): Builder
    {
        $query = $this->activeOrders();
        $search = trim($this->orderSearch);
        if ($search !== '') {
            $query->where(fn (Builder $query) => $query->whereLike('order_number', '%'.$search.'%')->orWhereLike('customer_name', '%'.$search.'%'));
        }
        if ($this->orderFilter === 'payable') {
            $this->payableOrders($query);
        }

        return $query;
    }

    private function orderDetails(Builder $query): Builder
    {
        return $query->select('orders.*')->selectSub(
            DB::table('cash_payments')->selectRaw('COUNT(*)')->whereColumn('cash_payments.order_id', 'orders.id'), 'has_cash_payment'
        )->with(['items.product' => fn ($query) => $query->withTrashed()]);
    }

    private function activeOrders(): Builder { return Order::query()->whereIn('status', self::ACTIVE_STATUSES); }
    private function payableOrders(Builder $query): Builder { return $query->where('status', 'awaiting_payment')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cash_payments')->whereColumn('cash_payments.order_id', 'orders.id')); }
    private function canPay(Order $order): bool { return ! $order->has_cash_payment && $order->status === 'awaiting_payment'; }
    public function with(): array {
        $this->authorizeCashier();
        $orderRows = $this->orderDetails($this->filteredOrders())->latest()->orderByDesc('id')->paginate(10, pageName: 'ordersPage');
        foreach ($orderRows as $order) { $order->setAttribute('can_pay', $this->canPay($order)); }
        $confirmationOrder = $this->confirmationOrderId === null ? null : $this->orderDetails(Order::query())->find($this->confirmationOrderId);
        return ['orderRows' => $orderRows, 'activeCount' => $this->activeOrders()->count(), 'confirmationOrder' => $confirmationOrder, 'confirmationEligible' => $confirmationOrder && $this->canPay($confirmationOrder)];
    }
};
?>
<div class="min-h-screen bg-pos-canvas text-pos-ink" data-cashier-page><x-pos-nav :show-navigation="false" /><main class="mx-auto max-w-7xl space-y-5 px-4 py-6"><h1 class="text-2xl font-bold">Pembayaran kasir</h1><p role="status">{{ $message }}</p>        <section id="cashier-orders-panel" aria-labelledby="cashier-orders-heading" class="space-y-4 rounded-2xl border border-pos-border bg-pos-surface p-4 sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-3"><h2 id="cashier-orders-heading" tabindex="-1" class="text-xl font-bold">Pesanan aktif</h2></div>
            <p class="text-sm text-pos-muted">Catat pembayaran tunai untuk pesanan pelanggan yang telah disajikan.</p>
            <div class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_14rem]"><flux:input wire:model.live.debounce.300ms="orderSearch" type="search" label="Cari pesanan" placeholder="Nomor pesanan atau nama pelanggan…" class="min-h-11" /><flux:select wire:model.live="orderFilter" label="Tampilkan pesanan" class="min-h-11"><option value="all">Semua</option><option value="payable">Perlu pembayaran</option></flux:select></div>
            <p wire:loading.delay wire:target="orderSearch,orderFilter,refreshOrders,previousPage,nextPage" role="status" class="text-sm text-pos-muted">Memuat pesanan…</p>
            @if($orderRows->isEmpty())
                <div class="rounded-xl border border-dashed border-pos-border-strong p-6"><h3 class="font-semibold">{{ $activeCount === 0 ? 'Tidak ada pesanan aktif.' : 'Tidak ada pesanan yang cocok.' }}</h3><p class="mt-2 text-sm text-pos-muted">{{ $activeCount === 0 ? 'Pesanan pelanggan akan muncul di sini setelah dikirim.' : 'Ubah pencarian atau filter pembayaran.' }}</p>@if($orderSearch !== '' || $orderFilter !== 'all')<flux:button wire:click="resetOrderFilters" class="mt-4 min-h-11">Reset filter</flux:button>@endif</div>
            @else
                <div class="hidden lg:block"><table class="w-full table-fixed text-left text-sm"><caption class="sr-only">Pesanan aktif dan tindakan kasir</caption><thead><tr class="border-b border-pos-border text-pos-muted"><th scope="col" class="w-[30%] py-3 pr-3">Pesanan</th><th scope="col" class="w-[28%] py-3 pr-3">Status</th><th scope="col" class="w-[18%] py-3 pr-3">Total</th><th scope="col" class="w-[24%] py-3">Tindakan</th></tr></thead><tbody>
                    @foreach($orderRows as $order)<tr wire:key="cashier-order-desktop-{{ $order->id }}" data-cashier-order="{{ $order->id }}" @class(['border-b border-pos-border align-top', 'bg-pos-soft' => false])><td class="py-4 pr-3"><x-cashier-order-identity :order="$order" :highlighted="false" /></td><td class="py-4 pr-3"><x-cashier-order-status :order="$order" /></td><td class="break-words py-4 pr-3 font-semibold"><x-cashier-money :hundredths="\App\Domain\Catalog\ProductAvailability::hundredths($order->total_amount)" /></td><td class="py-4"><x-cashier-order-actions :order="$order" context="desktop" /></td></tr>@endforeach
                </tbody></table></div>
                <div class="space-y-3 lg:hidden">@foreach($orderRows as $order)<article wire:key="cashier-order-mobile-{{ $order->id }}" data-cashier-order="{{ $order->id }}" @class(['min-w-0 space-y-4 rounded-xl border border-pos-border p-4', 'bg-pos-soft' => false])><x-cashier-order-identity :order="$order" :highlighted="false" /><x-cashier-order-status :order="$order" /><p class="break-words font-semibold">Total <x-cashier-money :hundredths="\App\Domain\Catalog\ProductAvailability::hundredths($order->total_amount)" /></p><x-cashier-order-actions :order="$order" context="mobile" /></article>@endforeach</div>
            @endif
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-pos-border pt-4"><p role="status" class="text-sm text-pos-muted">Menampilkan {{ $orderRows->firstItem() ?? 0 }} sampai {{ $orderRows->lastItem() ?? 0 }} dari {{ $orderRows->total() }} pesanan</p><nav aria-label="Halaman pesanan" class="flex gap-2"><flux:button wire:click="previousPage('ordersPage')" wire:loading.attr="disabled" :disabled="$orderRows->onFirstPage()" class="min-h-11">Sebelumnya</flux:button><flux:button wire:click="nextPage('ordersPage')" wire:loading.attr="disabled" :disabled="! $orderRows->hasMorePages()" class="min-h-11">Berikutnya</flux:button></nav></div>
        </section>
</main>    <flux:modal name="cashier-confirmation" wire:model.self="showConfirmation" :dismissible="false" :closable="false" data-cashier-confirmation class="max-h-[calc(100dvh-2rem)] w-[calc(100vw-2rem)] max-w-lg overflow-hidden rounded-2xl border border-pos-border bg-pos-surface! p-0! text-pos-ink">
        <form wire:submit="pay({{ $confirmationOrderId ?? 0 }})" class="flex max-h-[calc(100dvh-2rem)] flex-col" data-cashier-confirmation-form>
            <div class="shrink-0 border-b border-pos-border p-5"><h2 id="cashier-confirmation-heading" tabindex="-1" class="text-xl font-bold">Catat pembayaran tunai?</h2><p id="cashier-confirmation-description" class="mt-2 break-all text-sm text-pos-muted">{{ $confirmationOrderNumber }}</p></div>
            <div class="min-h-0 space-y-4 overflow-y-auto p-5">
                @error('confirmation')<p role="alert" tabindex="-1" data-cashier-confirmation-error class="rounded-xl border border-pos-danger-border bg-pos-danger-soft p-3 text-sm text-pos-danger">{{ $message }}</p>@enderror
                @if($confirmationOrder)
                    <x-cashier-order-identity :order="$confirmationOrder" /><x-cashier-order-status :order="$confirmationOrder" />
                    
                        <ul class="space-y-3" aria-label="Rincian pembayaran">@foreach($confirmationOrder->items as $item)<li wire:key="cashier-confirm-item-{{ $item->id }}" class="flex items-start justify-between gap-3 text-sm"><span class="min-w-0 break-words">{{ $item->quantity }} × {{ $item->product?->name ?? 'Produk tidak tersedia' }}<span class="mt-1 block text-xs text-pos-muted"><x-cashier-money :hundredths="\App\Domain\Catalog\ProductAvailability::hundredths($item->unit_price)" /> / produk</span></span><span class="shrink-0 font-medium"><x-cashier-money :hundredths="\App\Domain\Catalog\ProductAvailability::hundredths($item->subtotal)" /></span></li>@endforeach</ul>
                        <div class="flex flex-wrap justify-between gap-2 border-t border-pos-border pt-3 text-lg font-bold"><span>Total tunai</span><span><x-cashier-money :hundredths="\App\Domain\Catalog\ProductAvailability::hundredths($confirmationOrder->total_amount)" /></span></div><p class="text-sm text-pos-muted">Pastikan uang tunai telah diterima sebelum mencatat pembayaran.</p>
                    
                @endif
                @if(! $confirmationEligible)<p role="status" class="rounded-xl bg-pos-soft p-3 text-sm">{{ $confirmationOrder ? 'Status pesanan berubah atau tindakan ini belum tersedia. Tutup dialog untuk melihat daftar terbaru.' : 'Pesanan tidak ditemukan. Tutup dialog untuk melihat daftar terbaru.' }}</p>@endif
            </div>
            <div class="flex shrink-0 flex-wrap justify-end gap-3 border-t border-pos-border p-5"><flux:button type="button" wire:click="closeConfirmation" wire:loading.attr="disabled" wire:target="pay" class="min-h-11">Kembali</flux:button><flux:button type="submit" variant="primary" :disabled="! $confirmationEligible" wire:loading.attr="disabled" wire:target="pay" wire:key="cashier-confirm-{{ $confirmationOrderId }}-{{ $confirmationAction }}-{{ $confirmationEligible ? 'ready' : 'blocked' }}" class="min-h-11"><span wire:loading.remove wire:target="pay">Catat tunai</span><span wire:loading wire:target="pay">Menyimpan…</span></flux:button></div>
        </form>
    </flux:modal>
</div>
