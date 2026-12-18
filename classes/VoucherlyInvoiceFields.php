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

use VoucherlyApi\Enum\InvoiceAvailability;
use VoucherlyApi\Enum\InvoiceMissingData;
use VoucherlyApi\Exception\ApiException;
use VoucherlyApi\Model\Payment;
use VoucherlyApi\Model\PaymentGatewayList;

/**
 * The invoice request and the invoice data, collected in the customer's address form and sent to Voucherly with the cart's invoice address; without a request Voucherly issues the receipt.
 * Company and VAT number are PrestaShop's own address fields; the document, the codice fiscale, the SDI code and the PEC are kept per address in table voucherly_address_invoice.
 */
class VoucherlyInvoiceFields
{
    // Kept as the document of an address whose customer did not ask for the invoice; never offered as a choice.
    public const RECEIPT = 'receipt';

    public const PERSON = 'person';

    public const COMPANY = 'company';

    private const TABLE = 'voucherly_address_invoice';

    // Voucherly tells the availability with the payment gateways, so every read of them keeps it per environment, as [environment => [availability, time read]].
    private const AVAILABILITY_KEY = 'VOUCHERLY_INVOICE_AVAILABILITY';

    // As long as the lists of the stores are cached: a merchant who turns the invoice on sees the fields within this time.
    private const AVAILABILITY_TTL = 900;

    // PrestaShop keys a module's address field as <module>_<field name>.
    private const INVOICE = 'voucherly_invoice';

    private const DOCUMENT = 'voucherly_document';

    private const TAX_CODE = 'voucherly_tax_code';

    private const SDI = 'voucherly_sdi';

    private const PEC = 'voucherly_pec';

    // The One Page Checkout of PrestaShop 9.2 holds the delivery and the invoice address in one form, the invoice address's fields named with this prefix.
    private const INVOICE_ADDRESS_PREFIX = 'invoice_';

    /** @var array{identity: array<string, string>|null, row: array{document: string, tax_code: string, sdi: string, pec: string}}|null the invoice data of the address form validated last in this request */
    private static $validated;

    /** @var Voucherly */
    private $module;

    public function __construct(Voucherly $module)
    {
        $this->module = $module;
    }

