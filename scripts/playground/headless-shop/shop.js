// A small shop built outside WordPress on Headless FluentCart's routes: products, a cart kept by its Cart-Token,
// checkout with Cash on Delivery, a Stripe card or PayPal, the thank-you page, and a customer account signed in with an
// emailed code. Plain JavaScript, no build step. The shop's address is its own; the WordPress site is the one in
// ?api= (kept in localStorage), and it must list this shop's address under Headless FluentCart's allowed sites.
// The cart and customer tokens are kept per WordPress site, so a token is only ever sent back to the site that gave it.

const params = new URLSearchParams(location.search);
if (params.get('api')) localStorage.setItem('hfc-api', params.get('api').replace(/\/$/, ''));
const SITE = localStorage.getItem('hfc-api') || '';
const API = `${SITE}/wp-json/headless-fluentcart/v1`;
const view = document.getElementById('view');

const keep = (name) => ({
    get: () => localStorage.getItem(`hfc-${name}:${SITE}`) || '',
    set: (token) => (token ? localStorage.setItem(`hfc-${name}:${SITE}`, token) : localStorage.removeItem(`hfc-${name}:${SITE}`)),
});
const cartToken = keep('cart');
const customerToken = keep('customer');
const store = {
    get cart() { return cartToken.get(); },
    set cart(token) { cartToken.set(token); },
    get customer() { return customerToken.get(); },
    set customer(token) { customerToken.set(token); },
};

// Each page load gets a number; a page whose answer arrives after the shopper moved on draws nothing.
let routeGen = 0;
const stale = (gen) => gen !== routeGen;

async function api(path, { method = 'GET', body, customer = false } = {}) {
    const headers = { Accept: 'application/json' };
    if (store.cart) headers['Cart-Token'] = store.cart;
    if (customer && store.customer) headers['Customer-Token'] = store.customer;
    if (body) headers['Content-Type'] = 'application/json';
    const res = await fetch(API + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
    const token = res.headers.get('Cart-Token');
    if (token) store.cart = token;
    let json = null;
    try {
        json = await res.json();
    } catch (error) {
        // A cut-off answer to a request that worked: treat it as lost, so callers can read the result back.
        if (res.ok) throw Object.assign(new Error('The answer from the shop was cut off.'), { status: 0 });
    }
    if (!res.ok) {
        const error = new Error(json?.message || `The shop answered ${res.status}.`);
        error.status = res.status;
        error.code = json?.code;
        throw error;
    }
    return json;
}

const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// Parsed in a separate document that never runs scripts; only the text is kept, nothing is put on the page.
const text = (html) => new DOMParser().parseFromString(html || '', 'text/html').body.textContent || '';
// Forget a cart token only if it is still the one that was used (another tab may have started a new cart).
const forgetCart = (token) => { if (store.cart === token) store.cart = ''; };
const money = (cents, currency = 'USD') => new Intl.NumberFormat('en-US', { style: 'currency', currency: currency || 'USD' }).format((cents || 0) / 100);

function showCount(cart) {
    document.querySelector('[data-cart-count]').textContent = String(cart?.items_count ?? 0);
}

function notice(message, ok = false) {
    return `<p class="notice${ok ? ' ok' : ''}" role="${ok ? 'status' : 'alert'}">${esc(message)}</p>`;
}

async function products() {
    const gen = routeGen;
    const list = await api('/products?per_page=24');
    if (stale(gen)) return;
    view.innerHTML = `<h1>Products</h1><div class="grid">${list.map((p) => `
        <article class="card" data-product="${esc(p.slug)}">
            <h2><a href="#/product/${esc(p.slug)}">${esc(p.name)}</a></h2>
            <p class="muted">${esc(text(p.short_description))}</p>
            <p class="price">${p.price_range && p.price_range.min !== p.price_range.max ? `${money(p.price_range.min, p.currency)} to ${money(p.price_range.max, p.currency)}` : money(p.price_range?.min, p.currency)}</p>
            <a class="button" href="#/product/${esc(p.slug)}">View</a>
        </article>`).join('')}</div>`;
}

async function product(slug) {
    const gen = routeGen;
    const p = await api(`/products/${encodeURIComponent(slug)}`);
    if (stale(gen)) return;
    view.innerHTML = `<article class="card" data-product-page="${esc(p.slug)}">
        <h1>${esc(p.name)}</h1>
        <p class="muted">${esc(text(p.description || p.short_description))}</p>
        <form data-add>
            <div class="row">
                <div><label for="variation">Option</label><select id="variation" name="variation">${p.variations.map((v) => `<option value="${v.id}" ${v.purchasable === false ? 'disabled' : ''}>${esc(v.title)}, ${money(v.price, p.currency)}</option>`).join('')}</select></div>
                <div><label for="quantity">Quantity</label><input id="quantity" name="quantity" type="number" min="1" value="1"></div>
                <div><button type="submit">Add to cart</button></div>
            </div>
        </form>
        <div data-message></div>
    </article>`;
    view.querySelector('[data-add]').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = new FormData(event.target);
        // One add at a time: the first add makes the cart, and a second one sent alongside would make another.
        const button = event.target.querySelector('button');
        button.disabled = true;
        try {
            const cart = await api('/cart/add-item', { method: 'POST', body: { id: Number(form.get('variation')), quantity: Number(form.get('quantity')) } });
            showCount(cart);
            if (!stale(gen)) view.querySelector('[data-message]').innerHTML = notice(`Added to your cart.`, true);
        } catch (error) {
            if (!stale(gen)) view.querySelector('[data-message]').innerHTML = notice(error.message);
        } finally {
            button.disabled = false;
        }
    });
}

