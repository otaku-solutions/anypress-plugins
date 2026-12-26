# Headless FluentCart test shop

A small shop built outside WordPress on Headless FluentCart's routes, in plain HTML, CSS and JavaScript with no build step. It shows the whole path a front end takes:

- products and a product page with its options,
- a cart kept by the `Cart-Token` header (quantities, a coupon, the shopper's address and a shipping rate),
- checkout with Cash on Delivery or a Stripe card (Stripe.js's card field, `confirmCardPayment` or `confirmCardSetup`, then `POST /checkout/confirm`), trying a declined card again without placing a second order,
- PayPal: the order is placed first, then PayPal's own buttons (its JavaScript SDK from the order's `payment.sdk_url`) approve it and `POST /checkout/confirm` takes the money,
- the thank-you page, read with the order's id and key,
- an account page signed in with an emailed code (`Customer-Token`), listing the customer's orders.

To try it against a FluentCart shop, serve this folder from any address, add that address to Headless FluentCart's allowed sites, and open it with the shop's address in `?api=`:

```
https://your-front-end.example/?api=https://your-wordpress-shop.example
```

`npm run headless-fluentcart` in `scripts/playground` opens it in a real browser against a Playground store and places orders through it.