    public static function getCreateTableQuery(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . pSQL(_DB_PREFIX_ . self::TABLE) . '` (
            `id_address` int(10) unsigned NOT NULL,
            `document` varchar(16) NOT NULL DEFAULT \'\',
            `tax_code` varchar(16) NOT NULL DEFAULT \'\',
            `sdi` varchar(7) NOT NULL DEFAULT \'\',
            `pec` varchar(256) NOT NULL DEFAULT \'\',
            `date_upd` datetime NOT NULL,
            PRIMARY KEY (`id_address`)
        ) ENGINE=' . pSQL(_MYSQL_ENGINE_) . ' DEFAULT CHARSET=utf8mb4;';
    }

    public static function isShown(): bool
    {
        return InvoiceAvailability::UNAVAILABLE !== self::getAvailability();
    }

    public static function getAvailability(): string
    {
        $environment = self::getEnvironment();
        $kept = self::getKeptAvailability($environment);
        if (null === $kept || $kept['read'] < time() - self::AVAILABILITY_TTL) {
            // Kept as read now before asking, so a Voucherly that does not answer is asked again only after the same time.
            self::keepAvailability($environment, null !== $kept ? $kept['availability'] : InvoiceAvailability::UNAVAILABLE);
            $module = Module::getInstanceByName('voucherly');
            if ($module instanceof Voucherly) {
                $module->refreshInvoiceAvailability();
            }
            $kept = self::getKeptAvailability($environment);
        }

        return null !== $kept ? $kept['availability'] : InvoiceAvailability::UNAVAILABLE;
    }

    public static function rememberAvailability(PaymentGatewayList $list)
    {
        if (null !== $list->invoice && null !== $list->invoice->availability) {
            self::keepAvailability(self::getEnvironment(), $list->invoice->availability);
        }
    }

    /**
     * @return string[] what the invoice the customer asked for lacks, as InvoiceMissingData values
     */
    public static function getMissing(Payment $payment): array
    {
        return null !== $payment->invoice && is_array($payment->invoice->missing) ? $payment->invoice->missing : [];
    }

    // The message that stops the payment while the invoice lacks data, null when nothing is missing.
    public static function getMissingMessage(Voucherly $module, array $missing): ?string
    {
        $labels = [
            InvoiceMissingData::NAME => $module->l('the company name, or the first and last name', 'voucherlyinvoicefields'),
            InvoiceMissingData::TAX_ID => $module->l('the VAT number or the tax code', 'voucherlyinvoicefields'),
            InvoiceMissingData::ADDRESS => $module->l('address, postcode, city and province', 'voucherlyinvoicefields'),
            InvoiceMissingData::EMAIL => $module->l('the email address', 'voucherlyinvoicefields'),
            InvoiceMissingData::SDI => $module->l('a valid SDI code', 'voucherlyinvoicefields'),
            InvoiceMissingData::PEC => $module->l('a valid PEC address', 'voucherlyinvoicefields'),
        ];

        $items = [];
        foreach ($missing as $item) {
            $items[] = $labels[$item] ?? $module->l('the invoice data', 'voucherlyinvoicefields');
        }

        if ([] === $items) {
            return null;
        }

        return self::plain(sprintf($module->l('To get the invoice, enter %s.', 'voucherlyinvoicefields'), implode(', ', array_unique($items))));
    }

    // The customer's message for a refusal of Voucherly due to the invoice data, null for any other refusal.
    public static function getApiErrorMessage(Voucherly $module, ApiException $ex): ?string
    {
        if ('INVOICE_DATA_REQUIRED' === $ex->getErrorCode()) {
            $missing = $ex->getExtensions()['missing'] ?? [];

            return self::getMissingMessage($module, is_array($missing) ? $missing : []) ?? self::plain($module->l('Check the invoice address to get the invoice.', 'voucherlyinvoicefields'));
        }

        // Voucherly checks the invoice data when the billing details ask for the invoice, and names the first field to fix, such as BillingDetails.Address.PostalCode.
        $parameter = (string) $ex->getParameter();
        if ('VALIDATION_ERROR' !== $ex->getErrorCode() || 0 !== stripos($parameter, 'BillingDetails')) {
            return null;
        }

        switch (Tools::strtolower((string) Tools::substr($parameter, (int) strrpos($parameter, '.') + 1))) {
            case 'taxcode':
                $message = $module->l('The tax code is not valid.', 'voucherlyinvoicefields');
                break;
            case 'vatnumber':
                $message = $module->l('The VAT number is not valid.', 'voucherlyinvoicefields');
                break;
            case 'sdi':
                $message = $module->l('The SDI code has 7 letters and digits.', 'voucherlyinvoicefields');
                break;
            case 'pec':
                $message = $module->l('The PEC address is not valid.', 'voucherlyinvoicefields');
                break;
            case 'email':
                $message = $module->l('The email address is not valid.', 'voucherlyinvoicefields');
                break;
            case 'company':
            case 'firstname':
            case 'lastname':
                $message = $module->l('Check the name or the company name to get the invoice.', 'voucherlyinvoicefields');
                break;
            case 'postalcode':
                $message = $module->l('An Italian postcode has 5 digits.', 'voucherlyinvoicefields');
                break;
            case 'province':
                $message = $module->l('Choose the province to get the invoice.', 'voucherlyinvoicefields');
                break;
            default:
                $message = $module->l('Enter address, postcode, city and province to get the invoice.', 'voucherlyinvoicefields');
        }

        return self::plain($message);
    }

    // The message shown at the payment step, where the invoice address can no longer be changed.
    public static function getPaymentStepMessage(Voucherly $module, string $message): string
    {
        return $message . ' ' . self::plain($module->l('Change it in the invoice address to pay.', 'voucherlyinvoicefields'));
    }

    /**
     * The invoice data of an address as the billing details sent to Voucherly carry them: only those of the document the customer chose.
     *
     * @return array<string, string> property of PaymentBillingDetails => value
     */
    public static function getBillingValues(Address $address): array
    {
        $row = self::get((int) $address->id);
        $document = null !== $row ? $row['document'] : self::RECEIPT;

        $values = [];
        if (self::PERSON === $document) {
            $values['taxCode'] = $row['tax_code'];
        } elseif (self::COMPANY === $document) {
            $values['vatNumber'] = Tools::substr(self::normalize((string) $address->vat_number), 0, 28);
            $values['sdi'] = $row['sdi'];
            $values['pec'] = $row['pec'];
        }

        return array_filter($values, static function (string $value): bool {
            return '' !== $value;
        });
    }

    /**
     * @return FormField[]
     */
    public function getAddressFormFields(int $addressId, string $prefix = ''): array
    {
        if (!self::isShown()) {
            return [];
        }

        $row = $addressId > 0 ? self::get($addressId) : null;
        $options = $this->getDocumentOptions();

        $requested = null !== $row && isset($options[$row['document']]);

        $document = (new FormField())
            ->setName($prefix . self::DOCUMENT)
            // Not radio-buttons: on a change of country PrestaShop redraws the form and writes the old value into every input of that name, so both radios would send the same value.
            ->setType('select')
            ->setLabel($this->module->l('Invoice to', 'voucherlyinvoicefields'))
            ->setRequired(true)
            ->setValue($requested ? $row['document'] : self::PERSON);
        foreach ($options as $value => $label) {
            $document->addAvailableValue($value, $label);
        }

        $fields = [];
        if (!self::isInvoiceAlwaysIssued()) {
            $fields[] = (new FormField())
                ->setName($prefix . self::INVOICE)
                ->setType('checkbox')
                ->setLabel($this->module->l('I want an invoice', 'voucherlyinvoicefields'))
                // A submitted form leaves an unticked box out, and PrestaShop then keeps the box's initial value: a submitted form takes it from the request.
                ->setValue(Tools::getIsset($prefix . self::DOCUMENT) ? (bool) Tools::getValue($prefix . self::INVOICE) : $requested);
        }

        return array_merge($fields, [
            $document,
            (new FormField())
                ->setName($prefix . self::TAX_CODE)
                ->setType('text')
                ->setLabel($this->module->l('Tax code (codice fiscale)', 'voucherlyinvoicefields'))
                ->setMaxLength(16)
                ->setValue(null !== $row ? $row['tax_code'] : ''),
            (new FormField())
                ->setName($prefix . self::SDI)
                ->setType('text')
                ->setLabel($this->module->l('SDI code', 'voucherlyinvoicefields'))
                ->setMaxLength(7)
                ->setValue(null !== $row ? $row['sdi'] : ''),
            (new FormField())
                ->setName($prefix . self::PEC)
                ->setType('email')
                ->setLabel($this->module->l('PEC', 'voucherlyinvoicefields'))
                ->setMaxLength(256)
                ->setValue(null !== $row ? $row['pec'] : ''),
        ]);
    }

    /**
     * The request, the document and the codice fiscale go before the company, SDI code and PEC after the VAT number; without those fields, at the end.
     *
     * @param FormField[] $format the address form, keyed as PrestaShop keys it
     * @param FormField[] $fields the fields of getAddressFormFields()
     *
     * @return FormField[]
     */
    public static function placeInAddressForm(array $format, array $fields, string $moduleName, string $prefix = ''): array
    {
        $byName = [];
        foreach ($fields as $field) {
            $byName[Tools::substr($field->getName(), Tools::strlen($prefix))] = $field;
        }

        $isGiven = static function (string $name) use ($byName): bool {
            return isset($byName[$name]);
        };
        $before = array_values(array_filter([self::INVOICE, self::DOCUMENT, self::TAX_CODE], $isGiven));
        $after = array_values(array_filter([self::SDI, self::PEC], $isGiven));
        $anchorBefore = isset($format[$prefix . 'company']) ? $prefix . 'company' : (isset($format[$prefix . 'vat_number']) ? $prefix . 'vat_number' : null);
        $anchorAfter = isset($format[$prefix . 'vat_number']) ? $prefix . 'vat_number' : $anchorBefore;

        $placed = [];
        foreach ($format as $key => $formField) {
            if ($key === $anchorBefore) {
                foreach ($before as $name) {
                    $placed[$prefix . $moduleName . '_' . $name] = $byName[$name];
                }
            }
            $placed[$key] = $formField;
            if ($key === $anchorAfter) {
                foreach ($after as $name) {
                    $placed[$prefix . $moduleName . '_' . $name] = $byName[$name];
                }
            }
        }

        foreach ($byName as $name => $field) {
            if (!isset($placed[$prefix . $moduleName . '_' . $name])) {
                $placed[$prefix . $moduleName . '_' . $name] = $field;
            }
        }

        return $placed;
    }

    /**
     * Adds the fields to an address form, and in the One Page Checkout of PrestaShop 9.2 to its invoice address too, which is the one invoiced when it differs from the delivery address.
     *
     * @param FormField[] $format the address form, keyed as PrestaShop keys it
     *
     * @return FormField[]
     */
    public function addToAddressForm(array $format, string $moduleName, int $addressId): array
    {
        $isOnePageCheckout = isset($format[self::INVOICE_ADDRESS_PREFIX . 'id_country']);
        $cart = Context::getContext()->cart;
        if ($isOnePageCheckout && 0 === $addressId && Validate::isLoadedObject($cart)) {
            $addressId = (int) $cart->id_address_delivery;
        }

        $format = self::placeInAddressForm($format, $this->getAddressFormFields($addressId), $moduleName);
        if (!$isOnePageCheckout) {
            return $format;
        }

        $invoiceAddressId = Validate::isLoadedObject($cart) ? (int) $cart->id_address_invoice : 0;

        return self::placeInAddressForm($format, $this->getAddressFormFields($invoiceAddressId, self::INVOICE_ADDRESS_PREFIX), $moduleName, self::INVOICE_ADDRESS_PREFIX);
    }

    // Only presence and shape: whether the data make an invoice is Voucherly's to say, when the Payment is created.
    public function validateAddressForm(AbstractForm $form): bool
    {
        $prefix = '';
        $sameAddress = $form->getField('use_same_address');
        if (null !== $sameAddress && null !== $form->getField(self::INVOICE_ADDRESS_PREFIX . 'voucherly_' . self::DOCUMENT)) {
            $prefix = $sameAddress->getValue() ? '' : self::INVOICE_ADDRESS_PREFIX;
        }

        $document = $form->getField($prefix . 'voucherly_' . self::DOCUMENT);
        if (null === $document) {
            self::$validated = null;

            return true;
        }

        $invoice = $form->getField($prefix . 'voucherly_' . self::INVOICE);
        $requested = self::isInvoiceAlwaysIssued() || (null !== $invoice && $invoice->getValue());
        self::$validated = self::readAddressForm($form, $prefix, $requested);
        if (!$requested) {
            return true;
        }

        $valid = true;
        $choice = (string) $document->getValue();
        if (!isset($this->getDocumentOptions()[$choice])) {
            $document->addError($this->module->l('Choose whether the invoice is to a private person or to a business.', 'voucherlyinvoicefields'));

            return false;
        }

        if (self::PERSON === $choice) {
            $taxCode = $form->getField($prefix . 'voucherly_' . self::TAX_CODE);
            if (null !== $taxCode && !preg_match('/^[A-Z0-9]{16}$/', self::normalize((string) $taxCode->getValue()))) {
                $taxCode->addError('' === trim((string) $taxCode->getValue()) ? $this->module->l('Enter the tax code to get the invoice.', 'voucherlyinvoicefields') : self::plain($this->module->l('The tax code is not valid.', 'voucherlyinvoicefields')));
                $valid = false;
            }
        }

        if (self::COMPANY === $choice) {
            $company = $form->getField($prefix . 'company');
            if (null !== $company && '' === trim((string) $company->getValue())) {
                $company->addError(self::plain($this->module->l('Enter the company name to get the invoice.', 'voucherlyinvoicefields')));
                $valid = false;
            }

            $vatNumber = $form->getField($prefix . 'vat_number');
            if (null !== $vatNumber && '' === self::normalize((string) $vatNumber->getValue())) {
                $vatNumber->addError($this->module->l('Enter the VAT number to get the invoice.', 'voucherlyinvoicefields'));
                $valid = false;
            }

            $sdi = $form->getField($prefix . 'voucherly_' . self::SDI);
            $sdiValue = null !== $sdi ? self::normalize((string) $sdi->getValue()) : '';
            if ('' !== $sdiValue && !preg_match('/^[A-Z0-9]{7}$/', $sdiValue)) {
                $sdi->addError(self::plain($this->module->l('The SDI code has 7 letters and digits.', 'voucherlyinvoicefields')));
                $valid = false;
            }

            $pec = $form->getField($prefix . 'voucherly_' . self::PEC);
            $pecValue = null !== $pec ? trim((string) $pec->getValue()) : '';
            if ('' !== $pecValue && !Validate::isEmail($pecValue)) {
                $pec->addError(self::plain($this->module->l('The PEC address is not valid.', 'voucherlyinvoicefields')));
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * Called once an address is saved, with the invoice data of the address form validated just before: PrestaShop gives an address used by an order a new id when it is edited.
     * The data are read from the form, not from the request, because the One Page Checkout of PrestaShop 9.2 saves the delivery and the invoice address in one request, each from its own prefixed fields.
     */
    public static function saveFromValidatedForm(Address $address)
    {
        if (null === self::$validated || !Validate::isLoadedObject($address)) {
            return;
        }

        // The final submit of the One Page Checkout validates once and then saves both addresses, which only their content tells apart.
        if (null !== self::$validated['identity']) {
            foreach (self::$validated['identity'] as $field => $value) {
                if (self::normalizeIdentity((string) $address->{$field}) !== $value) {
                    return;
                }
            }
        }

        $row = array_map('pSQL', self::$validated['row']);
        $row['id_address'] = (int) $address->id;
        $row['date_upd'] = date('Y-m-d H:i:s');

        Db::getInstance()->insert(self::TABLE, $row, false, false, Db::REPLACE);
    }

    /**
     * @return array{identity: array<string, string>|null, row: array{document: string, tax_code: string, sdi: string, pec: string}}
     */
    private static function readAddressForm(AbstractForm $form, string $prefix, bool $requested): array
    {
        $value = static function (string $name) use ($form, $prefix): string {
            $field = $form->getField($prefix . 'voucherly_' . $name);

            return null !== $field ? (string) $field->getValue() : '';
        };

        $document = $requested ? $value(self::DOCUMENT) : self::RECEIPT;
        if (!in_array($document, [self::PERSON, self::COMPANY], true)) {
            $document = self::RECEIPT;
        }

        $identity = null;
        if ('' !== $prefix) {
            $identity = [];
            foreach (['firstname', 'lastname', 'address1', 'postcode', 'city', 'id_country'] as $name) {
                $field = $form->getField($prefix . $name);
                $identity[$name] = self::normalizeIdentity(null !== $field ? (string) $field->getValue() : '');
            }
        }

        return [
            'identity' => $identity,
            'row' => [
                'document' => $document,
                'tax_code' => self::PERSON === $document ? Tools::substr(self::normalize($value(self::TAX_CODE)), 0, 16) : '',
                'sdi' => self::COMPANY === $document ? Tools::substr(self::normalize($value(self::SDI)), 0, 7) : '',
                'pec' => self::COMPANY === $document ? Tools::substr(trim($value(self::PEC)), 0, 256) : '',
            ],
        ];
    }

    private static function normalizeIdentity(string $value): string
    {
        return Tools::strtolower(trim($value));
    }

    /**
     * @return array{document: string, tax_code: string, sdi: string, pec: string}|null
     */
    private static function get(int $addressId): ?array
    {
        if ($addressId <= 0) {
            return null;
        }

        $row = Db::getInstance()->getRow('
            SELECT `document`, `tax_code`, `sdi`, `pec` FROM `' . _DB_PREFIX_ . self::TABLE . '`
            WHERE id_address = ' . (int) $addressId, false);

        if (!is_array($row)) {
            return null;
        }

        return [
            'document' => (string) $row['document'],
            'tax_code' => (string) $row['tax_code'],
            'sdi' => (string) $row['sdi'],
            'pec' => (string) $row['pec'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function getDocumentOptions(): array
    {
        return [
            self::PERSON => $this->module->l('Private person', 'voucherlyinvoicefields'),
            self::COMPANY => $this->module->l('Business', 'voucherlyinvoicefields'),
        ];
    }

    private static function isInvoiceAlwaysIssued(): bool
    {
        return InvoiceAvailability::REQUIRED === self::getAvailability();
    }

    private static function normalize(string $value): string
    {
        return Tools::strtoupper((string) preg_replace('/\s+/', '', $value));
    }

    private static function getEnvironment(): string
    {
        return Configuration::get('VOUCHERLY_SANDBOX') ? 'sand' : 'live';
    }

    /**
     * @return array{availability: string, read: int}|null
     */
    private static function getKeptAvailability(string $environment): ?array
    {
        $kept = json_decode((string) Configuration::get(self::AVAILABILITY_KEY), true);
        $kept = is_array($kept) ? ($kept[$environment] ?? null) : null;

        return is_array($kept) && isset($kept['availability'], $kept['read']) ? ['availability' => (string) $kept['availability'], 'read' => (int) $kept['read']] : null;
    }

    private static function keepAvailability(string $environment, string $availability)
    {
        $kept = json_decode((string) Configuration::get(self::AVAILABILITY_KEY), true);
        $kept = is_array($kept) ? $kept : [];
        $kept[$environment] = ['availability' => $availability, 'read' => time()];
        Configuration::updateValue(self::AVAILABILITY_KEY, json_encode($kept));
    }

    // Module::l() escapes its text for HTML, and these messages are shown as text.
    private static function plain(string $message): string
    {
        return html_entity_decode($message, ENT_QUOTES, 'UTF-8');
    }
}
