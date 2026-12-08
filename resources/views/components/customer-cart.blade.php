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
                            <x-customer-product-image :path="$row['image_path']" :url="$row['image_url']" :show-label="false" wire:key="customer-image-cart-{{ $context }}-{{ $row['key'] }}-{{ md5((string) ($row['image_path'])) }}" class="size-14 rounded-xl" />
                            <div class="min-w-0 flex-1">
                                <h3 class="break-words text-sm font-semibold">{{ $row['name'] }}</h3>
                                <p class="mt-1 break-words text-xs text-pos-muted">{{ config('pos.currency') }} {{ number_format($row['price'] / 100, 0) }} / produk</p>
                            </div>
                        </div>
                        @if($row['invalid'])
                            <p class="mt-2 text-xs leading-relaxed text-pos-danger" role="status">{{ $row['limit'] === 0 ? 'Produk ini tidak tersedia. Hapus dari keranjang.' : 'Jumlah tidak valid atau melebihi ketersediaan. Tersedia: '.$row['limit'].'. Kurangi atau hapus pilihan ini.' }}</p>
                        @endif
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                            @if($row['has_product'] && $row['quantity'] > 0)
                                <x-customer-quantity :product-id="$row['product_id']" :name="$row['name']" :quantity="$row['quantity']" :limit="$row['limit']" :context="$context" />
                            @endif
                            <p class="break-words text-sm font-semibold text-pos-link">{{ config('pos.currency') }} {{ number_format($row['subtotal'] / 100, 0) }}</p>
                            <button type="button" x-on:click="remove(@js($row['key']))" wire:loading.attr="disabled" wire:target="submit,checkSubmission,viewPreviousSubmission,startNewSubmission" class="inline-flex h-8 min-h-11 items-center justify-center rounded-md bg-transparent px-3 text-sm font-medium text-pos-danger transition hover:bg-pos-danger-soft disabled:pointer-events-none disabled:opacity-75" aria-label="Hapus {{ $row['name'] }} dari keranjang">Hapus</button>
                        </div>
                        @if(! $row['invalid'] && $row['has_product'] && $row['quantity'] > 0)
                            <x-customer-quantity-limit :product-id="$row['product_id']" :quantity="$row['quantity']" :limit="$row['limit']" class="mt-2" />
                        @endif
                    </div>
                @empty
                    <p class="rounded-xl bg-pos-soft p-4 text-sm leading-relaxed text-pos-muted">Keranjang masih kosong. Tambahkan menu favorit Anda.</p>
                @endforelse
            </div>

            <div wire:ignore x-cloak x-show="ready" class="space-y-4">
                <template x-for="row in cartRows" :key="row.key">
                    <div class="border-b border-pos-border pb-4">
                        <div class="flex items-start gap-3">
                            <div class="relative size-14 shrink-0 overflow-hidden rounded-xl bg-pos-soft" x-data="{ broken: false }" x-effect="row.imageUrl; broken = false">
                                <div class="absolute inset-0 flex flex-col items-center justify-center gap-1 text-pos-muted" x-show="!row.imageUrl || broken" data-customer-image-fallback>
                                    <svg class="size-8 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                                    </svg>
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
                                    <button type="button" x-on:click="decrement(row.productId)" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" class="inline-flex h-10 min-h-11 w-10 min-w-11 items-center justify-center rounded-lg border border-pos-border bg-pos-surface text-pos-ink shadow-xs transition hover:bg-pos-soft disabled:pointer-events-none disabled:opacity-75" x-bind:aria-label="'Kurangi ' + row.name">
                                        <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path fill-rule="evenodd" d="M4 10a.75.75 0 0 1 .75-.75h10.5a.75.75 0 0 1 0 1.5H4.75A.75.75 0 0 1 4 10Z" clip-rule="evenodd" />
                                        </svg>
                                    </button>
                                    <span class="min-w-5 text-center text-sm font-semibold tabular-nums" aria-live="polite" x-text="row.quantity"></span>
                                    <button type="button" x-on:click="increment(row.productId)" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" x-bind:disabled="row.quantity >= row.limit" class="inline-flex h-10 min-h-11 w-10 min-w-11 items-center justify-center rounded-lg border border-pos-border bg-pos-surface text-pos-ink shadow-xs transition hover:bg-pos-soft disabled:pointer-events-none disabled:opacity-75" x-bind:aria-label="'Tambah ' + row.name">
                                        <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z" />
                                        </svg>
                                    </button>
                                </div>
                            </template>
                            <p class="break-words text-sm font-semibold text-pos-link" x-text="row.subtotalText"></p>
                            <button type="button" x-on:click="remove(row.key)" wire:loading.attr="disabled" wire:target="submit,checkSubmission,viewPreviousSubmission,startNewSubmission" class="inline-flex h-8 min-h-11 items-center justify-center rounded-md bg-transparent px-3 text-sm font-medium text-pos-danger transition hover:bg-pos-danger-soft disabled:pointer-events-none disabled:opacity-75" x-bind:aria-label="'Hapus ' + row.name + ' dari keranjang'">Hapus</button>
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
