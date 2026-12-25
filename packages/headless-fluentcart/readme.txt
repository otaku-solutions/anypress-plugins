=== Headless FluentCart ===
Contributors: otakusolutions
Tags: fluentcart, headless, rest api, ecommerce, checkout
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.2.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Run a FluentCart shop from a site built outside WordPress, such as a Next.js site, with FluentCart doing the work.

== Description ==

Headless FluentCart adds open REST routes to your WordPress site so a site built somewhere else can show your products, keep a cart, take payments and show orders, while FluentCart prices, taxes and records everything as it always does.

It follows the same pattern as WooCommerce's Store API: a cart is found by a Cart-Token header, not a WordPress login, and every cart call answers with the whole cart.

Routes start at `/wp-json/fluent-cart/store/v1/`. This version has the products, categories, the cart (items, coupons, the shopper's address and shipping rates), checkout with Cash on Delivery or Stripe, and the order for your thank-you page. More payment methods follow. The cart travels in a `Cart-Token` header, and every cart call answers with the whole cart, as FluentCart prices it.

= Settings =

Settings, Headless FluentCart:

* **Allowed Sites**: the addresses of the sites that may call the routes from a browser. Browsers on any other site are turned away.
* **Order Webhook Address** and **Webhook Secret**: kept for the next version, which will tell your site about paid, refunded and cancelled orders, signed with the secret. Nothing is sent yet.

= External services =

Headless FluentCart sends nothing anywhere itself. When a shopper pays with Stripe, FluentCart's own Stripe payment method talks to Stripe (https://stripe.com) with the keys you set in FluentCart, as it does on FluentCart's own checkout page: it makes the payment, and Headless FluentCart asks it to check a payment with Stripe and to cancel a payment that another one replaced. Stripe's terms: https://stripe.com/legal/ssa, privacy policy: https://stripe.com/privacy.

Headless FluentCart is not made by or connected with the makers of FluentCart.

== Changelog ==

= 0.2.0 =
* Checkout: the payment methods for a cart, placing the order with Cash on Delivery or Stripe, confirming a Stripe payment, and the order for the thank-you page.
* Other plugins can mark an order paid by a Stripe payment made outside FluentCart's checkout.

= 0.1.0 =
* First version: settings, allowed sites, the products and categories, and the cart with coupons, the shopper's address and shipping rates.
