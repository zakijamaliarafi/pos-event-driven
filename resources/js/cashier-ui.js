let cashierTrigger = null;
const afterCashierRender = (callback) => requestAnimationFrame(() => requestAnimationFrame(callback));
function labelCashierDialogs() {
 const dialog = document.querySelector('[data-cashier-confirmation] dialog');
 dialog?.setAttribute('aria-labelledby', 'cashier-confirmation-heading');
 dialog?.setAttribute('aria-describedby', 'cashier-confirmation-description');
}
document.addEventListener('click', (event) => { const trigger = event.target.closest('[data-cashier-open]'); if (trigger) cashierTrigger = trigger; });
document.addEventListener('cashier-confirmation-opened', () => afterCashierRender(() => {
    labelCashierDialogs();
    document.getElementById('cashier-confirmation-heading')?.focus();
}));

document.addEventListener('cashier-confirmation-invalid', () => afterCashierRender(() => {
    document.querySelector('[data-cashier-confirmation-error]')?.focus();
}));

function restoreCashierFocus() {
    afterCashierRender(() => {
        if (document.querySelector('[data-cashier-page] dialog[open]')) return;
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
    if (!dialog) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopImmediatePropagation();
        if (dialog.querySelector('[data-loading]')) return;
        const component = window.Livewire.find(dialog.closest('[wire\\:id]').getAttribute('wire:id'));
        component.call('closeConfirmation');
        return;
    }
    if (event.key !== 'Tab') return;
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
