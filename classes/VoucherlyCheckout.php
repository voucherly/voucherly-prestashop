<?php
/**
 * Copyright (C) 2024 Voucherly
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @author    Voucherly <info@voucherly.it>
 * @copyright 2024 Voucherly
 * @license   https://opensource.org/license/gpl-3-0/ GNU General Public License version 3 (GPL-3.0)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

use VoucherlyApi\Enum\LineType;
use VoucherlyApi\Enum\PaymentMode;
use VoucherlyApi\Enum\PaymentStatus;
use VoucherlyApi\Exception\ApiException;
use VoucherlyApi\Model\Payment;
use VoucherlyApi\Model\PaymentAddress;
use VoucherlyApi\Model\PaymentBillingDetails;
use VoucherlyApi\Model\PaymentContactDetails;
use VoucherlyApi\Request\CreatePaymentRequest;
use VoucherlyApi\Request\CreatePaymentRequestCompany;
use VoucherlyApi\Request\CreatePaymentRequestCustomer;
use VoucherlyApi\Request\CreatePaymentRequestStore;
use VoucherlyApi\Request\PaymentCheckoutRequest;
use VoucherlyApi\Request\PaymentDiscountPromotion;
use VoucherlyApi\Request\PaymentDiscountRequest;
use VoucherlyApi\Request\PaymentLineRequest;
use VoucherlyApi\Request\PaymentLineRequestProduct;
use VoucherlyApi\Request\UpdatePaymentRequest;
use VoucherlyApi\Request\UpdatePaymentRequestCustomer;

/**
 * The checkout paid with the Voucherly.js component: one row per Voucherly payment method, all paying the same Voucherly Payment of the cart.
 */
class VoucherlyCheckout
{
    public const MEAL_VOUCHER_TYPE = 'MealVoucher';

    public const WALLET_GATEWAY_ID = 'WALLET';

    public const PREPAID_GATEWAY_ID = 'PREPAID';

    public const GIFT_WRAPPING_LINE_ID = 'gift_wrapping';

    /** @var Voucherly */
    private $module;

    /** @var Context */
    private $context;

    /** @var array{cartId: int, checkout: array{rows: string[], wallet: ?array, prepaid: ?array}|null}|null */
    private $cartCheckout;

    /** @var array{cartId: int, payment: Payment|null}|null */
    private $paidSessionPayment;

    /** @var array<string, array{configurationId: ?string, gateways: ?string}> the gateway selection of each store, read once per request */
    private $storeGatewaySelections = [];

    public function __construct(Voucherly $module, Context $context)
    {
        $this->module = $module;
        $this->context = $context;
    }

    public static function getPublishableKey(): string
    {
        return trim((string) Configuration::get(Configuration::get('VOUCHERLY_SANDBOX') ? 'VOUCHERLY_SAND_PK' : 'VOUCHERLY_LIVE_PK'));
    }

    /**
     * The checkout rows paid with the component, each with the `paymentGateways.allowed` it passes to it: none with the hosted checkout, and then the single option with the hosted checkout stays.
     * Every meal-voucher modality joins one row; every other modality, or gateway without modalities, gets its own.
     *
     * @return object[]
     */
    public static function getComponentRows(Voucherly $module): array
    {
        // The settings refuse Voucherly components without the publishable key, which is missing only before the first save.
        if (Voucherly::CHECKOUT_HOSTED === Voucherly::getCheckoutMode() || '' === self::getPublishableKey()) {
            return [];
        }

        return array_values(self::buildComponentRows($module, $module->getCheckout()->getGatewaysJson(Context::getContext()->cart)));
    }

    /**
     * The rows of a list of gateways, keyed by row id: the configuration's catalog gives the rows the checkout draws, the checkout of the cart the ones available now.
     * The customer's credit and company prepaid quota are rows too, as on the hosted page.
     *
     * @param string|false|null $gatewaysJson
     *
     * @return array<string, object>
     */
    private static function buildComponentRows(Voucherly $module, $gatewaysJson): array
    {
        $rows = [];
        foreach (Voucherly::getCheckoutGateways($gatewaysJson, [self::WALLET_GATEWAY_ID, self::PREPAID_GATEWAY_ID]) as $gateway) {
            $methods = $gateway->methods ?? [];
            if ([] === $methods) {
                // A Voucherly that gives no checkout labels for the gateway leaves its name and image.
                $checkoutImages = $gateway->checkoutImages ?? ('' === (string) ($gateway->src ?? '') ? [] : [$gateway->src]);
                $methods = [(object) ['code' => null, 'type' => $gateway->type ?? '', 'checkoutName' => $gateway->checkoutName ?? $gateway->name, 'checkoutImages' => $checkoutImages, 'isExpress' => false]];
            }

            // The modality's type decides, not the gateway's: Satispay is Other, its meal vouchers are MealVoucher.
            foreach ($methods as $method) {
                if (self::MEAL_VOUCHER_TYPE !== ($method->type ?? '')) {
                    continue;
                }
                if (!isset($rows[self::MEAL_VOUCHER_TYPE])) {
                    $rows[self::MEAL_VOUCHER_TYPE] = (object) [
                        'id' => self::MEAL_VOUCHER_TYPE,
                        'name' => html_entity_decode($module->l('Pay with meal vouchers', 'voucherlycheckout'), ENT_QUOTES, 'UTF-8'),
                        'allowed' => [self::MEAL_VOUCHER_TYPE],
                        'icons' => [],
                        'express' => false,
                    ];
                }
                array_push($rows[self::MEAL_VOUCHER_TYPE]->icons, ...(array) ($method->checkoutImages ?? []));
            }

            // Name and images come from Voucherly, by the rule its component uses for its own rows: no image means none, never the gateway's.
            foreach ($methods as $method) {
                if (self::MEAL_VOUCHER_TYPE === ($method->type ?? '')) {
                    continue;
                }

                $code = isset($method->code) && '' !== (string) $method->code ? (string) $method->code : null;
                $id = null === $code ? $gateway->id : $gateway->id . '_' . $code;
                $rows[$id] = (object) [
                    'id' => $id,
                    'name' => (string) ($method->checkoutName ?? $gateway->name),
                    'allowed' => [null === $code ? $gateway->id : $gateway->id . ':' . $code],
                    'icons' => array_values((array) ($method->checkoutImages ?? [])),
                    // Paid with its own button, which opens a sheet or a popup only from the customer's click, so the button takes the place of Place order.
                    'express' => (bool) ($method->isExpress ?? false),
                ];
            }
        }

        return $rows;
    }

