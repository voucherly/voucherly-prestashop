# Voucherly x PrestaShop


The official [Voucherly][voucherly] PrestaShop plugin.

Requires PrestaShop 1.7.8 to 9.x and PHP 7.4 or later. Download `voucherly-prestashop.zip` from the [latest release][release] and upload it from Modules > Module Manager > Upload a module.

## Changing the order lines

Before the payment is created, the module runs the `actionVoucherlyPaymentLine` hook for each product of the cart. A module registered on it receives `line`, the `VoucherlyApi\Request\PaymentLineRequest` that will be sent, `product`, the row of `Cart::getProducts()`, and `cart`. The line is an object, so changes made to it are kept. For example, to send a product as non-food:

```php
public function hookActionVoucherlyPaymentLine(array $params)
{
    if (123 === (int) $params['product']['id_product']) {
        $params['line']->product->lineType = VoucherlyApi\Enum\LineType::NON_FOOD;
    }
}
```

With Voucherly components the payment is created before the order exists, when the customer selects a Voucherly row, and the line is built again whenever the cart changes.

## Paying without leaving the shop

The Checkout setting chooses how the customer pays. With Voucherly components, the recommended checkout, each Voucherly payment method gets its own row at checkout, where the customer pays without leaving the shop; it needs the publishable key of the environment in use. With the hosted checkout the customer leaves the shop and pays on the Voucherly page, and the settings can hide the logos of the payment methods. Names, logos and order of the rows come from Voucherly, and the order is created when Voucherly confirms the payment.

## Assigning the payment to a store

The `actionVoucherlyPaymentStore` hook receives `store`, by reference and `null`, and `cart`. Set `store` to a `VoucherlyApi\Request\CreatePaymentRequestStore`, which names the store by your own identifiers `externalId1` and `externalId2`, or to the ID of a Voucherly store such as `sto_01jkqh8ksaeszr3kme0vcq0hbz`; any other value sends no store. When no store matches your identifiers, Voucherly creates one with the `name` you send. When the store changes before anything is paid, the module moves the payment to the new store; once part of it is paid, the payment keeps its store. The checkout also shows the payment methods of that store, which can differ from the merchant's default, unless your API key has a payment gateway configuration of its own.

```php
public function hookActionVoucherlyPaymentStore(array $params)
{
    $store = new VoucherlyApi\Request\CreatePaymentRequestStore();
    $store->externalId1 = 'MI01';
    $store->name = 'Milano Centro';
    $params['store'] = $store;
}
```

## Company prepaid allowance

When the customer's company lives in your shop's data, for example in a B2B or corporate-welfare module, the `actionVoucherlyPaymentCompany` hook sends it with the payment. It receives `company`, by reference and `null`, and `cart`. Set `company` to a `VoucherlyApi\Request\CreatePaymentRequestCompany`, which names the company by your own `referenceId` and its `name`, or to the ID of a Voucherly company; any other value sends no company. When no company matches your `referenceId`, Voucherly creates one, and the customer of the payment joins it. With Voucherly components, a logged-in customer whose company has an active prepaid policy on Voucherly sees a prepaid row at checkout, with the amount still available. When the company changes before anything is paid, the module creates a new payment.

```php
public function hookActionVoucherlyPaymentCompany(array $params)
{
    $company = new VoucherlyApi\Request\CreatePaymentRequestCompany();
    $company->referenceId = 'ACME';
    $company->name = 'Acme S.p.A.';
    $params['company'] = $company;
}
```

PrestaShop passes `$params` by value, but `store` and `company` are references, so assigning them changes the value the module reads.

## Other payment methods next to Voucherly

With Voucherly components a customer can pay part of the order with meal vouchers and the rest with any other Voucherly method. Once part is paid, the checkout shows only the Voucherly methods, and an order of another payment module is refused, because it would charge the whole order again. To pay with another method instead, the customer cancels the Voucherly payment from the checkout page and what was paid is refunded.

Payment buttons that other modules show outside the checkout, such as express buttons on the cart or product page, do not know about the partial payment. If you use Voucherly for meal vouchers, the safest setup is to keep Voucherly as the only payment method, or to turn off express buttons outside the checkout.

[voucherly]: https://voucherly.it
[release]: https://github.com/voucherly/voucherly-prestashop/releases/latest
