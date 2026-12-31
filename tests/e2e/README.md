# WooCommerce Gateway Stripe End to End Tests

We use [Playwright](https://playwright.dev/) as our test runner.

## Table of contents

- [WooCommerce Gateway Stripe End to End Tests](#woocommerce-gateway-stripe-end-to-end-tests)
  - [Table of contents](#table-of-contents)
  - [Running E2E Tests](#running-e2e-tests)
    - [Pre-requisites](#pre-requisites)
    - [Environment Setup](#environment-setup)
    - [Running tests](#running-tests)
    - [Debugging tests](#debugging-tests)
    - [Running only selected test suites](#running-only-selected-test-suites)
  - [Guide for writing e2e tests](#guide-for-writing-e2e-tests)
    - [Creating the test structure](#creating-the-test-structure)
    - [Writing the test](#writing-the-test)
  - [Running E2E Tests via QIT](#running-e2e-tests-via-qit)
    - [Pre-requisites for QIT](#pre-requisites-for-qit)
    - [Environment Setup for QIT](#environment-setup-for-qit)
    - [Running QIT tests](#running-qit-tests)

## Running E2E Tests

### Pre-requisites

- Node.js ([Installation instructions](https://nodejs.org/en/download/))
- NVM ([Installation instructions](https://github.com/nvm-sh/nvm))
- A test site to run the tests on. **Jurassic Ninja sites are recommended**.
- Admin credentials (`wp-admin`) to the test site.

**For the automated setup (optional)**

- SSH access to the test site.
- WP CLI available on the test site server.
- Test keys for a Stripe account.

### Environment Setup

- Copy the file `/tests/e2e/config/local.env.example` to `/tests/e2e/config/local.env`.
- Edit the variables on the `local.env` file. Values left as `<placeholder>` are treated as unset.

**Woo Subscriptions and Woo Pre-Orders**

The local Docker setup (`npm run test:e2e-setup` with no `--base_url`) installs both plugins, which live in private repositories. It gets them from the first available source:

1. Manual `curl` using the `GITHUB_TOKEN` in `local.env` — a token with access to both repositories.
2. The [GitHub CLI](https://cli.github.com/), if you are logged in with a user with access to the repositories.
3. `woocommerce-subscriptions.zip` and `woocommerce-pre-orders.zip` files placed in `/tests/e2e/deps/`.

A source that cannot deliver a zip package moves on to the next one; the setup fails only if none of them can. Both plugins are resolved before the containers are built.

Downloads are kept in `/tests/e2e/deps/` (gitignored). Whenever a token or the GitHub CLI can deliver, the latest release is downloaded and replaces the copy there, so it is a fallback rather than a cache — a zip you put there is used only when neither of the other sources can.

### Running tests

**Test Setup**

To set up the test environment, run the command:

`npm run test:e2e-setup -- --base_url=SOME_URL_HERE`

This command will perform the following actions:

- Connect to the test server using SSH and the credentials in the `/tests/e2e/config/local.env` file.
- Install the latest version of WooCommerce from the official WordPress repository.
- Install the latest version of the WooCommerce Gateway Stripe plugin from the official WordPress repository.
  **Note:** you can specify a different version to test by using the `--version` flag. In this case, the plugin will be downloaded from GitHub instead.
- Install and activate the StoreFront theme.
- Configure WooCommerce on the test site (e.g. store address, currency, shipping methods).
- Import test products into WooCommerce.
- Create pages for the Cart blocks and Checkout blocks from WooCommerce Blocks.
- Set up the Stripe gateway using the keys from the `/tests/e2e/config/local.env` file and create a webhook endpoint on Stripe.

**Note:** To run this command, SSH and admin credentials are required.

The SSH and admin credentials are mandatory (view the parameters `--with_woo_setup` and `--with_stripe_setup` below for more info).

**Test execution**

Run only one test runner at a time against a shared store, including the local Docker stack. Projects change store-wide settings and install or remove fixtures. Concurrent runners need separate stores; parallel CI jobs each use their own Docker stack.

`npm run test:e2e -- --base_url=SOME_URL_HERE`

The default command to run the tests. It'll run the tests in the URL indicated by the `--base_url` parameter.

**Optional Parameters**

`--version`: Allows you to specify a specific plugin version to test. This will download the specified version from GitHub and upload it to the test site before running the tests. If no version is specified, the tests will use the version currently installed on the test site.

`--with_woo_setup`: Use this option when setting up a test site for the first time. It will use the SSH credentials from `tests/e2e/config/local.env` to set up the WooCommerce plugin with test products, store address, currency, and shipping methods, as well as installing and activating the StoreFront theme.

`--with_stripe_setup`: Use this option when setting up a test site for the first time. It will use the Stripe keys from `tests/e2e/config/local.env` to set up the plugin, create a webhook endpoint on Stripe, and set up the webhook secret in the Stripe plugin.

**⚠️ All the other parameters are passed to the Playwright CLI**

[Playwright CLI Docs](https://playwright.dev/docs/test-cli)

### Debugging tests

`npm run test:e2e-debug`

[Documentation](https://playwright.dev/docs/debug)

### Running only selected test suites

**Running Tests by Annotation**

Certain tests are annotated to indicate their specific focus, such as subscriptions, blocks, or smoke tests. These annotations are indicated in the test name with the `@` symbol in front of them, for example `Test XYZ @subscriptions`.

To only run tests with a specific annotation, use the `--grep @annotation` parameter when running the tests. For example:

`npm run test:e2e -- --base_url=SOME_URL_HERE --grep @subscriptions`

**Running Tests by File Name**

You can also run tests by specifying the file name containing the test you want to run. Keep in mind that there may be duplicate file names, especially between tests run in the regular checkout and in the blocks checkout.

 `npm run test:e2e -- --base_url=SOME_URL_HERE normal-card`

 In the above example, the command would run the tests with a file name containing `normal-card`.

### Standalone methods under Optimized Checkout

Run these projects separately against a disposable store:

```sh
npm run test:e2e-run -- --project=blik-oc
npm run test:e2e-run -- --project=acss-oc
```

Each project tests classic and Blocks checkout with Adaptive Pricing off and on.
`blik-oc` uses the existing Polish account keys (`STRIPE_PUB_KEY_PL` and
`STRIPE_SECRET_KEY_PL`) and PLN; `acss-oc` uses the default account and CAD.
Both accounts need a usable Payment Method Configuration and the corresponding
payment method available. The Docker runner supplies the existing Adaptive
Pricing prerequisites; remote stores need those prerequisites configured already.
These projects are excluded from QIT. They restore AP/OC to off, and BLIK restores
the default keys, but leave the store currency as configured by their setup.

## Guide for writing e2e tests
### Creating the test structure

Create a new directory under `/tests/e2e/tests/` with the name of the feature or component being tested.

For example, if we're testing the checkout process, the directory would be `/tests/e2e/tests/checkout/`.

### Writing the test

Make sure to follow the established naming conventions for the test files and directories, and to keep the tests organized and easy to understand.

The test should be self-explanatory and should be easily understood by anyone who reads it.

Make sure to follow best practices for writing e2e tests, such as using descriptive and meaningful test names, and keeping the tests as independent as possible to avoid flaky tests.

## Running E2E Tests via QIT

You can also run the e2e tests using QIT (the Quality Insights Toolkit).

### Pre-requisites for QIT

- Node.js ([Installation instructions](https://nodejs.org/en/download/))
- Docker
- The QIT CLI ([Installation instructions](https://qit.woo.com/docs/getting-started/#installation))
- Test keys for a Stripe account
- For Becs Direct Debit tests, you also need test keys for a Stripe account based in Australia (AU)
- For BLIK tests, you also need test keys for a Stripe account based in Poland (PL)
- For the Optimized Checkout save-and-reuse tests, you also need test keys for a Stripe account with Link turned off in its payment method configuration

### Environment Setup for QIT

- Copy the file `/tests/e2e/qit/qit.env.example` to `/tests/e2e/qit/qit.env`.
- Edit the variables in the `qit.env` file and replace the values with your Stripe test keys.

If you want to run the Becs Direct Debit or BLIK e2e tests, you need to have Stripe test keys for an Australian account (for Becs) or a Polish account (for BLIK). In these cases, you need to copy `/tests/e2e/qit/qit.au.env.example` to `/tests/e2e/qit/qit.au.env` for Becs or `/tests/e2e/qit/qit.pl.env.example` to `/tests/e2e/qit/qit.pl.env` for BLIK, and then replace the key values with your test keys. The Optimized Checkout save-and-reuse tests follow the same pattern with `/tests/e2e/qit/qit.link-off.env.example`, for an account with Link turned off; `npm run test:e2e:qit` does not run them yet.

### Running QIT tests

`npm run test:e2e:qit`

You can also run the tests directly via this more verbose command:

`qit run:e2e --config=qit.json --profile=main --test-package=./tests/e2e --env_file=./tests/e2e/qit/qit.env`

At this time, the main e2e test suites are run, but the Becs, BLIK, and Optimized Checkout Link-off tests are **not run**.
