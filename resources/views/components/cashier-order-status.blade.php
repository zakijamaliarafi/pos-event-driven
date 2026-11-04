@props(['order'])
<div><p class="font-medium text-pos-link">{{ __('orders.status.'.$order->status) }}</p>
@if($order->has_cash_payment && $order->status === 'awaiting_payment')<p class="text-xs text-pos-muted">Pembayaran sedang diproses</p>@elseif($order->status === 'awaiting_payment')<p class="text-xs text-pos-muted">Pembayaran setelah makan</p>@endif</div>
