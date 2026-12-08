@props(['productId', 'name', 'quantity', 'limit', 'context' => 'menu'])

<div class="flex items-center justify-between gap-1" role="group" aria-label="Jumlah {{ $name }}">
    <button type="button" x-on:click="decrement({{ $productId }})" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" class="inline-flex h-10 min-h-11 w-10 min-w-11 items-center justify-center rounded-lg border border-pos-border bg-pos-surface text-pos-ink shadow-xs transition hover:bg-pos-soft disabled:pointer-events-none disabled:opacity-75" aria-label="Kurangi {{ $name }}">
        <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M4 10a.75.75 0 0 1 .75-.75h10.5a.75.75 0 0 1 0 1.5H4.75A.75.75 0 0 1 4 10Z" clip-rule="evenodd" />
        </svg>
    </button>
    <span class="min-w-5 text-center text-sm font-semibold tabular-nums" aria-live="polite" x-text="ready ? qty({{ $productId }}) : '{{ $quantity }}'">{{ $quantity }}</span>
    <button type="button" x-on:click="increment({{ $productId }})" wire:loading.attr="disabled" wire:target="checkSubmission,viewPreviousSubmission,startNewSubmission,submit" @disabled($quantity >= $limit) x-bind:disabled="ready ? qty({{ $productId }}) >= productLimit({{ $productId }}, {{ $limit }}) : {{ $quantity >= $limit ? 'true' : 'false' }}" wire:key="quantity-add-{{ $context }}-{{ $productId }}-{{ $quantity >= $limit ? 'blocked' : 'ready' }}" class="inline-flex h-10 min-h-11 w-10 min-w-11 items-center justify-center rounded-lg border border-pos-border bg-pos-surface text-pos-ink shadow-xs transition hover:bg-pos-soft disabled:pointer-events-none disabled:opacity-75" aria-label="Tambah {{ $name }}">
        <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z" />
        </svg>
    </button>
</div>
