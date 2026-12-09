<?php

use App\Domain\Orders\TransitionOrder;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    public string $search = '';

    #[Locked]
    public string $queue = 'ready';

    #[Locked]
    public string $message = '';

    public bool $showConfirmation = false;

    #[Locked]
    public ?int $confirmationOrderId = null;

    #[Locked]
    public string $confirmationAction = '';

    #[Locked]
    public string $confirmationOrderNumber = '';

    #[Locked]
    public bool $confirmationFailed = false;

    #[Locked]
    public string $confirmationError = '';

    public function mount(): void
    {
        $this->authorizeWaiter();
    }

    private function authorizeWaiter(): void
    {
        abort_unless(auth()->user()?->hasRole('waiter'), 403);
    }

    #[On('order-view-changed')]
    public function refreshOrders(): void
    {
        $this->authorizeWaiter();
    }

    public function selectQueue(string $queue): void
    {
        $this->authorizeWaiter();
        abort_unless(in_array($queue, ['ready', 'awaiting_verification'], true), 422);
        $this->queue = $queue;
    }

    public function clearSearch(): void
    {
        $this->authorizeWaiter();
        $this->search = '';
    }

    private function orderDetails(): Builder
    {
        return Order::query()
            ->select([
                'orders.id',
                'orders.order_number',
                'orders.device_id',
                'orders.table_number',
                'orders.status',
                'orders.order_type',
                'orders.total_amount',
                'orders.customer_name',
                'orders.created_at',
                'orders.updated_at',
            ])
            ->with([
                'items' => fn ($query) => $query->select(['id', 'order_id', 'product_id', 'quantity', 'notes']),
                'items.product' => fn ($query) => $query->withTrashed()->select(['id', 'name', 'deleted_at']),
            ]);
    }

    private function queueOrders(string $status): Builder
    {
        $query = $this->orderDetails()->where('status', $status)
            ->whereIn('id', DB::table('order_read_models')->select('order_id')->where('status', $status));

        if ($status === 'awaiting_verification') {
            $query->whereNotNull('device_id');
        }

        return $query->orderBy($status === 'ready' ? 'updated_at' : 'created_at')->orderBy('id');
    }

    private function canAct(?Order $order, string $action): bool
    {
        if (! $order) {
            return false;
        }

        return match ($action) {
            'serve' => $order->status === 'ready',
            'reject' => $order->device_id !== null && $order->status === 'awaiting_verification',
            'verify' => $order->device_id !== null && $order->status === 'awaiting_verification'
                && DB::table('stock_reservations')->where('order_id', $order->id)->where('status', 'reserved')->exists(),
            default => false,
        };
    }

    public function openConfirmation(int $orderId, string $action): void
    {
        $this->authorizeWaiter();
        abort_unless(in_array($action, ['verify', 'reject', 'serve'], true), 422);
        $this->resetValidation('confirmation');
        $this->reset('showConfirmation', 'confirmationOrderId', 'confirmationAction', 'confirmationOrderNumber', 'confirmationFailed', 'confirmationError');
        $this->message = '';
        $order = $this->queueOrders($action === 'serve' ? 'ready' : 'awaiting_verification')->find($orderId);

        if (! $order) {
            $this->message = 'Pesanan tidak lagi tersedia dalam antrean. Daftar pesanan telah diperbarui.';
            $this->dispatch('waiter-confirmation-closed');

            return;
        }

        $this->confirmationOrderId = $order->id;
        $this->confirmationOrderNumber = $order->order_number;
        $this->confirmationAction = $action;
        $this->showConfirmation = true;
        $this->dispatch('waiter-confirmation-opened');
    }

    public function closeConfirmation(): void
    {
        $this->authorizeWaiter();
        $this->reset('showConfirmation', 'confirmationOrderId', 'confirmationAction', 'confirmationOrderNumber', 'confirmationFailed', 'confirmationError');
        $this->resetValidation('confirmation');
        $this->dispatch('waiter-confirmation-closed');
    }

    public function serve(int $orderId, TransitionOrder $orders): void
    {
        $this->transitionOrder($orderId, 'serve', $orders);
    }

    public function verify(int $orderId, TransitionOrder $orders): void
    {
        $this->transitionOrder($orderId, 'verify', $orders);
    }

    public function reject(int $orderId, TransitionOrder $orders): void
    {
        $this->transitionOrder($orderId, 'reject', $orders);
    }

    private function transitionOrder(int $orderId, string $action, TransitionOrder $orders): void
    {
        $this->authorizeWaiter();
        abort_unless($this->showConfirmation && $this->confirmationOrderId === $orderId && $this->confirmationAction === $action, 403);
        $this->resetValidation('confirmation');

        try {
            $order = $this->orderDetails()->findOrFail($orderId);
            if ($this->confirmationFailed || ! $this->canAct($order, $action)) {
                throw ValidationException::withMessages(['confirmation' => 'Status pesanan berubah atau tindakan ini belum tersedia. Tutup dialog untuk melihat daftar terbaru.']);
            }

            $order = $orders->{$action === 'serve' ? 'complete' : $action}($orderId);
            $messageKey = match ($action) {
                'verify' => 'verified',
                'reject' => 'rejected',
                default => $order->status === 'completed' ? 'completed' : 'served',
            };
            $this->message = $order->order_number.' — '.__('orders.messages.'.$messageKey);
            $this->closeConfirmation();
        } catch (ValidationException $exception) {
            $this->confirmationFailed = true;
            $this->confirmationError = collect($exception->errors())->flatten()->first();
            $this->addError('confirmation', $this->confirmationError);
            $this->dispatch('waiter-confirmation-invalid');
        } catch (ModelNotFoundException) {
            $this->confirmationFailed = true;
            $this->confirmationError = 'Pesanan tidak ditemukan. Tutup dialog untuk melihat daftar terbaru.';
            $this->addError('confirmation', $this->confirmationError);
            $this->dispatch('waiter-confirmation-invalid');
        }
    }

    public function with(): array
    {
        $this->authorizeWaiter();
        if ($this->confirmationError !== '') {
            $this->addError('confirmation', $this->confirmationError);
        }
        $search = trim(mb_substr($this->search, 0, 255));
        if ($search === '') {
            $allOrders = $this->orderDetails()
                ->join('order_read_models', function ($join): void {
                    $join->on('order_read_models.order_id', '=', 'orders.id')
                        ->on('order_read_models.status', '=', 'orders.status');
                })
                ->whereIn('orders.status', ['ready', 'awaiting_verification'])
                ->where(fn (Builder $query) => $query->where('orders.status', 'ready')->orWhereNotNull('orders.device_id'))
                ->get();

            $readyOrders = $allOrders
                ->where('status', 'ready')
                ->sort(static fn (Order $a, Order $b): int => ($a->updated_at?->getTimestamp() ?? 0) <=> ($b->updated_at?->getTimestamp() ?? 0) ?: $a->id <=> $b->id)
                ->values();

            $verificationOrders = $allOrders
                ->where('status', 'awaiting_verification')
                ->sort(static fn (Order $a, Order $b): int => ($a->created_at?->getTimestamp() ?? 0) <=> ($b->created_at?->getTimestamp() ?? 0) ?: $a->id <=> $b->id)
                ->values();

            $lanes = [
                'ready' => ['title' => 'Siap disajikan', 'count' => $readyOrders->count(), 'orders' => $readyOrders],
                'awaiting_verification' => ['title' => 'Menunggu verifikasi', 'count' => $verificationOrders->count(), 'orders' => $verificationOrders],
            ];
        } else {
            $lanes = [];
            $pattern = '%'.addcslashes($search, '\\%_').'%';
            foreach (['ready' => 'Siap disajikan', 'awaiting_verification' => 'Menunggu verifikasi'] as $status => $title) {
                $query = $this->queueOrders($status);
                $count = (clone $query)->count();
                $orders = $query->where(fn ($query) => $query->where('table_number', 'like', $pattern)
                    ->orWhere('customer_name', 'like', $pattern)->orWhere('order_number', 'like', $pattern))->get();
                $lanes[$status] = ['title' => $title, 'count' => $count, 'orders' => $orders];
            }
        }

        $confirmationOrder = null;
        if ($this->confirmationOrderId !== null) {
            $confirmationOrder = $lanes['ready']['orders']->firstWhere('id', $this->confirmationOrderId)
                ?? $lanes['awaiting_verification']['orders']->firstWhere('id', $this->confirmationOrderId)
                ?? $this->orderDetails()->find($this->confirmationOrderId);
        }

        return [
            'lanes' => $lanes,
            'hasSearch' => $search !== '',
            'activeCount' => array_sum(array_column($lanes, 'count')),
            'confirmationOrder' => $confirmationOrder,
            'confirmationEligible' => ! $this->confirmationFailed && $this->canAct($confirmationOrder, $this->confirmationAction),
        ];
    }
};
?>