    /**
     * Whether Voucherly offers the row for the cart, from the checkout of the cart: a method below its minimum, meal vouchers once the food part is paid, the credit or prepaid quota of a customer who has none are left out.
     * Without that answer every row stays and the component is the last filter, except credit and prepaid quota, which only the answer tells from a customer who has none.
     */
    public function isRowAvailable($row, Cart $cart): bool
    {
        $checkout = $this->getCartCheckout($cart);
        if (null === $checkout) {
            return [self::WALLET_GATEWAY_ID] !== $row->allowed && [self::PREPAID_GATEWAY_ID] !== $row->allowed;
        }

        return in_array($row->id, $checkout['rows'], true);
    }

    public function getRowNote($row, Cart $cart): ?string
    {
        if ([self::WALLET_GATEWAY_ID] === $row->allowed) {
            return $this->getWalletNote($cart);
        }

        if ([self::PREPAID_GATEWAY_ID] === $row->allowed) {
            return $this->getPrepaidNote($cart);
        }

        return null;
    }

    public function getWalletNote(Cart $cart): ?string
    {
        $wallet = $this->getCartCheckout($cart)['wallet'] ?? null;
        // A company that hides its prices hides the balance too.
        if (null === $wallet || null === $wallet['totalAmount']) {
            return null;
        }

        $amount = (int) $wallet['totalAmount'];
        // Credit topped up with meal vouchers pays only food products: the note carries the same tag as the balance in Voucherly's own component.
        $voucherAmount = min((int) $wallet['totalVoucherAmount'], $amount);
        if (0 < $voucherAmount && $voucherAmount === $amount) {
            return sprintf($this->plain($this->module->l('%s available in meal vouchers, food only', 'voucherlycheckout')), $this->formatAmount($amount));
        }

        if (0 < $voucherAmount) {
            return sprintf($this->plain($this->module->l('%1$s available, %2$s of it in meal vouchers, food only', 'voucherlycheckout')), $this->formatAmount($amount), $this->formatAmount($voucherAmount));
        }

        return sprintf($this->plain($this->module->l('%s available', 'voucherlycheckout')), $this->formatAmount($amount));
    }

    // The daily allowance left; a policy without a daily cap, or a company that hides its prices, has no amount to show.
    public function getPrepaidNote(Cart $cart): ?string
    {
        $amount = $this->getCartCheckout($cart)['prepaid']['availableAmount'] ?? null;
        if (null === $amount) {
            return null;
        }

        return sprintf($this->plain($this->module->l('%s available', 'voucherlycheckout')), $this->formatAmount((int) $amount));
    }

    // Once part of the cart's Payment is paid, only Voucherly can take the rest: another payment module would charge the whole order again.
    public function hasPartialPayment(Cart $cart): bool
    {
        return null !== $this->getPaidSessionPayment($cart);
    }

    /**
     * What Voucherly offers to pay the cart, read once per request: the row ids, and the customer's credit and prepaid quota for their notes.
     * PrestaShop keeps no server session to hold it longer, and the payment step is drawn again only when the page loads or the cart changes.
     * Until part of the cart's Payment is paid the cart decides, since that Payment may still carry an older cart; afterwards the Payment's lines are locked, so its own checkout is exact.
     *
     * @return array{rows: string[], wallet: ?array, prepaid: ?array}|null null without products or when Voucherly does not answer
     */
    private function getCartCheckout(Cart $cart): ?array
    {
        if (null !== $this->cartCheckout && $this->cartCheckout['cartId'] === (int) $cart->id) {
            return $this->cartCheckout['checkout'];
        }

        $this->cartCheckout = ['cartId' => (int) $cart->id, 'checkout' => null];
        if (!Validate::isLoadedObject($cart) || 0 === (int) $cart->nbProducts()) {
            return null;
        }

        try {
            $payment = $this->getPaidSessionPayment($cart);
            $client = $this->module->getCheckoutClient();
            $checkout = null === $payment ? $client->payments->checkout($this->getCartCheckoutRequest($cart)) : $client->payments->retrieveCheckout($payment->id);
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: unable to read the checkout of the cart: ' . $ex->getMessage(), 2, $ex->getCode(), 'Cart', (int) $cart->id, true);

            return null;
        }

        VoucherlyInvoiceFields::rememberAvailability($checkout->invoice);
        $data = [
            'rows' => array_keys(self::buildComponentRows($this->module, (string) json_encode(Voucherly::formatPaymentGateways($checkout->paymentGateways ?? [])))),
            'wallet' => null,
            'prepaid' => null,
        ];
        foreach ($checkout->paymentGateways ?? [] as $gateway) {
            if (self::WALLET_GATEWAY_ID === $gateway->id && null !== $gateway->wallet) {
                $data['wallet'] = ['totalAmount' => $gateway->wallet->totalAmount, 'totalVoucherAmount' => $gateway->wallet->totalVoucherAmount];
            } elseif (self::PREPAID_GATEWAY_ID === $gateway->id && null !== $gateway->prepaid) {
                $data['prepaid'] = ['availableAmount' => $gateway->prepaid->availableAmount];
            }
        }

        return $this->cartCheckout['checkout'] = $data;
    }

