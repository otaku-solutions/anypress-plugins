# Headless FluentCart

Open REST routes for running a FluentCart shop from a site built outside WordPress (Next.js or any front end). FluentCart still prices, taxes and records everything; the outside site only shows it.

It follows WooCommerce's Store API: the cart travels in a `Cart-Token` header, and every cart call answers with the whole cart.

- Routes: `/wp-json/fluent-cart/store/v1/`
- Settings: Settings, Headless FluentCart (allowed sites, order webhook address, webhook secret)
- Needs WordPress 6.9+, PHP 8.1+ and FluentCart

## Routes

| Route | What it does |
|---|---|
| `GET /about` | The plugin and FluentCart versions, and the cart header's name |
| `GET /products` | Published products with their variations (`page`, `per_page`, `search`, `category`, `orderby`, `order`; total in `X-WP-Total`) |
| `GET /products/{id or slug}` | One product, with its description, images and categories |
| `GET /categories` | Product categories |
| `GET /cart` | The cart for the `Cart-Token` header (an empty cart without one) |
| `POST /cart/add-item` | `id` (a variation id), `quantity`; starts a cart and answers its `Cart-Token` when there is none |
| `POST /cart/update-item` | `id`, `quantity` (0 takes it out) |
| `POST /cart/remove-item` | `id` |
| `POST /cart/apply-coupon`, `/cart/remove-coupon` | `code` |
| `POST /cart/update-customer` | `billing_email`, `billing_full_name`, `billing_country`, `billing_address_1`... and the `shipping_` ones; tax and shipping rates are worked out again |
| `POST /cart/select-shipping-rate` | `rate_id`, one of the cart's `shipping.rates` |
| `GET /checkout` | The cart and the payment methods it can be paid with (`offline_payment`, `stripe`) |
| `POST /checkout` | `payment_method`, `agree_terms` (when the shop asks for it), and any customer field to change last; places the order through FluentCart's own checkout and answers the order with its `id`, `key` and `payment` step |
| `POST /checkout/confirm` | `order`, `key`, `intent_id`: after Stripe.js confirms the payment, FluentCart asks Stripe and records it |
| `GET /order` | `order`, `key`: the order for the thank-you page |
| `GET /checkout/order` | With the cart's `Cart-Token`: the order that cart became, with its `key` and `payment` step, for when the answer to `POST /checkout` never arrived |

Money is in cents. Send the `Cart-Token` the first add answered on every later cart call; a token with no open cart answers 404.

For Stripe, `payment` is `{"type": "stripe", "client_secret", "intent_id", "publishable_key", "intent_type"}`: confirm it with Stripe.js (`confirmPayment`, or `confirmSetup` for a free trial), then call `/checkout/confirm`. Stripe's webhook to FluentCart records the payment too. When FluentCart's Stripe is set to its hosted checkout, `payment` is `{"type": "redirect", "url"}`: send the shopper to `url`, Stripe's own payment page, which returns them to FluentCart's receipt page. For Cash on Delivery, `payment` is `{"type": "none"}` and the order waits until the shop marks it paid. Keep the order's `id` and `key` for the thank-you page; they are the only way to read it.

## Rate limits

Each visitor (by IP address, and by account when signed in) may place 10 orders, confirm 20 payments, look up 30 orders and change carts 120 times a minute; more answers 429 `headless_fluentcart_too_many_requests` with `Retry-After: 60`. Reading products and carts is not limited. The limits use FluentCart's own rate limiter; change them with the `headless_fluentcart_rate_limits` filter (`place_order`, `confirm`, `order_lookup`, `cart_write`; 0 turns one off).

## Webhooks

With an Order Webhook Address set, the shop POSTs JSON to it when FluentCart creates, marks paid, refunds or cancels an order (`order.created`, `order.paid`, `order.refunded`, `order.canceled`) and when a subscription changes (`subscription.updated`). The body is `{"id", "type", "created", "data": {"order": ...}}` (subscriptions add `data.subscription`), with the same order shape as `GET /order`. Check the `Headless-FluentCart-Signature` header, `t=<unix time>,v1=<hex>`: `v1` is the HMAC-SHA256 of `"<t>.<raw body>"` with the Webhook Secret; refuse old times. Answer 2xx; anything else is tried again after 1, 5 and 30 minutes, 2 hours and 6 hours. `Headless-FluentCart-Delivery` stays the same across tries, so you can skip one you already have.

Other plugins can run the same cart steps in PHP through `HeadlessFluentCart\Cart\CartService` (find a cart with `CartTokens::find()`) and place orders through `HeadlessFluentCart\Checkout\CheckoutService`. To mark an order paid by a Stripe PaymentIntent made outside FluentCart's checkout (one that succeeded on the shop's Stripe account for exactly the order total and pays no other order), call `apply_filters('headless_fluentcart_mark_paid_by_stripe_intent', null, $order, 'pi_...')`; it answers the order, or a `WP_Error` saying why not, and cancels the intent FluentCart made for the order.

## Develop

```
composer install
composer test
```

The Playground check, on an online-store store: `npm run headless-fluentcart` in `scripts/playground`.
