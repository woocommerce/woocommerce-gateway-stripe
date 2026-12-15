# Lens: upgrade and version compatibility

## The defect class

Code that works on a fresh install with the latest WordPress and WooCommerce, and breaks for a store that upgraded from an earlier plugin version or runs an older supported WooCommerce or PHP version.

## How to look

1. Find changed code that reads stored data: options, order meta, user meta, saved payment tokens, transients, cached account data. Ask what a store that last wrote that data with the previous release has stored, and whether the new code can read it.
2. Find changed migrations and update routines. Check that each runs once, tolerates being interrupted, and leaves data the previous release can still read after a rollback.
3. Find new calls into WooCommerce or WordPress. Check that each function, class, hook and argument exists in the oldest supported WooCommerce and WordPress versions, and that the syntax runs on the minimum PHP version. The root `AGENTS.md` defines the supported range: "Version Support" for WooCommerce and WordPress, "Requirements" for PHP.
4. Find changes to the plugin header, minimum versions and version constants. Check that they agree with each other, and consider a store that auto-updates this plugin while still on the previous minimum.
5. Find upstream interfaces the plugin implements and classes it extends. Check the implementation against every WooCommerce version in that supported range, not only the newest.

## What tends to go wrong

- A new required key is read from a settings array that existing stores saved without it.
- A migration assumes every row has the shape the latest release writes.
- A function added in the newest WooCommerce is called without a guard.
- The minimum version is raised and a store below it loses the gateway on auto-update, with no notice shown beforehand.

## Past bugs in this class

- WooCommerce 10.9.0 added a required method to an internal interface this plugin implements. Plugin versions that did not have the method caused a fatal error on load.

## Not this lens

Deprecation notices that do not change behaviour, and support for WooCommerce or PHP versions below the supported range.
