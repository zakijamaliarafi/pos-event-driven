let customerTrigger = null;

const afterRender = (callback) => requestAnimationFrame(() => requestAnimationFrame(callback));

function registerCustomerAlpine() {
    if (!window.Alpine) {
        return;
    }

    window.Alpine.data('customerOrderApp', () => ({
        ready: false,
        catalog: {},
        orderedProducts: [],
        hasAvailableProducts: false,
        lowStockThreshold: 5,
        pageSize: 24,
        visibleLimit: 24,
        currency: 'Rp',
        linkedTable: null,
        clientMessage: '',
        lastServerHash: '',
        clearCartError: false,
        messages: {
            unavailable: 'Produk yang dipilih tidak tersedia.',
            limitReached: 'Jumlah :name sudah mencapai batas maksimal (:limit).',
            maxOrder: 'Maksimal 100 porsi per pesanan.',
            maxAvailable: 'Maksimal :limit porsi tersedia.',
        },

        init() {
            this.syncFromPayload(true);
            this.ready = true;

            if (this.$refs.catalogPayload) {
                const observer = new MutationObserver(() => this.syncFromPayload(false));
                observer.observe(this.$refs.catalogPayload, {
                    attributes: true,
                    childList: true,
                    characterData: true,
                    subtree: true,
                });
            }
        },

        syncFromPayload(initial = false) {
            const el = this.$refs.catalogPayload;
            if (!el) {
                return;
            }

            const hash = el.dataset.payloadHash || '';
            if (!initial && hash === this.lastServerHash) {
                return;
            }

            this.lastServerHash = hash;

            try {
                const payload = JSON.parse(el.textContent || '{}');
                const rawCatalog = payload.catalog || {};
                const currency = payload.currency || 'Rp';
                const catalog = {};
                const availableList = [];

                for (const [key, item] of Object.entries(rawCatalog)) {
                    const enriched = {
                        ...item,
                        categoryId: String(item.categoryId ?? ''),
                        lowerName: String(item.name || '').toLowerCase(),
                        priceText: `${currency} ${this.formatMoney((item.price || 0) / 100)}`,
                        lowStockText: item.lowStockText || null,
                        imageUrl: item.imageUrl || null,
                    };
                    catalog[key] = enriched;
                    if (enriched.available) {
                        availableList.push(enriched);
                    }
                }

                availableList.sort((a, b) => (a.order ?? 0) - (b.order ?? 0));

                this.catalog = catalog;
                this.orderedProducts = availableList;
                this.hasAvailableProducts = Boolean(payload.hasAvailableProducts ?? availableList.length > 0);
                this.lowStockThreshold = payload.lowStockThreshold ?? 5;
                this.currency = currency;
                this.linkedTable = payload.linkedTable ?? null;
                if (payload.messages) {
                    this.messages = { ...this.messages, ...payload.messages };
                }
                this.clientMessage = payload.serverMessage || '';
                this.clearCartError = false;
            } catch {
                // Ignore malformed JSON during intermediate DOM morphs.
            }
        },

        normalizedQuantities() {
            const raw = this.$wire.quantities;
            if (!raw || typeof raw !== 'object') {
                return {};
            }
            if (Array.isArray(raw)) {
                const map = {};
                raw.forEach((value, index) => {
                    if (value !== null && value !== undefined && index > 0) {
                        map[String(index)] = value;
                    }
                });
                return map;
            }
            return { ...raw };
        },

        validQty(value) {
            if (typeof value === 'number') {
                return Number.isInteger(value) && value >= 0 ? value : null;
            }
            if (typeof value === 'string' && /^\d+$/.test(value)) {
                const parsed = Number(value);
                return Number.isSafeInteger(parsed) && parsed >= 0 ? parsed : null;
            }
            return null;
        },

        qty(productId) {
            const map = this.normalizedQuantities();
            const key = String(productId);
            if (!(key in map)) {
                return 0;
            }
            return this.validQty(map[key]) ?? 0;
        },

        productLimit(productId, fallback = 0) {
            const item = this.catalog[String(productId)];
            return item ? item.limit : fallback;
        },

        limitNotice(productId, fallback = 0) {
            const limit = this.productLimit(productId, fallback);
            if (limit <= 0) {
                return '';
            }
            return limit >= 100
                ? this.messages.maxOrder
                : this.messages.maxAvailable.replace(':limit', String(limit));
        },

        increment(productId) {
            const key = String(productId);
            const map = this.normalizedQuantities();
            const current = key in map ? this.validQty(map[key]) : 0;

            if (current === null) {
                return;
            }

            const item = this.catalog[key];
            const limit = item ? item.limit : 0;

            if (current < limit) {
                map[key] = current + 1;
                this.$wire.quantities = map;
                this.clientMessage = '';
                this.clearCartError = true;
                return;
            }

            this.clientMessage = limit === 0
                ? this.messages.unavailable
                : this.messages.limitReached
                    .replace(':name', item?.name ?? '')
                    .replace(':limit', String(limit));
        },

        decrement(productId) {
            const key = String(productId);
            const map = this.normalizedQuantities();
            const current = key in map ? this.validQty(map[key]) : 0;

            if (current !== null && current > 1) {
                map[key] = current - 1;
            } else {
                delete map[key];
            }

            this.$wire.quantities = Object.keys(map).length > 0 ? map : [];
            this.clientMessage = '';
            this.clearCartError = true;
        },

        remove(key) {
            const map = this.normalizedQuantities();
            delete map[String(key)];
            this.$wire.quantities = Object.keys(map).length > 0 ? map : [];
            this.clientMessage = '';
            this.clearCartError = true;
        },

        setCategory(categoryId) {
            this.$wire.categoryId = String(categoryId);
            this.visibleLimit = this.pageSize;
        },

        resetFilters() {
            this.$wire.search = '';
            this.$wire.categoryId = '';
            this.visibleLimit = this.pageSize;
        },

        handleSearchInput() {
            this.visibleLimit = this.pageSize;
        },

        showMoreProducts() {
            this.visibleLimit += this.pageSize;
        },

        matchesProduct(categoryId, lowerName) {
            const activeCategory = String(this.$wire.categoryId ?? '');
            if (activeCategory !== '' && activeCategory !== String(categoryId)) {
                return false;
            }

            const needle = String(this.$wire.search ?? '').trim().toLowerCase();
            return needle === '' || lowerName.includes(needle);
        },

        get filteredProducts() {
            if (this.orderedProducts.length === 0) {
                return [];
            }

            const activeCategory = String(this.$wire.categoryId ?? '');
            const needle = String(this.$wire.search ?? '').trim().toLowerCase();

            if (activeCategory === '' && needle === '') {
                return this.orderedProducts;
            }

            return this.orderedProducts.filter((item) => {
                if (activeCategory !== '' && activeCategory !== item.categoryId) {
                    return false;
                }

                return needle === '' || item.lowerName.includes(needle);
            });
        },

        get visibleProducts() {
            return this.filteredProducts.slice(0, this.visibleLimit);
        },

        get visibleProductCount() {
            return this.filteredProducts.length;
        },

        get remainingProductCount() {
            return Math.max(0, this.filteredProducts.length - this.visibleLimit);
        },

        formatMoney(amount) {
            return Math.round(amount).toLocaleString('en-US');
        },

        invalidRowNotice(row) {
            if (row.limit === 0) {
                return 'Produk ini tidak tersedia. Hapus dari keranjang.';
            }
            return `Jumlah tidak valid atau melebihi ketersediaan. Tersedia: ${row.limit}. Kurangi atau hapus pilihan ini.`;
        },

        get cartRows() {
            const map = this.normalizedQuantities();
            const rows = [];

            for (const [id, rawValue] of Object.entries(map)) {
                const parsed = this.validQty(rawValue);
                if (parsed === 0) {
                    continue;
                }

                const isPositiveInt = /^\d+$/.test(id) && Number(id) > 0;
                const product = isPositiveInt ? (this.catalog[id] ?? null) : null;
                const limit = product ? product.limit : 0;
                const price = product ? product.price : 0;
                const quantity = parsed ?? 0;
                const subtotal = price * Math.min(quantity, 100);

                rows.push({
                    key: String(id),
                    productId: product ? product.id : null,
                    hasProduct: Boolean(product),
                    imageUrl: product?.imageUrl ?? null,
                    name: product?.name ?? 'Produk tidak tersedia',
                    quantity,
                    limit,
                    price,
                    priceText: `${this.currency} ${this.formatMoney(price / 100)} / produk`,
                    subtotal,
                    subtotalText: `${this.currency} ${this.formatMoney(subtotal / 100)}`,
                    invalid: parsed === null || parsed > limit,
                });
            }

            return rows;
        },

        get cartQuantity() {
            return this.cartRows.reduce((sum, row) => sum + row.quantity, 0);
        },

        get cartTotal() {
            return this.cartRows.reduce((sum, row) => sum + row.subtotal, 0);
        },

        get cartTotalText() {
            return `${this.currency} ${this.formatMoney(this.cartTotal / 100)}`;
        },

        get cartBlocked() {
            return this.cartRows.length === 0 || this.cartRows.some((row) => row.invalid);
        },

        get tableBadgeText() {
            if (this.linkedTable !== null) {
                return `Meja ${this.linkedTable}`;
            }
            const table = String(this.$wire.tableNumber ?? '').trim();
            return table !== '' ? `Meja ${table}` : 'Pilih meja';
        },
    }));
}

