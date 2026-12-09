import './echo';

function debounceDispatch(eventName, delay = 300, maxWait = 600) {
    let timer = null;
    let firstQueuedAt = null;

    const flush = () => {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
        firstQueuedAt = null;
        window.Livewire?.dispatch(eventName);
    };

    return () => {
        const now = Date.now();
        if (firstQueuedAt === null) {
            firstQueuedAt = now;
        }

        if (timer !== null) {
            clearTimeout(timer);
        }

        const remainingMax = maxWait - (now - firstQueuedAt);
        if (remainingMax <= 0) {
            flush();
            return;
        }

        timer = setTimeout(flush, Math.min(delay, remainingMax));
    };
}

function shouldHandleOrderChange(payload) {
    const status = payload?.status;
    if (!status) {
        return true;
    }

    if (document.querySelector('[data-kitchen-board]')) {
        return ['pending', 'preparing', 'ready', 'awaiting_payment', 'completed'].includes(status);
    }

    if (document.querySelector('[data-waiter-page]')) {
        return ['awaiting_verification', 'verifying', 'ready', 'awaiting_payment', 'completed', 'rejected', 'cancelled'].includes(status);
    }

    const cashierPage = document.querySelector('[data-cashier-page]');
    if (cashierPage) {
        if (cashierPage.dataset.cashierFilter === 'payable') {
            return ['awaiting_verification', 'awaiting_payment', 'completed', 'rejected', 'cancelled'].includes(status);
        }

        return status !== 'awaiting_inventory' && status !== 'verifying';
    }

    if (document.querySelector('[data-manager-inventory]')) {
        return status === 'completed' || status === 'rejected';
    }

    return true;
}

const dispatchOrderViewChanged = debounceDispatch('order-view-changed', 300, 600);
const dispatchInventoryChanged = debounceDispatch('inventory-changed', 500, 1000);

window.Echo.private('staff.orders')
    .listen('.order.changed', (payload) => {
        if (shouldHandleOrderChange(payload)) {
            dispatchOrderViewChanged();
        }
    });

if (document.querySelector('[data-manager-inventory]')) {
    window.Echo.private('manager.inventory').listen('.inventory.changed', dispatchInventoryChanged);
}
