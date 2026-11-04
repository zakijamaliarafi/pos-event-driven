<section class="rounded-2xl border border-pos-border bg-pos-surface p-4 sm:p-6" aria-labelledby="low-stock-heading" aria-busy="false" wire:loading.attr="aria-busy">
    <div class="flex flex-wrap items-center justify-between gap-3"><h2 id="low-stock-heading" class="text-xl font-bold">Stok bahan rendah ({{ $rows->total() }})</h2><a href="{{ route('menu.ingredient') }}" class="min-h-11 py-3 font-semibold text-pos-link">Kelola bahan</a></div>
    <p class="text-sm text-pos-muted">Stok tersedia dihitung setelah dikurangi cadangan pesanan.</p>
    <p wire:loading.delay role="status" class="text-sm text-pos-muted">Memuat stok bahan…</p>
    <div class="mt-4 grid gap-3 sm:grid-cols-2">
        @forelse($rows as $ingredient)
            @php($available = max(0, \App\Domain\Catalog\ProductAvailability::hundredths($ingredient->current_stock) - \App\Domain\Catalog\ProductAvailability::hundredths($ingredient->reserved_stock)))
            <article wire:key="low-stock-{{ $ingredient->id }}" class="min-w-0 rounded-xl border border-pos-border p-4">
                <h3 class="break-words font-semibold">{{ $ingredient->name }} — {{ $available === 0 ? 'Habis' : 'Rendah' }}</h3>
                <dl class="mt-2 grid grid-cols-2 gap-2 text-sm">
                    @foreach(['Total' => $ingredient->current_stock, 'Dicadangkan' => $ingredient->reserved_stock, 'Tersedia' => $available / 100, 'Batas rendah' => $ingredient->low_stock_threshold] as $label => $quantity)
                        <dt>{{ $label }}</dt><dd class="break-words text-right">{{ number_format((float) $quantity, 2, ',', '.') }} {{ $ingredient->unit }}</dd>
                    @endforeach
                </dl>
            </article>
        @empty
            <p class="py-4 text-pos-muted">Tidak ada bahan dengan stok rendah.</p>
        @endforelse
    </div>
    @if($rows->hasPages())
        <nav class="mt-4 flex flex-wrap gap-3" aria-label="Halaman stok bahan rendah">
            <flux:button class="min-h-11" wire:click="previousPage('stockPage')" wire:loading.attr="disabled" :disabled="$rows->onFirstPage()">Sebelumnya</flux:button>
            <flux:button class="min-h-11" wire:click="nextPage('stockPage')" wire:loading.attr="disabled" :disabled="! $rows->hasMorePages()">Berikutnya</flux:button>
        </nav>
    @endif
</section>
