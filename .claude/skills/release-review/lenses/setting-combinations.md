# Lens: setting, payment method and surface combinations

## The defect class

Code that works at default settings and breaks for one specific combination of a setting, a payment method and a checkout surface. Tests and manual checks usually exercise each payment method at defaults, so these combinations ship untested.

## How to look

1. List every setting, feature flag and option the changed code reads, directly or through a helper.
2. List every payment method the changed code branches on, or passes through a shared path.
3. List the surfaces that reach the changed code: classic checkout, Blocks checkout, Pay for Order, add payment method, change subscription payment method, and express checkout on the product, cart, checkout, and change subscription payment method pages.
4. For each new branch or assumption in the diff, ask which combination from those three lists makes it false. Trace that combination through the code and decide what the shopper or merchant would see.

## What tends to go wrong

- A new code path handles cards and assumes every other method behaves the same. Redirect methods, methods that convert to another type when saved, methods without a billing country requirement, and Amazon Pay in express checkout, which confirms with a confirmation token instead of a created payment method, are the usual exceptions.
- A feature is enabled while a setting it depends on is off, and nothing prevents that pairing.
- A value that is optional at default settings is treated as always present.
- A fix for one surface is not applied to the others that share the same handler.

## Past bugs in this class

- A fatal when a Bancontact, iDEAL or Sofort payment was placed with SEPA token saving enabled through the Adaptive Pricing checkout. The new checkout path saved tokens the way cards do, but those methods are stored as SEPA Direct Debit tokens.
- The save payment method checkbox was offered for those same methods in the Adaptive Pricing checkout, where Stripe cannot save them.
- Card and Link were blocked at classic checkout when the order had no billing country. The availability check assumed a billing country always exists.
- Express checkout payments failed when automatic account password generation was disabled in WooCommerce. The custom-field enforcement treated the core account password field as a required custom field.
- Adaptive Pricing could be enabled while webhooks were not configured, although it depends on webhooks to complete orders.

## Not this lens

Style, naming, missing tests, performance, and behaviour that is merely inconsistent without breaking a payment.
