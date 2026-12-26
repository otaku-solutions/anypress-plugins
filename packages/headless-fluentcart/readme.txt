=== Headless FluentCart ===
Contributors: otakusolutions
Tags: fluentcart, headless, rest api, ecommerce, checkout
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.4.1
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Run a FluentCart shop from a site built outside WordPress, such as a Next.js site, with FluentCart doing the work.

== Description ==

Headless FluentCart adds open REST routes to your WordPress site so a site built somewhere else can show your products, keep a cart, take payments and show orders, while FluentCart prices, taxes and records everything as it always does.

It follows the same pattern as WooCommerce's Store API: a cart is found by a Cart-Token header, not a WordPress login, and every cart call answers with the whole cart.

Routes start at `/wp-json/fluent-cart/store/v1/`. This version has the products, categories, the cart (items, coupons, the shopper's address and shipping rates), checkout with Cash on Delivery or Stripe, the order for your thank-you page, signed webhooks when orders change, and customer accounts (sign-in with a password or an emailed code, orders, subscriptions, turning off auto-renew and changing the card). More payment methods follow. The cart travels in a `Cart-Token` header, and every cart call answers with the whole cart, as FluentCart prices it.

= Settings =

Settings, Headless FluentCart:

* **Allowed Sites**: the addresses of the sites that may call the routes from a browser. Browsers on any other site are turned away.
* **Order Webhook Address** and **Webhook Secret**: where to tell your site about new, paid, refunded and cancelled orders and subscription changes (`order.created`, `order.paid`, `order.refunded`, `order.canceled`, `subscription.updated`). Each is a JSON POST with a `Headless-FluentCart-Signature` header, `t=<time>,v1=<HMAC-SHA256 of "<time>.<body>" with the secret>`. A webhook your site does not take with a 2xx answer is tried again after 1, 5 and 30 minutes, 2 hours and 6 hours.

= External services =

Headless FluentCart sends data to one place itself: the Order Webhook Address you enter, which should be your own site. It sends the order or subscription that changed (items, totals, status and the buyer's email). Nothing is sent while the address is empty. When a shopper pays with Stripe, FluentCart's own Stripe payment method talks to Stripe (https://stripe.com) with the keys you set in FluentCart, as it does on FluentCart's own checkout page: it makes the payment, and Headless FluentCart asks it to check a payment with Stripe and to cancel a payment that another one replaced. Stripe's terms: https://stripe.com/legal/ssa, privacy policy: https://stripe.com/privacy.

Headless FluentCart is not made by or connected with the makers of FluentCart.

== Changelog ==

= 0.4.1 =
* GET /checkout gives the Stripe publishable key with the Stripe method, so a front end can show Stripe's card field before the order is placed.

= 0.4.0 =
* Customer accounts: sign in with a password or an emailed code for a customer token, then the customer's profile, orders and subscriptions, through FluentCart's own customer portal.
* Customers can turn off a subscription's auto-renew and put a new card on it.

= 0.3.0 =
* Rate limits on placing orders, confirming payments, order lookups and cart changes, with FluentCart's own rate limiter.
* An order can be read back with its cart's token when the checkout answer was lost.

= 0.2.0 =
* Checkout: the payment methods for a cart, placing the order with Cash on Delivery or Stripe, confirming a Stripe payment, and the order for the thank-you page.
* Other plugins can mark an order paid by a Stripe payment made outside FluentCart's checkout.
* Signed order and subscription webhooks to your site, tried again when it does not answer.

= 0.1.0 =
* First version: settings, allowed sites, the products and categories, and the cart with coupons, the shopper's address and shipping rates.
