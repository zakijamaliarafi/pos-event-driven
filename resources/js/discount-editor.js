let discountTrigger = null;

function labelDiscountDialogs() {
    for (const name of ['editor', 'delete']) {
        const dialog = document.querySelector(`[data-discount-${name}] dialog`);
        dialog?.setAttribute('aria-labelledby', `discount-${name}-heading`);
        dialog?.setAttribute('aria-describedby', `discount-${name}-description`);
    }
}

function afterDiscountRender(callback) {
    requestAnimationFrame(() => requestAnimationFrame(callback));
}

function restoreDiscountFocus() {
    afterDiscountRender(() => {
        const triggerKey = discountTrigger?.dataset.discountOpen;
        const trigger = discountTrigger?.isConnected && discountTrigger.getClientRects().length
            ? discountTrigger
            : [...document.querySelectorAll('[data-discount-open]')].find((element) => element.dataset.discountOpen === triggerKey && element.getClientRects().length);
        (trigger ?? document.getElementById('discounts-heading'))?.focus();
        discountTrigger = null;
    });
}

function registerDiscountAlpine() {
    if (!window.Alpine) {
        return;
    }

    window.Alpine.data('discountEditorApp', () => ({
        ready: false,
        products: [],
        days: ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'],
        labels: {
            startDate: 'Tanggal' + ' mulai *',
            endDate: 'Tanggal' + ' selesai *',
            day: 'Hari *',
            chooseDay: 'Pilih' + ' hari...',
            startTime: 'Jam' + ' mulai *',
            endTime: 'Jam' + ' selesai *',
        },
        originalDraft: null,
        showDiscardConfirm: false,
        productSearch: '',
        productCategoryFilter: '',
        lastHash: '',

        init() {
            this.syncFromPayload(true);
            this.ready = true;

            if (this.$refs.discountPayload) {
                const observer = new MutationObserver(() => this.syncFromPayload(false));
                observer.observe(this.$refs.discountPayload, {
                    attributes: true,
                    childList: true,
                    characterData: true,
                    subtree: true,
                });
            }
        },

        syncFromPayload(initial = false) {
            const el = this.$refs.discountPayload;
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
                this.products = payload.products || [];
                this.originalDraft = this.normalizeDraft(payload.originalDraft || {});
                this.showDiscardConfirm = Boolean(payload.showDiscardConfirm);
                this.productSearch = String(this.$wire.discountProductSearch ?? '');
                this.productCategoryFilter = String(this.$wire.discountProductCategoryFilter ?? '');
            } catch {
                // Ignore transient DOM morph state.
            }
        },

        normalizeDraft(raw) {
            const products = Array.isArray(raw.products)
                ? [...new Set(raw.products.map((id) => String(id)))].sort()
                : [];

            return {
                name: String(raw.name ?? ''),
                type: String(raw.type ?? 'percentage'),
                value: String(raw.value ?? '0'),
                schedule: String(raw.schedule ?? 'interval'),
                start_date: String(raw.start_date ?? ''),
                end_date: String(raw.end_date ?? ''),
                day: raw.day === null || raw.day === undefined || raw.day === '' ? '' : String(raw.day),
                start_time: String(raw.start_time ?? ''),
                end_time: String(raw.end_time ?? ''),
                active: Boolean(raw.active ?? true),
                products,
            };
        },

        currentDraft() {
            return this.normalizeDraft({
                name: this.$wire.discountName,
                type: this.$wire.discountType,
                value: this.$wire.discountValue,
                schedule: this.$wire.scheduleType,
                start_date: this.$wire.startDate,
                end_date: this.$wire.endDate,
                day: this.$wire.routineDay,
                start_time: this.$wire.startTime,
                end_time: this.$wire.endTime,
                active: this.$wire.discountActive,
                products: this.selectedProductIds,
            });
        },

        get selectedProductIds() {
            const raw = this.$wire.selectedProducts;
            if (!Array.isArray(raw)) {
                return [];
            }
            return [...new Set(raw.map((id) => String(id)))];
        },

        get filteredProducts() {
            const search = String(this.productSearch ?? '').trim().toLowerCase();
            const category = String(this.productCategoryFilter ?? '');

            return this.products.filter((product) => {
                if (category !== '' && String(product.categoryId) !== category) {
                    return false;
                }
                return search === '' || String(product.name || '').toLowerCase().includes(search);
            });
        },

        isProductSelected(productId) {
            return this.selectedProductIds.includes(String(productId));
        },

        toggleProduct(productId) {
            if (this.showDiscardConfirm) {
                return;
            }
            const id = String(productId);
            const current = new Set(this.selectedProductIds);
            if (current.has(id)) {
                current.delete(id);
            } else {
                current.add(id);
            }
            this.$wire.selectedProducts = [...current];
        },

        selectFilteredProducts() {
            if (this.showDiscardConfirm || this.filteredProducts.length === 0) {
                return;
            }
            const current = new Set(this.selectedProductIds);
            this.filteredProducts.forEach((product) => current.add(String(product.id)));
            this.$wire.selectedProducts = [...current];
        },

        clearFilteredProducts() {
            if (this.showDiscardConfirm || this.filteredProducts.length === 0) {
                return;
            }
            const filtered = new Set(this.filteredProducts.map((product) => String(product.id)));
            this.$wire.selectedProducts = this.selectedProductIds.filter((id) => !filtered.has(id));
        },

        isDirty() {
            if (!this.originalDraft) {
                return false;
            }
            return JSON.stringify(this.currentDraft()) !== JSON.stringify(this.originalDraft);
        },

        requestClose() {
            if (this.isDirty()) {
                this.showDiscardConfirm = true;
                afterDiscountRender(() => document.querySelector('[data-discount-confirmation] button')?.focus());
                return;
            }
            this.closeCleanly();
        },

        continueEditing() {
            this.showDiscardConfirm = false;
            if (this.$wire.showDiscountDiscardConfirmation) {
                this.$wire.continueDiscountEditing();
                return;
            }
            afterDiscountRender(() => document.querySelector('[data-discount-editor] input')?.focus());
        },

        discardChanges() {
            if (!this.showDiscardConfirm) {
                return;
            }
            if (this.$wire.showDiscountDiscardConfirmation) {
                this.$wire.discardDiscountChanges();
                return;
            }
            this.closeCleanly();
        },

        closeCleanly() {
            this.showDiscardConfirm = false;
            this.productSearch = '';
            this.productCategoryFilter = '';
            this.$wire.showDiscountModal = false;
            restoreDiscountFocus();
        },

        submitDiscount() {
            if (this.showDiscardConfirm || this.products.length === 0) {
                return;
            }
            this.$wire.saveDiscount();
        },
    }));
}

