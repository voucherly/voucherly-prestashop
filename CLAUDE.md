# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

PrestaShop payment module for Voucherly (Italian meal voucher payments). Distributed as a ZIP attached to GitHub releases, not through PrestaShop Addons. Supports PrestaShop 1.7.8 to 9.x on PHP 7.4 or later: the Voucherly SDK uses typed properties, and 1.7.8 is the first PrestaShop release running on PHP 7.4.

## Commands

```bash
composer install                    # Dev tools (php-cs-fixer, phpstan, php-dev-tools) in the host vendor
composer fix-code                   # php-cs-fixer + autoindex + header-stamp

# Local test environment (Docker, run from Git Bash). Version: 1.7 (1.7.8.11, PHP 7.4), 8 (8.2.8, PHP 8.1, default), 9 (9.2.0, PHP 8.5)
scripts/env.sh start [1.7|8|9]      # http://localhost:8017 | 8080 | 8090, back office /admin-dev (demo@prestashop.com / prestashop_demo)
scripts/env.sh tunnel [version]     # Public HTTPS URL (Voucherly rejects non-HTTPS callback URLs); prints URL and a new admin password
scripts/env.sh tunnel-stop [version]
scripts/env.sh log [version]        # PHP error log + latest PrestaShop log entries
scripts/env.sh phpstan [version]    # PHPStan level 5 against that PrestaShop version, as the PrestaShop validator does
scripts/env.sh cs                   # php-cs-fixer and header-stamp in dry-run mode
scripts/env.sh console [version] <args>     # bin/console
scripts/env.sh zip                  # build/voucherly-prestashop.zip
scripts/env.sh destroy [version]    # Delete containers and data
```

The module folder is mounted live into the container, while its `vendor` is a separate volume holding only production dependencies, as in the ZIP. PrestaShop redirects every host but the main shop URL, so while the tunnel is up the shop lives on the tunnel host and `tunnel-stop` moves it back to localhost.

## Release

Releases work as in the Voucherly SDKs. `.github/workflows/ci.yml` checks every pull request and every push to `main`: PHPStan against 1.7.8, 8.2 and 9.2, coding standards, PHP 7.4 lint, and `scripts/build-zip.sh`, whose ZIP is kept as an artifact.

A release is a pushed tag `vX.Y.Z`. Bump the version and add the `## [X.Y.Z] - YYYY-MM-DD` section to `CHANGELOG.md` first (see Version Management). `.github/workflows/release.yml` checks that the tag, `voucherly.php`, `composer.json` and a dated `CHANGELOG.md` section agree, runs the CI, then builds the ZIP and creates the GitHub release with `voucherly-prestashop.zip` and that section as notes. Never create a GitHub release by hand. Files listed in `scripts/list-of-excluded-files.txt` are kept out of the ZIP.

The online PrestaShop validator (validator.prestashop.com) needs a PrestaShop account, so it is run by hand on the built ZIP.

## Architecture

- `voucherly.php`: `Voucherly extends PaymentModule`. Configuration and refund forms (`getContent`), checkout option and saved cards (`hookPaymentOptions`), Voucherly box on the order page (`hookDisplayAdminOrderMainBottom`).
- `controllers/front/payment.php`: builds `CreatePaymentRequest` from the cart and redirects to the Voucherly hosted checkout.
- `controllers/front/callback.php`: server-to-server webhook that creates the order with `validateOrder`. Voucherly retries it up to 3 times when the answer is not HTTP 2xx with `ok:true`, also concurrently, so it holds a MySQL `GET_LOCK` on the cart and answers duplicates with `ok:true`. It always answers HTTP 200 with `ok`/`stop` in the JSON.
- `controllers/front/redirect.php`: customer return from Voucherly. Voucherly delivers the callback first, so the order already exists.
- `classes/VoucherlyUsers.php`: maps PrestaShop customers to Voucherly customers, per environment (`t` sandbox, `p` live).

Payment gateways are cached in the `VOUCHERLY_GATEWAYS` configuration, with their configuration in `VOUCHERLY_GATEWAYS_CONFIGURATION`, when the settings are saved and once a day; `Hidden` and `Custom` gateways are filtered out at display time.

### Component checkout (one row per gateway)

The merchant chooses the checkout in `VOUCHERLY_CHECKOUT_MODE`: `components` ("Voucherly components", recommended and the default of a new install) or `hosted` ("Hosted checkout"), read by `Voucherly::getCheckoutMode()`. The mode is never inferred from the publishable key (Francesco, 2026-12-14): saving Voucherly components without the publishable key of the environment in use is refused, and `upgrade-2.3.0.php` sets `hosted` on shops that update. The publishable keys stay always visible, next to the API keys, so that the merchant is led to Voucherly components (Francesco, 2026-12-14); `views/js/admin.js` shows title, description and logos only with the hosted checkout. With Voucherly components and at least one cached checkout gateway, `hookPaymentOptions` returns one `PaymentOption` per row instead of the single hosted-checkout option. The rules mirror the WooCommerce plugin (`voucherly-woocommerce`, `CLAUDE.md`), so a product decision is taken there first.