    // The body of the cart's Payment without what Voucherly ignores here, and with the configuration of the rows and the day the prepaid quota is counted on, in the shop's timezone.
    private function getCartCheckoutRequest(Cart $cart): PaymentCheckoutRequest
    {
        $request = new PaymentCheckoutRequest();

        $store = $this->getPaymentStore($cart);
        if ($store instanceof CreatePaymentRequestStore) {
            $request->store = $store;
        } elseif (null !== $store) {
            $request->storeId = $store;
        }

        $company = $this->getPaymentCompany($cart);
        if ($company instanceof CreatePaymentRequestCompany) {
            $request->company = $company;
        } elseif (null !== $company) {
            $request->companyId = $company;
        }

        // Only a logged-in customer has a credit to show: a guest's Payment carries no customer the shop keeps.
        $customerId = $this->getLoggedVoucherlyCustomerId();
        if ('' !== $customerId) {
            $request->customerId = $customerId;
        }

        $configurationId = $this->getGatewaySelection($cart)['configurationId'];
        if (null !== $configurationId) {
            $request->paymentGatewayConfigurationId = $configurationId;
        }

        $request->referenceDate = new DateTimeImmutable('now');
        [$request->lines, $request->discounts] = $this->getPaymentLinesAndDiscounts($cart);

        return $request;
    }

    /**
     * What is paid and what is left, shown above the payment methods while the cart's Payment is partly paid.
     *
     * @return array{message: string, blocked: bool}|null
     */
    public function getPaymentNotice(Cart $cart): ?array
    {
        $payment = $this->getPaidSessionPayment($cart);
        $stored = VoucherlyCartPayment::get((int) $cart->id);
        if (null === $payment || null === $stored) {
            return null;
        }

        // Voucherly refuses new lines once part of the Payment is paid, so a changed cart blocks the rows until the customer puts it back or cancels.
        if ($stored['hash'] !== $this->getCartHash($cart)) {
            return ['message' => $this->getPaidCartChangedMessage($payment), 'blocked' => true];
        }

        return ['message' => $this->getPaidMessage($payment), 'blocked' => false];
    }

    public function getPaidMessage(Payment $payment): string
    {
        return sprintf(
            $this->plain($this->module->l('You already paid %1$s. %2$s is left to pay. Choose how to pay the rest.', 'voucherlycheckout')),
            $this->formatAmount((int) $payment->paidAmount),
            $this->formatAmount((int) $payment->finalAmount - (int) $payment->paidAmount)
        );
    }

    public function getGatewaysJson(?Cart $cart): ?string
    {
        return $this->getGatewaySelection($cart)['gateways'];
    }

    /**
     * The gateways the checkout lists and the configuration they belong to, which the cart's Payment is created on, so the customer pays with one of the rows shown even if the merchant switches configuration meanwhile.
     * A store's Payments use the configuration the store resolves to, so the list follows the store of the cart; configurationId is null when Voucherly did not resolve it for that store.
     *
     * @return array{configurationId: ?string, gateways: ?string}
     */
    public function getGatewaySelection(?Cart $cart): array
    {
        $store = null !== $cart && Validate::isLoadedObject($cart) ? $this->getPaymentStore($cart) : null;
        $storeQuery = self::getStoreQuery($store);
        $gatewaysJson = Configuration::get('VOUCHERLY_GATEWAYS');
        if (null === $storeQuery) {
            // A store the API cannot look up may have a configuration of its own, which only the Payment's own resolution picks.
            $configurationId = null === $store ? (string) Configuration::get('VOUCHERLY_GATEWAYS_CONFIGURATION') : '';

            return ['configurationId' => '' === $configurationId ? null : $configurationId, 'gateways' => false === $gatewaysJson ? null : (string) $gatewaysJson];
        }

        $storeKey = md5((string) json_encode($storeQuery));
        if (isset($this->storeGatewaySelections[$storeKey])) {
            return $this->storeGatewaySelections[$storeKey];
        }

        $selection = VoucherlyStoreGateways::get($storeKey);
        if (null === $selection) {
            try {
                $catalog = $this->module->fetchCatalog($store);
                $selection = [
                    'configurationId' => Voucherly::getPaymentGatewayConfigurationId($catalog),
                    'gateways' => (string) json_encode(Voucherly::formatPaymentGateways($catalog->paymentGateways ?? [])),
                ];
                // The configuration a store resolves to can change on the dashboard, so its list is read again often.
                VoucherlyStoreGateways::save($storeKey, $selection['configurationId'], $selection['gateways'], 900);
            } catch (Exception $ex) {
                // The default rows could offer gateways the store's Payment does not have, so without the store's own list the checkout keeps the hosted page, which resolves the store itself.
                PrestaShopLogger::addLog('Voucherly: unable to read the payment gateways of store ' . json_encode($storeQuery) . ': ' . $ex->getMessage(), 3, $ex->getCode(), null, null, true);
                $selection = ['configurationId' => null, 'gateways' => '[]'];
                VoucherlyStoreGateways::save($storeKey, null, $selection['gateways'], 300);
            }
        }

        return $this->storeGatewaySelections[$storeKey] = $selection;
    }

    /**
     * The references that find the store the Payment is created with, or null when there is no store or the API cannot look it up.
     *
     * @param CreatePaymentRequestStore|string|null $store
     *
     * @return array<string, string>|null
     */
    private static function getStoreQuery($store): ?array
    {
        if (is_string($store)) {
            return ['storeId' => $store];
        }

        if (!$store instanceof CreatePaymentRequestStore) {
            return null;
        }

        $query = [];
        foreach (['externalId1' => 'storeExternalId1', 'externalId2' => 'storeExternalId2'] as $property => $parameter) {
            $value = trim((string) ($store->{$property} ?? ''));
            if ('' !== $value) {
                $query[$parameter] = $value;
            }
        }

        return [] === $query ? null : $query;
    }

