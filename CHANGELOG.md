# Changelog

## [2.4.0] - 2026-12-23

- With Voucherly components the checkout shows only the Voucherly methods that can pay the cart: a method below its minimum amount, meal vouchers when nothing left in the cart can be paid with them, and the Voucherly credit or company prepaid allowance the customer cannot use are left out
- When "Confirm the payment" is an order status, a paid order waits in the new "Waiting for Voucherly confirmation" status, so the merchant can remove the products missing after picking; the confirmation then charges only the products delivered
- When one order of a cart split among several carriers is cancelled, its products are left out of the confirmation instead of refunding the whole payment
- Cart rules go to Voucherly with their name and code, shown on the payment page, and the confirmation sends back what each one takes off the delivered order, also for a cart rule added in the back office
- The payment matches the order total to the cent with every rounding setting of PrestaShop; gift wrapping is sent as its own line
- Update voucherly/voucherly-php-sdk to 2.6.0

## [2.3.1] - 2026-12-18

- A product line whose price is above its catalogue price no longer makes Voucherly refuse the payment
- When Apple Pay or Google Pay shows no button on the customer's device, the express row says so and asks to choose another method

## [2.3.0] - 2026-12-18

- New Checkout setting: with Voucherly components, the default on a new install, each Voucherly payment method gets its own row at checkout and the customer pays without leaving the shop, also in the One Page Checkout of PrestaShop 9.2; shops that update keep the hosted checkout
- Meal vouchers share one "Pay with meal vouchers" row; names, logos and order of the rows come from Voucherly
- Express methods such as Apple Pay and Google Pay pay in one click with their own button in place of the order button
- The customer can pay part of the order with meal vouchers and the rest with another Voucherly method, or cancel the payment and get back what was paid; other payment methods are hidden until the order is paid
- Saved cards are shown inside their row, and can also pay the rest after a partial payment
- Customers can pay with their Voucherly credit and top it up at checkout
- Company prepaid allowance, through the new `actionVoucherlyPaymentCompany` hook
- New `actionVoucherlyPaymentStore` hook to assign the payment to one of the merchant's stores; the checkout shows the payment methods of that store
- New "Confirm the payment" setting: confirm every Voucherly payment as soon as the customer pays, or when the order reaches a chosen status and cancel it when the order is cancelled before; left empty, the auto-confirm of the Voucherly Dashboard applies as before
- The invoice and delivery addresses of the cart go to Voucherly with the payment and prefill the forms of payment methods such as Floa
- When Voucherly issues receipts and invoices for the merchant, the customer can ask for the invoice in the address form, with the tax code of a private person or the company, VAT number, SDI code and PEC of a business; Voucherly issues the invoice, or the receipt when none is asked, and an invoiced order keeps its invoice data (holder, tax code, VAT number, SDI code, PEC, address) in the order page of the back office and in the customer's order details
- Update voucherly/voucherly-php-sdk to 2.5.0

## [2.2.0] - 2026-12-11

- Title and description of the payment method can be changed in the settings, for each language
- Option to hide the logos of the payment methods at checkout
- New "Categories excluded from meal vouchers" setting: products in these categories are always sent as non-food
- New `actionVoucherlyPaymentLine` hook to adjust the order lines sent to Voucherly
- Update voucherly/voucherly-php-sdk to 2.1.0

## [2.1.0] - 2026-10-01

- Requires PrestaShop 1.7.8 or later (PHP 7.4 or later), tested up to PrestaShop 9.2
- Update voucherly/voucherly-php-sdk to 2.0.0
- Make the payment callback idempotent when Voucherly delivers the same payment more than once, even concurrently, so a cart never gets two orders
- Fix the paid amount of orders of 1,000 € or more, which were created in "Payment error" status
- Fix fatal error when saving the settings without a valid API key
- Fix fatal errors when the Voucherly API cannot be reached at checkout, on return from Voucherly and in the payment callback
- Fix the Voucherly payment option with the One Page Checkout of PrestaShop 9.2
- Hide manual and custom payment methods from the checkout icons
- Hide expired saved cards
- Show saved card logos at the same size as the Voucherly logo
- Link the order page to the payment on the new Voucherly Dashboard address
- Fix PHP 8.2+ deprecation notice
- Fix Italian translation of the checkout error messages
- PrestaShop validator fixes

## [2.0.2] - 2026-02-10

- Fix checkout as a guest customer

## [2.0.1] - 2025-02-17

- Refactor Voucherly icon's style

## [2.0.0] - 2025-01-13

- Added "Shipping as food" option
- Display payment gateways' icons
- Pay with customer payment methods
- Added "Category for food products" option
