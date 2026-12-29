=== Otaku Migration for Fluent ===
Contributors: otakusolutions
Tags: migration, fluentcrm, fluent forms, fluentcommunity, fluentbooking
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.19.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Moves your forms, shop, contacts, bookings, help desk, affiliates, community, courses and members into the Fluent plugins, with an undo.

== Description ==

Each switch copies one plugin's data into the Fluent plugin that replaces it, using the Fluent plugin's own importer where it has one:

* Forms: Contact Form 7, WPForms, Ninja Forms and Gravity Forms into Fluent Forms, with entries, and the pages that show them.
* Shop: WooCommerce into FluentCart, with the FluentCart Migrator add-on.
* Digital shop: Easy Digital Downloads 3 into FluentCart, with the FluentCart Migrator add-on, and the pages that show it.
* SureCart: a SureCart store into FluentCart, read through the SureCart plugin: products and prices, customers, paid orders and active subscriptions. A subscription whose card SureCart saved in Stripe keeps charging that card from FluentCart when FluentCart's Stripe is connected to the same Stripe account; others are paid by invoice.
* StudioCart: a StudioCart shop into FluentCart, read from StudioCart's own data (it works with StudioCart switched off): products and payment plans, customers, paid orders and active Stripe subscriptions. Stripe keeps charging those subscriptions, and FluentCart records each renewal once its Stripe is connected to the same Stripe account.
* ARMember: ARMember members into FluentCart without resetting their dates, read from ARMember's own data (it works with ARMember switched off): paid plans, members with their mailing addresses, past payments, and running subscriptions with their start date, next due date and renewals paid. Stripe subscriptions keep charging in Stripe; ones members pay each period are billed by FluentCart from their next due date.
* Form subscriptions: Fluent Forms' Stripe subscriptions into FluentCart, with their payments: a draft product per form, the subscribers as customers, and each subscription with the same Stripe subscription id, which Stripe keeps charging. The forms keep working in Fluent Forms.
* Contacts: WooCommerce buyers, MailPoet and Newsletter subscribers into FluentCRM.
* Help desk: Awesome Support, SupportCandy or JS Help Desk into Fluent Support.
* Affiliates: AffiliateWP, Affiliates Manager, Solid Affiliate, SliceWP or Ultimate Affiliate Pro into FluentAffiliate.
* Community: BuddyPress or BuddyBoss into FluentCommunity.
* bbPress: bbPress forums into FluentCommunity, read from bbPress's own data (it works with bbPress switched off): categories as space groups, forums as spaces with their moderators and members, topics as posts (sticky and closed ones stay so), replies as comments, topic tags as topics and favourites as bookmarks, each with its author and date.
* Courses: LearnDash, Tutor LMS or LifterLMS into FluentCommunity courses, with students and their progress. Paid one-time orders from Tutor LMS's and LifterLMS's own checkouts come into FluentCart (when it is active) with their dates, amounts and refunds, so FluentCart's reports show each course's past sales, and each sold course gets a FluentCart product that enrols new buyers. Students keep their enrolment and completion dates, and buyers are tagged in FluentCRM.
* Circle: a Circle community into FluentCommunity, through Circle's Admin API.
* Skool: a Skool group's members into FluentCommunity, from the members CSV you export from the group's Members tab, with their answers to the membership questions in FluentCRM. Nothing signs in to Skool. Skool has no export for the classroom or posts, so those are rebuilt in FluentCommunity.
* Calendly: a Calendly account into FluentBooking, through Calendly's API: availability schedules, event types and upcoming bookings.
* MemberPress: active members into FluentCommunity spaces and courses, with FluentCRM tags. Tick billing and active Stripe subscriptions move to FluentCart, where they keep renewing in Stripe; PayPal and other gateways stay in MemberPress.

Open Tools > Migrate to Fluent. Check says what would come across, what can't, and anything in the way, and changes nothing. Switch runs it. Undo takes out what the switch added; check the Fluent plugin afterwards if you added to it by hand since. The old plugin and its data are never changed, and emails are held while a switch runs, so nobody gets a welcome email for a copied account. Take a backup before you switch.