    /**
     * The cart's Payment, created on the first selection of a Voucherly row and kept in line with the cart.
     *
     * @param bool $create false when the customer confirms the order: the Payment the component shows must already exist
     * @param bool $mayUpdate false after a wallet sheet approved the Payment's amount
     */
    public function prepareSessionPayment(Cart $cart, Customer $customer, bool $create, bool $mayUpdate = true): ?Payment
    {
        $update = $this->getCartPaymentUpdate($cart);
        if ([] === $update->lines) {
            throw new UnexpectedValueException('The cart has no products');
        }
        $hash = md5((string) json_encode($update));
        $store = $this->getPaymentStore($cart);
        $storeKey = $this->getKey($store);
        $companyKey = $this->getKey($this->getPaymentCompany($cart));
        $configurationId = $this->getGatewaySelection($cart)['configurationId'];
        $details = $this->getPaymentDetails($cart, $customer);
        $detailsKey = md5((string) json_encode($details));
        $stored = VoucherlyCartPayment::get((int) $cart->id);
        $payment = null !== $stored ? $this->retrieveOpenPayment($stored['id_payment']) : null;

        // A customer who signs in after the Payment was created needs a Payment with their own Voucherly customer, which shows their saved cards.
        if ($create && null !== $payment && 0 === (int) $payment->paidAmount) {
            $voucherlyCustomerId = VoucherlyUsers::getVoucherlyId((int) $customer->id);
            if ($stored['id_customer'] !== (int) $customer->id || ('' !== $voucherlyCustomerId && $voucherlyCustomerId !== $payment->customerId)) {
                $payment = null;
            }
        }

        // Voucherly cannot change the company or the payment gateway configuration of a Payment, so a change before anything is paid needs a new Payment.
        if (null !== $payment && 0 === (int) $payment->paidAmount && ($stored['company_key'] !== $companyKey || $stored['configuration_key'] !== (string) $configurationId)) {
            if (!$create) {
                throw new UnexpectedValueException('The company or the payment gateway configuration changed after the Payment was created');
            }
            $payment = null;
        }

        if (null !== $payment) {
            // Voucherly refuses a new store once part of the Payment is paid, so the Payment keeps the store it was partly paid in.
            $storeChanged = 0 === (int) $payment->paidAmount && $stored['store_key'] !== $storeKey;

            // Voucherly refuses new billing and shipping details once part of the Payment is paid, as it refuses a new customer.
            $detailsChanged = 0 === (int) $payment->paidAmount && $stored['details_key'] !== $detailsKey;
            $storedDetailsKey = $detailsChanged ? $detailsKey : $stored['details_key'];

            // The amount also catches a Payment changed outside this checkout, for example from the dashboard.
            if (!$storeChanged && $stored['hash'] === $hash && $stored['amount'] === (int) $payment->finalAmount) {
                if ($detailsChanged) {
                    $payment = $this->updatePaymentDetails($cart, $payment, $details);
                    VoucherlyCartPayment::save((int) $cart->id, $payment->id, $stored['id_customer'], $hash, (int) $payment->finalAmount, $stored['store_key'], $stored['company_key'], $stored['configuration_key'], $storedDetailsKey);
                }

                return $payment;
            }

            // The customer approved the Payment's amount in a wallet sheet: a different cart must not change what is charged.
            if (!$mayUpdate) {
                throw new UnexpectedValueException('The cart no longer matches the Payment approved in the wallet');
            }

            if ($storeChanged) {
                if ($store instanceof CreatePaymentRequestStore) {
                    $update->store = $store;
                } else {
                    // A null storeId takes the store off the Payment.
                    $update->storeId = $store;
                }
            }

            if ($detailsChanged) {
                $update->billingDetails = $details['billing'];
                $update->shippingDetails = $details['shipping'];
            }

            try {
                $payment = $this->module->getVoucherlyClient()->payments->update($payment->id, $update);
                VoucherlyCartPayment::save((int) $cart->id, $payment->id, $stored['id_customer'], $hash, (int) $payment->finalAmount, $storeChanged ? $storeKey : $stored['store_key'], $stored['company_key'], $stored['configuration_key'], $storedDetailsKey);

                return $payment;
            } catch (ApiException $ex) {
                // A Payment whose lines or store cannot change is replaced; any other refusal, such as a customer already paying it, reaches the customer.
                if (422 !== $ex->getStatusCode()) {
                    throw $ex;
                }
            }
        }

        if (!$create) {
            return null;
        }

        $request = $this->getPaymentRequest($cart, $customer);
        if (null !== $configurationId) {
            $request->paymentGatewayConfigurationId = $configurationId;
        }

        try {
            $payment = $this->createPayment($request, (int) $customer->id);
        } catch (ApiException $ex) {
            if (!self::isMissingConfiguration($ex)) {
                throw $ex;
            }

            // The merchant switched off or deleted the configuration the rows came from: the rows are read again and the Payment takes the configuration in force.
            PrestaShopLogger::addLog('Voucherly: payment gateway configuration ' . $configurationId . ' not found, the payment gateways are read again: ' . $ex->getMessage(), 2, $ex->getCode(), 'Cart', (int) $cart->id, true);
            $this->module->getAndUpdatePaymentGateways();
            $this->storeGatewaySelections = [];
            $configurationId = $this->getGatewaySelection($cart)['configurationId'];
            if (null === $configurationId) {
                unset($request->paymentGatewayConfigurationId);
            } else {
                $request->paymentGatewayConfigurationId = $configurationId;
            }
            $payment = $this->createPayment($request, (int) $customer->id);
        }
        VoucherlyCartPayment::save((int) $cart->id, $payment->id, (int) $customer->id, $hash, (int) $payment->finalAmount, $storeKey, $companyKey, (string) $configurationId, $detailsKey);

        return $payment;
    }

