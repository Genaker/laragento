// Everything that the store does in the browser. The pages come ready from the server; this only makes them quicker to use.
const meta = () => document.querySelector('meta[name=csrf-token]');
const token = () => meta().content;

// A kept page is the same for everybody. What belongs to this visitor (the token of the forms, the cart, the wish list, the comparison,
// the name, a message) comes with one request, see PartsController: at once for somebody with a session, else before the first form.
let asked = null;
const parts = () => asked = asked || fetch('/parts', {headers: {'Accept': 'application/json'}}).then(answer => answer.json()).then(data => {
    meta().content = data.token;
    document.querySelectorAll('input[name=_token]').forEach(input => { input.value = data.token; });
    for (const [name, html] of Object.entries(data.html)) document.querySelectorAll(`[data-part="${name}"]`).forEach(part => { part.innerHTML = html; });
    Alpine.store('cart').count = data.cart;
    Object.assign(Alpine.store('saved'), data.saved);
    if (data.message) Alpine.store('message').show(data.message, data.isError);
}).catch(() => { asked = null; });
const ready = () => token() ? Promise.resolve() : parts();
// a simple form of a kept page has no token yet
document.addEventListener('submit', event => {
    const form = event.target, input = form.querySelector('input[name=_token]');
    if (event.defaultPrevented || !input || input.value) return;
    event.preventDefault();
    ready().then(() => { input.value = token(); if (input.value) form.requestSubmit(event.submitter); });
});

async function send(url, body, method = 'POST') {
    await ready();
    if (method !== 'POST') body.append('_method', method);
    const answer = await fetch(url, {method: 'POST', body, headers: {'X-CSRF-TOKEN': token(), 'Accept': 'application/json'}});
    const data = await answer.json().catch(() => ({}));
    if (!answer.ok) throw new Error(data.message || 'Error ' + answer.status);
    return data;
}

const form = values => {
    const data = new FormData();
    Object.entries(values).forEach(([name, value]) => data.append(name, value));
    return data;
};

// "I am not a robot": the script of Google or Cloudflare comes only when the visitor sees the form
const captchas = {
    ids: new Map(), scripts: {},
    load: (name, script) => captchas.scripts[name] ??= new Promise((done, failed) => {
        window.captchaIsReady = done;
        document.head.append(Object.assign(document.createElement('script'), {src: script + '?render=explicit&onload=captchaIsReady', async: true, onerror: failed}));
    }),
    watch() {
        const seen = new IntersectionObserver(all => all.filter(one => one.isIntersecting).forEach(async ({target}) => {
            seen.unobserve(target);
            const {captcha, key, script} = target.dataset;
            await captchas.load(captcha, script);
            captchas.ids.set(target, window[captcha].render(target, {sitekey: key}));
        }), {rootMargin: '200px'});
        document.querySelectorAll('[data-captcha]').forEach(one => seen.observe(one));
    },
    // an answer works once
    reset: () => captchas.ids.forEach((id, element) => window[element.dataset.captcha].reset(id)),
};
document.addEventListener('DOMContentLoaded', captchas.watch);

