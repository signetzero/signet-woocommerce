# Signet WooCommerce Bridge

A WordPress plugin that issues [Signet](https://signetzero.com/) licenses when WooCommerce orders complete, and takes them back on refunds.

**Version 1.4.1.** Needs WordPress 6.0 or newer, PHP 7.4 or newer and WooCommerce. GPL-2.0-or-later, see [LICENSE](LICENSE).

The full guide is at [signetzero.com/docs/stores/woocommerce](https://signetzero.com/docs/stores/woocommerce/).

## What It Does

Your customers buy as they always did, and Signet signs their license keys.

* A completed order issues a license for every product you mapped to a plan, one per unit, and an order note says which.
* A refunded or canceled order revokes its licenses.
* WooCommerce Subscriptions renewals extend the license they belong to.
* Customers see their keys on the order page and in their order emails.
* Renewal reminders and expiry notices can go out in your store's own email design, with the plan's renew link when it has one.
* The store uses its own API key, and accepts a notice from Signet only with a valid signature.

You need a Signet account, see [pricing](https://signetzero.com/pricing/).

## Install

1. In the Signet console, open **Connections**, choose **WooCommerce** and download this plugin.
2. In WordPress, open **Plugins > Add New > Upload Plugin**, and choose the ZIP file.
3. Activate it and open **Signet Bridge** in the menu.
4. Enter the server address and the API key from the console, then map your products to plans.
5. Place a test order before you go live.

The console's download is the code in this repository. Updates then arrive in WordPress like any other plugin's.

## Releases Into Your Store

A release you publish in Signet can become the download of your WooCommerce products, and buyers keep their links. [Publish in your store](https://signetzero.com/docs/releases/publish-in-your-store/) explains the steps.

## Other Stores

Selling on Easy Digital Downloads instead? Use [Signet for Easy Digital Downloads](https://github.com/signetzero/signet-edd). Stripe, Paddle, Lemon Squeezy, Gumroad and the [other stores](https://signetzero.com/stores/) connect without a plugin.

## Security

Please report a weakness privately to security@signetzero.com, as [SECURITY.md](SECURITY.md) explains.

## Changelog

See [readme.txt](readme.txt).
