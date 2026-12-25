# Headless FluentCart

Open REST routes for running a FluentCart shop from a site built outside WordPress (Next.js or any front end). FluentCart still prices, taxes and records everything; the outside site only shows it.

It follows WooCommerce's Store API: the cart travels in a `Cart-Token` header, and every cart call answers with the whole cart.

- Routes: `/wp-json/fluent-cart/store/v1/`
- Settings: Settings, Headless FluentCart (allowed sites, order webhook address, webhook secret)
- Needs WordPress 6.9+, PHP 8.1+ and FluentCart

## Develop

```
composer install
composer test
```
