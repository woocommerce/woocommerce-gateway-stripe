=== WooCommerce Stripe Payment Gateway ===
Contributors: woocommerce, automattic
Tags: credit card, stripe, payments, woocommerce, woo
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 11.2.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Attributions: thorsten-stripe

Accept debit and credit cards in 135+ currencies, many local methods like Alipay, ACH, and SEPA, and express checkout with Apple Pay and Google Pay.

== Description ==

Changing consumer behavior has resulted in an explosion of payment methods and experiences, which are great for increasing conversion and lowering costs—but can be difficult for businesses to maintain. Give customers a best-in-class checkout experience while you remain focused on your core business. This is the official plugin created by Stripe and WooCommerce.

= Drive 11.9% in revenue with an optimized checkout experience from Stripe =

The enhanced checkout experience from Stripe can help customers:

- **Boost conversion:** Provide an optimal experience across mobile, tablet, and desktop with a responsive checkout, and offer 23 payment methods, including [Link](https://stripe.com/payments/link), [Apple Pay](https://woocommerce.com/apple-pay/), and [Google Pay](https://www.google.com/payments/solutions/), out of the box.
- **Expand your customer base:** Convert customers who might otherwise abandon their cart with buy now, pay later methods like Klarna, Affirm, and Afterpay/Clearpay, wallets like Apple Pay, Google Pay, Alipay, and WeChat Pay, and local payment methods such as Bancontact in Europe and Alipay in Asia Pacific. Deliver a localized payment experience with out-of-the-box support for localized error messages, right-to-left languages, and automatic adjustment of input fields based on payment method and country.
- **Meet existing customer demand and localize the experience:** Offer [local payment methods](https://stripe.com/guides/payment-methods-guide), such as ACH Direct Debit, Bacs Direct Debit, Bancontact, BECS Direct Debit, BLIK, Boleto, Cash App Pay, EPS, iDEAL, Multibanco, OXXO, Pre-authorized debit payments, Przelewy 24, and SEPA Direct Debit, and let customers pay in their local currency across 150+ countries with [Adaptive Pricing](https://support.stripe.com/questions/adaptive-pricing).
- **Fight fraud:** Detect and prevent fraud with [Stripe Radar](https://stripe.com/radar), which offers seamlessly integrated, powerful fraud-detection tools that use machine learning to detect and flag potentially fraudulent transactions.
- **Accept in-person payments for products and services:** Use the Stripe Terminal M2 card reader or get started with no additional hardware using Tap to Pay on iPhone, or Tap to Pay on Android, with [WooCommerce POS](https://woocommerce.com/woocommerce-pos/) in the free WooCommerce mobile app.
- **Support subscriptions:** Support recurring payments with various payment methods via [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/).
- **Manage cash flow:** Get paid within minutes with Stripe Instant Payouts, if eligible.
- **Achieve [PCI-DSS](https://docs.stripe.com/security) compliance with [Stripe Elements](https://stripe.com/payments/elements) hosted input fields.**
- Support Strong Customer Authentication (SCA).

Stripe is available for store owners and merchants in [46 countries worldwide](https://stripe.com/global), with more to come.

== Compatibility Notes ==

The following items note specific versions that include important changes, features, or deprecations.

* 11.4.0
   - The WC_Stripe_Option_Lock class no longer allows custom locks from outside the plugin to be specified, only allowlisted locks are supported
   - Stripe log messages now start with a request ID and entry number - custom log parsers or filters that match the start of a message might need updating
* 11.3.0
   - Orders placed on hold due to a dispute no longer send a failed order email - can be re-enabled via the wc_stripe_send_failed_order_email_for_dispute filter
   - Orders that are already in a failed status no longer send a failed order email when the order status is updated and stays failed
   - The wc_stripe_express_checkout_normalize_address filter also runs when express checkout looks up shipping rates, which includes only the shipping address, redacted by the wallet, so it may not contain street lines and may contain a truncated postcode
   - Stock can be held for up to 10 days while an ACH Direct Debit order waits for microdeposit verification - the hold time can be changed via the wc_stripe_ach_microdeposit_stock_hold_minutes filter
* 11.2.0
   - Express checkout buttons now use the same size across payment methods and locations
* 11.1.0
   - Sofort is no longer offered at checkout, since Stripe discontinued it on March 31, 2025; existing Sofort orders can still be refunded and Sofort-initiated subscriptions keep renewing
* 11.0.0
   - Express checkout merges the wc_stripe_express_checkout_normalize_address filter result over the address it sent; removing a field no longer clears it, return an empty string instead
* 10.9.1
   - Some express checkout helpers now require the caller to specify whether they are in the WooCommerce Cart context
* 10.9.0
   - Express checkout processes Classic Checkout custom fields by default (opt out via the wc_stripe_express_checkout_enable_classic_checkout_custom_fields filter)
* 10.8.0
   - Optimized Checkout Suite enabled by default for eligible existing stores
   - Adaptive Pricing enabled by default for eligible existing stores
   - Removed deprecated code and constants from 10.2.0 and before - [Full list - PR #5294](https://github.com/woocommerce/woocommerce-gateway-stripe/pull/5294)
* 10.7.0
   - Optimized Checkout Suite re-enabled by default for new installs
   - Adaptive Pricing enabled by default for new installs
   - Removed deprecated backend methods that called wc_deprecated_function - [Full list - PR #5066](https://github.com/woocommerce/woocommerce-gateway-stripe/pull/5066)
* 10.6.0
   - Adaptive Pricing available
* 10.4.0
   - Optimized Checkout Suite no longer enabled by default for new installs
   - Removed the main Payment Request Buttons backend class, WC_Stripe_Payment_Request, which was deprecated in 10.2.0
   - Removed the deprecated WC_Stripe_Apple_Pay class
* 10.3.0
   - Removed legacy checkout payment method classes and settings retrieval methods
* 10.2.0
   - Optimized Checkout Suite enabled by default for all new installations
   - Add minimum transaction amounts for BRL, INR, NZD, THB, CZK, HUF, AED, MYR, PLN, RON
* 10.1.0
   - Improved express checkout address handling for countries without state/postal codes
* 10.0.0
   - Payment Request Buttons are fully replaced by Express Checkout
   - Legacy Checkout is fully deprecated and no longer available
* 9.8.0
  - Optimized Checkout Suite available via a configuration setting
  - We will disable the Affirm or Klarna payment methods if the respective official plugin is enabled
* 9.7.0
  - Improved express checkout support for custom checkout fields
  - Validate customer details against required billing fields from checkout before sending to Stripe
* 9.6.0
  - Legacy checkout deprecated by default
  - Voucher payment methods can be used for subscription purchases when manual renewals are available
  - Include extension data from block checkout for express checkout orders
  - Add hooks to support custom checkout fields for Classic Checkout
* 9.5.0
   - Synchronize payment methods with Stripe
   - Support Pre-Authorized Debit (PAD) in Canada and the US
   - Support BLIK in Poland and from other EU countries
   - Support BECS Direct Debit payments in Australia

== Frequently Asked Questions ==

= In which specific countries is Stripe available? =

Stripe is available in the following countries, with more to come:

- Australia
- Austria
- Belgium
- Brazil
- Bulgaria
- Canada
- Croatia
- Cyprus
- Czech Republic
- Denmark
- Estonia
- Finland
- France
- Germany
- Gibraltar
- Greece
- Hong Kong
- Hungary
- India
- Ireland
- Italy
- Japan
- Latvia
- Liechtenstein
- Lithuania
- Luxembourg
- Malaysia
- Malta
- Mexico
- Netherlands
- New Zealand
- Norway
- Poland
- Portugal
- Romania
- Singapore
- Slovakia
- Slovenia
- Spain
- Sweden
- Switzerland
- Thailand
- United Arab Emirates
- United Kingdom
- United States

= Does this require an SSL certificate? =

Yes. In Live Mode, an SSL certificate must be installed on your site to use Stripe. In addition to SSL encryption, Stripe provides an extra JavaScript method to secure card data using [Stripe Elements](https://stripe.com/elements).

= Does this support both production mode and sandbox mode for testing? =

Yes, it does. Both production and test (sandbox) modes are driven by the API keys you use with a checkbox in the admin settings to toggle between both.

= Where can I find documentation? =

Refer to the [Stripe WooCommerce Extension documentation for more information, including how to set up and configure the extension](https://woocommerce.com/document/stripe/).

= Where can I get support or talk to other users? =

If you get stuck, you can ask for help in the [Plugin Forum](https://wordpress.org/support/plugin/woocommerce-gateway-stripe/).

== Screenshots ==

1. With the enhanced checkout from Stripe, you can surface 23 payment methods including buy now, pay later methods; and Link, an accelerated checkout experience.
2. Link autofills your customers’ payment information to create an easy and secure checkout experience.
3. Convert customers who would usually abandon their cart and increase average order value with buy now, pay later options like Klarna, Afterpay, and Affirm. Accept credit and debit card payments from Visa, Mastercard, American Express, Discover, and Diners.
4. Stripe Radar offers seamlessly integrated, powerful fraud-detection tools that use machine learning to detect and flag potentially fraudulent transactions.
5. Accept in-person payments for products and services using the Stripe Terminal M2 card reader.
6. Get started with no additional hardware using Tap to Pay on iPhone, or Tap to Pay on Android.

== Changelog ==

= 11.3.0 - 2026-12-08 =

**New Features**

* Add - Allow revoking Connect API keys when disconnecting Stripe account
* Add - Recover pending Stripe orders automatically and add manual payment status checks
* Update - Allow payment intent data to be customized via the wc_stripe_checkout_session_payment_intent_data filter

**Important Fixes and Updates**

* Update - Improve performance for express checkout, blocks cart, and blocks checkout
* Update - Improve express checkout wallet startup, availability checks, reuse, and recovery
* Fix - Apply the wc_stripe_express_checkout_normalize_address filter when express checkout looks up shipping rates, so the rates shown in the wallet match the address the order is created with
* Fix - Don't send failed order emails for new disputes, can be enabled via wc_stripe_send_failed_order_email_for_dispute filter
* Fix - Don't send a failed order email when the order status was already failed
* Fix - Fix express checkout and block checkout payments failing with a missing required customer field that the checkout did not ask the shopper for
* Fix - Fix express checkout showing the wrong amount on product pages for variations that use global attributes with non-ASCII term names
* Fix - Fix payments failing on the block checkout when a shopper pays with a card saved by another payment gateway while Optimized Checkout is enabled
* Fix - Keep Adaptive Pricing orders from being auto-cancelled as unpaid while Stripe can still confirm their payment
* Fix - Keep a subscription's Stripe customer when its card is changed with 3D Secure, so renewals don't fail
* Fix - Keep express checkout working for guests on product pages served from a full-page cache, instead of failing with an invalid shipping address
* Fix - Move orders with an expired, uncaptured authorization to Failed instead of leaving them On hold
* Fix - Preserve payment method configuration sync, fallback ID, and saved checkout methods when Stripe list fetch fails or returns malformed data
* Fix - Preserve saved payment method and checkout preferences when reconnecting a Stripe account
* Fix - Keep locally saved payment method selections in sync with Stripe
* Fix - Prevent a fatal when a Checkout Session webhook settles before the PaymentIntent charge is available
* Fix - Prevent a PHP notice and an immediate, unthrottled retry when a subscription renewal fails on a non-card payment method
* Fix - Prevent a second charge when an Adaptive Pricing order is paid again while an earlier payment for it may still succeed
* Fix - Prevent a second charge when a shopper pays again through Adaptive Pricing for an order an earlier payment attempt already paid
* Fix - Prevent the same Stripe charge from being recorded twice on an order, which doubled its Stripe fee and could repeat the payment complete actions
* Fix - Retry the Adaptive Pricing Checkout Session webhook when Stripe answers the PaymentIntent lookup with an error, such as a rate limit, instead of leaving the order pending until reconciliation
* Fix - Show country-restricted payment methods such as iDEAL on Adaptive Pricing checkout once the shopper enters a billing country they are available in

**Other Fixes and Updates**

* Update - Avoid loading unnecessary Stripe checkout scripts on product, cart, and Blocks checkout pages
* Update - Start wallet availability checks earlier on Cart and Checkout blocks
* Update - Pass the shopper's login state to the wc_stripe_checkout_session_payment_intent_data filter, so a store can customize Checkout Sessions for guests only
* Update - Remove duplicate account API keys from webhook settings
* Update - Update the Klarna logo at checkout and in the payment method settings, and update its settings description
* Fix - Stop rewriting a saved payment method's name, email, and phone in Stripe when it is used at checkout; only the billing address is refreshed
* Fix - Accept webhooks whose Stripe-Signature header has extra entries, repeated signatures or a different entry order, instead of rejecting them as invalid
* Fix - Avoid a false order total notice and error log on Adaptive Pricing checkout after the cart is emptied
* Fix - Avoid expensive variation lookup in express checkout setup on product pages
* Fix - Avoid internal metadata warnings when generating Agentic Commerce product feeds with WooCommerce 11.4 or newer
* Fix - Fix BLIK and Pre-Authorized Debit payments in block checkout failing for logged-in shoppers whose saved Stripe customer no longer exists
* Fix - Fix invalid HTML on the Stripe settings connect screen, where the live connect button was nested inside another button on sites without SSL

**Internal Changes and Upcoming Features**

* Add - Record a Tracks event when the plugin version changes
* Dev - Add checkout state helper to identify Store API checkouts
* Dev - Add E2E coverage for 3D Secure card payments in Optimized Checkout with a wallet payment method enabled
* Dev - Add WC_Stripe_Tracks class to support more consistent events
* Dev - Behind a feature flag, find Stripe events whose webhook delivery failed and process them in the background
* Dev - Extract webhook settings and automatic configuration into a dedicated class, and reconfigure webhooks when the saved signing secret is empty
* Dev - Fix Agentic Commerce product rating unit tests failing with a deprecation notice on WooCommerce 11.4
* Dev - Let PHPStan see the gateway methods that payment method classes forward to the main Stripe gateway
* Dev - Load React's JSX runtime from WordPress core instead of bundling it, and declare "Tested up to" only in readme.txt
* Dev - Remove unit test skip guards that can no longer fire and tests that cover nothing
* Dev - Run every E2E test project under both a classic theme (Storefront) and a block theme (Twenty Twenty-Five) in CI, and make the shared E2E helpers theme-agnostic
* Dev - Support Link popups and embedded modals in express checkout E2E tests
* Dev - Update follow-redirects in the E2E test package to 1.16.3 to address a security advisory
* Dev - Update PHP unit tests to use onlyMethods() instead of setMethods()
* Dev - Update stylelint to 16.26.1 to drop the vulnerable postcss 7 dependency
* Dev - Update the homepage URL in composer.json
* Dev - Upgrade @wordpress/scripts to 34.2.0 and Node to 20.20.2
* Dev - Upgrade Playwright to stay compatible with GitHub CI environment
* Dev - Use changelog directory to streamline development workflow
* Dev - Use the Jest version and preset bundled with @wordpress/scripts, and fail JS tests on unexpected console errors and warnings

[See changelog for full details across versions](https://raw.githubusercontent.com/woocommerce/woocommerce-gateway-stripe/trunk/changelog.txt).
