<?php

namespace App\Livewire;

use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class NotificationBell extends Component
{
    #[Locked]
    public string $dropdownPosition = 'bottom';

    #[Locked]
    public bool $compact = false;

    #[On('order-view-changed')]
    #[On('inventory-changed')]
    public function refreshNotifications(): void
    {
        abort_unless(Auth::check(), 403);
    }

    public function markRead(string $notificationId): void
    {
        abort_unless(Auth::check(), 403);
        $notification = Auth::user()->notifications()->select(['id', 'read_at'])->whereKey($notificationId)->first();
        abort_unless($notification, 404);
        $notification->markAsRead();
    }

    public function render(): View
    {
        abort_unless(Auth::check(), 403);

        $recent = Auth::user()
            ->unreadNotifications()
            ->select(['id', 'data', 'created_at'])
            ->latest()
            ->limit(6)
            ->get();

        $hasMoreThanFive = $recent->count() > 5;

        return view('livewire.notification-bell', [
            'unreadCount' => $hasMoreThanFive ? Auth::user()->unreadNotifications()->count() : $recent->count(),
            'alerts' => $hasMoreThanFive ? $recent->take(5) : $recent,
        ]);
    }
}