registerCustomerAlpine();
document.addEventListener('alpine:init', registerCustomerAlpine);

function labelCustomerDialogs() {
    document.querySelector('[data-customer-cart] dialog')?.setAttribute('aria-labelledby', 'mobile-cart-heading');
    document.querySelector('[data-customer-tracking] dialog')?.setAttribute('aria-labelledby', 'customer-tracking-heading');
}

let headerObserver = null;

function fitCustomerHeader() {
    headerObserver?.disconnect();
    const root = document.querySelector('[data-customer-order]');
    const header = root?.querySelector('header');
    if (!header) {
        return;
    }
    headerObserver = new ResizeObserver(() => {
        root.style.setProperty('--customer-header-height', header.getBoundingClientRect().height + 'px');
    });
    headerObserver.observe(header);
}

labelCustomerDialogs();
fitCustomerHeader();
document.addEventListener('livewire:init', labelCustomerDialogs);
document.addEventListener('livewire:navigated', labelCustomerDialogs);
document.addEventListener('livewire:init', fitCustomerHeader);
document.addEventListener('livewire:navigated', fitCustomerHeader);

document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-customer-open]');
    if (trigger) {
        customerTrigger = trigger;
    }
});

document.addEventListener('customer-checkout-invalid', () => {
    afterRender(() => {
        const checkout = [...document.querySelectorAll('[data-customer-checkout]')]
            .find((element) => element.getClientRects().length);
        const invalid = checkout?.querySelector('[data-customer-invalid], [aria-invalid="true"]');
        invalid?.focus();
        (invalid?.closest('[data-flux-field]') ?? invalid)?.scrollIntoView({ block: 'center' });
    });
});

