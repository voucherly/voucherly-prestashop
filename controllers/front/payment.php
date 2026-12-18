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

class VoucherlyPaymentModuleFrontController extends ModuleFrontController
{
    /** @var Voucherly */
    public $module;

    public function postProcess()
    {
        $cart = $this->context->cart;
        if (!$this->module->active || !$this->isPaymentAllowed() || !Validate::isLoadedObject($cart) || !$cart->nbProducts()
            || !$cart->id_customer || !$cart->id_address_delivery || !$cart->id_address_invoice) {
            $this->redirectToCheckout();
        }

        $customer = new Customer($cart->id_customer);
        if (false === Validate::isLoadedObject($customer)) {
            $this->redirectToCheckout();
        }

        $checkout = $this->module->getCheckout();

        try {
            $request = $checkout->getPaymentRequest($cart, $customer, (string) Tools::getValue('pm'));
            $payment = $checkout->createPayment($request, (int) $customer->id);
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: unable to create the payment: ' . $ex->getMessage(), 3, $ex->getCode(), 'Cart', (int) $cart->id, true);

            $invoiceMessage = $ex instanceof VoucherlyApi\Exception\ApiException ? VoucherlyInvoiceFields::getApiErrorMessage($this->module, $ex) : null;
            if (null !== $invoiceMessage) {
                $this->errors[] = VoucherlyInvoiceFields::getPaymentStepMessage($this->module, $invoiceMessage);
            } else {
                $this->warning[] = $this->module->l('An issue has occurred, please try again. If the problem persists, please contact customer service.', 'payment');
            }
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true, (int) $this->context->language->id));

            exit;
        }

        // The customer completes the invoice data in the invoice address, where the order keeps them, rather than on the hosted page; the unpaid Payment expires on its own.
        $invoiceMessage = VoucherlyInvoiceFields::getMissingMessage($this->module, VoucherlyInvoiceFields::getMissing($payment));
        if (null !== $invoiceMessage) {
            $this->errors[] = VoucherlyInvoiceFields::getPaymentStepMessage($this->module, $invoiceMessage);
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true, (int) $this->context->language->id));

            exit;
        }

        if (!empty($payment->customerId)) {
            VoucherlyUsers::set((int) $customer->id, $payment->customerId);
        }

        Tools::redirect($payment->checkoutUrl);
    }

    /**
     * @return never
     */
    private function redirectToCheckout()
    {
        Tools::redirect($this->context->link->getPageLink('order', true, (int) $this->context->language->id));
        exit;
    }

    // The customer can switch payment method, or the merchant restrict this one, after the checkout page was rendered.
    private function isPaymentAllowed(): bool
    {
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] === $this->module->name) {
                return true;
            }
        }

        return false;
    }
}
