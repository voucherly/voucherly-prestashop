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

/**
 * Called by the checkout script: the cart's Payment for the component, the customer's confirmation, and the cancellation of a partly paid Payment.
 */
class VoucherlyComponentModuleFrontController extends ModuleFrontController
{
    /** @var Voucherly */
    public $module;

    public $ssl = true;

    public function postProcess()
    {
        $action = (string) Tools::getValue('action');
        $checkout = $this->module->getCheckout();

        if ('cancel' === $action) {
            $this->cancel($checkout);
        }

        if (!Tools::isSubmit('token') || Tools::getValue('token') !== Tools::getToken(false) || !$this->isCheckoutReady()) {
            $this->respond(400, ['message' => $checkout->getUnavailableMessage()]);
        }

        if ('payment' === $action) {
            $this->payment($checkout);
        }

        if ('confirm' === $action) {
            $this->confirm($checkout);
        }

        $this->respond(400, ['message' => $checkout->getUnavailableMessage()]);
    }

    /**
     * @return never
     */
    private function payment(VoucherlyCheckout $checkout)
    {
        $cart = $this->context->cart;

        // Concurrent requests would each create a Payment, and the cart would keep only one of them.
        if (!VoucherlyCartPayment::lock((int) $cart->id)) {
            $this->respond(409, ['message' => $checkout->getUnavailableMessage()]);
        }

        $payment = null;
        $error = null;
        try {
            $payment = $checkout->prepareSessionPayment($cart, $this->context->customer, true);
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: unable to prepare the checkout payment: ' . $ex->getMessage(), 2, $ex->getCode(), 'Cart', (int) $cart->id, true);
            $error = $ex;
        }
        VoucherlyCartPayment::unlock((int) $cart->id);

        if (null !== $error || null === $payment) {
            $this->respond(null !== $error && ($this->isPaymentInProgress($error) || $this->isInvoiceRefused($error)) ? 409 : 502, [
                'message' => null !== $error ? $checkout->getCustomerMessage($error, $cart) : $checkout->getUnavailableMessage(),
                'cancellable' => null !== $error && $this->isPaymentInProgress($error),
            ]);
        }

        // Voucherly would refuse to start the payment, and the invoice address is changed back at the address step.
        $this->respondIfInvoiceIncomplete($payment);

        $data = ['paymentId' => $payment->id];
        if (0 < (int) $payment->paidAmount) {
            $data['paidMessage'] = $checkout->getPaidMessage($payment);
        }

        $this->respond(200, $data);
    }

    /**
     * @return never
     */
    private function confirm(VoucherlyCheckout $checkout)
    {
        $cart = $this->context->cart;

        // The same check PrestaShop runs before submitting the payment form, which version 1.7 does not run.
        if (true !== $cart->isAllProductsInStock() || true !== $cart->checkAllProductsAreStillAvailableInThisState() || true !== $cart->checkAllProductsHaveMinimalQuantities()) {
            $this->respond(409, ['cartUrl' => $this->context->link->getPageLink('cart', null, null, ['action' => 'show'])]);
        }

        try {
            $payment = $checkout->confirmSessionPayment($cart, $this->context->customer, '1' === Tools::getValue('wallet'));
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: unable to confirm the checkout payment: ' . $ex->getMessage(), 2, $ex->getCode(), 'Cart', (int) $cart->id, true);

            $this->respond($ex instanceof UnexpectedValueException || $this->isPaymentInProgress($ex) || $this->isInvoiceRefused($ex) ? 409 : 502, [
                'message' => $checkout->getCustomerMessage($ex, $cart),
                'cancellable' => $this->isPaymentInProgress($ex),
            ]);
        }

        $this->respondIfInvoiceIncomplete($payment);

        $this->respond(200, ['ok' => true]);
    }

    /**
     * @return never
     */
    private function cancel(VoucherlyCheckout $checkout)
    {
        $orderLink = $this->context->link->getPageLink('order', true, (int) $this->context->language->id);

        if (!Tools::isSubmit('token') || Tools::getValue('token') !== Tools::getToken(false) || !Validate::isLoadedObject($this->context->cart)) {
            Tools::redirect($orderLink);
            exit;
        }

        try {
            $checkout->cancelSessionPayment($this->context->cart);
            $this->success[] = $this->module->l('Payment cancelled. We will soon refund what you already paid.', 'component');
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: unable to cancel the checkout payment: ' . $ex->getMessage(), 3, $ex->getCode(), 'Cart', (int) $this->context->cart->id, true);
            $this->errors[] = $checkout->getUnavailableMessage();
        }

        $this->redirectWithNotifications($orderLink);
        exit;
    }

    private function isCheckoutReady(): bool
    {
        $cart = $this->context->cart;
        $customer = $this->context->customer;

        if (!$this->module->active || [] === VoucherlyCheckout::getComponentRows($this->module) || !Validate::isLoadedObject($cart) || !$cart->nbProducts() || $cart->orderExists()
            || !Validate::isLoadedObject($customer) || (int) $cart->id_customer !== (int) $customer->id || !$cart->id_address_delivery || !$cart->id_address_invoice) {
            return false;
        }

        // The merchant can restrict the module, after the checkout page was rendered.
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] === $this->module->name) {
                return true;
            }
        }

        return false;
    }

    private function respondIfInvoiceIncomplete(VoucherlyApi\Model\Payment $payment)
    {
        $message = VoucherlyInvoiceFields::getMissingMessage($this->module, VoucherlyInvoiceFields::getMissing($payment));
        if (null !== $message) {
            $this->respond(409, ['message' => VoucherlyInvoiceFields::getPaymentStepMessage($this->module, $message)]);
        }
    }

    // The customer fixes the invoice address; a 502 would also have its message replaced by proxies such as Cloudflare.
    private function isInvoiceRefused(Exception $ex): bool
    {
        return $ex instanceof VoucherlyApi\Exception\ApiException && null !== VoucherlyInvoiceFields::getApiErrorMessage($this->module, $ex);
    }

    private function isPaymentInProgress(Exception $ex): bool
    {
        return $ex instanceof VoucherlyApi\Exception\ApiException && 'PAYMENT_IN_PROGRESS' === $ex->getErrorCode();
    }

    /**
     * @return never
     */
    private function respond(int $status, array $data)
    {
        http_response_code($status);
        header('Content-Type: application/json');
        $this->ajaxRender(json_encode($data));
        exit;
    }
}
