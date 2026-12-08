let cashierTrigger = null;
let lastSelectedOrderId = null;

const afterCashierRender = (callback) => requestAnimationFrame(() => requestAnimationFrame(callback));

function registerCashierAlpine() {
    if (!window.Alpine) {
        return;
    }

    window.Alpine.data('cashierWorkspace', () => ({
        ready: false,
        selectedId: null,
        ordersById: {},
        zeroMoneyText: 'Rp 0',
        lastHash: '',

        init() {
            this.syncFromPayload(true);
            this.ready = true;

            if (this.$refs.cashierPayload) {
                const observer = new MutationObserver(() => this.syncFromPayload(false));
                observer.observe(this.$refs.cashierPayload, {
                    attributes: true,
                    childList: true,
                    characterData: true,
                    subtree: true,
                });
            }
        },

        syncFromPayload(initial = false) {
            const el = this.$refs.cashierPayload;
            if (!el) {
                return;
            }
            const hash = el.dataset.payloadHash || '';
            if (!initial && hash === this.lastHash) {
                return;
            }
            this.lastHash = hash;

            try {
                const payload = JSON.parse(el.textContent || '{}');
                this.ordersById = payload.orders || {};
                this.zeroMoneyText = payload.zeroMoney || 'Rp 0';

                if (initial) {
                    this.selectedId = payload.serverSelectedId ?? null;
                } else if (payload.serverSelectedId !== null && payload.serverSelectedId !== undefined) {
                    this.selectedId = payload.serverSelectedId;
                } else if (this.selectedId !== null && !(String(this.selectedId) in this.ordersById)) {
                    this.selectedId = null;
                }
            } catch {
                // Ignore transient DOM morph state.
            }
        },

        get selectedOrder() {
            if (this.selectedId === null) {
                return null;
            }
            return this.ordersById[String(this.selectedId)] ?? null;
        },

        isSelected(orderId) {
            return this.selectedOrder !== null && Number(this.selectedOrder.id) === Number(orderId);
        },

        selectOrder(orderId) {
            const order = this.ordersById[String(orderId)] ?? null;
            if (!order) {
                this.selectedId = null;
                return;
            }

            this.selectedId = order.id;
            lastSelectedOrderId = order.id;

            if (!window.matchMedia('(min-width: 1024px)').matches) {
                afterCashierRender(() => {
                    const panel = document.getElementById('cashier-payment-panel');
                    panel?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    document.getElementById('cashier-detail-heading')?.focus({ preventScroll: true });
                });
            }
        },

        clearSelection() {
            const previousId = this.selectedId ?? lastSelectedOrderId;
            this.selectedId = null;

            afterCashierRender(() => {
                const orderCard = previousId !== null
                    ? document.querySelector(`[data-cashier-order="${previousId}"]`)
                    : null;
                const target = orderCard?.getClientRects().length
                    ? orderCard
                    : document.getElementById('cashier-orders-heading');
                target?.focus();
                lastSelectedOrderId = null;
            });
        },

        get footerHelperText() {
            const order = this.selectedOrder;
            if (!order) {
                return 'Pilih pesanan berstatus siap bayar untuk mencatat pembayaran tunai.';
            }
            if (order.canPay) {
                return 'Pesanan telah disajikan. Pastikan uang tunai diterima sebelum konfirmasi.';
            }
            if (order.hasCashPayment && order.status === 'awaiting_payment') {
                return 'Pembayaran tunai sudah dicatat dan sedang diproses.';
            }
            return 'Tidak ada tindakan kasir saat ini. Pembayaran dibuka setelah pesanan disajikan pramusaji.';
        },
    }));
}

registerCashierAlpine();
document.addEventListener('alpine:init', registerCashierAlpine);

function labelCashierDialogs() {
    const dialog = document.querySelector('[data-cashier-confirmation] dialog');
    dialog?.setAttribute('aria-labelledby', 'cashier-confirmation-heading');
    dialog?.setAttribute('aria-describedby', 'cashier-confirmation-description');
}

document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-cashier-open]');
    if (trigger) {
        cashierTrigger = trigger;
    }
});

document.addEventListener('cashier-order-selected', (event) => {
    lastSelectedOrderId = event.detail?.orderId ?? null;
    if (window.matchMedia('(min-width: 1024px)').matches) {
        return;
    }
    afterCashierRender(() => {
        const panel = document.getElementById('cashier-payment-panel');
        panel?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        document.getElementById('cashier-detail-heading')?.focus({ preventScroll: true });
    });
});

document.addEventListener('cashier-selection-cleared', () => {
    afterCashierRender(() => {
        const orderCard = lastSelectedOrderId !== null
            ? document.querySelector(`[data-cashier-order="${lastSelectedOrderId}"]`)
            : null;
        const target = orderCard?.getClientRects().length
            ? orderCard
            : document.getElementById('cashier-orders-heading');
        target?.focus();
        lastSelectedOrderId = null;
    });
});

document.addEventListener('cashier-confirmation-opened', () => afterCashierRender(() => {
    labelCashierDialogs();
    document.getElementById('cashier-confirmation-heading')?.focus();
}));

document.addEventListener('cashier-confirmation-invalid', () => afterCashierRender(() => {
    document.querySelector('[data-cashier-confirmation-error]')?.focus();
}));

function restoreCashierFocus() {
    afterCashierRender(() => {
        if (document.querySelector('[data-cashier-page] dialog[open]')) {
            return;
        }
        const key = cashierTrigger?.dataset.cashierOpen;
        const trigger = cashierTrigger?.isConnected && cashierTrigger.getClientRects().length
            ? cashierTrigger
            : [...document.querySelectorAll('[data-cashier-open]')].find((element) => element.dataset.cashierOpen === key && element.getClientRects().length);
        (trigger ?? document.getElementById('cashier-orders-heading'))?.focus();
        cashierTrigger = null;
    });
}

document.addEventListener('cashier-dialog-closed', restoreCashierFocus);

document.addEventListener('keydown', (event) => {
    const dialog = document.querySelector('[data-cashier-confirmation] dialog[open]');
    if (!dialog) {
        return;
    }
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopImmediatePropagation();
        if (dialog.querySelector('[data-loading]')) {
            return;
        }
        const component = window.Livewire.find(dialog.closest('[wire\\:id]').getAttribute('wire:id'));
        component.call('closeConfirmation');
        return;
    }
    if (event.key !== 'Tab') {
        return;
    }
    const controls = [...dialog.querySelectorAll('button, input, select, a[href], [tabindex]')]
        .filter((element) => element.tabIndex >= 0 && !element.matches(':disabled') && element.getClientRects().length);
    const first = controls[0];
    const last = controls.at(-1);
    const active = document.activeElement;
    const outside = !dialog.contains(active) || active.id === dialog.getAttribute('aria-labelledby');
    if (first && (event.shiftKey ? active === first || outside : active === last || outside)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
    }
}, true);