    // The customer confirmed the order: the Payment shown by the component gets the customer, and the browser then pays it; the callback creates the order once it is paid.
    public function confirmSessionPayment(Cart $cart, Customer $customer, bool $wallet): Payment
    {
        $payment = $this->prepareSessionPayment($cart, $customer, false, !$wallet);
        if (null === $payment) {
            throw new UnexpectedValueException('No open Payment for the cart');
        }

        // As on the hosted page, the Voucherly customer is kept on the shop's customer, so the component shows the cards saved with it at the next checkout.
        if (!$customer->is_guest && !empty($payment->customerId)) {
            VoucherlyUsers::set((int) $customer->id, $payment->customerId);
        }

        $update = new UpdatePaymentRequest();
        $update->metadata = ['cartId' => (string) $cart->id];
        $paymentCustomer = new UpdatePaymentRequestCustomer();
        $paymentCustomer->email = (string) $customer->email;
        $paymentCustomer->firstName = (string) $customer->firstname;
        $paymentCustomer->lastName = (string) $customer->lastname;
        $update->customer = $paymentCustomer;
        $details = $this->getPaymentDetails($cart, $customer);
        $update->billingDetails = $details['billing'];
        $update->shippingDetails = $details['shipping'];

        try {
            // No lines: a change of lines reloads the open component, which would lose what the customer typed in it.
            $payment = $this->module->getVoucherlyClient()->payments->update($payment->id, $update);
        } catch (ApiException $ex) {
            if (409 !== $ex->getStatusCode() || 'PAYMENT_IN_PROGRESS' !== $ex->getErrorCode()) {
                throw $ex;
            }

            // Once part of the Payment is paid only its metadata can change, and the callback needs nothing else.
            $metadataOnly = new UpdatePaymentRequest();
            $metadataOnly->metadata = $update->metadata;
            $payment = $this->module->getVoucherlyClient()->payments->update($payment->id, $metadataOnly);
        }

        return $payment;
    }

    // Voucherly cannot change the lines of a Payment once part of it is paid, so the customer either puts the cart back or cancels the Payment.
    public function cancelSessionPayment(Cart $cart)
    {
        $stored = VoucherlyCartPayment::get((int) $cart->id);
        $payment = null !== $stored ? $this->retrieveOpenPayment($stored['id_payment']) : null;
        if (null !== $payment) {
            $this->module->getVoucherlyClient()->payments->void($payment->id);
        }

        VoucherlyCartPayment::delete((int) $cart->id);
        $this->paidSessionPayment = null;
    }

    public function getCustomerMessage(Exception $ex, Cart $cart): string
    {
        if ($ex instanceof UnexpectedValueException) {
            return $this->plain($this->module->l('Your cart has changed. Check it and pay again.', 'voucherlycheckout'));
        }

        if ($ex instanceof ApiException && 'PAYMENT_IN_PROGRESS' === $ex->getErrorCode()) {
            return $this->getPaidCartChangedMessage($this->getPaidSessionPayment($cart));
        }

        $invoiceMessage = $ex instanceof ApiException ? VoucherlyInvoiceFields::getApiErrorMessage($this->module, $ex) : null;
        if (null !== $invoiceMessage) {
            return VoucherlyInvoiceFields::getPaymentStepMessage($this->module, $invoiceMessage);
        }

        return $this->getUnavailableMessage();
    }

    public function getUnavailableMessage(): string
    {
        return $this->plain($this->module->l('This payment method is not available right now. Try again in a moment or choose another method.', 'voucherlycheckout'));
    }

    public function getPaymentRequest(Cart $cart, Customer $customer, string $customerPaymentMethodId = ''): CreatePaymentRequest
    {
        $request = new CreatePaymentRequest();
        $request->mode = PaymentMode::PAYMENT;
        $request->referenceId = Tools::passwdGen();

        // Left unset, the Payment follows the auto-confirm of the Voucherly Dashboard.
        $confirmPayment = (string) Configuration::get('VOUCHERLY_CONFIRM_PAYMENT');
        if ('' !== $confirmPayment) {
            $request->isAutoConfirm = Voucherly::CONFIRM_ON_PAYMENT === $confirmPayment;
        }

        $store = $this->getPaymentStore($cart);
        if ($store instanceof CreatePaymentRequestStore) {
            $request->store = $store;
        } elseif (null !== $store) {
            $request->storeId = $store;
        }

        $company = $this->getPaymentCompany($cart);
        if ($company instanceof CreatePaymentRequestCompany) {
            $request->company = $company;
        } elseif (null !== $company) {
            $request->companyId = $company;
        }

        $voucherlyCustomerId = VoucherlyUsers::getVoucherlyId((int) $customer->id);
        if (!empty($voucherlyCustomerId)) {
            $request->customerId = $voucherlyCustomerId;

            if ('' !== $customerPaymentMethodId) {
                $request->customerPaymentMethodId = $customerPaymentMethodId;
            }
        }

        $paymentCustomer = new CreatePaymentRequestCustomer();
        $paymentCustomer->firstName = (string) $customer->firstname;
        $paymentCustomer->lastName = (string) $customer->lastname;
        $paymentCustomer->email = (string) $customer->email;
        $request->customer = $paymentCustomer;

        $redirectUrl = urldecode($this->context->link->getModuleLink($this->module->name, 'redirect', [], true));
        $request->redirectOkUrl = $redirectUrl;
        $request->redirectKoUrl = $redirectUrl;
        $request->callbackUrl = urldecode($this->context->link->getModuleLink($this->module->name, 'callback', [], true));

        $details = $this->getPaymentDetails($cart, $customer);
        if (null !== $details['billing']) {
            $request->billingDetails = $details['billing'];
        }
        if (null !== $details['shipping']) {
            $request->shippingDetails = $details['shipping'];
        }

        $address = new Address((int) $cart->id_address_delivery);
        $request->country = Country::getIsoById((int) $address->id_country) ?: null;
        $request->language = Language::getIsoById((int) $this->context->language->id) ?: null;

        $request->metadata = [
            'cartId' => (string) $cart->id,
        ];

        [$request->lines, $request->discounts] = $this->getPaymentLinesAndDiscounts($cart);

        return $request;
    }