function totalsTable(t) {
    const rows = [['Subtotal', t.subtotal], t.discount ? ['Discount', -t.discount] : null, ['Shipping', t.shipping], t.tax ? ['Tax', t.tax] : null, ['Total', t.total]].filter(Boolean);
    return `<table class="totals" data-totals>${rows.map(([name, cents]) => `<tr><td>${name}</td><td class="num" data-total="${name.toLowerCase()}">${money(cents, t.currency)}</td></tr>`).join('')}</table>`;
}

async function cart() {
    const gen = routeGen;
    const c = await api('/cart');
    if (stale(gen)) return;
    showCount(c);
    if (!c.items_count) {
        view.innerHTML = `<h1>Your cart</h1><p>Your cart is empty. <a href="#/">See the products</a>.</p>`;
        return;
    }
    view.innerHTML = `<h1>Your cart</h1>
        <table><thead><tr><th>Item</th><th class="num">Quantity</th><th class="num">Total</th><th></th></tr></thead><tbody>
        ${c.items.map((i) => `<tr data-item="${i.id}"><td>${esc(i.name)}<br><span class="muted">${esc(i.variation)}</span></td>
            <td class="num"><input aria-label="Quantity of ${esc(i.name)}" type="number" min="0" value="${i.quantity}" data-qty="${i.id}" style="width:5em"></td>
            <td class="num">${money(i.total, c.totals.currency)}</td>
            <td class="num"><button class="quiet" data-remove="${i.id}">Remove</button></td></tr>`).join('')}
        </tbody></table>
        <div class="two" style="margin-top:1.5rem">
            <form data-coupon class="card"><label for="coupon">Coupon</label><div class="row"><input id="coupon" name="code" value="${esc(c.coupons[0] || '')}"><button type="submit">Apply</button></div></form>
            <div class="card">${totalsTable(c.totals)}<p><a class="button" href="#/checkout">Check out</a></p></div>
        </div><div data-message></div>`;
    const redo = (promise) => promise.then(() => { if (!stale(gen)) cart(); }).catch((error) => { if (!stale(gen)) view.querySelector('[data-message]').innerHTML = notice(error.message); });
    view.querySelectorAll('[data-qty]').forEach((input) => input.addEventListener('change', () => redo(api('/cart/update-item', { method: 'POST', body: { id: Number(input.dataset.qty), quantity: Number(input.value) } }))));
    view.querySelectorAll('[data-remove]').forEach((button) => button.addEventListener('click', () => redo(api('/cart/remove-item', { method: 'POST', body: { id: Number(button.dataset.remove) } }))));
    view.querySelector('[data-coupon]').addEventListener('submit', (event) => {
        event.preventDefault();
        redo(api('/cart/apply-coupon', { method: 'POST', body: { code: new FormData(event.target).get('code') } }));
    });
}

