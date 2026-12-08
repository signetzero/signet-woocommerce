=== Signet WooCommerce Bridge ===
Contributors: signet
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Issues Signet licenses when WooCommerce orders complete, and takes them back on refunds.

== Description ==

This plugin connects your WooCommerce store to your Signet account. Your customers buy as they always did. Signet signs their license keys.

* A completed order issues a license for every product you mapped to a plan, one per unit, and an order note says which.
* A refunded or canceled order revokes its licenses.
* WooCommerce Subscriptions renewals extend the license they belong to.
* Customers see their keys on the order page and in their order emails.
* Renewal reminders and expiry notices can go out in your store's own email design, with the plan's renew link when it has one.
* The store uses its own API key, and accepts a notice from Signet only with a valid signature.

You need a Signet account: signetzero.com.

== Installation ==

1. In the Signet console, open Connections, choose WooCommerce and download this plugin.
2. In WordPress, open Plugins, Add New, Upload Plugin, and choose the ZIP file.
3. Activate it and open Signet Bridge in the menu.
4. Enter the server address and the API key from the console, then map your products to plans.
5. Place a test order before you go live.

== Changelog ==

= 1.4.1 =
* No change in what it does: the release code is now shared with Signet for Easy Digital Downloads, and tested in both.

= 1.4.0 =
* Releases: a release published in Signet is fetched by this store, checked, and becomes the download of your products when you click "Publish in this store". Buyers keep their links, and the version before can be put back. Off until you let this store's API key fetch releases in Signet.

= 1.3.3 =
* The API key and the webhook secret are no longer password fields, so browsers and password managers don't fill them with a saved sign-in.

= 1.3.2 =
* Icon and banner on the Plugins and Updates screens.
* View details opens the details of this plugin. Before, it opened an empty plugin search.
* WordPress shows which version the plugin was tested with.

= 1.3.1 =
* Expiry notices can carry your renew link.
* The expired notice says what stops when the license ends, as the plan is set up in Signet.

= 1.3.0 =
* Settings screen in a new design.
* The plugin updates itself from the Signet server it came from.
* Clearer wording in order and license emails.
