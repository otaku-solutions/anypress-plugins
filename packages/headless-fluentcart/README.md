# Headless FluentCart

Open REST routes for running a FluentCart shop from a site built outside WordPress (Next.js or any front end). FluentCart still prices, taxes and records everything; the outside site only shows it.

It follows WooCommerce's Store API: the cart travels in a `Cart-Token` header, and every cart call answers with the whole cart.

- Routes: `/wp-json/headless-fluentcart/v1/`
- Settings: Settings, Headless FluentCart (allowed sites, order webhook address, webhook secret)
- Needs WordPress 6.9+, PHP 8.1+ and FluentCart
- Download: the newest `headless-fluentcart-v*` release on this repository's Releases page (`headless-fluentcart.zip`, with `SHA256SUMS`)
- Updates: WordPress offers new releases on its Plugins and Updates screens, like any other plugin (see Updates)

## Set up the shop

1. In WordPress, Plugins, Add New, Upload Plugin: upload `headless-fluentcart.zip` and activate it. FluentCart must be active first.
2. Set up FluentCart as usual: products, tax, shipping, coupons, and the payment methods you want (Cash on Delivery, Stripe, PayPal and FluentCart's free Stripe Managed Payments add-on work through these routes; others can be asked for). Everything the outside site shows comes from these settings.
3. Settings, Headless FluentCart:
   - **Allowed Sites**: the address of every site that calls the routes from a browser, one per line, like `https://shop.example.com`. Only `https`, apart from `localhost`. A browser on any other site gets 403. Calls from a server (no `Origin` header) are not checked.
   - **Order Webhook Address**: optional. Where the shop tells your site about new, paid, refunded and cancelled orders (see Webhooks).
   - **Webhook Secret**: made when you save. Copy it to your site so it can check each webhook. Tick "Make a new secret when I save" to change it.
4. For Stripe, keep FluentCart's own Stripe webhook set up in Stripe as FluentCart's settings show it: Stripe tells FluentCart about payments that finish later. For PayPal, connect it in FluentCart with its Smart Buttons checkout and keep FluentCart's PayPal webhook: PayPal tells FluentCart about renewals, refunds and payments it held for review.
5. Open `/wp-json/headless-fluentcart/v1/about` on the shop: it answers the plugin and FluentCart versions when everything is on.

The shop keeps working as a normal WordPress shop too: its own pages, checkout and customer portal stay as they are.

## Build a front end

A browser on an allowed site, or your own server, calls the routes with `fetch`. A whole working example, in plain JavaScript with no build step, is `scripts/playground/headless-shop` in this repository: products, a cart, checkout with Cash on Delivery, Stripe or PayPal, the thank-you page and a signed-in account page.

```js
const api = 'https://wp.example.com/wp-json/headless-fluentcart/v1';
let cartToken = localStorage.getItem('cartToken');

async function call(path, options = {}) {
  const headers = { 'Content-Type': 'application/json', ...(cartToken ? { 'Cart-Token': cartToken } : {}) };
  const res = await fetch(api + path, { ...options, headers });
  const token = res.headers.get('Cart-Token');
  if (token) localStorage.setItem('cartToken', (cartToken = token));
  if (!res.ok) throw await res.json(); // { code, message, data: { status } }
  return res.json();
}

const products = await call('/products?per_page=12');
const cart = await call('/cart/items', { method: 'POST', body: JSON.stringify({ id: products[0].variations[0].id, quantity: 1 }) });
await call('/cart/customer', { method: 'PATCH', body: JSON.stringify({ billing_email: 'ana@example.com', billing_full_name: 'Ana Ruiz', billing_country: 'US' }) });
const { payment_methods } = await call('/checkout');
const order = await call('/checkout', { method: 'POST', body: JSON.stringify({ payment_method: 'offline_payment' }) });
// Keep order.id and order.key for the thank-you page: GET /order?order=<id>&key=<key>
```

Things to get right:

- Keep the `Cart-Token` in the browser (local storage) and send it on every cart and checkout call. When a cart call answers 404, the cart has become an order or expired: first ask `GET /checkout/order` with the same token, and go to that order if it answers one; only then forget the token and start a new cart.
- Show the totals the cart answers. Don't add up prices in the front end: FluentCart works out coupons, tax and shipping.
- After `POST /checkout`, keep the cart token until the order is paid (or, for Cash on Delivery, until you have the order). If the answer never arrives, or the shopper reloads before Stripe.js or PayPal has confirmed the payment, `GET /checkout/order` with the same token gives the order back with its payment step, so a shopper is never charged twice.
- With Stripe, load Stripe.js with the `publishable_key` from `GET /checkout`, confirm the payment the order answers, then call `POST /checkout/confirm`.
- With Stripe Managed Payments (FluentCart's free add-on, where Stripe is the seller of record and handles sales tax), place the order, then send the shopper to the order's `payment.url`, Stripe's own checkout page. Stripe sends them back to FluentCart's receipt page, which records the payment; `POST /checkout/confirm` with just `order` and `key` records it too, and the add-on's own Stripe webhook catches anything later. Stripe offers it for digital products only, so it isn't listed for a cart that ships; where it is listed, the add-on takes plain Stripe's place, as on FluentCart's own checkout. It needs FluentCart's Checkout and Receipt pages, which FluentCart makes when it is set up: Stripe sends the shopper back to the Receipt page after paying, and to the Checkout page if they leave Stripe's page. Without a Checkout page, Stripe refuses the order.
- With PayPal, place the order first, then load PayPal's JavaScript SDK from the order's `payment.sdk_url` and draw PayPal's buttons; when the buyer approves, call `POST /checkout/confirm` with the id the buttons give back. The shop takes the money itself when it confirms, so don't capture in the browser. PayPal's buttons include its Debit or Credit Card button, so shoppers can pay by card without a PayPal account. A free trial where FluentCart bills renewals itself (the `setup` flow below) also needs FluentCart's Checkout page: without one, PayPal refuses to save the buyer's PayPal.
- For each webhook, check its signature, save it (or queue it) where it can't be lost, and only then answer 2xx; answer an error when saving fails, so the shop tries again. Skip a `Headless-FluentCart-Delivery` you have already handled.

## Routes

| Route | What it does |
|---|---|
| `GET /about` | The plugin and FluentCart versions, and the cart header's name |
| `GET /products` | Published products with their variations (`page`, `per_page`, `search`, `category`, `orderby`, `order`; total in `X-WP-Total`) |
| `GET /products/{id or slug}` | One product, with its description, images and categories |
| `GET /categories` | Product categories |
| `GET /products/{id or slug}/reviews` | The product's approved reviews (`page`, `per_page`, `rating`, `verified`, `sort_by` `created_at` or `rating`, `sort_order`) |
| `GET /products/{id or slug}/reviews/summary` | Its average rating, the count of each star, and whether the visitor (or the customer of a `Customer-Token`) may review it |
| `POST /products/{id or slug}/reviews` | `content`, `rating`, `title`; send the `Customer-Token` for a signed-in customer, or `reviewer_name` and `reviewer_email` for a guest. FluentCart's review settings decide who may review (by default, customers who bought it) and whether a review waits for approval |
| `GET /cart` | The cart for the `Cart-Token` header (an empty cart without one) |
| `POST /cart/items` | `id` (a variation id), `quantity`; starts a cart and answers its `Cart-Token` when there is none |
| `PATCH /cart/items/{id}` | `quantity` (0 takes it out); `id` is the variation id |
| `DELETE /cart/items/{id}` | Takes the item out |
| `POST /cart/coupons` | `code` |
| `DELETE /cart/coupons/{code}` | Takes the coupon off |
| `PATCH /cart/customer` | `billing_email`, `billing_full_name`, `billing_country`, `billing_address_1`... and the `shipping_` ones; tax and shipping rates are worked out again |
| `PUT /cart/shipping-rate` | `rate_id`, one of the cart's `shipping.rates` |
| `GET /checkout` | The cart and the payment methods it can be paid with (`offline_payment`, `stripe`, `paypal`, `stripe_managed_payments`); the Stripe method carries the shop's `publishable_key` for Stripe.js, and the PayPal one its `client_id` |
| `POST /checkout` | `payment_method`, `agree_terms` (when the shop asks for it), and any customer field to change last; places the order through FluentCart's own checkout and answers the order with its `id`, `key` and `payment` step |
| `POST /checkout/confirm` | `order`, `key`, and for Stripe `intent_id`: after Stripe.js confirms the payment, FluentCart asks Stripe and records it. For Stripe Managed Payments, nothing more: the add-on asks Stripe about the order's checkout. For PayPal, the id PayPal's buttons gave back instead: `paypal_order_id`, `paypal_subscription_id` or `paypal_setup_token`; FluentCart asks PayPal, checks the approval belongs to this order, takes the money and records it |
| `GET /order` | `order`, `key`: the order for the thank-you page |
| `GET /checkout/order` | With the cart's `Cart-Token`: the order that cart became, with its `key` and `payment` step, for when the answer to `POST /checkout` never arrived |
| `POST /customer/sign-in` | `email` and `password`, or `email` and `code`: answers `{"token", "expires_in"}`. `email` alone emails a 6-digit code (15 minutes, 5 tries) and answers 202 whether or not the address has an account. A code also signs in someone who only bought as a guest: FluentCart makes their account from their customer record |
| `POST /customer/sign-out` | Ends the `Customer-Token` sent with it |
| `GET /customer` | The signed-in customer's profile |
| `PATCH /customer` | `first_name`, `last_name`: changes the customer's name (the email stays the account's) |
| `POST /customer/addresses` | `type` (`billing` or `shipping`), `name`, `address_1`, `address_2`, `city`, `state`, `postcode`, `country`, `label`, `company_name`, `vat_number`: saves an address |
| `PUT /customer/addresses/{id}` | The same fields: changes a saved address |
| `POST /customer/addresses/{id}/primary` | `type`: makes it the primary billing or shipping address |
| `DELETE /customer/addresses/{id}` | Deletes a saved address |
| `GET /customer/downloads` | Files from the customer's paid orders (`page`, `per_page`, `search`), each with a signed download link that works for an hour |
| `GET /customer/orders`, `/customer/orders/{id}` | Their orders (`page`, `per_page`), and one order with its items, payments and downloads |
| `GET /customer/subscriptions`, `/customer/subscriptions/{id}` | Their subscriptions, and one subscription |
| `GET /customer/reviews` | The customer's reviews; `type=pending` lists what they bought and have not reviewed yet |
| `POST /customer/subscriptions/{id}/pause`, `/resume` | Pauses and resumes a subscription, where FluentCart allows it: subscriptions the shop bills itself, or a payment method that can pause; otherwise FluentCart's reason comes back as an error |
| `POST /customer/subscriptions/{id}/cancel` | Turns off auto-renew, in FluentCart and at Stripe or PayPal |
| `POST /customer/subscriptions/{id}/payment-method` | `payment_method_id` (a card made with Stripe.js): checked with Stripe, then put on the subscription. When the bank wants the shopper to confirm, answers `{"status": "requires_action", "client_secret"}`: confirm it with Stripe.js (`confirmCardSetup`) and send the call again with `verified: true`. The shop asks Stripe that the confirmation succeeded before saving the card; until it has, the answer is 422 `headless_fluentcart_card_not_confirmed` |

Money is in cents. Send the `Cart-Token` the first add answered on every later cart call; a token with no open cart answers 404.

For Stripe, `payment` is `{"type": "stripe", "client_secret", "intent_id", "publishable_key", "intent_type"}`: confirm it with Stripe.js (`confirmPayment`, or `confirmSetup` for a free trial), then call `/checkout/confirm`. Stripe's webhook to FluentCart records the payment too. When FluentCart's Stripe is set to its hosted checkout, `payment` is `{"type": "redirect", "url"}`: send the shopper to `url`, Stripe's own payment page, which returns them to FluentCart's receipt page. Stripe Managed Payments answers the same `{"type": "redirect", "url"}`; when reading the order back gives `{"type": "none"}` instead (the order is paid, or Stripe's page has expired), look at the order's `paid` rather than sending the shopper anywhere. For PayPal, `payment` is `{"type": "paypal", "flow", "client_id", "sdk_url", ...}`, by `flow`: `order` carries `paypal_order_id` (return it from the buttons' `createOrder`, then confirm with `paypal_order_id: data.orderID`); `subscription` carries `plan_id`, `custom_id` and `brand_name` (call `actions.subscription.create({plan_id, custom_id})` in `createSubscription`, then confirm with `paypal_subscription_id: data.subscriptionID`); `setup`, for a free trial when FluentCart bills renewals itself, carries `setup_token_id` and `user_id_token` (load the SDK with `data-user-id-token`, return the token from `createVaultSetupToken`, then confirm with `paypal_setup_token: data.vaultSetupToken`). PayPal's webhook to FluentCart records later payments. For Cash on Delivery, `payment` is `{"type": "none"}` and the order waits until the shop marks it paid. Keep the order's `id` and `key` for the thank-you page; they are the only way to read it.

## Customer accounts

The `/customer` routes need a `Customer-Token` header with the token from `/customer/sign-in`. A token lasts 30 days (the `headless_fluentcart_customer_token_ttl` filter changes it), ends on sign-out, and every token of an account ends when its password changes, however it is changed. The account routes are FluentCart's own customer portal routes run as that customer, so they answer what FluentCart's portal shows, in the same shape; an account whose email is not confirmed yet gets 403 `headless_fluentcart_confirm_email` until it signs in with a code.

Early renewal and plan upgrades are FluentCart Pro features, so they are not routes here yet.

## Rate limits

Each visitor (by IP address, and by account when signed in) may place 10 orders, confirm 20 payments, look up 30 orders, change carts 120 times, sign in 10 times, read their account 60 times and change their account, subscriptions or reviews 20 times a minute; more answers 429 `headless_fluentcart_too_many_requests` with `Retry-After: 60`. Reading products and carts is not limited. The limits use FluentCart's own rate limiter; change them with the `headless_fluentcart_rate_limits` filter (`place_order`, `confirm`, `order_lookup`, `cart_write`, `sign_in`, `account`, `account_write`; 0 turns one off).

## Webhooks

With an Order Webhook Address set, the shop POSTs JSON to it when FluentCart creates, marks paid, refunds or cancels an order (`order.created`, `order.paid`, `order.refunded`, `order.canceled`) and when a subscription changes (`subscription.updated`). The body is `{"id", "type", "created", "data": {"order": ...}}` (subscriptions add `data.subscription`), with the same order shape as `GET /order`. Check the `Headless-FluentCart-Signature` header, `t=<unix time>,v1=<hex>`: `v1` is the HMAC-SHA256 of `"<t>.<raw body>"` with the Webhook Secret; refuse old times. Answer 2xx; anything else is tried again after 1, 5 and 30 minutes, 2 hours and 6 hours. `Headless-FluentCart-Delivery` stays the same across tries, so you can skip one you already have.

Other plugins can run the same cart steps in PHP through `HeadlessFluentCart\Cart\CartService` (find a cart with `CartTokens::find()`) and place orders through `HeadlessFluentCart\Checkout\CheckoutService`. To mark an order paid by a Stripe PaymentIntent made outside FluentCart's checkout (one that succeeded on the shop's Stripe account for exactly the order total and pays no other order), call `apply_filters('headless_fluentcart_mark_paid_by_stripe_intent', null, $order, 'pi_...')`; it answers the order, or a `WP_Error` saying why not, and cancels the intent FluentCart made for the order.

## Updates

The plugin's header names this repository as its update source (`Update URI`), so WordPress asks it, not wordpress.org, about new versions. Twice a day WordPress reads the repository's public releases, and when a newer `headless-fluentcart-v*` release is there, the Plugins and Updates screens offer it as usual, auto-updates included. Before installing, the plugin downloads the release's `headless-fluentcart.zip`, `SHA256SUMS` and `headless-fluentcart.zip.sig`, and installs it only when the zip matches its checksum and the signature is good for that exact version and file; otherwise the update stops with an error and the plugin stays as it was.

## Develop

```
composer install
composer test
```

The Playground check, on an online-store store: `npm run headless-fluentcart` in `scripts/playground`.
