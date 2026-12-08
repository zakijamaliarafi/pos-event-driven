let ingredientTrigger = null;

function labelIngredientDialogs() {
    for (const name of ['editor', 'delete']) {
        const dialog = document.querySelector(`[data-ingredient-${name}] dialog`);
        dialog?.setAttribute('aria-labelledby', `ingredient-${name}-heading`);
        dialog?.setAttribute('aria-describedby', `ingredient-${name}-description`);
    }
}

function afterIngredientRender(callback) {
    requestAnimationFrame(() => requestAnimationFrame(callback));
}

function restoreIngredientFocus() {
    afterIngredientRender(() => {
        const triggerKey = ingredientTrigger?.dataset.ingredientOpen;
        const triggers = [...document.querySelectorAll('[data-ingredient-open]')];
        const trigger = ingredientTrigger?.isConnected && ingredientTrigger.getClientRects().length
            ? ingredientTrigger
            : triggers.find((element) => element.dataset.ingredientOpen === triggerKey && element.getClientRects().length);
        (trigger ?? document.getElementById('ingredients-heading'))?.focus();
        ingredientTrigger = null;
    });
}

function registerIngredientAlpine() {
    if (!window.Alpine) {
        return;
    }

    window.Alpine.data('ingredientEditorApp', () => ({
        ready: false,
        originalDraft: { name: '', unit: '', current_stock: '0', low_stock_threshold: '0' },
        showDiscardConfirm: false,
        lastHash: '',

        init() {
            this.syncFromPayload(true);
            this.ready = true;

            if (this.$refs.ingredientPayload) {
                const observer = new MutationObserver(() => this.syncFromPayload(false));
                observer.observe(this.$refs.ingredientPayload, {
                    attributes: true,
                    childList: true,
                    characterData: true,
                    subtree: true,
                });
            }
        },

        syncFromPayload(initial = false) {
            const el = this.$refs.ingredientPayload;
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
                this.showDiscardConfirm = Boolean(payload.showDiscardConfirm);
            } catch {
                // Ignore transient DOM morph state.
            }
        },

        normalizeDraft(raw) {
            return {
                name: String(raw.name ?? ''),
                unit: String(raw.unit ?? ''),
                current_stock: String(raw.current_stock ?? '0'),
                low_stock_threshold: String(raw.low_stock_threshold ?? '0'),
            };
        },

        currentDraft() {
            return this.normalizeDraft({
                name: this.$wire.ingredientName,
                unit: this.$wire.ingredientUnit,
                current_stock: this.$wire.ingredientStock,
                low_stock_threshold: this.$wire.ingredientThreshold,
            });
        },

        isDirty() {
            return JSON.stringify(this.currentDraft()) !== JSON.stringify(this.originalDraft);
        },

        requestClose() {
            if (this.isDirty()) {
                this.showDiscardConfirm = true;
                afterIngredientRender(() => document.querySelector('[data-ingredient-confirmation] button')?.focus());
                return;
            }
            this.closeCleanly();
        },

        continueEditing() {
            this.showDiscardConfirm = false;
            if (this.$wire.showIngredientDiscardConfirmation) {
                this.$wire.continueIngredientEditing();
                return;
            }
            afterIngredientRender(() => document.querySelector('[data-ingredient-editor] input')?.focus());
        },

        discardChanges() {
            if (!this.showDiscardConfirm) {
                return;
            }
            if (this.$wire.showIngredientDiscardConfirmation) {
                this.$wire.discardIngredientChanges();
                return;
            }
            this.closeCleanly();
        },

        closeCleanly() {
            this.showDiscardConfirm = false;
            this.$wire.showIngredientModal = false;
            restoreIngredientFocus();
        },

        submitIngredient() {
            if (this.showDiscardConfirm) {
                return;
            }
            this.$wire.saveIngredient();
        },
    }));
}

registerIngredientAlpine();
document.addEventListener('alpine:init', registerIngredientAlpine);

labelIngredientDialogs();
document.addEventListener('livewire:navigated', labelIngredientDialogs);

document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-ingredient-open]');
    if (trigger) {
        ingredientTrigger = trigger;
    }
});

document.addEventListener('ingredient-confirmation-requested', () => {
    afterIngredientRender(() => document.querySelector('[data-ingredient-confirmation] button')?.focus());
});

document.addEventListener('ingredient-editing-resumed', () => {
    afterIngredientRender(() => document.querySelector('[data-ingredient-editor] input')?.focus());
});

document.addEventListener('ingredient-validation-failed', () => {
    afterIngredientRender(() => document.querySelector('[data-ingredient-editor] [aria-invalid="true"]')?.focus());
});

document.addEventListener('keydown', (event) => {
    const dialog = document.querySelector('[data-ingredient-editor] dialog[open], [data-ingredient-delete] dialog[open]');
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
    if (dialog.querySelector('[data-loading]')) {
        return;
    }
    if (dialog.closest('[data-ingredient-editor]')) {
        const closeTrigger = dialog.querySelector('[data-ingredient-close-trigger]');
        if (closeTrigger) {
            closeTrigger.click();
            return;
        }
    }
    const component = dialog.closest('[wire\\:id]');
    const action = dialog.closest('[data-ingredient-editor]') ? 'requestIngredientClose' : 'closeIngredientDeleteModal';
    window.Livewire.find(component.getAttribute('wire:id')).call(action);
}, true);

document.addEventListener('ingredient-dialog-closed', restoreIngredientFocus);
