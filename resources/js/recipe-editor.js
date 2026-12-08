let recipeTrigger = null;

function labelRecipeDialog() {
    const dialog = document.querySelector('[data-recipe-editor] dialog');
    if (dialog) {
        dialog.setAttribute('aria-labelledby', 'recipe-editor-heading');
        dialog.setAttribute('aria-describedby', 'recipe-editor-description');
    }
}

labelRecipeDialog();
document.addEventListener('livewire:navigated', labelRecipeDialog);

function afterRecipeRender(callback) {
    requestAnimationFrame(() => requestAnimationFrame(callback));
}

function restoreRecipeFocus(productId) {
    afterRecipeRender(() => {
        const triggers = document.querySelectorAll(`[data-recipe-open="${Number(productId)}"]`);
        const trigger = recipeTrigger?.isConnected && recipeTrigger.getClientRects().length
            ? recipeTrigger
            : [...triggers].find((element) => element.getClientRects().length);
        (trigger ?? document.getElementById('recipes-heading'))?.focus();
        recipeTrigger = null;
    });
}

function makeUuid() {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID();
    }
    return 'row-' + Date.now() + '-' + Math.random().toString(16).slice(2);
}

function registerRecipeAlpine() {
    if (!window.Alpine) {
        return;
    }

    window.Alpine.data('recipeEditorApp', () => ({
        ready: false,
        ingredients: [],
        ingredientsById: {},
        originalRows: {},
        productId: null,
        conflict: false,
        showDiscardConfirm: false,
        showClearConfirm: false,
        discardAction: 'close',
        searches: {},
        serverErrors: {},
        lastHash: '',

        init() {
            this.syncFromPayload(true);
            this.ready = true;

            if (this.$refs.recipePayload) {
                const observer = new MutationObserver(() => this.syncFromPayload(false));
                observer.observe(this.$refs.recipePayload, {
                    attributes: true,
                    childList: true,
                    characterData: true,
                    subtree: true,
                });
            }
        },

        syncFromPayload(initial = false) {
            const el = this.$refs.recipePayload;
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
                this.ingredients = payload.ingredients || [];
                const byId = {};
                this.ingredients.forEach((item) => {
                    byId[String(item.id)] = item;
                });
                this.ingredientsById = byId;
                this.originalRows = this.normalizeRowsObject(payload.originalRows || {});
                this.productId = payload.productId ?? null;
                this.conflict = Boolean(payload.conflict);
                this.showDiscardConfirm = Boolean(payload.showDiscardConfirm);
                this.showClearConfirm = Boolean(payload.showClearConfirm);
                this.discardAction = payload.discardAction || 'close';
                this.serverErrors = payload.errors || {};
            } catch {
                // Ignore transient DOM morph state.
            }
        },

        normalizeRowsObject(raw) {
            if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
                return {};
            }
            const normalized = {};
            for (const [key, row] of Object.entries(raw)) {
                if (row && typeof row === 'object') {
                    normalized[String(key)] = {
                        inventory_item_id: String(row.inventory_item_id ?? ''),
                        quantity_required: String(row.quantity_required ?? ''),
                    };
                }
            }
            return normalized;
        },

        get rowsMap() {
            return this.normalizeRowsObject(this.$wire.recipeRows);
        },

        get rowKeys() {
            return Object.keys(this.rowsMap);
        },

        row(key) {
            return this.rowsMap[String(key)] || { inventory_item_id: '', quantity_required: '1' };
        },

        ingredientFor(key) {
            const id = this.row(key).inventory_item_id;
            return id !== '' ? (this.ingredientsById[String(id)] ?? null) : null;
        },

        summaryLabel(key) {
            const selected = this.ingredientFor(key);
            if (selected) {
                return selected.name;
            }
            return this.row(key).inventory_item_id !== ''
                ? 'Bahan tidak tersedia — pilih pengganti'
                : 'Cari atau pilih bahan...';
        },

        unitLabel(key) {
            return this.ingredientFor(key)?.unit ?? '—';
        },

        optionsForRow(key) {
            const currentId = this.row(key).inventory_item_id;
            const otherIds = new Set(
                this.rowKeys
                    .filter((otherKey) => otherKey !== String(key))
                    .map((otherKey) => this.row(otherKey).inventory_item_id)
                    .filter((id) => id !== '')
            );
            const search = String(this.searches[key] ?? '').trim().toLowerCase();

            return this.ingredients.filter((ingredient) => {
                const id = String(ingredient.id);
                if (id === currentId) {
                    return true;
                }
                if (otherIds.has(id)) {
                    return false;
                }
                return search === '' || String(ingredient.name || '').toLowerCase().includes(search);
            });
        },

        fieldError(field) {
            const messages = this.serverErrors[field];
            return Array.isArray(messages) && messages.length > 0 ? messages[0] : '';
        },

        clearFieldError(field) {
            if (this.serverErrors[field]) {
                const next = { ...this.serverErrors };
                delete next[field];
                this.serverErrors = next;
            }
        },

        addRow() {
            const key = makeUuid();
            const next = { ...this.rowsMap, [key]: { inventory_item_id: '', quantity_required: '1' } };
            this.$wire.recipeRows = next;
            this.showClearConfirm = false;
            this.$wire.showRecipeClearConfirmation = false;

            afterRecipeRender(() => {
                const row = [...document.querySelectorAll('[data-recipe-row]')]
                    .find((element) => element.dataset.recipeRow === key && element.getClientRects().length);
                row?.querySelector('summary')?.focus();
            });
        },

        removeRow(key) {
            const next = { ...this.rowsMap };
            delete next[String(key)];
            const nextSearches = { ...this.searches };
            delete nextSearches[String(key)];
            this.searches = nextSearches;
            this.$wire.recipeRows = Object.keys(next).length > 0 ? next : [];
            this.showClearConfirm = false;
            this.$wire.showRecipeClearConfirmation = false;
            this.clearFieldError(`recipeRows.${key}.inventory_item_id`);
            this.clearFieldError(`recipeRows.${key}.quantity_required`);
        },

        setIngredient(key, value, detailsEl) {
            const next = { ...this.rowsMap };
            next[String(key)] = {
                ...this.row(key),
                inventory_item_id: String(value ?? ''),
            };
            this.$wire.recipeRows = next;
            this.clearFieldError(`recipeRows.${key}.inventory_item_id`);

            if (detailsEl) {
                detailsEl.open = false;
                detailsEl.querySelector('summary')?.focus();
            }
        },

        setQuantity(key, value) {
            const next = { ...this.rowsMap };
            next[String(key)] = {
                ...this.row(key),
                quantity_required: String(value ?? ''),
            };
            this.$wire.recipeRows = next;
            this.clearFieldError(`recipeRows.${key}.quantity_required`);
        },

        isDirty() {
            return JSON.stringify(this.rowsMap) !== JSON.stringify(this.originalRows);
        },

        requestClose() {
            if (this.isDirty()) {
                this.discardAction = 'close';
                this.showClearConfirm = false;
                this.$wire.showRecipeClearConfirmation = false;
                this.showDiscardConfirm = true;
                afterRecipeRender(() => document.querySelector('[data-recipe-confirmation] button')?.focus());
                return;
            }
            this.closeCleanly();
        },

        requestReload() {
            this.discardAction = 'reload';
            this.showClearConfirm = false;
            this.$wire.showRecipeClearConfirmation = false;
            this.showDiscardConfirm = true;
            afterRecipeRender(() => document.querySelector('[data-recipe-confirmation] button')?.focus());
        },

        continueEditing() {
            this.showDiscardConfirm = false;
            this.showClearConfirm = false;
            this.$wire.showRecipeClearConfirmation = false;
            if (this.$wire.showRecipeDiscardConfirmation) {
                this.$wire.continueRecipeEditing();
            }
        },

        discardChanges() {
            if (!this.showDiscardConfirm) {
                return;
            }
            if (this.discardAction === 'reload') {
                this.$wire.reloadConflictingRecipe();
                return;
            }
            if (this.$wire.showRecipeDiscardConfirmation) {
                this.$wire.discardRecipeChanges();
                return;
            }
            this.closeCleanly();
        },

        closeCleanly() {
            const closedProductId = this.productId;
            this.showDiscardConfirm = false;
            this.showClearConfirm = false;
            this.searches = {};
            this.serverErrors = {};
            this.$wire.recipeRows = [];
            this.$wire.showRecipeClearConfirmation = false;
            this.$wire.showRecipeModal = false;
            restoreRecipeFocus(closedProductId);
        },

        submitRecipe() {
            if (this.conflict || this.showDiscardConfirm) {
                return;
            }
            if (this.rowKeys.length === 0 && !this.showClearConfirm) {
                this.showClearConfirm = true;
                this.$wire.showRecipeClearConfirmation = true;
                afterRecipeRender(() => document.querySelector('[data-recipe-confirmation] button')?.focus());
                return;
            }
            this.$wire.saveWholeRecipe();
        },
    }));
}