    /**
     * The cart's invoice and delivery addresses, which Voucherly keeps on the Payment and methods such as Floa read to fill their forms.
     *
     * @return array{billing: PaymentBillingDetails|null, shipping: PaymentContactDetails|null}
     */
    public function getPaymentDetails(Cart $cart, Customer $customer): array
    {
        return [
            'billing' => $this->getContactDetails((int) $cart->id_address_invoice, (string) $customer->email, new PaymentBillingDetails()),
            'shipping' => $cart->isVirtualCart() ? null : $this->getContactDetails((int) $cart->id_address_delivery, '', new PaymentContactDetails()),
        ];
    }

    /**
     * @template T of PaymentBillingDetails|PaymentContactDetails
     *
     * @param T $details
     *
     * @return T|null
     */
    private function getContactDetails(int $addressId, string $email, $details)
    {
        $address = new Address($addressId);
        if (!Validate::isLoadedObject($address)) {
            return null;
        }

        // Each value with the length Voucherly accepts.
        $contact = [
            'firstName' => [(string) $address->firstname, 100],
            'lastName' => [(string) $address->lastname, 100],
            'company' => [(string) $address->company, 200],
            'email' => [$email, 256],
            'phoneNumber' => [(string) ($address->phone_mobile ?: $address->phone), 50],
        ];
        $postal = [
            'line1' => [(string) $address->address1, 200],
            'line2' => [(string) $address->address2, 200],
            'postalCode' => [(string) $address->postcode, 20],
            'city' => [(string) $address->city, 100],
            'province' => [$address->id_state ? (string) (new State((int) $address->id_state))->iso_code : '', 50],
            'country' => [(string) Country::getIsoById((int) $address->id_country), 2],
        ];

        $hasDetails = false;
        foreach ($contact as $property => [$value, $length]) {
            if ('' !== trim($value)) {
                $details->{$property} = Tools::substr(trim($value), 0, $length);
                $hasDetails = true;
            }
        }

        $postalAddress = new PaymentAddress();
        $hasAddress = false;
        foreach ($postal as $property => [$value, $length]) {
            if ('' !== trim($value)) {
                $postalAddress->{$property} = Tools::substr(trim($value), 0, $length);
                $hasAddress = true;
            }
        }
        if ($hasAddress) {
            $details->address = $postalAddress;
        }

        if ($details instanceof PaymentBillingDetails) {
            foreach (VoucherlyInvoiceFields::getBillingValues($address) as $property => $value) {
                $details->{$property} = $value;
            }
        }

        return $hasDetails || $hasAddress ? $details : null;
    }

    // The details help some payment methods, such as Floa, fill their forms: a refusal must not stop the customer from paying.
    private function updatePaymentDetails(Cart $cart, Payment $payment, array $details): Payment
    {
        $update = new UpdatePaymentRequest();
        $update->billingDetails = $details['billing'];
        $update->shippingDetails = $details['shipping'];

        try {
            $payment = $this->module->getVoucherlyClient()->payments->update($payment->id, $update);
        } catch (ApiException $ex) {
            // Invoice data Voucherly refuses would leave the Payment with the previous ones, so the customer is told now rather than invoiced on those.
            if (null !== VoucherlyInvoiceFields::getApiErrorMessage($this->module, $ex)) {
                throw $ex;
            }

            PrestaShopLogger::addLog('Voucherly: unable to update the billing and shipping details of payment ' . $payment->id . ': ' . $ex->getMessage(), 2, $ex->getCode(), 'Cart', (int) $cart->id, true);
        }

        return $payment;
    }

    public function createPayment(CreatePaymentRequest $request, int $customerId): Payment
    {
        try {
            $payment = $this->module->getVoucherlyClient()->payments->create($request);
        } catch (ApiException $ex) {
            // A Voucherly customer kept on the shop's customer that Voucherly no longer has would refuse every payment of that customer.
            if (empty($request->customerId ?? null) || 'RESOURCE_MISSING' !== $ex->getErrorCode() || self::isMissingConfiguration($ex)) {
                throw $ex;
            }

            PrestaShopLogger::addLog('Voucherly: customer ' . $request->customerId . ' not found, the payment is created without it: ' . $ex->getMessage(), 2, $ex->getCode(), 'Customer', $customerId, true);
            VoucherlyUsers::remove($customerId);
            $request->customerId = null;
            $request->customerPaymentMethodId = null;

            $payment = $this->module->getVoucherlyClient()->payments->create($request);
        }

        return $payment;
    }

    private static function isMissingConfiguration(ApiException $ex): bool
    {
        return 'RESOURCE_MISSING' === $ex->getErrorCode() && 0 === strcasecmp('paymentGatewayConfigurationId', (string) $ex->getParameter());
    }

    public function getCartHash(Cart $cart): string
    {
        return md5((string) json_encode($this->getCartPaymentUpdate($cart)));
    }

    // The cart's Payment when part of it is paid, read once per request: the payment step asks for it more than once.
    private function getPaidSessionPayment(Cart $cart): ?Payment
    {
        if (null === $this->paidSessionPayment || $this->paidSessionPayment['cartId'] !== (int) $cart->id) {
            $stored = VoucherlyCartPayment::get((int) $cart->id);

            try {
                $payment = null !== $stored ? $this->retrieveOpenPayment($stored['id_payment']) : null;
            } catch (Exception $ex) {
                $payment = null;
            }

            $this->paidSessionPayment = ['cartId' => (int) $cart->id, 'payment' => null !== $payment && 0 < (int) $payment->paidAmount ? $payment : null];
        }

        return $this->paidSessionPayment['payment'];
    }

    private function getPaidCartChangedMessage(?Payment $payment): string
    {
        return sprintf(
            $this->plain($this->module->l('You already paid %s. To finish paying, put the cart back as it was.', 'voucherlycheckout')),
            null !== $payment ? $this->formatAmount((int) $payment->paidAmount) : ''
        );
    }

    private function retrieveOpenPayment(string $paymentId): ?Payment
    {
        try {
            $payment = $this->module->getVoucherlyClient()->payments->retrieve($paymentId);
        } catch (ApiException $ex) {
            // A Payment of the other environment, after switching sandbox, is not found.
            if (404 === $ex->getStatusCode()) {
                return null;
            }

            throw $ex;
        }

        return PaymentStatus::REQUESTED === $payment->status ? $payment : null;
    }

