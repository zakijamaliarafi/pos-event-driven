@props(['path' => null, 'url' => null, 'showLabel' => true])
@php($resolvedUrl = $url ?? ($path ? Storage::disk('public')->url($path) : null))

<div {{ $attributes->class('relative shrink-0 overflow-hidden bg-pos-soft') }} x-data="{ broken: false }" x-init="const image = $el.querySelector('img'); if (image?.complete && image.naturalWidth === 0) broken = true;">
    <div class="absolute inset-0 flex flex-col items-center justify-center gap-1 text-pos-muted" @if($resolvedUrl) x-show="broken" x-cloak @endif data-customer-image-fallback>
        <svg class="size-8 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
        </svg>
        <span class="{{ $showLabel ? 'px-2 text-center text-xs' : 'sr-only' }}">Foto belum tersedia</span>
    </div>
    @if($resolvedUrl)
        <img src="{{ $resolvedUrl }}" alt="" loading="lazy" class="absolute inset-0 h-full w-full object-cover" x-show="!broken" x-on:error="broken = true" x-on:load="broken = false" />
    @endif
</div>