<div class="min-h-screen bg-pos-canvas text-pos-ink" x-data="waiterWorkspace(@js($queue), @js($search))" data-waiter-page>
    @php
        $waiterClientPayload = [
            'counts' => [
                'ready' => $lanes['ready']['count'],
                'awaiting_verification' => $lanes['awaiting_verification']['count'],
            ],
            'lanes' => collect($lanes)->map(fn (array $lane) => $lane['orders']->map(fn (Order $order): array => [
                'id' => $order->id,
                'fields' => [
                    mb_strtolower((string) ($order->table_number ?? '')),
                    mb_strtolower((string) ($order->customer_name ?? '')),
                    mb_strtolower((string) $order->order_number),
                ],
            ])->values()->all())->all(),
        ];
    @endphp
    <script type="application/json" x-ref="waiterPayload" data-payload-hash="{{ md5(json_encode($waiterClientPayload)) }}">@json($waiterClientPayload)</script>
    <x-pos-nav :show-navigation="false" />
    <main class="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6">
        <div class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:label for="waiter-search" class="text-xs! sm:text-sm!">Cari pesanan</flux:label>
                <p class="inline-block rounded-full border border-pos-border bg-pos-soft px-2.5 py-0.5 text-xs font-semibold tabular-nums sm:px-3 sm:py-1 sm:text-sm" data-test="waiter-active-count">{{ $activeCount }} pesanan aktif</p>
            </div>
            <div class="flex flex-wrap items-end gap-3">
                <div class="min-w-0 flex-1"><flux:input id="waiter-search" x-model="clientSearch" placeholder="Meja, nama pelanggan, atau nomor pesanan" maxlength="255" class:input="min-h-11 text-xs! sm:text-sm!" /></div>
                <div @if(! $hasSearch) x-cloak @endif x-show="ready ? hasActiveSearch : {{ $hasSearch ? 'true' : 'false' }}">
                    <flux:button type="button" x-on:click="clearSearch()" data-waiter-clear class="min-h-11 text-xs! sm:text-sm!">Hapus pencarian</flux:button>
                </div>
            </div>
        </div>
        <div role="status" aria-live="polite" aria-atomic="true" class="text-xs font-medium text-pos-link sm:text-sm">{{ $message }}</div>
        <p wire:loading.delay wire:target="refreshOrders" role="status" class="text-xs text-pos-muted sm:text-sm">Memuat antrean…</p>
        <div class="grid grid-cols-2 gap-2 lg:hidden" role="group" aria-label="Pilih antrean" data-waiter-queues>
            @foreach($lanes as $status => $lane)
                <button
                    type="button"
                    wire:key="waiter-queue-{{ $status }}"
                    x-on:click="selectQueue('{{ $status }}')"
                    aria-pressed="{{ $queue === $status ? 'true' : 'false' }}"
                    x-bind:aria-pressed="(ready ? activeQueue : '{{ $queue }}') === '{{ $status }}' ? 'true' : 'false'"
                    aria-controls="waiter-lane-{{ $status }}"
                    data-waiter-queue="{{ $status }}"
                    class="min-h-12 min-w-0 rounded-xl border px-2.5 py-2.5 text-xs font-semibold sm:px-3 sm:py-3 sm:text-sm {{ $queue === $status ? 'border-pos-action bg-pos-action text-pos-action-foreground' : 'border-pos-border bg-pos-surface hover:bg-pos-soft' }}"
                    x-bind:class="(ready ? activeQueue : '{{ $queue }}') === '{{ $status }}' ? 'border-pos-action bg-pos-action text-pos-action-foreground' : 'border-pos-border bg-pos-surface hover:bg-pos-soft'"
                >
                    {{ $lane['title'] }} <span class="ml-1 tabular-nums">({{ $lane['count'] }})</span>
                </button>
            @endforeach
        </div>
        <div class="grid gap-6 lg:grid-cols-2" wire:loading.attr="aria-busy" wire:target="refreshOrders">
            @foreach($lanes as $status => $lane)
                <section
                    id="waiter-lane-{{ $status }}"
                    wire:key="waiter-lane-{{ $status }}"
                    aria-labelledby="waiter-heading-{{ $status }}"
                    class="min-w-0 {{ $queue === $status ? 'block' : 'hidden' }} lg:block"
                    x-bind:class="(ready ? activeQueue : '{{ $queue }}') === '{{ $status }}' ? 'block' : 'hidden'"
                >
                    <div class="mb-4 {{ $hasSearch ? 'flex' : 'hidden lg:flex' }} flex-wrap items-center justify-between gap-2 rounded-xl border border-pos-border bg-pos-soft p-4" data-waiter-lane-header="{{ $status }}" x-bind:class="(ready ? hasActiveSearch : {{ $hasSearch ? 'true' : 'false' }}) ? 'flex' : 'hidden lg:flex'">
                        <h2 id="waiter-heading-{{ $status }}" tabindex="-1" class="text-base font-bold sm:text-lg">{{ $lane['title'] }}</h2>
                        <p class="text-xs tabular-nums sm:text-sm" x-text="ready ? laneSummaryText('{{ $status }}', {{ $lane['count'] }}) : @js(($hasSearch ? $lane['orders']->count().' dari '.$lane['count'] : $lane['count']).' pesanan')">{{ $hasSearch ? $lane['orders']->count().' dari '.$lane['count'] : $lane['count'] }} pesanan</p>
                    </div>
                    <div class="space-y-4">
                        @foreach($lane['orders'] as $order)
                            <x-waiter-order-card :order="$order" :lane="$status" x-show="!ready || matchesOrder('{{ $status }}', {{ $order->id }})" />
                        @endforeach

                        @if($lane['orders']->isEmpty())
                            <div class="space-y-3 rounded-xl border border-dashed border-pos-border-strong bg-pos-surface p-4 text-xs text-pos-muted sm:p-5 sm:text-sm">
                                @if($lane['count'] > 0 && $hasSearch)
                                    <p>Pesanan tidak ditemukan dalam antrean ini. Coba meja, nama, atau nomor pesanan lain.</p>
                                    <flux:button type="button" x-on:click="clearSearch()" data-waiter-clear class="min-h-11 text-xs! sm:text-sm!">Hapus pencarian</flux:button>
                                @else
                                    <p>{{ $status === 'ready' ? 'Belum ada pesanan yang siap disajikan.' : 'Tidak ada pesanan pelanggan yang perlu diverifikasi.' }}</p>
                                @endif
                            </div>
                        @else
                            <div x-cloak x-show="ready && hasActiveSearch && laneMatchCount('{{ $status }}') === 0" class="space-y-3 rounded-xl border border-dashed border-pos-border-strong bg-pos-surface p-4 text-xs text-pos-muted sm:p-5 sm:text-sm">
                                <p>Pesanan tidak ditemukan dalam antrean ini. Coba meja, nama, atau nomor pesanan lain.</p>
                                <flux:button type="button" x-on:click="clearSearch()" data-waiter-clear class="min-h-11 text-xs! sm:text-sm!">Hapus pencarian</flux:button>
                            </div>
                        @endif
                    </div>
                </section>
            @endforeach
        </div>
    </main>
    <flux:modal name="waiter-confirmation" wire:model.self="showConfirmation" :dismissible="false" :closable="false" data-waiter-confirmation class="max-h-[calc(100dvh-2rem)] w-[calc(100vw-2rem)] max-w-lg overflow-hidden rounded-2xl border border-pos-border bg-pos-surface! p-0! text-pos-ink">
        <form wire:submit="{{ $confirmationAction ?: 'verify' }}({{ $confirmationOrderId ?? 0 }})" class="flex max-h-[calc(100dvh-2rem)] flex-col" data-waiter-confirmation-form>
            <div class="shrink-0 border-b border-pos-border p-5">
                <h2 id="waiter-confirmation-heading" tabindex="-1" class="text-lg font-bold sm:text-xl">{{ match ($confirmationAction) { 'reject' => 'Tolak pesanan?', 'serve' => 'Tandai sudah disajikan?', default => 'Verifikasi pesanan?' } }}</h2>
                <p id="waiter-confirmation-description" class="mt-2 break-all text-xs text-pos-muted sm:text-sm">{{ $confirmationOrderNumber }}</p>
            </div>
            <div class="min-h-0 space-y-4 overflow-y-auto overscroll-contain p-5">
                @error('confirmation')<p role="alert" tabindex="-1" data-waiter-confirmation-error class="rounded-xl border border-pos-danger-border bg-pos-danger-soft p-3 text-xs text-pos-danger sm:text-sm">{{ $message }}</p>@enderror
                @if($confirmationOrder)
                    <x-waiter-order-card :order="$confirmationOrder" :lane="$confirmationAction === 'serve' ? 'ready' : 'awaiting_verification'" :show-actions="false" />
                    <p class="text-xs leading-relaxed sm:text-sm">{{ match ($confirmationAction) { 'reject' => 'Pesanan akan ditolak. Stok yang dicadangkan akan segera dikembalikan.', 'serve' => 'Pastikan semua item sudah disajikan atau diserahkan. Pembayaran tunai selanjutnya dicatat oleh kasir.', default => 'Pastikan meja dan semua item sesuai permintaan pelanggan. Pemakaian stok akan diproses sebelum pesanan diterima dapur.' } }}</p>
                @endif
                @if(! $confirmationEligible && $confirmationError === '')<p role="status" tabindex="-1" data-waiter-confirmation-unavailable class="rounded-xl bg-pos-soft p-3 text-xs sm:text-sm">{{ $confirmationOrder ? 'Status pesanan berubah atau tindakan ini belum tersedia. Tutup dialog untuk melihat daftar terbaru.' : 'Pesanan tidak ditemukan. Tutup dialog untuk melihat daftar terbaru.' }}</p>@endif
            </div>
            <div class="flex shrink-0 flex-wrap justify-end gap-3 border-t border-pos-border p-5">
                <flux:button type="button" wire:click="closeConfirmation" wire:loading.attr="disabled" wire:target="verify,reject,serve" class="min-h-11 text-xs! sm:text-sm!">Kembali</flux:button>
                <flux:button type="submit" :variant="$confirmationAction === 'reject' ? 'danger' : 'primary'" :disabled="! $confirmationEligible" wire:loading.attr="disabled" wire:target="verify,reject,serve" wire:key="waiter-confirm-{{ $confirmationOrderId }}-{{ $confirmationAction }}-{{ $confirmationEligible ? 'ready' : 'blocked' }}" class="min-h-11 whitespace-normal text-xs! sm:text-sm!">
                    <span wire:loading.remove wire:target="verify,reject,serve">{{ match ($confirmationAction) { 'reject' => 'Ya, tolak', 'serve' => 'Ya, sudah disajikan', default => 'Ya, verifikasi' } }}</span>
                    <span wire:loading wire:target="verify,reject,serve">{{ match ($confirmationAction) { 'reject' => 'Menolak…', 'serve' => 'Mencatat penyajian…', default => 'Memverifikasi…' } }}</span>
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
