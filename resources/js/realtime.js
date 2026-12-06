import './echo';

function debounceDispatch(eventName, delay = 100) {
    let timer = null;

    return () => {
        if (timer !== null) {
            clearTimeout(timer);
        }

        timer = setTimeout(() => {
            timer = null;
            window.Livewire?.dispatch(eventName);
        }, delay);
    };
}

const dispatchOrderViewChanged = debounceDispatch('order-view-changed');
const dispatchInventoryChanged = debounceDispatch('inventory-changed');

window.Echo.private('staff.orders')
    .listen('.order.changed', dispatchOrderViewChanged);

if (document.querySelector('[data-manager-inventory]')) {
    window.Echo.private('manager.inventory').listen('.inventory.changed', dispatchInventoryChanged);
}
