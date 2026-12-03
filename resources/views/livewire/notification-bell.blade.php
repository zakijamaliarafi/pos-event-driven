<div>
    <flux:dropdown :position="$dropdownPosition" align="end">
        <flux:button square :size="$compact ? 'sm' : 'base'" aria-label="Notifikasi ({{ $unreadCount }})" class="relative border-pos-border-strong bg-pos-surface text-pos-ink" data-test="notifications-toggle">
            <flux:icon.bell variant="mini" :class="$compact ? 'size-4' : ''" />
            @if($unreadCount > 0)
                <span class="absolute -right-1 -top-1 rounded-full bg-blue-600 px-1 text-xs text-white" data-test="notifications-count">{{ $unreadCount }}</span>
            @endif
        </flux:button>
        <div popover class="w-72 max-w-[calc(100vw-2rem)] space-y-3 rounded-xl border border-pos-border bg-pos-surface p-4 text-pos-ink shadow-lg" data-test="notifications-panel">
            @forelse($alerts as $alert)
                <div wire:key="notification-{{ $alert->id }}" class="border-b border-pos-border pb-2 text-xs">
                    <strong class="block text-pos-link">{{ $alert->data['title'] }}</strong>
                    <p>{{ $alert->data['message'] }}</p>
                    @if(isset($alert->data['url']))<a href="{{ $alert->data['url'] }}" class="block min-h-11 py-3 text-pos-link">Kelola bahan</a>@endif
                    <flux:button wire:click="markRead('{{ $alert->id }}')" wire:loading.attr="disabled" class="min-h-11">Tandai dibaca</flux:button>
                </div>
            @empty
                <p class="text-xs text-pos-muted">Belum ada notifikasi baru.</p>
            @endforelse
        </div>
    </flux:dropdown>
</div>
