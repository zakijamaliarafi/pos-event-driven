<?php

namespace App\Livewire;

use App\Models\InventoryItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class LowStockPanel extends Component
{
    use WithPagination;

    #[On('inventory-changed')]
    public function refreshStock(): void
    {
        abort_unless(Auth::user()?->hasRole('manager'), 403);
        $this->resetPage('stockPage');
    }

    public function render(): View
    {
        abort_unless(Auth::user()?->hasRole('manager'), 403);
        $rows = InventoryItem::query()->whereRaw('current_stock - reserved_stock <= low_stock_threshold')
            ->orderByRaw('CASE WHEN current_stock - reserved_stock <= 0 THEN 0 ELSE 1 END')->orderBy('name')->orderBy('id')
            ->paginate(10, pageName: 'stockPage');

        return view('livewire.low-stock-panel', ['rows' => $rows]);
    }
}
