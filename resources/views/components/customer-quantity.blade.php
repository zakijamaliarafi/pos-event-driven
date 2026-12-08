@props(['productId', 'name', 'quantity', 'limit', 'context' => 'menu'])

<div class="flex items-center justify-between gap-1" role="group" aria-label="Jumlah {{ $name }}">
    <flux:button square type="button" x-on:click="decrement({{ $productId }})" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" class="min-h-11 min-w-11" aria-label="Kurangi {{ $name }}" icon="minus" />
    <span class="min-w-5 text-center text-sm font-semibold tabular-nums" aria-live="polite" x-text="ready ? qty({{ $productId }}) : '{{ $quantity }}'">{{ $quantity }}</span>
    <flux:button square type="button" x-on:click="increment({{ $productId }})" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" :disabled="$quantity >= $limit" x-bind:disabled="ready ? qty({{ $productId }}) >= productLimit({{ $productId }}, {{ $limit }}) : {{ $quantity >= $limit ? 'true' : 'false' }}" wire:key="quantity-add-{{ $context }}-{{ $productId }}-{{ $quantity >= $limit ? 'blocked' : 'ready' }}" class="min-h-11 min-w-11" aria-label="Tambah {{ $name }}" icon="plus" />
</div>