- `classes/VoucherlyCheckout.php` holds the logic. Rows come from `VOUCHERLY_GATEWAYS` (`GET /v1/payment_gateways?include=Methods`): `MealVoucher` modalities share one "Pay with meal vouchers" row with `allowed: ["MealVoucher"]`, other modalities get `GATEWAY:code`, a gateway without modalities gets `GATEWAY`; names and icons are `checkoutName`/`checkoutImages`, in API order. `Hidden` gateways are left out, and of the `Custom` ones only `WALLET` (logged-in customer with a Voucherly customer, even at zero, with the balance note from `customers->retrieve(..., include Wallet)`) and `PREPAID` (company from the hook and a prepaid policy with something left today).
- A store can have its own payment gateway configuration on Voucherly, so the rows, and the icons of the single option, follow the store of the cart (`VoucherlyCheckout::getGatewaySelection()`). `GET /v1/payment_gateways` resolves the configuration as `POST /v1/payments` does (configuration given, then the API key's default, then the store's, then the merchant's default) and answers with `paymentGatewayConfigurationId` besides `items`. With a store from `actionVoucherlyPaymentStore` the module calls it with `storeId`, or with `storeExternalId1` and `storeExternalId2` for a `CreatePaymentRequestStore` (Voucherly looks for `externalId1` first, then `externalId2`, as at creation, and never creates a store from the list), and keeps the configuration and the list per store and environment for 15 minutes in table `voucherly_store_gateways` (`VoucherlyStoreGateways`), emptied by every refresh of `VOUCHERLY_GATEWAYS`. One cache per store, not one per configuration (Francesco, 2026-12-13): the call that reveals a store's configuration already returns its list, so splitting them would save no call. A list that cannot be read is kept empty for five minutes, so the checkout falls back on the hosted page, which resolves the store itself, rather than offer the default gateways.
- The cart's Payment is created with `paymentGatewayConfigurationId` of the rows, so the customer pays on the configuration of the rows shown even if the merchant switches it meanwhile; a store the API could not look up sends none, because the default could take the Payment away from the store's own configuration. PATCH takes no configuration, so `voucherly_cart_payment` keeps it in `configuration_key` and a configuration changed while nothing is paid gets a new Payment. A creation refused with `RESOURCE_MISSING` on `paymentGatewayConfigurationId` (switched off or deleted; Voucherly answers 400) reads the gateways again and creates the Payment once more on the configuration in force.
- Each row's action is `component?row=<id>`: the One Page Checkout of PrestaShop 9.2 keys the selected option on module, action and texts, so two rows with the same action would select each other.
- One Payment per cart and environment, kept in table `voucherly_cart_payment` (`VoucherlyCartPayment`, with a MySQL lock per cart) with a hash of its lines and the keys of store and company. `controllers/front/component.php` answers the browser: `payment` creates it on the first row selection or PATCHes the lines and store (a company changed while nothing is paid gets a new Payment, because PATCH takes no company), `confirm` runs the core stock checks and sends `metadata.cartId`, the customer and the billing and shipping details, `cancel` voids it. Once part is paid Voucherly refuses new lines, so a changed cart blocks the rows with the amount already paid and a cancel link. With `wallet=1` (Express) a cart that no longer matches is refused instead of PATCHed, because the customer approved that amount in the sheet.
- The cart's invoice address goes on the Payment as `billingDetails`, with the customer's email, and its delivery address as `shippingDetails`, left out for a virtual cart (work item #1017): `PaymentContactDetails` with a `PaymentAddress`, built by `VoucherlyCheckout::getPaymentDetails()` with the state's `iso_code` as `province` (`MI` for Italy), `phone_mobile` or else `phone`, and every value cut to the length Voucherly accepts. Methods such as Floa read them to fill their forms; Voucherly keeps them on the Payment, never on the customer, and does not check email or postcode. The addresses are complete before the payment step, so they go on the Payment at creation; `voucherly_cart_payment` keeps their hash in `details_key`, and changed addresses are sent with the next PATCH of the lines or alone, a PATCH without lines that does not reload the component and whose refusal is only logged. Each object replaces the Payment's whole, `null` takes it away, and once part of the Payment is paid Voucherly refuses them as it refuses a new customer. The deprecated `shippingAddress` text is no longer sent.
- The PrestaShop order is created by the callback, never at confirmation: `validateOrder` with the cart from `metadata.cartId`, as for the hosted page. `redirect.php` sends a Payment still `Requested` back to checkout.
- While the session Payment is partly paid only Voucherly rows are offered: `actionPresentPaymentOptions` drops the others on 8 and 9, `views/js/checkout.js` hides them on 1.7, and `actionObjectOrderAddBefore` refuses any order of another module for that cart with a `PrestaShopException`.
- `views/js/checkout.js` mounts Voucherly.js in the selected row with `locked: true` (`save: 'never'` for guests), and on the core order button confirms, unlocks and calls `Voucherly.submit()`. Any status but `done` relocks the component; the order button is always freed, because `done` also covers a declined card. Express rows hide the order button and mount `initExpress` in the binary block. The One Page Checkout submits the payment form with `HTMLFormElement.prototype.submit`, which skips `onsubmit`: the script listens to `opcFinalSubmitStarted`, detaches the form so that submit is a no-op, and frees the Pay button with a synthetic persisted `pageshow`, the only event that unlocks it. The OPC creates the guest after page load, so the token is read from `prestashop.static_token`.
- `Cart::getProducts()` keeps one cache per cart, and the stock checks fill it with products that have no prices: the lines are built with `getProducts(true)`.
- Hooks for the shop's developer: `actionVoucherlyPaymentLine`, `actionVoucherlyPaymentStore`, `actionVoucherlyPaymentCompany` (README). Development hooks: `actionVoucherlyClientOptions` (`VoucherlyClient` options, e.g. `baseUrl` and `transport` for a local API) and `actionVoucherlyComponentScript` (`scriptUrl` of Voucherly.js and the checkout `baseUrl`).
- Assets are registered as remote URLs with `?v=<version>`, because PrestaShop puts no version in asset URLs.

### Payment confirmation

`VOUCHERLY_CONFIRM_PAYMENT` ("Confirm the payment", work item #1016, Francesco, 2026-12-16) follows the WooCommerce plugin (`confirmPayment`, see its `CLAUDE.md`) and applies to every Voucherly payment. Empty, the default, sends no `isAutoConfirm` and the module never confirms; `payment` ("On payment") sends `isAutoConfirm: true`; an `OrderState` id (any but `PS_OS_CANCELED`, `PS_OS_REFUND` and `PS_OS_ERROR`) sends `isAutoConfirm: false`, and `hookActionOrderStatusPostUpdate` confirms the Payment of the order's `OrderPayment::$transaction_id` when the order enters that state, and refunds it when the order enters `PS_OS_CANCELED` while the Payment is still `Paid` (the note follows the Payment's `refundedAmount`, not its status, which is `Refunded` even when only authorizations were released). A cart split into several orders (one per carrier, same reference, `Order::getBrother()`) has one Payment, and each Voucherly transaction allows a single capture (a partial capture releases the rest of a card; Younited, FLOA and HeyLight confirm only in full). So the Payment is confirmed only when every order of the cart that is not cancelled has reached the chosen state (`isEveryOtherOrderOfCartAtStatus()`, from `order_history`, so a state reached and then left still counts); until then the order gets a note that the confirmation waits for the others. Cancelling one of them never refunds while others are left, because a refund of a `Paid` Payment releases its authorizations in full: it leaves a note and a warning log asking the merchant to refund that order's amount from the payment page on the Voucherly Dashboard once the Payment is confirmed (the module's refund form refunds the whole Payment and stays as it is), and confirms if the cancelled order was the last one the confirmation waited for. Cancelling the last order left refunds as for a single order. (Francesco, 2026-12-16.) `validateOrder` adds the `OrderPayment` with the transaction id before it sets the first state, so the state the callback gives (`PS_OS_WS_PAYMENT`) can be the confirming one. Results and failures are a private message in the order's customer thread, the only note the order page of 1.7.7 and later shows, and failures also go to `PrestaShopLogger` with the order as object. The hook is registered by `install()` and by `upgrade-2.3.0.php`.

A product is non-food when it is in one of `VOUCHERLY_NON_FOOD_CATEGORIES` (JSON list of ids), otherwise food when `VOUCHERLY_FOOD_CATEGORY` is empty or contains it. `VOUCHERLY_TITLE` and `VOUCHERLY_DESCRIPTION` are per language and fall back to the translated default text when empty. Each product line goes through the `actionVoucherlyPaymentLine` hook, documented in `README.md`. A configuration key added after 2.1.0 needs its default in `install()` and in an `upgrade/upgrade-X.Y.Z.php` script, because a missing key reads as false.

## Version Management

Version must be updated in `voucherly.php` (`$this->version`) and `composer.json`, with a new section in `CHANGELOG.md`. Then run `composer update --lock`: the `version` of `composer.json` is part of the `content-hash` of `composer.lock`.

## Code Standards

- PrestaShop coding standard via `.php-cs-fixer.dist.php`, GPL headers via header-stamp (`assets/gpl.txt`); header-stamp is limited to source files because it rewrites the `composer.json` license.
- `composer fix-code` runs autoindex with `--exclude=vendor,build`: an `index.php` inside `vendor` makes php-cs-fixer stop silently with exit code 0. If php-cs-fixer stops at 0% without a report, delete `vendor` and run `composer install` again.
- PHP files are checked out with LF (`.gitattributes`), so php-cs-fixer gives the same result on Windows as in CI.
- Smarty variables are always escaped (`|escape:'html':'UTF-8'`); in the front office PrestaShop turns that modifier into a no-op because output is already escaped.
- Translations use the legacy system: `translations/it.php`, keys are `<{voucherly}prestashop>{source}_{md5}`. Front controllers must call `$this->module->l('...', 'payment')` with their file name as source.
- No automated test suite is configured.