The same switches run from WP-CLI (`wp otaku-migration course switch --dry-run`, `wp otaku-migration forms switch`, and so on). They run only for an administrator signed in to this site or a WP-CLI user on its server; the plugin registers no WordPress abilities and no REST routes for them.

Install and turn on the Fluent plugin a switch copies into first (and, for the shop, FluentCart's free Migrator add-on). The switches never turn plugins on or off; Check says which one is still off.

On websites hosted by Otaku Solutions the switches are already built in, and this plugin does nothing.

= Source code =

All the code is plain, readable PHP, with nothing compiled or minified.

== External services ==

This plugin connects to outside services only when you run a switch that needs one: Circle for the Circle switch, Calendly for the Calendly switch, and SureCart and Stripe for the SureCart switch.

* **Circle** (circle.so), through Circle's Admin API at `https://app.circle.so/api/admin/v2/`. It is used to read your Circle community (spaces, members, posts, comments and courses) so the switch can copy them into FluentCommunity. Requests are sent only when an administrator runs Check or Switch for Circle, and they carry the Admin API token the administrator types in, which is used for that run only and never saved. Nothing is sent to Circle beyond those read requests. Circle's terms: https://circle.so/terms , privacy policy: https://circle.so/privacy

* **Calendly** (calendly.com), through Calendly's API at `https://api.calendly.com/`. It is used to read your Calendly account (your user, availability schedules, event types, upcoming scheduled events and their invitees) so the switch can copy them into FluentBooking. Requests are sent only when an administrator runs Check or Switch for Calendly, and they carry the personal access token the administrator types in, which is used for that run only and never saved. Nothing is sent to Calendly beyond those read requests. Calendly's terms: https://calendly.com/legal/customer-terms-conditions , privacy notice: https://calendly.com/legal/privacy-notice

* **SureCart** (surecart.com). The SureCart switch reads your store through the SureCart plugin you already have, which asks SureCart's API at `https://api.surecart.com/v1/` with the connection saved in SureCart's settings. It reads your products, prices, customers, paid orders, active subscriptions and customer email settings so the switch can copy them into FluentCart. The one change it makes in SureCart: each subscription that moved is set to end with its current period (no refund), unless you untick that box, and Undo sets them to renew again. It also downloads each paid order's invoice PDF from `https://app.surecart.com/statements/orders/`, the address SureCart gives for it, sending only that address. Requests are sent only when an administrator runs Check, Switch or Undo for SureCart, and for invoices left to download, a few a minute afterwards. SureCart's terms: https://surecart.com/terms-and-conditions/ , privacy policy: https://surecart.com/privacy-policy/

* **Stripe** (stripe.com). For each subscription whose card SureCart saved in Stripe, the SureCart switch asks Stripe's API at `https://api.stripe.com/v1/` (through FluentCart's own Stripe settings and secret key) which Stripe customer the saved card belongs to, so FluentCart can charge it at renewal. It sends only the saved card's Stripe id, only when an administrator runs Switch for SureCart, and only if FluentCart's Stripe is connected. Nothing is charged or changed in Stripe by the switch. Stripe's terms: https://stripe.com/legal/ssa , privacy policy: https://stripe.com/privacy

No other switch sends anything off your site. The Skool switch reads only the CSV file you upload, which is used for that run and never saved. The Shop switch links to FluentCart's own page for its free Migrator add-on but never downloads it; you install it yourself.

== Screenshots ==

1. Tools > Migrate to Fluent: what this site holds comes first, then the switches that read an online service, then the rest.
2. One switch at a time: Check says what would come across and changes nothing, then Switch, then Undo if needed.

== Changelog ==

= 1.19.0 =
* ARMember: FluentCart's Customers list now shows the city, state, postcode and country of members whose address came across (it showed "No billing address provided" though the customer's own page had the address).
* ARMember: plans that lapsed in ARMember but are still listed on the member (suspended after a failed payment, overdue, or past their grace period) no longer become active FluentCart subscriptions. Their past payments still come across as orders, and the switch names them.

