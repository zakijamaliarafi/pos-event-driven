import './echo';
import './customer-order-ui';

const subscribedOrders = new Set();
let refreshTimer = null;

function scheduleCustomerOrderRefresh() {
    if (refreshTimer !== null) {
        clearTimeout(refreshTimer);
    }

    refreshTimer = setTimeout(() => {
        refreshTimer = null;
        window.Livewire?.dispatch('customer-order-view-changed');
    }, 100);
}

function handleCustomerOrderChange(orderId, payload) {
    const status = payload?.status;
    if (status) {
        const card = document.querySelector(`[data-test="tracked-order-${orderId}"]`);
        if (card && card.dataset.orderStatus === status) {
            return;
        }
    }

    scheduleCustomerOrderRefresh();
}

function subscribeToOrder(orderId) {
    const id = Number(orderId);

    if (!Number.isSafeInteger(id) || id < 1 || subscribedOrders.has(id)) {
        return;
    }

    subscribedOrders.add(id);
    window.Echo.private(`customer.order.${id}`)
        .listen('.order.changed', (payload) => handleCustomerOrderChange(id, payload));
}

function subscribeToVisibleOrders() {
    document.querySelectorAll('[data-pos-order-id]').forEach((element) => {
        subscribeToOrder(element.dataset.posOrderId);
    });
}

document.addEventListener('livewire:init', subscribeToVisibleOrders);
document.addEventListener('livewire:navigated', subscribeToVisibleOrders);
window.addEventListener('customer-order-submitted', (event) => subscribeToOrder(event.detail.orderId));
