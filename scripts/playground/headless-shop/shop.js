// A small shop built outside WordPress on Headless FluentCart's routes: products, a cart kept by its Cart-Token,
// checkout with Cash on Delivery or a Stripe card, the thank-you page, and a customer account signed in with an
// emailed code. Plain JavaScript, no build step. The shop's address is its own; the WordPress site is the one in
// ?api= (kept in localStorage), and it must list this shop's address under Headless FluentCart's allowed sites.

const params = new URLSearchParams(location.search);
if (params.get('api')) localStorage.setItem('hfc-api', params.get('api').replace(/\/$/, ''));
const API = `${localStorage.getItem('hfc-api') || ''}/wp-json/fluent-cart/store/v1`;
const view = document.getElementById('view');

const store = {
    get cart() { return localStorage.getItem('hfc-cart') || ''; },
    set cart(token) { token ? localStorage.setItem('hfc-cart', token) : localStorage.removeItem('hfc-cart'); },
    get customer() { return localStorage.getItem('hfc-customer') || ''; },
    set customer(token) { token ? localStorage.setItem('hfc-customer', token) : localStorage.removeItem('hfc-customer'); },
};

async function api(path, { method = 'GET', body, customer = false } = {}) {
    const headers = { Accept: 'application/json' };
    if (store.cart) headers['Cart-Token'] = store.cart;
    if (customer && store.customer) headers['Customer-Token'] = store.customer;
    if (body) headers['Content-Type'] = 'application/json';
    const res = await fetch(API + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
    const token = res.headers.get('Cart-Token');
    if (token) store.cart = token;
    const json = await res.json().catch(() => null);
    if (!res.ok) {
        const error = new Error(json?.message || `The shop answered ${res.status}.`);
        error.status = res.status;
        error.code = json?.code;
        throw error;
    }
    return json;
}

const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const text = (html) => { const div = document.createElement('div'); div.innerHTML = html || ''; return div.textContent || ''; };
const money = (cents, currency = 'USD') => new Intl.NumberFormat('en-US', { style: 'currency', currency: currency || 'USD' }).format((cents || 0) / 100);

function showCount(cart) {
    document.querySelector('[data-cart-count]').textContent = String(cart?.items_count ?? 0);
}

function notice(message, ok = false) {
    return `<p class="notice${ok ? ' ok' : ''}" role="${ok ? 'status' : 'alert'}">${esc(message)}</p>`;
}

async function products() {
    const list = await api('/products?per_page=24');
    view.innerHTML = `<h1>Products</h1><div class="grid">${list.map((p) => `
        <article class="card" data-product="${esc(p.slug)}">
            <h2><a href="#/product/${esc(p.slug)}">${esc(p.name)}</a></h2>
            <p class="muted">${esc(text(p.short_description))}</p>
            <p class="price">${p.price_range && p.price_range.min !== p.price_range.max ? `${money(p.price_range.min, p.currency)} to ${money(p.price_range.max, p.currency)}` : money(p.price_range?.min, p.currency)}</p>
            <a class="button" href="#/product/${esc(p.slug)}">View</a>
        </article>`).join('')}</div>`;
}

async function product(slug) {
    const p = await api(`/products/${encodeURIComponent(slug)}`);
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
        try {
            const cart = await api('/cart/add-item', { method: 'POST', body: { id: Number(form.get('variation')), quantity: Number(form.get('quantity')) } });
            showCount(cart);
            view.querySelector('[data-message]').innerHTML = notice(`Added to your cart.`, true);
        } catch (error) {
            view.querySelector('[data-message]').innerHTML = notice(error.message);
        }
    });
}

function totalsTable(t) {
    const rows = [['Subtotal', t.subtotal], t.discount ? ['Discount', -t.discount] : null, ['Shipping', t.shipping], t.tax ? ['Tax', t.tax] : null, ['Total', t.total]].filter(Boolean);
    return `<table class="totals" data-totals>${rows.map(([name, cents]) => `<tr><td>${name}</td><td class="num" data-total="${name.toLowerCase()}">${money(cents, t.currency)}</td></tr>`).join('')}</table>`;
}

async function cart() {
    const c = await api('/cart');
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
    const redo = (promise) => promise.then(() => cart()).catch((error) => { view.querySelector('[data-message]').innerHTML = notice(error.message); });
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
        script.onerror = () => reject(new Error('Stripe.js did not load.'));
        document.head.append(script);
    });
    return stripeJs;
}

