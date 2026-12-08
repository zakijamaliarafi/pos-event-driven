@props(['productId' => null, 'quantity', 'limit'])

@php($reached = $quantity > 0 && $quantity >= $limit && $limit > 0)
@php($notice = $limit >= 100 ? __('orders.messages.max_order_quantity_reached') : __('orders.messages.max_available_quantity_reached', ['limit' => $limit]))

@if($productId !== null)
    <p
        {{ $attributes->class('text-xs leading-snug text-pos-muted') }}
        @if(! $reached) x-cloak @endif
        x-show="ready ? (qty({{ $productId }}) > 0 && qty({{ $productId }}) >= productLimit({{ $productId }}, {{ $limit }}) && productLimit({{ $productId }}, {{ $limit }}) > 0) : {{ $reached ? 'true' : 'false' }}"
        x-text="ready ? limitNotice({{ $productId }}, {{ $limit }}) : @js($reached ? $notice : '')"
        role="status"
        data-test="customer-quantity-limit"
    >@if($reached){{ $notice }}@endif</p>
@elseif($reached)
    <p {{ $attributes->class('text-xs leading-snug text-pos-muted') }} role="status" data-test="customer-quantity-limit">
        {{ $notice }}
    </p>
@endif