registerRecipeAlpine();
document.addEventListener('alpine:init', registerRecipeAlpine);

document.addEventListener('recipe-confirmation-requested', () => {
    afterRecipeRender(() => document.querySelector('[data-recipe-confirmation] button')?.focus());
});

document.addEventListener('recipe-row-added', (event) => {
    afterRecipeRender(() => {
        const row = [...document.querySelectorAll('[data-recipe-row]')]
            .find((element) => element.dataset.recipeRow === event.detail.key);
        row?.querySelector('summary')?.focus();
    });
});

document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-recipe-open]');
    if (trigger) {
        recipeTrigger = trigger;
    }
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || event.repeat) {
        return;
    }

    const dialog = document.querySelector('[data-recipe-editor] dialog[open]');
    if (!dialog || dialog.querySelector('button[type="submit"][data-loading]')) {
        return;
    }

    const picker = dialog.querySelector('[data-recipe-picker][open]');
    if (picker) {
        event.preventDefault();
        event.stopPropagation();
        picker.open = false;
        picker.querySelector('summary')?.focus();

        return;
    }

    event.preventDefault();
    event.stopPropagation();
    const closeButton = dialog.querySelector('[data-recipe-close-trigger]');
    if (closeButton) {
        closeButton.click();
        return;
    }
    const component = dialog.closest('[wire\\:id]');
    window.Livewire.find(component.getAttribute('wire:id')).call('requestRecipeClose');
}, true);

document.addEventListener('recipe-editor-closed', (event) => {
    restoreRecipeFocus(event.detail.productId);
});
