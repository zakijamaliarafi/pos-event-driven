let productTrigger = null;

function labelProductDialogs() {
    for (const name of ['editor', 'delete']) {
        const dialog = document.querySelector(`[data-product-${name}] dialog`);
        dialog?.setAttribute('aria-labelledby', `product-${name}-heading`);
        dialog?.setAttribute('aria-describedby', `product-${name}-description`);
    }
}

function afterProductRender(callback) {
    requestAnimationFrame(() => requestAnimationFrame(callback));
}

function restoreProductFocus() {
    afterProductRender(() => {
        const triggerKey = productTrigger?.dataset.productOpen;
        const triggers = [...document.querySelectorAll('[data-product-open]')];
        const trigger = productTrigger?.isConnected && productTrigger.getClientRects().length
            ? productTrigger
            : triggers.find((element) => element.dataset.productOpen === triggerKey && element.getClientRects().length);
        (trigger ?? document.getElementById('products-heading'))?.focus();
        productTrigger = null;
    });
}

function registerProductAlpine() {
    if (!window.Alpine) {
        return;
    }

    window.Alpine.data('productEditorApp', () => ({
        ready: false,
        originalDraft: { name: '', category_id: '', price: '' },
        hasUploadedImage: false,
        hasCategories: false,
        showDiscardConfirm: false,
        lastHash: '',

        init() {
            this.syncFromPayload(true);
            this.ready = true;

            if (this.$refs.productPayload) {
                const observer = new MutationObserver(() => this.syncFromPayload(false));
                observer.observe(this.$refs.productPayload, {
                    attributes: true,
                    childList: true,
                    characterData: true,
                    subtree: true,
                });
            }
        },

        syncFromPayload(initial = false) {
            const el = this.$refs.productPayload;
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
                this.originalDraft = this.normalizeDraft(payload.originalDraft || {});
                this.hasUploadedImage = Boolean(payload.hasUploadedImage);
                this.hasCategories = Boolean(payload.hasCategories);
                this.showDiscardConfirm = Boolean(payload.showDiscardConfirm);
            } catch {
                // Ignore transient DOM morph state.
            }
        },

        normalizeDraft(raw) {
            return {
                name: String(raw.name ?? ''),
                category_id: raw.category_id === null || raw.category_id === undefined || raw.category_id === ''
                    ? ''
                    : String(raw.category_id),
                price: String(raw.price ?? ''),
            };
        },

        currentDraft() {
            return this.normalizeDraft({
                name: this.$wire.productName,
                category_id: this.$wire.productCategoryId,
                price: this.$wire.productPrice,
            });
        },

        isDirty() {
            return this.hasUploadedImage
                || Boolean(this.$wire.productImage)
                || JSON.stringify(this.currentDraft()) !== JSON.stringify(this.originalDraft);
        },

        requestClose() {
            if (this.isDirty()) {
                this.showDiscardConfirm = true;
                afterProductRender(() => document.querySelector('[data-product-confirmation] button')?.focus());
                return;
            }
            this.closeCleanly();
        },

        continueEditing() {
            this.showDiscardConfirm = false;
            if (this.$wire.showProductDiscardConfirmation) {
                this.$wire.continueProductEditing();
                return;
            }
            afterProductRender(() => document.querySelector('[data-product-editor] input')?.focus());
        },

        discardChanges() {
            if (!this.showDiscardConfirm) {
                return;
            }
            if (this.hasUploadedImage || Boolean(this.$wire.productImage) || this.$wire.showProductDiscardConfirmation) {
                this.$wire.discardProductChanges();
                return;
            }
            this.closeCleanly();
        },

        closeCleanly() {
            this.showDiscardConfirm = false;
            this.$wire.showProductModal = false;
            restoreProductFocus();
        },

        submitProduct() {
            if (this.showDiscardConfirm || !this.hasCategories) {
                return;
            }
            this.$wire.saveProduct();
        },
    }));
}

registerProductAlpine();
document.addEventListener('alpine:init', registerProductAlpine);

labelProductDialogs();
document.addEventListener('livewire:navigated', labelProductDialogs);

document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-product-open]');
    if (trigger) {
        productTrigger = trigger;
    }
});

document.addEventListener('product-confirmation-requested', () => {
    afterProductRender(() => document.querySelector('[data-product-confirmation] button')?.focus());
});

document.addEventListener('product-editing-resumed', () => {
    afterProductRender(() => document.querySelector('[data-product-editor] input')?.focus());
});

document.addEventListener('product-validation-failed', () => {
    afterProductRender(() => document.querySelector('[data-product-editor] [aria-invalid="true"]')?.focus());
});

document.addEventListener('keydown', (event) => {
    const dialog = document.querySelector('[data-product-editor] dialog[open], [data-product-delete] dialog[open]');
    if (!dialog) {
        return;
    }
    if (event.key === 'Tab') {
        const controls = [...dialog.querySelectorAll('button, input, select, textarea, a[href], [tabindex]')]
            .filter((element) => element.tabIndex >= 0 && !element.matches(':disabled') && element.getClientRects().length);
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
    if (dialog.querySelector('[data-loading]') || dialog.querySelector('[data-product-upload-status]')?.getClientRects().length) {
        return;
    }
    if (dialog.closest('[data-product-editor]')) {
        const closeTrigger = dialog.querySelector('[data-product-close-trigger]');
        if (closeTrigger) {
            closeTrigger.click();
            return;
        }
    }
    const component = dialog.closest('[wire\\:id]');
    const action = dialog.closest('[data-product-editor]') ? 'requestProductClose' : 'closeProductDeleteModal';
    window.Livewire.find(component.getAttribute('wire:id')).call(action);
}, true);

document.addEventListener('product-dialog-closed', restoreProductFocus);