let stripeJs;
function loadStripe() {
    stripeJs ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://js.stripe.com/v3/';
        script.onload = () => resolve(window.Stripe);
        script.onerror = () => {
            stripeJs = null; // let the next try load it again
            script.remove();
            reject(new Error('The card form did not load. Check your connection and choose Card again.'));
        };
        document.head.append(script);
    });
    return stripeJs;
}

// PayPal's JavaScript SDK, loaded with the address the order's payment step gives (its currency and intent).
const paypalJs = new Map();
function loadPayPal(payment) {
    if (!paypalJs.has(payment.sdk_url)) {
        paypalJs.set(payment.sdk_url, new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = payment.sdk_url;
            if (payment.user_id_token) script.dataset.userIdToken = payment.user_id_token;
            script.onload = () => resolve(window.paypal);
            script.onerror = () => {
                paypalJs.delete(payment.sdk_url); // let the next try load it again
                reject(new Error('PayPal could not be loaded. Check your connection and try again.'));
            };
            document.head.append(script);
        }));
    }
    return paypalJs.get(payment.sdk_url);
}

// Draws PayPal's buttons for a placed order and resolves with the order once PayPal approved it and
// the shop confirmed it. PayPal's buttons start what the order was given: a PayPal order to pay, a
// subscription on the shop's plan, or (for a free trial) saving the buyer's PayPal.
async function payWithPayPal(order, box) {
    const paypal = await loadPayPal(order.payment);
    const p = order.payment;
    return new Promise((resolve, reject) => {
        const confirm = (ids) => api('/checkout/confirm', { method: 'POST', body: { order: order.id, key: order.key, ...ids } }).then(resolve, reject);
        const options = { onError: (error) => reject(new Error(error?.message || 'PayPal could not take the payment.')) };
        if (p.flow === 'subscription') {
            options.createSubscription = (data, actions) => actions.subscription.create({ plan_id: p.plan_id, custom_id: p.custom_id, application_context: { shipping_preference: 'NO_SHIPPING', ...(p.brand_name ? { brand_name: p.brand_name } : {}) } });
            options.onApprove = (data) => confirm({ paypal_subscription_id: data.subscriptionID });
        } else if (p.flow === 'setup') {
            options.createVaultSetupToken = () => p.setup_token_id;
            options.onApprove = (data) => confirm({ paypal_setup_token: data.vaultSetupToken });
        } else {
            // The shop takes the money itself when it confirms, so the buttons only approve.
            options.createOrder = () => p.paypal_order_id;
            options.onApprove = (data) => confirm({ paypal_order_id: data.orderID });
        }
        box.hidden = false;
        box.innerHTML = '';
        paypal.Buttons(options).render(box).catch(reject);
    });
}