document.addEventListener('alpine:init', () => {
    Alpine.store('message', {
        text: '', isError: false,
        show(text, isError = false) {
            Object.assign(this, {text, isError});
            clearTimeout(this.timer);
            this.timer = setTimeout(() => { this.text = ''; }, 5000);
        },
    });
    Alpine.store('cart', {count: Number(document.getElementById('cart-count')?.textContent || 0)});
    document.addEventListener('alpine:initialized', () => { if (!token() && document.cookie.includes('store_visitor=')) parts(); });

    // the hearts, the comparison and their counters. Without JavaScript, and for the wish list of a guest, the buttons are simple forms
    Alpine.store('saved', {
        wishes: null, compared: [], isBusy: false,
        ...JSON.parse(document.getElementById('saved')?.textContent || '{}'),
        get count() { return Object.keys(this.wishes || {}).length; },
        has(what, id) { return what === 'wish' ? !!this.wishes?.[id] : this.compared.includes(id); },
        wish(event, id) { if (this.wishes) this.change(event, this.wishes[id] ? `/wishlist/${this.wishes[id]}` : `/wishlist/${id}`, this.wishes[id]); },
        compare(event, id) { this.change(event, `/compare/${id}`, this.has('compare', id)); },
        async change(event, url, isThere) {
            event.preventDefault();
            this.isBusy = true;
            try {
                const {message, wishes, compared} = await send(url, form({}), isThere ? 'DELETE' : 'POST');
                Object.assign(this, {wishes, compared});
                Alpine.store('message').show(message);
            } catch (error) {
                Alpine.store('message').show(error.message, true);
            } finally {
                this.isBusy = false;
            }
        },
    });

    // one small piece of work at a time, so the page answers to the visitor at once
    const later = work => (window.requestIdleCallback || setTimeout)(work);

    // choosing of a color and a size, for the page of a product and for the lists
    const options = {
        attributes: [], variants: [], chosen: {}, isBusy: false,
        // is there something in stock with this option and with what is chosen in the other attributes?
        isPossible(code, id) {
            const wanted = {...this.chosen, [code]: id};
            return this.variants.some(one => one.in_stock && Object.entries(wanted).every(([name, value]) => one.options[name] === value));
        },
        get variant() {
            return this.variants.length && this.attributes.every(one => this.chosen[one.code])
                ? this.variants.find(one => this.attributes.every(({code}) => one.options[code] === this.chosen[code])) : null;
        },
        // the picture of the color, also before the size is chosen
        get pictureOfChoice() {
            const chosen = Object.entries(this.chosen);
            return chosen.length ? this.variants.find(one => one.image && chosen.every(([code, id]) => one.options[code] === id))?.image : null;
        },
        async put(body) {
            this.isBusy = true;
            try {
                const data = await send('/checkout/cart', body);
                window.dispatchEvent(new CustomEvent('cart', {detail: data}));
            } catch (error) {
                Alpine.store('message').show(error.message, true);
            } finally {
                this.isBusy = false;
            }
        },
    };
    // getters must stay getters
    const mix = own => Object.defineProperties({}, {...Object.getOwnPropertyDescriptors(options), chosen: {value: {}, writable: true, enumerable: true, configurable: true}, ...Object.getOwnPropertyDescriptors(own)});

    Alpine.data('product', data => mix({
        ...data, shown: data.main, isZoomed: false, isOwn: true, added: [],
        stock: [],
        // after the page is shown, so it does not wait for the numbers
        init() { this.stockUrl && later(async () => { const answer = await fetch(this.stockUrl); if (answer.ok) this.stock = await answer.json(); }); },
        // of the chosen variant; nothing when nobody counts the product
        get left() { return this.stock.find(one => one.id === (this.variant?.id ?? this.id) && one.qty !== null); },
        get picture() { return (!this.isOwn && this.pictureOfChoice) || this.pictures[this.shown]?.image; },
        show(number) { this.shown = number; this.isOwn = true; },
        turn(step) { this.show((this.shown + step + this.pictures.length) % this.pictures.length); },
        choose(code, id) { this.chosen[code] = id; this.isOwn = false; },
        label(code) { return this.attributes.find(one => one.code === code).options.find(one => one.id === this.chosen[code])?.label || ''; },
        add(element) { return this.put(new FormData(element)); },
        // what is chosen or written in the customizable options
        count(element) {
            this.added = [...element.querySelectorAll('[data-price]')].filter(one => one.tagName === 'OPTION' ? one.selected : (/^(radio|checkbox)$/.test(one.type) ? one.checked : one.value.trim()))
                .map(({dataset}) => [Number(dataset.price), Number(dataset.percent)]);
        },
        get price() { return Number(this.variant?.amount ?? this.money.price); },
        get extra() { return this.added.reduce((sum, [price, percent]) => sum + price + this.price * percent / 100, 0); },
        get withOptions() {
            return new Intl.NumberFormat(this.money.locale, {style: 'currency', currency: this.money.currency}).format((this.price + this.extra) * this.money.rate);
        },
    }));

    document.addEventListener('alpine:initialized', () => document.querySelectorAll('[data-later]').forEach(one => later(() => {
        one.removeAttribute('x-ignore');
        delete one._x_ignore;
        Alpine.initTree(one);
    })));

    // the same addresses as App\Pictures makes: every width of the place for srcset
    window.sized = (url, format, widths) => {
        const at = (url || '').indexOf('/media/');
        return at < 0 || !/\.(jpe?g|png)$/i.test(url) ? null : widths.map(width => `/img/${width}/${url.slice(at + 7)}.${format} ${width}w`).join(', ');
    };

    Alpine.data('card', (id, type, mustChoose) => mix({
        id, type,
        init() { this.fill(window.swatchesKnown || {}); },
        get image() { return this.pictureOfChoice; },
        // the colors are first
        get ordered() { return [...this.attributes].sort((one, two) => !!this.caption(one.options[0]) - !!this.caption(two.options[0])); },
        fill(all) {
            if (!all[id]) return;
            Object.assign(this, {attributes: all[id].attributes, variants: all[id].variants});
            // the color of the filter is the color of the picture
            const filters = JSON.parse(this.$root.closest('[data-chosen]')?.dataset.chosen || '{}');
            this.attributes.forEach(({code, options}) => {
                const found = options.filter(one => (filters[code] || []).map(Number).includes(one.id));
                if (found.length === 1) this.chosen[code] = found[0].id;
            });
        },
        choose(code, option) {
            if (this.chosen[code] === option) delete this.chosen[code]; else this.chosen[code] = option;
        },
        look: ({swatch}) => swatch?.type === 'color' ? 'background:' + swatch.value : (swatch?.type === 'image' ? `background:center/cover url("${swatch.value}")` : ''),
        caption: ({swatch, label}) => ['color', 'image'].includes(swatch?.type) ? '' : (swatch?.value || label),
        add(element, page) {
            // nothing is chosen yet: the page of the product is the place for that
            if (mustChoose && !this.variant || !['simple', 'virtual', 'configurable'].includes(type)) { location.href = page; return; }
            const body = new FormData(element);
            Object.entries(this.chosen).forEach(([code, option]) => body.append(`options[${code}]`, option));
            return this.put(body);
        },
    }));

    // one question to the server about all products of the list, when the list is seen
    Alpine.data('swatches', () => ({
        init() {
            new IntersectionObserver(async ([entry], observer) => {
                if (!entry.isIntersecting) return;
                observer.disconnect();
                const ids = [...this.$root.querySelectorAll('[data-product]')].map(one => one.dataset.product);
                const answer = await fetch('/swatches?ids=' + ids.join(','));
                if (!answer.ok) return;
                window.swatchesKnown = {...window.swatchesKnown, ...await answer.json()};
                // a card that is not alive yet takes them when it starts
                this.$root.querySelectorAll('[data-product]').forEach(one => later(() => one._x_dataStack && Alpine.$data(one).fill(window.swatchesKnown)));
            }).observe(this.$root);
        },
    }));

    // the cart at the side of the page
    Alpine.data('minicart', () => ({
        isOpen: false,
        open() { this.isOpen = true; this.$nextTick(() => this.$refs.close.focus()); },
        update({count, html}) { Alpine.store('cart').count = count; this.$refs.body.innerHTML = html; },
        async set(id, qty) {
            try { this.update(await send('/checkout/cart', form({[`lines[${id}]`]: qty}), 'PUT')); } catch (error) { Alpine.store('message').show(error.message, true); }
        },
    }));

    // the link to a wish list
    Alpine.data('link', title => ({
        canSend: !!navigator.share,
        async copy(done) {
            const field = this.$refs.link;
            field.select();
            // the clipboard is only there with https
            try { await navigator.clipboard.writeText(field.value); } catch { document.execCommand('copy'); }
            Alpine.store('message').show(done);
        },
        pass() { navigator.share({title, url: this.$refs.link.value}).catch(() => {}); },
    }));

    Alpine.data('search', () => ({
        found: '', last: 0,
        async ask(text) {
            const number = ++this.last;
            const answer = text.trim().length < 2 ? null : await fetch('/search/suggest?q=' + encodeURIComponent(text));
            const html = answer?.ok ? await answer.text() : '';
            // an older answer must not replace a newer one
            if (number === this.last) this.found = html;
        },
    }));

    Alpine.data('address', (country, region) => ({
        country, region, all: JSON.parse(document.getElementById('regions').textContent),
        get regions() { return this.all[this.country] || []; },
        init() { this.$watch('country', () => { this.region = ''; }); },
    }));

    Alpine.data('checkout', (totals, couponUrl) => ({
        payment: '', same: '1', book: '0', error: '', isBusy: false, last: 0,
        init() { this.book = this.$refs.address.dataset.book; this.payment = this.$refs.form.querySelector('[name=payment]:checked')?.value; },
        changed({target}) {
            if (/^address|^method$|^payment$/.test(target.name) && !/name\]|telephone|street|company|city/.test(target.name)) this.$nextTick(() => this.count());
        },
        async count() {
            const number = ++this.last;
            this.isBusy = true;
            try {
                const body = new FormData(this.$refs.form);
                // the number of a bank account is sent only with the order
                [...body.keys()].filter(name => name.startsWith('details[')).forEach(name => body.delete(name));
                const data = await send(totals, body);
                // an older answer must not replace a newer one
                if (number !== this.last) return;
                if (this.$refs.methods) this.$refs.methods.innerHTML = data.methods;
                this.$refs.summary.innerHTML = data.summary;
                this.$refs.total.value = data.total;
                this.error = '';
            } catch (error) {
                this.error = error.message;
            } finally {
                if (number === this.last) this.isBusy = false;
            }
        },
        coupon(code) { return this.change(couponUrl, code ? {code} : {remove: 1}); },
        credit(fields) { return this.change('/checkout/credit', fields); },
        async change(url, fields) {
            try { await send(url, form(fields), 'PUT'); this.error = ''; await this.count(); } catch (error) { this.error = error.message; }
        },
        async place(element) {
            this.isBusy = true;
            try { location.href = (await send(element.action, new FormData(element))).url; } catch (error) {
                this.isBusy = false;
                captchas.reset();
                await this.count();
                this.error = error.message;
                window.scrollTo({top: 0, behavior: 'smooth'});
            }
        },
    }));
});
