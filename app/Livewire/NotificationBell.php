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
        $notification = Auth::user()->notifications()->whereKey($notificationId)->first();
        abort_unless($notification, 404);
        $notification->markAsRead();
    }

    public function render(): View
    {
        abort_unless(Auth::check(), 403);

        return view('livewire.notification-bell', [
            'unreadCount' => Auth::user()->unreadNotifications()->count(),
            'alerts' => Auth::user()->unreadNotifications()->latest()->limit(5)->get(),
        ]);
    }
}