document.addEventListener('customer-order-submitted', () => {
    afterRender(() => {
        customerTrigger = document.querySelector('[data-customer-open="tracking"]');
        document.getElementById('customer-tracking-heading')?.focus();
    });
});

document.addEventListener('close', (event) => {
    if (!event.target.matches('[data-customer-cart] dialog, [data-customer-tracking] dialog')) {
        return;
    }
    afterRender(() => {
        if (document.querySelector('[data-customer-order] dialog[open]')) {
            return;
        }
        const type = customerTrigger?.dataset.customerOpen;
        const trigger = customerTrigger?.isConnected
            ? customerTrigger
            : document.querySelector('[data-customer-open="' + type + '"]');
        trigger?.focus();
    });
}, true);

document.addEventListener('keydown', (event) => {
    const dialog = document.querySelector('[data-customer-cart] dialog[open], [data-customer-tracking] dialog[open]');
    if (!dialog) {
        return;
    }
    if (event.key === 'Escape' && dialog.querySelector('[data-customer-cart-fields][disabled]')) {
        event.preventDefault();
        event.stopImmediatePropagation();
        return;
    }
    if (event.key !== 'Tab') {
        return;
    }
    const controls = [...dialog.querySelectorAll('button, input, a[href], summary, [tabindex]')]
        .filter((element) => element.tabIndex >= 0 && !element.matches(':disabled') && element.getClientRects().length);
    const first = controls[0];
    const last = controls.at(-1);
    const active = document.activeElement;
    const outside = !dialog.contains(active);
    const heading = active.id === dialog.getAttribute('aria-labelledby');
    if (first && (event.shiftKey ? active === first || outside || heading : active === last || outside || heading)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
    }
}, true);
