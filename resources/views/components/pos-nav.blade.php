@props(['customerToolbar' => false, 'showNavigation' => true, 'compactBottom' => false])
@php
    $pageUrl = \Livewire\Livewire::originalUrl();
    $isCustomerPage = parse_url($pageUrl, PHP_URL_PATH) === parse_url(route('customer.order'), PHP_URL_PATH);
    $headerClasses = match (true) {
        $compactBottom => 'sticky bottom-3 z-30 mb-3 mr-4 w-fit max-w-[calc(100%-2rem)] self-end rounded-2xl border border-pos-border bg-pos-surface shadow-md sm:mr-6',
        $customerToolbar => 'sticky top-0 z-30 border-b border-pos-border bg-pos-surface',
        default => 'border-b border-pos-border bg-pos-surface',
    };
    $containerClasses = match (true) {
        $compactBottom => 'flex flex-wrap items-center gap-2.5 px-3 py-1.5',
        $customerToolbar => 'mx-auto flex max-w-7xl flex-wrap items-center gap-3 px-4 py-3 sm:px-6',
        default => 'mx-auto flex max-w-7xl flex-wrap items-center gap-5 px-5 py-4',
    };
    $dropdownPosition = $compactBottom ? 'top' : 'bottom';
    $buttonSize = $compactBottom ? 'sm' : 'base';
@endphp
<header @if($showNavigation) x-data="{ navigationOpen: false }" x-on:keydown.escape="if (navigationOpen) { navigationOpen = false; $refs.navigationToggle.focus() }" @endif class="{{ $headerClasses }}">
    <div class="{{ $containerClasses }}">
        <a href="{{ route('home') }}" aria-label="POS" class="flex shrink-0 items-center gap-3 text-lg font-bold text-pos-ink">
            <img src="{{ asset('oemah-tahu-mark.svg') }}" class="{{ $compactBottom ? 'h-8 w-8' : 'h-10 w-10' }} shrink-0" alt="">
            @if($isCustomerPage)
                <span class="leading-tight">Oemah Tahu<br class="sm:hidden"> Purwokerto</span>
            @endif
        </a>
        {{ $brandMeta ?? '' }}
        @if($showNavigation)
            @auth
            <nav id="pos-navigation" x-cloak x-bind:class="navigationOpen ? 'flex' : 'hidden'" class="order-3 w-full min-w-0 flex-col items-stretch gap-2 border-t border-pos-border pt-3 text-sm font-medium text-pos-muted *:inline-flex *:min-h-11 *:shrink-0 *:items-center lg:order-none lg:flex lg:w-auto lg:flex-1 lg:flex-row lg:items-center lg:gap-4 lg:border-0 lg:pt-0" aria-label="Navigasi utama">
                    @if(auth()->user()->hasRole('cashier')) <a class="hover:text-pos-link" href="{{ route('cashier.payments') }}">Kasir</a> @endif
                    @if(auth()->user()->hasRole('manager'))
                        @foreach(['dashboard.revenue' => 'Dasbor', 'menu.ingredient' => 'Bahan', 'menu.recipes' => 'Resep', 'menu.category' => 'Kategori', 'menu.menu' => 'Produk', 'menu.discount' => 'Diskon'] as $route => $label)
                            <a href="{{ route($route) }}" @if($pageUrl === route($route)) aria-current="page" @endif class="rounded-lg px-3 py-2 {{ $pageUrl === route($route) ? 'bg-pos-action font-semibold text-pos-action-foreground' : 'hover:bg-pos-soft hover:text-pos-link' }}">{{ $label }}</a>
                        @endforeach
                    @endif
                    @if(auth()->user()->hasRole('kitchen')) <a class="hover:text-pos-link" href="{{ route('kitchen.view') }}">Dapur</a> @endif
                    @if(auth()->user()->hasRole('waiter')) <a class="hover:text-pos-link" href="{{ route('waiter.view') }}">Pramusaji</a> @endif
            </nav>
            @endauth
        @endif
        <div class="ml-auto flex shrink-0 items-center {{ $compactBottom ? 'gap-1.5' : 'gap-2' }}">
            <flux:button x-data x-on:click="$flux.dark = ! $flux.dark" square :size="$buttonSize" aria-label="Tampilan" x-bind:aria-label="$flux.dark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap'" class="border-pos-border-strong bg-pos-surface text-pos-ink hover:bg-pos-soft {{ $customerToolbar ? 'min-h-11 min-w-11' : '' }}" data-test="theme-toggle">
                <flux:icon.moon class="{{ $compactBottom ? 'size-4' : 'size-5' }} dark:hidden" />
                <flux:icon.sun class="hidden {{ $compactBottom ? 'size-4' : 'size-5' }} dark:block" />
            </flux:button>
            @auth
                @if(auth()->user()->hasRole('manager'))<span data-manager-inventory hidden></span>@endif
                <livewire:notification-bell :dropdown-position="$dropdownPosition" :compact="$compactBottom" />
                <flux:dropdown :position="$dropdownPosition" align="end">
                    <flux:button icon="user" square :size="$buttonSize" :icon:class="$compactBottom ? 'size-4' : ''" aria-label="Menu pengguna" class="border-pos-border-strong bg-pos-surface text-pos-ink hover:bg-pos-soft" data-test="user-menu-toggle" />
                    <flux:menu class="max-w-[calc(100vw-2rem)] border-pos-border bg-pos-surface text-pos-ink">
                        <flux:menu.heading class="break-words text-pos-ink">{{ auth()->user()->name }}</flux:menu.heading>
                        <flux:menu.separator />
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full" data-test="logout-button">Keluar</flux:menu.item>
                        </form>
                    </flux:menu>
                </flux:dropdown>
                @if($showNavigation)
                    <button type="button" x-ref="navigationToggle" x-on:click="navigationOpen = ! navigationOpen" x-bind:aria-expanded="navigationOpen" aria-expanded="false" aria-controls="pos-navigation" aria-label="Buka atau tutup navigasi" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-pos-border-strong bg-pos-surface text-pos-ink shadow-sm hover:bg-pos-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-link lg:hidden">
                        <flux:icon.bars-3 x-show="! navigationOpen" class="size-5" />
                        <flux:icon.x-mark x-cloak x-show="navigationOpen" class="size-5" />
                    </button>
                @endif
            @endauth
        </div>
        @if($customerToolbar)
            <div class="order-4 flex w-full min-w-0 flex-wrap items-center justify-between gap-3">
                {{ $customerContext ?? '' }}
                <div class="flex min-w-0 flex-wrap items-center gap-2">{{ $customerActions ?? '' }}</div>
            </div>
        @endif
    </div>
</header>