async function checkout() {
    const gen = routeGen;
    const c = await api('/cart');
    if (stale(gen)) return;
    if (!c.items_count) {
        // The cart may have become an order on an earlier visit (the shopper left before the
        // thank-you page): show that order rather than an empty cart.
        const token = store.cart;
        const order = token ? await api('/checkout/order').catch(() => null) : null;
        if (stale(gen)) return;
        if (order?.id) {
            // An unpaid card order keeps the cart token: the thank-you page finishes its payment.
            if (order.paid || !['stripe', 'paypal'].includes(order.payment_method)) forgetCart(token);
            location.hash = `#/thanks/${encodeURIComponent(order.id)}/${encodeURIComponent(order.key)}`;
        } else {
            location.hash = '#/cart';
        }
        return;
    }
    const offer = await api('/checkout');
    if (stale(gen)) return;
    const cu = c.customer || {};
    const field = (name, label, type = 'text') => `<label for="${name}">${label}</label><input id="${name}" name="${name}" type="${type}" value="${esc(cu[name] || '')}" ${['billing_email', 'billing_full_name'].includes(name) ? 'required' : ''}>`;
    view.innerHTML = `<h1>Check out</h1><div class="two">
        <form data-address class="card">
            <h2>Your details</h2>
            ${field('billing_email', 'Email', 'email')}${field('billing_full_name', 'Full name')}${field('billing_phone', 'Phone', 'tel')}${field('billing_address_1', 'Address')}
            <div class="row"><div>${field('billing_city', 'City')}</div><div>${field('billing_state', 'State')}</div><div>${field('billing_postcode', 'ZIP code')}</div></div>
            <label for="billing_country">Country</label><select id="billing_country" name="billing_country"><option value="US">United States</option></select>
            <p><button type="submit" class="quiet">Save details</button></p>
            <div data-rates></div>
        </form>
        <form data-pay class="card">
            <h2>Payment</h2>
            <div data-sum>${totalsTable(c.totals)}</div>
            ${offer.payment_methods.map((m, n) => `<label><input type="radio" name="method" value="${esc(m.id)}" ${n === 0 ? 'checked' : ''} style="width:auto"> ${esc(m.title || m.id)}</label>`).join('')}
            <div data-card hidden><label>Card</label><div class="stripe-card" id="card"></div></div>
            <p><button type="submit" data-place>Place order</button></p>
            <div data-paypal hidden></div>
            <div data-message></div>
        </form></div>`;

    const rates = (shipping) => {
        if (!c.needs_shipping || !shipping) return '';
        if (!shipping.rates.length) return `<p class="muted">${esc(shipping.message || 'Add your address to see the shipping choices.')}</p>`;
        return `<h3>Shipping</h3>${shipping.rates.map((r) => `<label><input type="radio" name="rate" value="${esc(r.id)}" ${String(shipping.selected_rate) === String(r.id) ? 'checked' : ''} style="width:auto"> ${esc(r.name)}, ${money(r.price, c.totals.currency)}</label>`).join('')}`;
    };
    const ratesBox = view.querySelector('[data-rates]');
    const sum = view.querySelector('[data-sum]');
    const message = view.querySelector('[data-message]');
    // Redraws keep the lock taken while an order is placed.
    let ratesLocked = false;
    const lockRates = (locked) => { ratesLocked = locked; ratesBox.querySelectorAll('input').forEach((input) => { input.disabled = locked; }); };
    const drawRates = (shipping) => { ratesBox.innerHTML = rates(shipping); lockRates(ratesLocked); };
    drawRates(c.shipping);
    // Rate changes run one after another; checkout waits for the last one and stops when the
    // rate the cart holds could not be read back after a failed change.
    let rateChain = Promise.resolve();
    let rateKnown = true;
    ratesBox.addEventListener('change', (event) => {
        if (event.target.name !== 'rate') return;
        const rateId = event.target.value;
        rateChain = rateChain.then(() => api('/cart/select-shipping-rate', { method: 'POST', body: { rate_id: rateId } })
            .then((updated) => { rateKnown = true; drawRates(updated.shipping); sum.innerHTML = totalsTable(updated.totals); })
            .catch(async (error) => {
                message.innerHTML = notice(error.message);
                // Show the rate the cart really has.
                const saved = await api('/cart').catch(() => null);
                rateKnown = Boolean(saved);
                if (saved) { drawRates(saved.shipping); sum.innerHTML = totalsTable(saved.totals); }
            }));
    });
    view.querySelector('[data-address]').addEventListener('submit', async (event) => {
        event.preventDefault();
        try {
            const updated = await api('/cart/update-customer', { method: 'POST', body: Object.fromEntries(new FormData(event.target)) });
            drawRates(updated.shipping);
            sum.innerHTML = totalsTable(updated.totals);
            message.innerHTML = notice('Details saved.', true);
        } catch (error) {
            message.innerHTML = notice(error.message);
        }
    });

    let stripe;
    let card;
    let readBack = false; // the order is placed but its payment step must be read back before paying
    let placed = null; // the order placed on the first try, so a declined card can be tried again without a second order
    const payForm = view.querySelector('[data-pay]');
    const cardBox = view.querySelector('[data-card]');
    let cardReady = null;
    const choose = async (method) => {
        cardBox.hidden = method !== 'stripe';
        if (method === 'stripe' && !card) {
            // One card form however often this is asked for while Stripe.js loads.
            cardReady ??= (async () => {
                const key = offer.payment_methods.find((m) => m.id === 'stripe')?.publishable_key;
                stripe = (await loadStripe())(key);
                card = stripe.elements().create('card');
                card.mount('#card');
            })().catch((error) => { cardReady = null; throw error; });
            await cardReady;
        }
    };
    payForm.addEventListener('change', (event) => {
        if (event.target.name !== 'method') return;
        if (placed) {
            // The order is placed with its payment method; keep that one.
            payForm.querySelector(`[name="method"][value="${placed.payment_method}"]`).checked = true;
            return;
        }
        choose(event.target.value).catch((error) => { message.innerHTML = notice(error.message); });
    });
    choose(new FormData(payForm).get('method')).catch((error) => { message.innerHTML = notice(error.message); });
    payForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = view.querySelector('[data-place]');
        const token = store.cart;
        button.disabled = true;
        message.innerHTML = '';
        try {
            lockRates(true);
            await rateChain; // the order is placed with the rate the cart holds, so let every change finish first
            if (!rateKnown) throw new Error('The shipping choice could not be checked. Reload the page and try again.');
            const method = new FormData(payForm).get('method');
            if (method === 'stripe' && !card) {
                await choose('stripe'); // the card form may still be loading
            }
            const phone = view.querySelector('#billing_phone').value;
            let order = placed;
            if (!order && readBack) {
                // The order exists already: fetch it again rather than placing a second one.
                order = await api('/checkout/order');
                readBack = false;
                placed = order;
            }
            if (!order) {
                try {
                    order = await api('/checkout', { method: 'POST', body: { payment_method: method, billing_phone: phone } });
                } catch (error) {
                    // The answer was lost on the way, or the cart became an order on an earlier visit
                    // to this page (404): read the order back with the cart token.
                    if (!error.status || error.status >= 500 || error.status === 404) {
                        order = await api('/checkout/order').catch(() => { throw error; });
                    } else throw error;
                }
                placed = order;
            }
            if (stale(gen)) return; // the shopper left; the order stays on the cart token for their next checkout
            if (order.payment?.type === 'redirect' && order.payment.url) {
                // Stripe's own payment page; it returns the shopper to the shop's receipt page, so keep the cart token.
                // Only an http(s) address: a javascript: one would run in this page.
                const next = new URL(order.payment.url, location.href);
                if (next.protocol !== 'https:' && next.protocol !== 'http:') throw new Error('The payment page address was refused.');
                location.href = next.href;
                return;
            }
            if (order.payment_method === 'stripe' && !order.paid && order.payment?.type !== 'stripe') {
                // Read back, but the payment step could not be fetched again: keep the cart token and let them retry.
                placed = null;
                readBack = true;
                throw new Error('Your order is saved but its payment could not be continued. Try Place order again in a moment.');
            }
            if (order.payment_method === 'paypal' && !order.paid && order.payment?.type !== 'paypal') {
                placed = null;
                readBack = true;
                throw new Error('Your order is saved but its payment could not be continued. Try Place order again in a moment.');
            }
            if (order.payment?.type === 'paypal') {
                // PayPal's buttons take over from the Place order button.
                button.hidden = true;
                order = await payWithPayPal(order, view.querySelector('[data-paypal]'));
            }
            if (order.payment?.type === 'stripe') {
                const confirm = order.payment.intent_type === 'setup' ? stripe.confirmCardSetup : stripe.confirmCardPayment;
                const result = await confirm.call(stripe, order.payment.client_secret, { payment_method: { card } });
                if (result.error) throw new Error(result.error.message);
                order = await api('/checkout/confirm', { method: 'POST', body: { order: order.id, key: order.key, intent_id: order.payment.intent_id } });
            }
            if (stale(gen)) return; // keep the cart token so the next checkout finds this order
            forgetCart(token);
            location.hash = `#/thanks/${encodeURIComponent(order.id)}/${encodeURIComponent(order.key)}`;
        } catch (error) {
            if (stale(gen)) return;
            message.innerHTML = notice(error.message);
            button.disabled = false;
            button.hidden = false;
            if (!placed && !readBack) lockRates(false); // once the order exists its shipping is fixed
        }
    });
}

