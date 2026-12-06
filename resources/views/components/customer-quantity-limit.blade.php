@props(['quantity', 'limit'])

@if($quantity > 0 && $quantity >= $limit && $limit > 0)
    <p {{ $attributes->class('text-xs leading-snug text-pos-muted') }} role="status" data-test="customer-quantity-limit">
        {{ $limit >= 100 ? __('orders.messages.max_order_quantity_reached') : __('orders.messages.max_available_quantity_reached', ['limit' => $limit]) }}
    </p>
@endif
