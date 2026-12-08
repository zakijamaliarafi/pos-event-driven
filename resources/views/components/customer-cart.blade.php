@props(['context', 'rows', 'total', 'blocked', 'recoveryOrder', 'linkedTable'])

<form wire:submit="submit" class="customer-cart-form flex flex-col" data-customer-checkout="{{ $context }}" novalidate>
    <div class="flex shrink-0 items-center justify-between gap-3 border-b border-pos-border p-5">
        <h2 id="{{ $context }}-cart-heading" tabindex="-1" @if($context === 'mobile') autofocus @endif class="text-xl font-bold">Keranjang Anda</h2>
        @if($context === 'mobile')
            <flux:modal.close><flux:button square variant="ghost" icon="x-mark" wire:loading.attr="disabled" wire:target="submit,checkSubmission,viewPreviousSubmission,startNewSubmission" class="min-h-11 min-w-11" aria-label="Tutup keranjang" /></flux:modal.close>
        @endif
    </div>
    <div class="min-h-0 min-w-0 flex-1 overflow-y-auto p-4 sm:p-5" data-customer-cart-scroll>
        <x-order-submission-summary :order="$recoveryOrder" :actions="true" />
        @if($this->submissionNotice)
            <p role="status" class="mb-4 rounded-xl bg-pos-soft p-3 text-sm">{{ $this->submissionNotice }}</p>
        @endif
        <fieldset wire:loading.attr="disabled" wire:target="submit,checkSubmission,viewPreviousSubmission,startNewSubmission" class="min-w-0 space-y-5" data-customer-cart-fields>
            @error('cart')<p x-show="!clearCartError" role="alert" tabindex="-1" data-customer-invalid class="rounded-xl border border-pos-danger-border bg-pos-danger-soft p-3 text-sm text-pos-danger">{{ $message }}</p>@enderror
            <div x-show="!ready" class="space-y-4">
                @forelse($rows as $row)
                    <div wire:key="cart-{{ $context }}-{{ $row['key'] }}" class="border-b border-pos-border pb-4">
                        <div class="flex items-start gap-3">
                            <x-customer-product-image :path="$row['product']?->image_url" :show-label="false" wire:key="customer-image-cart-{{ $context }}-{{ $row['key'] }}-{{ md5((string) ($row['product']?->image_url)) }}" class="size-14 rounded-xl" />
                            <div class="min-w-0 flex-1">
                                <h3 class="break-words text-sm font-semibold">{{ $row['name'] }}</h3>
                                <p class="mt-1 break-words text-xs text-pos-muted">{{ config('pos.currency') }} {{ number_format($row['price'] / 100, 0) }} / produk</p>
                            </div>
                        </div>
                        @if($row['invalid'])
                            <p class="mt-2 text-xs leading-relaxed text-pos-danger" role="status">{{ $row['limit'] === 0 ? 'Produk ini tidak tersedia. Hapus dari keranjang.' : 'Jumlah tidak valid atau melebihi ketersediaan. Tersedia: '.$row['limit'].'. Kurangi atau hapus pilihan ini.' }}</p>
                        @endif
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                            @if($row['product'] && $row['quantity'] > 0)
                                <x-customer-quantity :product-id="$row['product']->id" :name="$row['name']" :quantity="$row['quantity']" :limit="$row['limit']" :context="$context" />
                            @endif
                            <p class="break-words text-sm font-semibold text-pos-link">{{ config('pos.currency') }} {{ number_format($row['subtotal'] / 100, 0) }}</p>
                            <flux:button type="button" variant="ghost" size="sm" x-on:click="remove(@js($row['key']))" wire:loading.attr="disabled" wire:target="submit,checkSubmission,viewPreviousSubmission,startNewSubmission" class="min-h-11 text-pos-danger!" aria-label="Hapus {{ $row['name'] }} dari keranjang">Hapus</flux:button>
                        </div>
                        @if(! $row['invalid'] && $row['product'] && $row['quantity'] > 0)
                            <x-customer-quantity-limit :product-id="$row['product']->id" :quantity="$row['quantity']" :limit="$row['limit']" class="mt-2" />
                        @endif
                    </div>
                @empty
                    <p class="rounded-xl bg-pos-soft p-4 text-sm leading-relaxed text-pos-muted">Keranjang masih kosong. Tambahkan menu favorit Anda.</p>
                @endforelse
            </div>

            <div x-cloak x-show="ready" class="space-y-4">
                <template x-for="row in cartRows" :key="row.key">
                    <div class="border-b border-pos-border pb-4">
                        <div class="flex items-start gap-3">
                            <div class="relative size-14 shrink-0 overflow-hidden rounded-xl bg-pos-soft" x-data="{ broken: false }">
                                <div class="absolute inset-0 flex flex-col items-center justify-center gap-1 text-pos-muted" x-show="!row.imageUrl || broken" data-customer-image-fallback>
                                    <flux:icon.photo class="size-8" />
                                    <span class="sr-only">Foto belum tersedia</span>
                                </div>
                                <template x-if="row.imageUrl">
                                    <img x-bind:src="row.imageUrl" alt="" loading="lazy" class="absolute inset-0 h-full w-full object-cover" x-show="!broken" x-on:error="broken = true" x-on:load="broken = false" />
                                </template>
                            </div>
                            <div class="min-w-0 flex-1">
                                <h3 class="break-words text-sm font-semibold" x-text="row.name"></h3>
                                <p class="mt-1 break-words text-xs text-pos-muted" x-text="row.priceText"></p>
                            </div>
                        </div>
                        <template x-if="row.invalid">
                            <p class="mt-2 text-xs leading-relaxed text-pos-danger" role="status" x-text="invalidRowNotice(row)"></p>
                        </template>
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                            <template x-if="row.hasProduct && row.quantity > 0">
                                <div class="flex items-center justify-between gap-1" role="group" x-bind:aria-label="'Jumlah ' + row.name">
                                    <flux:button square type="button" x-on:click="decrement(row.productId)" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" class="min-h-11 min-w-11" x-bind:aria-label="'Kurangi ' + row.name" icon="minus" />
                                    <span class="min-w-5 text-center text-sm font-semibold tabular-nums" aria-live="polite" x-text="row.quantity"></span>
                                    <flux:button square type="button" x-on:click="increment(row.productId)" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" x-bind:disabled="row.quantity >= row.limit" class="min-h-11 min-w-11" x-bind:aria-label="'Tambah ' + row.name" icon="plus" />
                                </div>
                            </template>
                            <p class="break-words text-sm font-semibold text-pos-link" x-text="row.subtotalText"></p>
                            <flux:button type="button" variant="ghost" size="sm" x-on:click="remove(row.key)" wire:loading.attr="disabled" wire:target="submit,checkSubmission,viewPreviousSubmission,startNewSubmission" class="min-h-11 text-pos-danger!" x-bind:aria-label="'Hapus ' + row.name + ' dari keranjang'">Hapus</flux:button>
                        </div>
                        <template x-if="!row.invalid && row.hasProduct && row.quantity > 0 && row.quantity >= row.limit && row.limit > 0">
                            <p class="mt-2 text-xs leading-snug text-pos-muted" role="status" data-test="customer-quantity-limit" x-text="limitNotice(row.productId, row.limit)"></p>
                        </template>
                    </div>
                </template>
                <p x-show="cartRows.length === 0" class="rounded-xl bg-pos-soft p-4 text-sm leading-relaxed text-pos-muted">Keranjang masih kosong. Tambahkan menu favorit Anda.</p>
            </div>

            <div class="space-y-4">
                @if($linkedTable !== null)
                    <div>
                        <p class="text-sm font-medium">Nomor meja</p>
                        <p class="mt-2 rounded-lg border border-pos-border bg-pos-soft px-3 py-3 text-sm font-semibold">Meja {{ $linkedTable }}</p>
                        <p class="mt-1 text-xs text-pos-muted">Meja mengikuti tautan yang Anda buka. Jika keliru, pindai kode meja yang benar.</p>
                    </div>
                @else
                    <flux:field>
                        <flux:label for="{{ $context }}-table-number">Nomor meja <span class="text-pos-danger">*</span></flux:label>
                        <flux:input id="{{ $context }}-table-number" type="number" min="1" max="2147483647" inputmode="numeric" wire:model="tableNumber" :invalid="$errors->has('table_number')" aria-invalid="{{ $errors->has('table_number') ? 'true' : 'false' }}" aria-describedby="{{ $context }}-table-error" required class="min-h-11" />
                        <flux:error id="{{ $context }}-table-error" name="table_number" />
                    </flux:field>
                @endif
                <flux:field>
                    <flux:label for="{{ $context }}-customer-name">Nama Anda <span class="text-pos-danger">*</span></flux:label>
                    <flux:input id="{{ $context }}-customer-name" type="text" maxlength="100" autocomplete="name" wire:model="customerName" :invalid="$errors->has('customer_name')" aria-invalid="{{ $errors->has('customer_name') ? 'true' : 'false' }}" aria-describedby="{{ $context }}-name-error" required class="min-h-11" />
                    <flux:error id="{{ $context }}-name-error" name="customer_name" />
                </flux:field>
                <flux:field>
                    <flux:label for="{{ $context }}-customer-phone">Nomor telepon <span class="font-normal text-pos-muted">(opsional)</span></flux:label>
                    <flux:input id="{{ $context }}-customer-phone" type="tel" maxlength="20" autocomplete="tel" wire:model="customerPhone" :invalid="$errors->has('customer_phone')" aria-invalid="{{ $errors->has('customer_phone') ? 'true' : 'false' }}" aria-describedby="{{ $context }}-phone-error" class="min-h-11" />
                    <flux:error id="{{ $context }}-phone-error" name="customer_phone" />
                </flux:field>
            </div>
        </fieldset>
    </div>
    <div class="shrink-0 space-y-3 border-t border-pos-border bg-pos-soft p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-2 text-lg font-bold">
            <span>Total</span>
            <span class="break-words text-pos-link" data-test="cart-total-{{ $context }}" x-text="ready ? cartTotalText : @js(config('pos.currency').' '.number_format($total / 100, 0))">{{ config('pos.currency') }} {{ number_format($total / 100, 0) }}</span>
        </div>
        <p class="text-xs leading-relaxed text-pos-muted">Pesanan diverifikasi pramusaji. Bayar tunai di kasir setelah makan.</p>
        <flux:button type="submit" variant="primary" class="min-h-12 w-full" :disabled="$blocked" x-bind:disabled="ready ? cartBlocked : {{ $blocked ? 'true' : 'false' }}" wire:loading.attr="disabled" wire:target="submit,checkSubmission,viewPreviousSubmission,startNewSubmission" wire:key="customer-submit-{{ $context }}-{{ $blocked ? 'blocked' : 'ready' }}">
            <span wire:loading.remove wire:target="submit">Kirim pesanan</span>
            <span wire:loading wire:target="submit">Mengirim pesanan…</span>
        </flux:button>
    </div>
</form>