async function thanks(id, key) {
    const gen = routeGen;
    const order = await api(`/order?order=${encodeURIComponent(id)}&key=${encodeURIComponent(key)}`);
    if (stale(gen)) return;
    showCount(null);
    view.innerHTML = `<article class="card" data-order="${esc(order.id)}">
        <h1>Thank you!</h1>
        <p>Order <strong data-number>${esc(order.number)}</strong> is <strong data-payment>${order.paid ? 'paid' : 'waiting for payment'}</strong>. We sent the details to ${esc(order.email)}.</p>
        <table>${order.items.map((i) => `<tr><td>${esc(i.name)} <span class="muted">${esc(i.variation)}</span> × ${i.quantity}</td><td class="num">${money(i.total, order.totals.currency)}</td></tr>`).join('')}</table>
        ${totalsTable(order.totals)}
    </article>`;
    if (!order.paid && ['stripe', 'paypal'].includes(order.payment_method) && store.cart) await finishPayment(gen, order.id);
}

// A card order left unpaid (the shopper went away before paying): read its payment step
// back with the cart token and let them pay here.
async function finishPayment(gen, orderId) {
    const token = store.cart;
    const placed = await api('/checkout/order').catch(() => null);
    // Only the order on this page: the saved cart token may belong to another one.
    if (stale(gen)) return;
    if (String(placed?.id) !== String(orderId) || !['stripe', 'paypal'].includes(placed?.payment?.type)) {
        view.insertAdjacentHTML('beforeend', `<div class="card">${notice('This order can only be paid from the browser and cart it was placed with. Contact the store to pay for it.')}</div>`);
        return;
    }
    if (placed.payment.type === 'paypal') {
        view.insertAdjacentHTML('beforeend', '<div class="card"><h2>Finish paying</h2><div data-paypal></div><div data-message></div></div>');
        try {
            await payWithPayPal(placed, view.querySelector('[data-paypal]'));
            if (stale(gen)) return;
            forgetCart(token);
            route();
        } catch (error) {
            if (!stale(gen)) view.querySelector('[data-message]').innerHTML = notice(error.message);
        }
        return;
    }
    view.insertAdjacentHTML('beforeend', `<form data-pay-again class="card">
        <h2>Finish paying</h2><label>Card</label><div class="stripe-card" id="card"></div>
        <p><button type="submit" data-pay-button>Pay now</button></p><div data-message></div></form>`);
    const stripe = (await loadStripe())(placed.payment.publishable_key);
    if (stale(gen)) return;
    const card = stripe.elements().create('card');
    card.mount('#card');
    const form = view.querySelector('[data-pay-again]');
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button');
        button.disabled = true;
        try {
            const confirm = placed.payment.intent_type === 'setup' ? stripe.confirmCardSetup : stripe.confirmCardPayment;
            const result = await confirm.call(stripe, placed.payment.client_secret, { payment_method: { card } });
            if (result.error) throw new Error(result.error.message);
            await api('/checkout/confirm', { method: 'POST', body: { order: placed.id, key: placed.key, intent_id: placed.payment.intent_id } });
            if (stale(gen)) return; // keep the cart token so the next checkout finds this order
            forgetCart(token);
            route();
        } catch (error) {
            if (stale(gen)) return;
            form.querySelector('[data-message]').innerHTML = notice(error.message);
            button.disabled = false;
        }
    });
}