= 1.18.0 =
* ARMember: put a plan's members into a FluentCart product you made yourself instead of a new draft product, for example several ARMember plans into one product's variations. Make the product and its variations in FluentCart first; Check lists your ARMember plans and the FluentCart variations with their ids, and you enter plan id:variation id pairs. Members keep their own price, start date and next due date. A plan can go into a variation billed on the same period (or a one-time variation for a one-time plan), and Undo leaves your product in place.

= 1.17.0 =
* ARMember: members' mailing addresses now come across as their billing and shipping addresses in FluentCart. They are read from the profile fields you added in ARMember, found by their label ("Mailing Address", "Street", "City", "State", "Zip", or one "City, State, Zip" field), and Check names the fields it will use. A customer who already has an address in FluentCart keeps it, and Undo takes the new addresses out again.

= 1.16.2 =
* The WordPress.org Preview now opens in every browser and starts on the Courses switch. Nothing in the plugin changed.

= 1.16.1 =
* The plugin page on WordPress.org can now open a Preview: a WordPress site in your browser with a sample Tutor LMS course and three students, ready to move into FluentCommunity with Check, Switch and Undo. Nothing in the plugin changed.

= 1.16.0 =
* bbPress: a new switch moves bbPress forums into FluentCommunity, read from what bbPress keeps in WordPress so it works with bbPress switched off. Categories become space groups and forums become spaces with the same privacy (hidden forums become secret spaces, a forum inside a private or hidden one is at least as closed, and closed forums or categories take posts only from moderators), with their moderators, their subscribers and everyone who posted in them as members. Topics become posts with their author, date and tags, sticky topics stay pinned and closed topics take no more comments; replies become comments, FluentCommunity shows one level of replies, so every reply in a thread of replies goes under the reply that started it (for A, B answering A and C answering B, both B and C sit under A), and favourites become bookmarks. Guest posts show the guest's name. Members blocked in bbPress keep their posts but aren't made members. Pending, spam and trashed posts stay in bbPress. Nothing is emailed, bbPress's data isn't changed, and Undo takes it all out again.

= 1.15.0 =
* ARMember: a new switch moves ARMember members into FluentCart without resetting their subscription dates, read from ARMember's own tables so it works with ARMember switched off: paid plans as draft FluentCart products (a variation per payment cycle, with the free trial), members as customers (linked to their WordPress user), paid payments as orders on the date they were paid, and running recurring plans as FluentCart subscriptions that keep the date the member joined, the next due date and the renewals already paid. Stripe auto-debit subscriptions (ARMember Pro) keep their Stripe subscription id, so Stripe goes on charging them and FluentCart records each renewal once its Stripe uses the same Stripe account and webhook. Subscriptions members pay each period themselves become manual FluentCart subscriptions, and FluentCart asks for the next payment on the date ARMember had it due. PayPal auto-debit subscriptions, cancelled plans and free plans stay in ARMember and are listed. Nothing is charged or emailed, and Undo takes it all out again (keeping any subscription FluentCart has already recorded a renewal for).

