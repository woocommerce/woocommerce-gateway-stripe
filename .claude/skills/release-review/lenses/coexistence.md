# Lens: coexistence with other gateways and third-party code

## The defect class

Plugin code that runs on a page or hook it shares with other payment gateways, other plugins or the theme, and assumes it is the only one there. The plugin's own flows keep working, so its own tests pass, while someone else's flow breaks.

## How to look

1. Find changed code that attaches to something shared: a form submit handler, a document-level event listener, a WooCommerce or WordPress filter, a global constant, a script handle, a global JavaScript object such as `Stripe`.
2. For each one, ask what happens when the shopper has selected a different gateway, or when another plugin has already acted on the same hook or global.
3. Check that the code returns early, without side effects, whenever the request or selection is not for this plugin.
4. Check that the code does not change what a WordPress or WooCommerce conditional reports to other code, such as `is_cart()` or `is_checkout()`.
5. Check assumptions about checkout fields: other plugins add required fields, remove default ones and change validation.

## What tends to go wrong

- A submit handler intercepts a shared form and blocks or alters the submission even when another gateway is selected.
- A constant or global is defined to make the plugin's own code path work and changes behaviour for everything else on the page.
- The code assumes the version of Stripe.js on the page is the one this plugin loaded.
- Validation is applied to fields the plugin does not own.
- A CSS rule or DOM change meant for this plugin's markup uses a selector that also matches other gateways' elements, such as WooCommerce's shared save payment method checkbox.

## Past bugs in this class

- Classic checkout sent an empty payment method to Stripe when the checkout form had extra required fields built from grouped controls: checkbox groups, multi-selects or radio buttons. The required-field check looked only at the first input of each required field and misjudged them, and the server did not reject an empty payment method before calling Stripe.
- The checkout page was reported as the cart page, with `is_cart()` returning true, whenever express checkout buttons were enabled. The plugin defined a cart constant during full page renders to make its own cart calculations work, which made analytics and other plugins misread the page.
- Adaptive Pricing failed at checkout when the Stripe.js build on the page was not the one the code expected. Newer builds keep `initCheckout()` as a stub that throws. The code took the method's presence to mean it worked, created a Checkout Session and then failed, instead of falling back to the standard checkout.
- Express checkout enforced required custom checkout fields that belonged to WooCommerce core's account creation.
- With Link enabled, WooCommerce's "Save payment information to my account" checkbox was hidden for every gateway on the page. The plugin added a body class to hide its own duplicate checkbox, but the CSS selectors matched the shared WooCommerce markup, so shoppers could not save payment details with any other gateway.

## Not this lens

Compatibility with a specific named plugin that cannot be reasoned about from this codebase. Raise a suspicion only when the shared surface and the wrong assumption are both visible in the diff.