    private function getLoggedVoucherlyCustomerId(): string
    {
        $customer = $this->context->customer;
        if (!Validate::isLoadedObject($customer) || $customer->is_guest || !$customer->isLogged()) {
            return '';
        }

        return VoucherlyUsers::getVoucherlyId((int) $customer->id);
    }

    /**
     * The store a cart belongs to lives in the data of whatever module lets the customer choose it, so the shop's developer gives it through this hook.
     *
     * @return CreatePaymentRequestStore|string|null
     */
    private function getPaymentStore(Cart $cart)
    {
        /** @var mixed $store */
        $store = null;
        Hook::exec('actionVoucherlyPaymentStore', ['store' => &$store, 'cart' => $cart]);
        if ($store instanceof CreatePaymentRequestStore) {
            return $store;
        }

        return is_string($store) && '' !== trim($store) ? trim($store) : null;
    }

    /**
     * The customer's company lives in the shop's own data, such as a B2B or corporate-welfare module, so the shop's developer gives it through this hook.
     *
     * @return CreatePaymentRequestCompany|string|null
     */
    private function getPaymentCompany(Cart $cart)
    {
        /** @var mixed $company */
        $company = null;
        Hook::exec('actionVoucherlyPaymentCompany', ['company' => &$company, 'cart' => $cart]);
        if ($company instanceof CreatePaymentRequestCompany) {
            return $company;
        }

        return is_string($company) && '' !== trim($company) ? trim($company) : null;
    }

    // A stable key of the store or company sent with the Payment, kept with the cart to notice when it changes.
    private function getKey($value): string
    {
        if (is_object($value)) {
            return (string) json_encode($value);
        }

        return (string) $value;
    }

    private function getCartPaymentUpdate(Cart $cart): UpdatePaymentRequest
    {
        $update = new UpdatePaymentRequest();
        [$update->lines, $update->discounts] = $this->getPaymentLinesAndDiscounts($cart);

        return $update;
    }

    /**
     * @return array{0: PaymentLineRequest[], 1: PaymentDiscountRequest[]}
     */
    private function getPaymentLinesAndDiscounts(Cart $cart): array
    {
        $lines = [];
        $productLines = [];

        // Refreshed: PrestaShop keeps one product cache per cart, and the stock checks fill it with products that have no prices.
        $products = $cart->getProducts(true);

        // PrestaShop rounds each unit, each line or only the order total (PS_ROUND_TYPE), so each line carries its total_wt, and with rounding on the total the cents go where the largest fractions are.
        $lineAmounts = self::splitInCents(
            array_map(static function (array $product): float {
                return (float) $product['total_wt'] * 100;
            }, $products),
            (int) round(array_sum(array_column($products, 'total_wt')) * 100)
        );

        foreach ($products as $key => $product) {
            $lineProduct = new PaymentLineRequestProduct();
            $lineProduct->externalId = (string) $product['id_product'];
            $lineProduct->name = (string) $product['name'];
            $lineProduct->variant = (string) ($product['attributes'] ?? '');
            $lineProduct->image = (string) $this->context->link->getImageLink($product['link_rewrite'], $product['id_image'], 'cart_default');
            $lineProduct->taxRate = (float) $product['rate'];

            $line = new PaymentLineRequest();
            $line->externalId = self::getLineExternalId((int) $product['id_product'], (int) $product['id_product_attribute'], (int) ($product['id_customization'] ?? 0));
            $line->quantity = (int) $product['cart_quantity'];
            // The discount is on the whole line, so a line total the quantity does not divide is charged to the cent; Voucherly prorates it when a confirmation lowers the quantity.
            // Voucherly refuses a negative discount, so a price above the catalogue one is charged as it is.
            $line->unitAmount = max((int) round($product['price_without_reduction'] * 100), (int) ceil($lineAmounts[$key] / max($line->quantity, 1)));
            $line->discountAmount = $line->unitAmount * $line->quantity - $lineAmounts[$key];

            $lineProduct->lineType = $this->isFoodProduct((int) $product['id_product']) ? LineType::FOOD : LineType::NON_FOOD;

            $line->product = $lineProduct;

            // The line is an object, so a module can change it in place, for example its lineType.
            Hook::exec('actionVoucherlyPaymentLine', ['line' => $line, 'product' => $product, 'cart' => $cart]);

            $lines[] = $line;
            $productLines[] = $line;
        }

        $shippingAmount = $cart->getTotalShippingCost();
        if ($shippingAmount > 0) {
            $carrier = new Carrier((int) $cart->id_carrier);

            $shippingAmountNetAmount = $cart->getTotalShippingCost(null, false);

            $shippingProduct = new PaymentLineRequestProduct();
            // PrestaShop gives a carrier a new id every time it is edited, while its reference stays the same.
            $shippingProduct->externalId = 'shipping_' . $carrier->id_reference;
            $shippingProduct->name = (string) $carrier->name;
            $shippingProduct->lineType = Configuration::get('VOUCHERLY_SHIPPING_FOOD') ? LineType::FOOD : LineType::SHIPPING;
            $shippingProduct->taxRate = $this->calculateTaxRate($shippingAmount - $shippingAmountNetAmount, $shippingAmountNetAmount);

            $shipping = new PaymentLineRequest();
            $shipping->unitAmount = (int) round($shippingAmount * 100);
            $shipping->quantity = 1;
            $shipping->product = $shippingProduct;

            $lines[] = $shipping;
        }

        $wrappingAmount = (float) $cart->getOrderTotal(true, Cart::ONLY_WRAPPING);
        if ($wrappingAmount > 0) {
            $wrappingNetAmount = (float) $cart->getOrderTotal(false, Cart::ONLY_WRAPPING);

            $wrappingProduct = new PaymentLineRequestProduct();
            $wrappingProduct->name = $this->context->getTranslator()->trans('Gift wrapping', [], 'Shop.Theme.Checkout');
            $wrappingProduct->lineType = LineType::ADDITIONAL_CHARGE;
            $wrappingProduct->taxRate = $this->calculateTaxRate($wrappingAmount - $wrappingNetAmount, $wrappingNetAmount);

            $wrapping = new PaymentLineRequest();
            $wrapping->externalId = self::GIFT_WRAPPING_LINE_ID;
            $wrapping->unitAmount = (int) round($wrappingAmount * 100);
            $wrapping->quantity = 1;
            $wrapping->product = $wrappingProduct;

            $lines[] = $wrapping;
        }

        // validateOrder puts the order in error when the amount paid differs from this total by a cent.
        $total = (int) round($cart->getOrderTotal(true, Cart::BOTH) * 100);
        $linesAmount = 0;
        foreach ($lines as $line) {
            $linesAmount += $line->unitAmount * $line->quantity - ($line->discountAmount ?? 0);
        }

        // The cart rules take what PrestaShop takes off, which their value_real does not always add up to, shared in proportion to it.
        $rules = array_values(array_filter($cart->getCartRules(), static function (array $rule): bool {
            return $rule['value_real'] > 0;
        }));
        $discountsAmount = empty($rules) ? 0 : max($linesAmount - $total, 0);
        $rulesValue = (float) array_sum(array_column($rules, 'value_real'));
        $shares = self::splitInCents(array_map(static function (array $rule) use ($discountsAmount, $rulesValue): float {
            return $rule['value_real'] / $rulesValue * $discountsAmount;
        }, $rules), $discountsAmount);

        $discounts = [];
        foreach ($rules as $key => $rule) {
            if ($shares[$key] > 0) {
                $discount = new PaymentDiscountRequest();
                $discount->amount = $shares[$key];
                $discount->promotion = self::getCartRulePromotion((int) $rule['id_cart_rule'], (string) $rule['name'], (string) ($rule['description'] ?? ''), (string) ($rule['code'] ?? ''));

                $discounts[] = $discount;
            }
        }

        // What the cart rules cannot take goes on the last products, as the Mollie module does.
        $residual = $linesAmount - $discountsAmount - $total;
        for ($i = count($productLines) - 1; $i >= 0 && 0 !== $residual; --$i) {
            $line = $productLines[$i];
            $taken = min($residual, $line->unitAmount * $line->quantity - $line->discountAmount);
            $line->discountAmount += $taken;
            if ($line->discountAmount < 0) {
                $raise = (int) ceil(-$line->discountAmount / max($line->quantity, 1));
                $line->unitAmount += $raise;
                $line->discountAmount += $raise * $line->quantity;
            }
            $residual -= $taken;
        }

        return [$lines, $discounts];
    }