async function checkout() {
    const [c, offer] = await Promise.all([api('/cart'), api('/checkout')]);
    if (!c.items_count) {
        location.hash = '#/cart';
        return;
    }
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
    ratesBox.innerHTML = rates(c.shipping);
    ratesBox.addEventListener('change', async (event) => {
        if (event.target.name !== 'rate') return;
        const updated = await api('/cart/select-shipping-rate', { method: 'POST', body: { rate_id: event.target.value } });
        sum.innerHTML = totalsTable(updated.totals);
    });
    view.querySelector('[data-address]').addEventListener('submit', async (event) => {
        event.preventDefault();
        try {
            const updated = await api('/cart/update-customer', { method: 'POST', body: Object.fromEntries(new FormData(event.target)) });
            ratesBox.innerHTML = rates(updated.shipping);
            sum.innerHTML = totalsTable(updated.totals);
            message.innerHTML = notice('Details saved.', true);
        } catch (error) {
            message.innerHTML = notice(error.message);
        }
    });

    let stripe;
    let card;
    let placed = null; // the order placed on the first try, so a declined card can be tried again without a second order
    const payForm = view.querySelector('[data-pay]');
    const cardBox = view.querySelector('[data-card]');
    const choose = async (method) => {
        cardBox.hidden = method !== 'stripe';
        if (method === 'stripe' && !card) {
            const key = offer.payment_methods.find((m) => m.id === 'stripe')?.publishable_key;
            stripe = (await loadStripe())(key);
            card = stripe.elements().create('card');
            card.mount('#card');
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
        button.disabled = true;
        message.innerHTML = '';
        try {
            const method = new FormData(payForm).get('method');
            const phone = view.querySelector('#billing_phone').value;
            let order = placed;
            if (!order) {
                try {
                    order = await api('/checkout', { method: 'POST', body: { payment_method: method, billing_phone: phone } });
                } catch (error) {
                    // The answer was lost on the way: read the order back with the cart token.
                    if (!error.status || error.status >= 500) order = await api('/checkout/order');
                    else throw error;
                }
                placed = order;
            }
            if (order.payment?.type === 'stripe') {
                const confirm = order.payment.intent_type === 'setup' ? stripe.confirmCardSetup : stripe.confirmCardPayment;
                const result = await confirm.call(stripe, order.payment.client_secret, { payment_method: { card } });
                if (result.error) throw new Error(result.error.message);
                order = await api('/checkout/confirm', { method: 'POST', body: { order: order.id, key: order.key, intent_id: order.payment.intent_id } });
            }
            store.cart = '';
            location.hash = `#/thanks/${encodeURIComponent(order.id)}/${encodeURIComponent(order.key)}`;
        } catch (error) {
            message.innerHTML = notice(error.message);
            button.disabled = false;
        }
    });
}

async function thanks(id, key) {
    const order = await api(`/order?order=${encodeURIComponent(id)}&key=${encodeURIComponent(key)}`);
    showCount(null);
    view.innerHTML = `<article class="card" data-order="${esc(order.id)}">
        <h1>Thank you!</h1>
        <p>Order <strong data-number>${esc(order.number)}</strong> is <strong data-payment>${order.paid ? 'paid' : 'waiting for payment'}</strong>. We sent the details to ${esc(order.email)}.</p>
        <table>${order.items.map((i) => `<tr><td>${esc(i.name)} <span class="muted">${esc(i.variation)}</span> × ${i.quantity}</td><td class="num">${money(i.total, order.totals.currency)}</td></tr>`).join('')}</table>
        ${totalsTable(order.totals)}
    </article>`;
}

async function account() {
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
                account();
            } catch (error) {
                message.innerHTML = notice(error.message);
            }
        });
        return;
    }
    try {
        const answer = await api('/customer/orders', { customer: true });
        const orders = answer?.orders?.data || [];
        view.innerHTML = `<h1>Your orders</h1>
            <table data-orders><thead><tr><th>Order</th><th>Status</th><th class="num">Total</th></tr></thead><tbody>
            ${orders.map((o) => `<tr data-order="${esc(o.uuid)}"><td>${esc(o.invoice_no || o.receipt_number || o.uuid)}</td><td>${esc(o.payment_status || o.status)}</td><td class="num">${money(o.total_amount, o.currency)}</td></tr>`).join('') || '<tr><td colspan="3">No orders yet.</td></tr>'}
            </tbody></table><p><button class="quiet" data-sign-out>Sign out</button></p>`;
        view.querySelector('[data-sign-out]').addEventListener('click', async () => {
            await api('/customer/sign-out', { method: 'POST', customer: true }).catch(() => null);
            store.customer = '';
            account();
        });
    } catch (error) {
        if (error.status === 401) {
            store.customer = '';
            account();
            return;
        }
        throw error;
    }
}

async function route() {
    const [, page, ...rest] = location.hash.replace(/^#/, '').split('/');
    try {
        if (page === 'product') await product(decodeURIComponent(rest[0]));
        else if (page === 'cart') await cart();
        else if (page === 'checkout') await checkout();
        else if (page === 'thanks') await thanks(decodeURIComponent(rest[0]), decodeURIComponent(rest[1]));
        else if (page === 'account') await account();
        else await products();
    } catch (error) {
        view.innerHTML = notice(`Something went wrong: ${error.message}`);
    }
}

window.addEventListener('hashchange', route);
route();
api('/cart').then(showCount).catch(() => null);