= 1.14.0 =
* SureCart: each subscription that moves is now set to end with its current period in SureCart (SureCart's own cancel at the end of the period, no refund), so only FluentCart charges the next renewal; Undo sets them to renew in SureCart again. Untick the box to cancel them yourself. It isn't done while SureCart's "Subscription cancellation" email is on, so customers aren't told their subscription was cancelled.
* SureCart: subscriptions keep SureCart's tax on renewals, on top of the price or included in it, and orders keep their tax.
* SureCart: paid orders keep SureCart's order number as their invoice number, and SureCart's original invoice PDF is saved on each order; customers download it from the order in their FluentCart account.
* SureCart: the report lists what SureCart's integrations give each product's buyers (courses, groups, roles), FluentCRM automations that start from SureCart, and the subscriptions paid by invoice, to set up again in FluentCart.

= 1.13.0 =
* StudioCart: a new switch moves a StudioCart shop into FluentCart, read from StudioCart's own posts so it works with StudioCart switched off: products and their payment plans as draft FluentCart products (one variation per plan, one-time or subscription, with trial days, sign-up fees and instalments), customers (linked to the WordPress user with the same email), paid orders with their payment and refunds, and active, trialing and past-due Stripe subscriptions with the same Stripe subscription id, so Stripe goes on charging them and FluentCart records each renewal once its Stripe uses the same Stripe account and webhook. PayPal subscriptions stay in StudioCart. Live or test orders. Nothing is charged or emailed, and Undo takes it all out again (keeping any subscription FluentCart has already recorded a renewal for).
* Form subscriptions: a new switch moves Fluent Forms' active Stripe subscriptions into FluentCart through Fluent Forms' own code: a draft product per form with a variation per plan (interval, trial, sign-up fee, number of payments), the subscribers as customers, the first payment as each subscription's order and later payments as its renewals, with refunds, and the same Stripe subscription id, so Stripe goes on charging and FluentCart records each new renewal once its Stripe uses the same Stripe account and webhook. One-time payments, PayPal and cancelled subscriptions stay in Fluent Forms. Live or test payments; nothing is charged or emailed, and Undo takes it out again (keeping any subscription FluentCart has recorded a new renewal for).

= 1.12.0 =
* SureCart: a new switch moves a SureCart store into FluentCart, read through the SureCart plugin's own connection: products and their prices as draft FluentCart products (one variation per price, one-time or subscription, with trial days and setup fees), customers (linked to the WordPress user with the same email), paid orders with their items, payment and refunds, and active, trialing and past-due subscriptions due on their SureCart renewal date. A subscription whose card SureCart saved in Stripe becomes one FluentCart charges itself, on that saved card, when FluentCart's Stripe is connected to the same Stripe account; the rest are paid by invoice. Live or test data. Nothing is charged or emailed, and Undo takes it all out again (keeping any subscription FluentCart has already renewed). Cancel the subscriptions in SureCart before their next renewal, so nobody is charged twice.

= 1.11.0 =
* MemberPress: a new "sales" option brings past payments into FluentCart as orders, with their dates, amounts, tax, payment method and refunds, and without emails, so FluentCart's reports show each membership's sales. Each membership gets a draft FluentCart product. Payments taken on a gateway in test mode stay behind. With billing on too, a moved Stripe subscription's first payment is counted once. Undo takes the orders, the customers it added and the products out.
* MemberPress: undo of moved subscriptions now also removes the order records FluentCart keeps beside each order.

= 1.10.0 =
* Courses: Tutor LMS assignments come across as lessons in their place in the course, and a student who submitted one has that lesson marked finished on the day they submitted.
* Courses: FluentCommunity has no place for quiz scores or assignment submissions, so the course switch now has a "Download grades (CSV)" button (and `wp otaku-migration course grades --from=`): one row per finished quiz attempt or assignment submission from Tutor LMS or LifterLMS, with the course, student, date, score, result and the submitted answer.

= 1.9.0 =
* Courses: students moved from Tutor LMS or LifterLMS keep the dates they enrolled, finished each lesson and finished the course, so FluentCommunity's student list, Insights and drip schedule count from then. When FluentCRM is active, each buyer who kept a course is tagged "Bought: <course>", without starting tag automations; buyers who aren't contacts yet are added as transactional contacts. Undo takes the tags and those contacts out again.

= 1.8.0 =
* Courses: paid one-time orders from Tutor LMS's and LifterLMS's own checkouts move into FluentCart with their original dates, amounts, payment method and refunds, without emails, so FluentCart's reports show each course's revenue and sales. Each sold course gets a FluentCart product at its current price, linked to the course through FluentCommunity's paywall. Undo removes the orders, the customers it added and the products.

= 1.7.0 =
* A new Tools > Migrate to Fluent page. Switches whose old plugin is on this site come first, then Circle, Skool and Calendly, which read an online service. The rest are folded under "Not on this site".
* Each switch opens on its own page, with its steps (Check, Switch, then Undo if needed) and its report in one place.
* Switch and Undo ask first in the page, saying what will happen, instead of a browser pop-up.

= 1.6.0 =
* The plugin is named Otaku Migration for Fluent, with the slug and text domain otaku-migration-for-fluent.
* The WP-CLI commands are `wp otaku-migration <switch> switch` (`wp otaku-migration course switch --dry-run`, and so on).
* The Tools page is Tools > Migrate to Fluent. The switches run only from there and WP-CLI. The plugin registers no WordPress abilities, so AI tools and other remote clients can't run them.

= 1.5.0 =
* When a switch can move from more than one plugin and several are on this website (help desks, affiliate plugins, course plugins), the card lists them to pick from instead of asking you to type one.
* The report table after Check and Switch uses plain words: "Completed lessons" instead of completed_lessons, and columns named "In the old plugin", "In the Fluent plugin now" and so on.

= 1.4.0 =
* Skool: upload the members CSV from a Skool group's Members tab (Export) and its members become WordPress users (no email is sent) in one FluentCommunity space or course, or a new private "Skool members" space. With FluentCRM on they are tagged "Skool member" and each answer to a membership question goes into a FluentCRM custom field. Rows without an email are listed and skipped, and Undo takes it all back out.

= 1.3.0 =
* Calendly: a Calendly account moves to FluentBooking through Calendly's API with a personal access token: availability schedules with their weekly and dated hours, event types as booking types (length, description, locations, seats for group events, inactive ones as drafts), and upcoming bookings with each invitee's name, email, time zone, answers and meeting link. No booking email is sent for what comes across, and Undo takes it all back out.

= 1.2.0 =
* Digital shop: an Easy Digital Downloads 3 shop moves to FluentCart through the FluentCart Migrator add-on's own EDD migration (downloads, orders, customers, coupons, subscriptions and licences), and EDD's shortcodes and blocks on the site's pages, its own checkout and account pages included, become FluentCart's. Undo puts the pages back.
* Forms: Gravity Forms forms and their entries move to Fluent Forms, through Fluent Forms' own importer with its mistakes put right (hidden name and address parts stay hidden, dates and times keep their format, entry limits and messages keep their values, the default confirmation stays the main one, and entries keep the visitor's IP address, browser and page). Pages, blocks and drafts that show a Gravity Forms form are swapped, and Check lists the show/hide rules and add-on feeds that don't come across.

