=== Headless FluentCart ===
Contributors: otakusolutions
Tags: fluentcart, headless, rest api, ecommerce, checkout
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.8.1
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Run a FluentCart shop from a site built outside WordPress, such as a Next.js site, with FluentCart doing the work.

== Description ==

Headless FluentCart adds open REST routes to your WordPress site so a site built somewhere else can show your products, keep a cart, take payments and show orders, while FluentCart prices, taxes and records everything as it always does.

It follows the same pattern as WooCommerce's Store API: a cart is found by a Cart-Token header, not a WordPress login, and every cart call answers with the whole cart.

Routes start at `/wp-json/headless-fluentcart/v1/`. This version has the products, categories, the cart (items, coupons, the shopper's address and shipping rates), checkout with Cash on Delivery, Stripe, PayPal or Stripe Managed Payments, the order for your thank-you page, signed webhooks when orders change, customer accounts (sign-in with a password or an emailed code, orders, downloads, the customer's name and saved addresses, subscriptions with pausing, resuming, turning off auto-renew and changing the card), and product reviews. Other payment methods are added on request. The cart travels in a `Cart-Token` header, and every cart call answers with the whole cart, as FluentCart prices it.

= Settings =

Settings, Headless FluentCart:

* **Allowed Sites**: the addresses of the sites that may call the routes from a browser. Browsers on any other site are turned away.
* **Order Webhook Address** and **Webhook Secret**: where to tell your site about new, paid, refunded and cancelled orders and subscription changes (`order.created`, `order.paid`, `order.refunded`, `order.canceled`, `subscription.updated`). Each is a JSON POST with a `Headless-FluentCart-Signature` header, `t=<time>,v1=<HMAC-SHA256 of "<time>.<body>" with the secret>`. A webhook your site does not take with a 2xx answer is tried again after 1, 5 and 30 minutes, 2 hours and 6 hours.

== Installation ==

1. Upload `headless-fluentcart.zip` in Plugins, Add New, Upload Plugin, and activate it. FluentCart must be active.
2. Set up FluentCart as usual: products, tax, shipping, coupons and payment methods. Cash on Delivery, Stripe, PayPal and FluentCart's free Stripe Managed Payments add-on work through the routes.
3. In Settings, Headless FluentCart, add the address of the site that will call the routes from a browser, like `https://shop.example.com`, under Allowed Sites. Add an Order Webhook Address if your site should hear about orders, and copy the Webhook Secret to it.
4. Open `/wp-json/headless-fluentcart/v1/about` on your site: it shows the plugin and FluentCart versions when everything is on.

The full list of routes, with what each takes and answers, is in the plugin's README.md.

== Frequently Asked Questions ==

= Does my WordPress shop still work? =

Yes. FluentCart's own pages, checkout and customer portal keep working. Headless FluentCart only adds routes next to them.

= Which payment methods work? =

Cash on Delivery, Stripe (card payments, subscriptions and free trials, and FluentCart's hosted Stripe checkout) and PayPal (one-time payments, PayPal subscriptions, and free trials that save the buyer's PayPal), and FluentCart's free Stripe Managed Payments add-on (Stripe's own checkout page, with Stripe as the seller of record, for digital products). Other payment methods are added when shops ask for them.

= How do shoppers sign in? =

With their FluentCart account's password, or with a 6-digit code emailed to them. A code also works for someone who has only bought as a guest. The front end keeps the customer token it gets back and sends it in a `Customer-Token` header.

= How does it update? =

WordPress offers each new release on its Plugins and Updates screens, from this plugin's GitHub releases. An update is installed only when the download matches its published checksum and signature.

= Is it safe to open these routes? =

The routes only do what a shopper can do on FluentCart's own checkout page. Browsers on sites you have not allowed are turned away, a cart is only reachable with its token, an order only with its key, and placing orders, signing in and the other writes are rate limited per visitor.

= External services =

Headless FluentCart sends data to two places itself. For updates, WordPress's own update check (about twice a day) and the Plugins screen ask GitHub (https://github.com) for this plugin's public releases at https://api.github.com/repos/otaku-solutions/anypress-plugins/releases, and an update downloads its files from github.com; these requests name only the plugin and its version, not your site, and no shop or shopper data is sent. GitHub's terms: https://docs.github.com/site-policy/github-terms/github-terms-of-service, privacy statement: https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement. The other is the Order Webhook Address you enter, which should be your own site. It sends the order or subscription that changed (items, totals, status and the buyer's email). Nothing is sent while the address is empty. When a shopper pays with Stripe, FluentCart's own Stripe payment method talks to Stripe (https://stripe.com) with the keys you set in FluentCart, as it does on FluentCart's own checkout page: it makes the payment, and Headless FluentCart asks it to check a payment with Stripe and to cancel a payment that another one replaced. Stripe's terms: https://stripe.com/legal/ssa, privacy policy: https://stripe.com/privacy. When a shopper pays with PayPal, FluentCart's own PayPal payment method talks to PayPal (https://www.paypal.com) with the keys you set in FluentCart in the same way, and Headless FluentCart asks it to check and take a payment the shopper approved. PayPal's terms and privacy policy are linked at the foot of https://www.paypal.com. With FluentCart's Stripe Managed Payments add-on, that add-on talks to Stripe with its own keys, and Headless FluentCart asks it to check the shopper's Stripe checkout.

Headless FluentCart is not made by or connected with the makers of FluentCart.

== Changelog ==

= 0.8.1 =
* PayPal: confirming an order with a PayPal payment made for another order is now refused (402), instead of answering as if it went through with the order left unpaid.

= 0.8.0 =
* The routes moved to their own address, `/wp-json/headless-fluentcart/v1/` (they were under `/wp-json/fluent-cart/store/v1/`). Change the address your front end calls.
* The cart routes now follow WordPress's REST style: `POST /cart/items` adds, `PATCH` and `DELETE /cart/items/{id}` change and take out, `POST /cart/coupons` and `DELETE /cart/coupons/{code}`, `PATCH /cart/customer` and `PUT /cart/shipping-rate`. The old `/cart/add-item`-style routes are gone.
* Customer accounts: downloads with signed links, name changes, saved addresses (add, change, make primary, delete), and pausing and resuming subscriptions where FluentCart allows it.
* Product reviews: read a product's reviews and rating summary, and write one as a signed-in customer or a guest, under FluentCart's own review settings.
* Updates: WordPress offers new releases from GitHub on its Plugins screen, and installs one only when its checksum and signature are good.

= 0.7.0 =
* Stripe Managed Payments: with FluentCart's free add-on, a front end sends the shopper to Stripe's own checkout page, and the add-on records the payment.

= 0.6.0 =
* PayPal: a front end shows PayPal's own buttons and confirms through FluentCart's PayPal code, for one-time payments, PayPal subscriptions and free trials that save the buyer's PayPal.
* GET /checkout gives the PayPal client id with the PayPal method.

= 0.5.0 =
* First published release, as a zip on the plugin's GitHub releases.
* Setup steps, a front-end quick start and answers to common questions in the readme.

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
