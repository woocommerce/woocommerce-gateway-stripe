# Lens: webhook and order-status ordering

## The defect class

Payment state and order state disagreeing because two things happened in an order the code did not expect: a webhook arriving before, during or instead of the shopper's return to the site, an event delivered twice, or an event for one kind of object handled as another. Lock contention is a common way these orderings go wrong: one path holds a lock, and the other path skips its work instead of waiting or retrying.

## How to look

1. Find changed code on the webhook path, the order status path, and any code that takes or checks a lock: order payment and refund locks, checkout session locks, or any other lock the plugin adds.
2. For each event type the changed code handles, walk through these orderings: the webhook arrives first; the shopper's request arrives first; both run at the same moment; the webhook arrives twice; the webhook never arrives.
3. For each ordering, decide the final order status and whether the payment was taken. Any ordering that leaves a paid order pending, an unpaid order processing, or a failed payment unreported is a suspicion.
4. Check how an event is routed to its handler. Where two features produce the same Stripe object type, check what distinguishes them and whether that marker is always set.
5. Remember that webhook and Action Scheduler requests have no cart and no session.

## What tends to go wrong

- One path holds an order, refund or similar lock, and the other path sees the lock and gives up, with nothing to retry it.
- A handler added for a new feature also matches events that belong to an existing feature, or the reverse.
- The failure path updates Stripe but not the order, so the shopper sees an error and the merchant sees a pending order.
- A handler performs unsafe reads on `WC()->cart` or `WC()->session`, or depends on them for logic, and the handler is reachable from a webhook.

## Past bugs in this class

- Adaptive Pricing orders were stuck in pending after a successful payment. The settlement webhook arrived while the shopper's request held the order lock, skipped the order, and was never retried.
- Adaptive Pricing checkout sessions were classified as agentic commerce sessions in webhooks, so their payments were dropped. Both features produce Checkout Session events.
- Adaptive Pricing orders stayed in Pending Payment after a declined payment, instead of being marked failed promptly.
- A redirect payment method saved as a SEPA token caused a fatal inside the webhook handler, leaving the order unpaid.

## Not this lens

Log wording, retry timing that only delays a correct outcome, and webhook signature verification.