= 1.1.1 =
* The plugin's website link changed.

= 1.1.0 =
* MemberPress: with billing ticked, active Stripe subscriptions move to FluentCart. Each keeps the same Stripe subscription, so Stripe goes on charging as before and FluentCart records the renewals; connect FluentCart's Stripe settings to the same Stripe account, then switch off MemberPress's Stripe gateway. Undo keeps any subscription FluentCart has already recorded a payment on.

= 1.0.3 =
* The switches never turn other plugins on or off. When the Fluent plugin a switch copies into (or FluentCart's Migrator add-on) is off, Check says so and asks you to turn it on.
* The Move to Fluent page loads its few lines of style and its "are you sure?" prompts the WordPress way, on that page only.

= 1.0.2 =
* The switches read and write through each plugin's own functions (FluentCRM, Fluent Forms, FluentCommunity, Fluent Support, FluentAffiliate, FluentCart, BuddyPress, MailPoet, WooCommerce) and WordPress's own post, user and comment queries, instead of their database tables. The only direct reads left are of tables a plugin keeps for itself and offers no function for while it is switched off (MemberPress, LearnDash and LifterLMS progress, MailPoet's sign-up IP addresses, The Newsletter Plugin's subscribers).

= 1.0.1 =
* Files can't be opened directly from the web.
* The readme lists the outside service the Circle switch uses.


= 1.0.0 =
* First release: the forms, shop, contacts, help desk, affiliates, community, courses, Circle and MemberPress switches, with the Move to Fluent page under Tools.
