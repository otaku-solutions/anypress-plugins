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

Money is in cents. Send the `Cart-Token` the first add answered on every later cart call; a token with no open cart answers 404.

Other plugins can run the same cart steps in PHP through `HeadlessFluentCart\Cart\CartService` (find a cart with `CartTokens::find()`).

## Develop

```
composer install
composer test
```

The Playground check, on an online-store store: `npm run headless-fluentcart` in `scripts/playground`.