async function account() {
    const gen = routeGen;
    if (!store.customer) {
        view.innerHTML = `<form data-sign-in class="card" style="max-width:420px">
            <h1>Sign in</h1>
            <label for="email">Email</label><input id="email" name="email" type="email" required>
            <div data-code-box hidden><label for="code">The 6-digit code we emailed you</label><input id="code" name="code" inputmode="numeric" autocomplete="one-time-code"></div>
            <p><button type="submit" data-sign-in-button>Email me a code</button></p>
            <div data-message></div></form>`;
        const form = view.querySelector('[data-sign-in]');
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(form));
            const message = form.querySelector('[data-message]');
            try {
                if (!data.code) {
                    await api('/customer/sign-in', { method: 'POST', body: { email: data.email } });
                    form.querySelector('[data-code-box]').hidden = false;
                    form.querySelector('[data-sign-in-button]').textContent = 'Sign in';
                    message.innerHTML = notice('If that email has orders here, a code is on its way.', true);
                    return;
                }
                const signed = await api('/customer/sign-in', { method: 'POST', body: data });
                store.customer = signed.token;
                if (!stale(gen)) account();
            } catch (error) {
                message.innerHTML = notice(error.message);
            }
        });
        return;
    }
    try {
        const answer = await api('/customer/orders', { customer: true });
        if (stale(gen)) return;
        const orders = answer?.orders?.data || [];
        view.innerHTML = `<h1>Your orders</h1>
            <table data-orders><thead><tr><th>Order</th><th>Status</th><th class="num">Total</th></tr></thead><tbody>
            ${orders.map((o) => `<tr data-order="${esc(o.uuid)}"><td>${esc(o.invoice_no || o.receipt_number || o.uuid)}</td><td>${esc(o.payment_status || o.status)}</td><td class="num">${money(o.total_amount, o.currency)}</td></tr>`).join('') || '<tr><td colspan="3">No orders yet.</td></tr>'}
            </tbody></table><p><button class="quiet" data-sign-out>Sign out</button></p>`;
        view.querySelector('[data-sign-out]').addEventListener('click', async () => {
            const told = await api('/customer/sign-out', { method: 'POST', customer: true }).then(() => true, () => false);
            store.customer = '';
            if (stale(gen)) return;
            await account();
            // Signed out here either way; say so when the store could not end the sign-in itself.
            if (!told && !stale(gen)) view.querySelector('[data-message]').innerHTML = notice('Signed out on this device. The store could not be reached, so its sign-in ends when it expires.');
        });
    } catch (error) {
        if (error.status === 401) {
            store.customer = '';
            if (stale(gen)) return;
            account();
            return;
        }
        throw error;
    }
}

async function route() {
    const gen = ++routeGen;
    const [, page, ...rest] = location.hash.replace(/^#/, '').split('/');
    try {
        if (page === 'product') await product(decodeURIComponent(rest[0]));
        else if (page === 'cart') await cart();
        else if (page === 'checkout') await checkout();
        else if (page === 'thanks') await thanks(decodeURIComponent(rest[0]), decodeURIComponent(rest[1]));
        else if (page === 'account') await account();
        else await products();
    } catch (error) {
        if (!stale(gen)) view.innerHTML = notice(`Something went wrong: ${error.message}`);
    }
}

window.addEventListener('hashchange', route);
route();
api('/cart').then(showCount).catch(() => null);
