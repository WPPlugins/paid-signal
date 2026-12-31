=== Paid Signal ===
Contributors: paidsignal
Tags: woocommerce, conversions api, cash on delivery, meta, tiktok
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Tell your ad platforms about the orders that were actually paid.

== Description ==

With cash on delivery, an order is not a sale until the money arrives. Paid Signal sends Meta, TikTok, Snapchat and Google a purchase only when the order is paid, so your campaigns learn from customers who pay.

This plugin connects your store to Paid Signal, a paid service with a 7-day free trial. Plans are billed in US dollars by Polar (polar.sh).

== External service ==

This plugin sends data to https://app.paidsignal.app, and only after you press Connect on WooCommerce > Paid Signal.

* On Connect: your site address, store name, country and currency.
* For each order, when it is placed and when its status changes: order number, status, amounts, items, payment method, customer name, email, phone, city and governorate, IP address, browser, and the ad click identifiers and UTM tags that brought the customer.

* On Disconnect, or when the plugin is deleted: a request to disconnect the store and end the subscription.

The service hashes customer details before sending a conversion to the ad platforms you connect.

Terms: https://app.paidsignal.app/terms
Privacy: https://app.paidsignal.app/privacy

The plugin also stores a first-party cookie, ps_click, holding the ad click for 90 days. It respects the WP Consent API "marketing" category when a consent plugin provides it.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce > Paid Signal and press Connect.
3. Press Open Paid Signal and follow the setup steps.

== Changelog ==

= 1.0.0 =
* First release.
