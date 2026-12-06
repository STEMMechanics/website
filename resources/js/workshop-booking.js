window.SM = window.SM || {};
window.SM.workshopSuggestions = config => ({
    selected: config.selected || [],
    availability: config.availability || {},
    summary: config.cartSummary || {},
    offers: config.offers || {},
    ticketCount(count) { return count + (count === 1 ? ' ticket' : ' tickets'); },
    offerLabel(id) {
        const offer = this.offers[id];
        return offer?.count > 0 ? offer.price + ' for ' + this.ticketCount(offer.count) : '';
    },
    heldLabel(id) {
        const held = this.summary.workshops?.[id];
        return held ? this.ticketCount(held.count) + ' · ' + held.price : '';
    },
    reviewLabel() {
        if (this.selected.length === 1) return 'Continue with ' + config.workshopTitle + ' only';
        return 'Review ' + this.selected.length + ' workshops' + (this.summary.subtotal ? ' · ' + this.summary.subtotal : '');
    },
    soldOut(id) { return this.availability[id] != null && this.availability[id] < 1; },
    label(id, title) {
        if (this.selected.includes(id)) return 'Remove';
        if (this.soldOut(id)) return 'Sold out';
        return title ? 'Add ' + title : 'Add workshop';
    },
    busy: false,
    error: '',
    async change(id) {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        try {
            const response = await fetch(config.url, {
                method: 'POST', credentials: 'same-origin',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf},
                body: JSON.stringify({action: this.selected.includes(id) ? 'remove' : 'add', workshop_id: id}),
            });
            if (response.status === 419) throw new Error('Your session expired. Reload the page and try again.');
            const result = await response.json().catch(() => ({message: 'Unable to update your booking. Please try again.'}));
            if (result.redirect) { window.location.assign(result.redirect); return; }
            if (!response.ok) throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'Unable to update your booking. Please try again.');
            this.selected = result.selected;
            this.availability = result.availability || this.availability;
            this.summary = result.cart_summary || this.summary;
            this.offers = result.offers || this.offers;
            window.dispatchEvent(new CustomEvent('workshop-hold-updated', {detail: {expires_at: result.expires_at, booking_id: config.bookingId}}));
            window.dispatchEvent(new CustomEvent('workshop-cart-updated', {detail: result.bookings}));
        } catch (error) {
            this.error = error.message || 'Unable to update your booking. Please try again.';
        } finally {
            this.busy = false;
        }
    },
});
window.SM.workshopBookingReview = config => ({
    participants: config.participants.map(person => ({...person, age: person.age ?? '', workshops: person.workshops || []})),
    prices: config.prices,
    reviewVersion: config.reviewVersion,
    conflicted: false,
    submitting: false,
    saveError: '',
    saveTimer: null,
    saving: null,
    savedSnapshot: null,
    navigationHandler: null,
    unloadHandler: null,
    init() {
        this.savedSnapshot = JSON.stringify(this.participants);
        if (config.draftUrl) {
            this.navigationHandler = async event => {
                const link = event.target.closest('a[href]');
                if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target === '_blank' || link.hasAttribute('download') || link.getAttribute('href').startsWith('#')) return;
                if (JSON.stringify(this.participants) === this.savedSnapshot && !this.saving) return;
                event.preventDefault();
                if (await this.saveDraft()) window.location.assign(link.href);
            };
            this.unloadHandler = () => { this.saveDraft(); };
            document.addEventListener('click', this.navigationHandler, true);
            window.addEventListener('pagehide', this.unloadHandler);
        }
        this.$watch('participants', () => {
            this.syncCartSelection();
            if (config.draftUrl) {
                clearTimeout(this.saveTimer);
                this.saveTimer = setTimeout(() => this.saveDraft(), 300);
            }
        });
        this.$nextTick(() => this.syncCartSelection());
    },
    async saveDraft() {
        if (this.conflicted) return false;
        if (this.submitting) return true;
        clearTimeout(this.saveTimer);
        if (this.saving) {
            if (!await this.saving) return false;
            return this.saveDraft();
        }
        const snapshot = JSON.stringify(this.participants);
        if (snapshot === this.savedSnapshot) return true;
        this.saving = (async () => {
            try {
                const response = await fetch(config.draftUrl, {
                    method:'POST', credentials:'same-origin', keepalive:true,
                    headers:{'Accept':'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':config.csrf},
                    body:JSON.stringify({participants:JSON.parse(snapshot), review_version:this.reviewVersion}),
                });
                if (!response.ok) {
                    const result = await response.json().catch(() => ({}));
                    if (response.status === 409 && result.redirect) {
                        this.conflicted = true;
                        window.location.assign(result.redirect);
                        return false;
                    }
                    throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'Could not save your participant details. Please try again before leaving this page.');
                }
                const result = await response.json();
                this.reviewVersion = result.review_version;
                this.savedSnapshot = snapshot;
                this.saveError = '';
                return true;
            } catch (error) {
                this.saveError = error.message || 'Could not save your participant details. Please try again before leaving this page.';
                return false;
            }
        })();
        const saved = await this.saving;
        this.saving = null;
        if (saved && snapshot !== JSON.stringify(this.participants)) return this.saveDraft();
        return saved;
    },
    async submitReview(event) {
        clearTimeout(this.saveTimer);
        if (this.conflicted) { event.preventDefault(); return; }
        if (this.submitting) return;
        this.submitting = true;
        if (this.saving) {
            event.preventDefault();
            await this.saving;
            if (!this.conflicted) {
                await this.$nextTick();
                event.target.requestSubmit();
            }
        }
    },
    destroy() {
        clearTimeout(this.saveTimer);
        if (this.navigationHandler) document.removeEventListener('click', this.navigationHandler, true);
        if (this.unloadHandler) window.removeEventListener('pagehide', this.unloadHandler);
    },
    syncCartSelection() {
        window.dispatchEvent(new CustomEvent('workshop-selection-updated', {detail: {
            bookingId: config.bookingId,
            count: Object.keys(this.prices).reduce((sum, id) => sum + this.quantity(id), 0),
        }}));
    },
    money(amount) { return new Intl.NumberFormat('en-AU', {style:'currency', currency:'AUD'}).format(amount); },
    addParticipant() {
        if (this.participants.length < 10) this.participants.push({firstname:'', surname:config.surname, age:'', workshops:[]});
    },
    quantity(id) { return this.participants.filter(person => person.workshops.includes(id)).length; },
    selectionFull(person, id) {
        const capacity = this.prices[id]?.capacity;
        return capacity != null && !person.workshops.includes(id) && this.quantity(id) >= capacity;
    },
    overCapacity(id) {
        const capacity = this.prices[id]?.capacity;
        return capacity != null && this.quantity(id) > capacity;
    },
    get hasOverCapacitySelection() { return Object.keys(this.prices).some(id => this.overCapacity(id)); },
    amount(id) {
        const count = this.quantity(id), price = this.prices[id];
        const early = price.early_price === null ? 0 : Math.min(count, price.early_places);
        return (count - early) * price.price + early * (price.early_price || 0);
    },
    get total() { return Object.keys(this.prices).reduce((sum, id) => sum + this.amount(id), 0); },
});