    /**
     * @param array<int|string, float> $amounts
     *
     * @return array<int|string, int>
     */
    public static function splitInCents(array $amounts, int $total): array
    {
        // Largest remainder: each amount is cut to the cent and the cents left go to the largest fractions, so the parts add up to the total.
        $cents = [];
        $fractions = [];
        foreach ($amounts as $key => $amount) {
            // Rounded first, so that the 802.99999 of 8.03 * 100 stays 803.
            $exact = round($amount, 4);
            $cents[$key] = (int) floor($exact);
            $fractions[$key] = $exact - $cents[$key];
        }

        arsort($fractions);
        $left = $total - array_sum($cents);
        foreach (array_keys($fractions) as $key) {
            if ($left <= 0) {
                break;
            }
            ++$cents[$key];
            --$left;
        }

        return $cents;
    }

    // The order keeps product, combination and customization of each line, so the confirmation finds the Payment line of an order line without storing anything.
    public static function getLineExternalId(int $productId, int $productAttributeId, int $customizationId): string
    {
        return $productId . '-' . $productAttributeId . '-' . $customizationId;
    }

    public static function getCartRuleExternalId(int $cartRuleId): string
    {
        return 'cart_rule_' . $cartRuleId;
    }

    // Creation and confirmation describe a cart rule alike, so one added in the back office shows on the Payment as one of the checkout.
    public static function getCartRulePromotion(int $cartRuleId, string $name, string $description, string $code): PaymentDiscountPromotion
    {
        $promotion = new PaymentDiscountPromotion();
        $promotion->externalId = self::getCartRuleExternalId($cartRuleId);
        $promotion->name = Tools::substr($name, 0, 100);
        if ('' !== trim($description)) {
            $promotion->description = Tools::substr($description, 0, 400);
        }
        // An automatic rule has no code, so it stays a line of the summary instead of a code the customer entered.
        if ('' !== $code) {
            $promotion->code = Tools::substr($code, 0, 100);
        }

        return $promotion;
    }

    private function isFoodProduct(int $productId): bool
    {
        $categoryIds = array_map('intval', Product::getProductCategories($productId));

        if (!empty(array_intersect(Voucherly::getNonFoodCategoryIds(), $categoryIds))) {
            return false;
        }

        $foodCategoryId = (int) Configuration::get('VOUCHERLY_FOOD_CATEGORY');

        return 0 === $foodCategoryId || in_array($foodCategoryId, $categoryIds, true);
    }

    private function calculateTaxRate($taxAmount, $netAmount): float
    {
        if ($netAmount == 0 || $taxAmount == 0) {
            return 0.0;
        }

        return round($taxAmount / $netAmount * 100, 2);
    }

    public function formatAmount(int $cents): string
    {
        $currency = $this->context->currency;
        $isoCode = Validate::isLoadedObject($currency) ? $currency->iso_code : 'EUR';

        return $this->context->getCurrentLocale()->formatPrice($cents / 100, $isoCode);
    }

    // Module::l() escapes HTML, while these texts reach Smarty and the browser as plain text.
    private function plain(string $translated): string
    {
        return html_entity_decode($translated, ENT_QUOTES, 'UTF-8');
    }
}
