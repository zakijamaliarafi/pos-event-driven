import './echo';

window.Echo.private('staff.orders')
    .listen('.order.changed', () => window.Livewire?.dispatch('order-view-changed'));

if (document.querySelector('[data-manager-inventory]')) {
    window.Echo.private('manager.inventory').listen('.inventory.changed', () => window.Livewire?.dispatch('inventory-changed'));
}