registerDiscountAlpine();
document.addEventListener('alpine:init', registerDiscountAlpine);

labelDiscountDialogs();
document.addEventListener('livewire:navigated', labelDiscountDialogs);
document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-discount-open]');
    if (trigger) {
        discountTrigger = trigger;
    }
});
document.addEventListener('discount-confirmation-requested', () => {
    afterDiscountRender(() => document.querySelector('[data-discount-confirmation] button')?.focus());
});
document.addEventListener('discount-editing-resumed', () => {
    afterDiscountRender(() => document.querySelector('[data-discount-editor] input')?.focus());
});
document.addEventListener('discount-validation-failed', () => {
    afterDiscountRender(() => {
        const dialog = document.querySelector('[data-discount-editor] dialog[open]');
        (dialog?.querySelector('[aria-invalid="true"]') ?? dialog?.querySelector('input'))?.focus();
    });
});
document.addEventListener('keydown', (event) => {
    const dialog = document.querySelector('[data-discount-editor] dialog[open], [data-discount-delete] dialog[open]');
    if (!dialog) {
        return;
    }
    if (event.key === 'Tab') {
        const controls = [...dialog.querySelectorAll('button, input, select, textarea, a[href], [tabindex]')]
            .filter((element) => element.tabIndex >= 0 && !element.matches(':disabled') && !element.hasAttribute('disabled') && !element.closest('fieldset[disabled]') && element.getClientRects().length);
        const first = controls[0];
        const last = controls[controls.length - 1];
        const outside = !dialog.contains(document.activeElement);
        if (first && (event.shiftKey ? document.activeElement === first || outside : document.activeElement === last || outside)) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        }
        return;
    }
    if (event.key !== 'Escape' || event.repeat) {
        return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    if (dialog.querySelector('[data-loading]')) {
        return;
    }
    if (dialog.closest('[data-discount-editor]')) {
        const closeTrigger = dialog.querySelector('[data-discount-close-trigger]');
        if (closeTrigger) {
            closeTrigger.click();
            return;
        }
    }
    const component = dialog.closest('[wire\\:id]');
    const action = dialog.closest('[data-discount-editor]') ? 'closeDiscountModal' : 'closeDiscountDeleteModal';
    window.Livewire.find(component.getAttribute('wire:id')).call(action);
}, true);
document.addEventListener('discount-dialog-closed', restoreDiscountFocus);
