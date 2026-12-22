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

require_once __DIR__ . '/vendor/autoload.php';

class Voucherly extends PaymentModule
{
    public const CHECKOUT_COMPONENTS = 'components';
    public const CHECKOUT_HOSTED = 'hosted';
    public const CONFIRM_ON_PAYMENT = 'payment';
    public const AWAITING_CONFIRMATION_STATE = 'VOUCHERLY_OS_AWAITING_CONFIRMATION';

    private const DASHBOARD_URL = 'https://dashboard.voucherly.it';
    private const DASHBOARD_API_KEY_URL = self::DASHBOARD_URL . '/developer/api-key';

    protected $limited_currencies = ['EUR'];

    /** @var VoucherlyApi\VoucherlyClient|null */
    private $voucherlyClient;

    /** @var VoucherlyApi\VoucherlyClient|null */
    private $checkoutClient;

    /** @var VoucherlyCheckout|null */
    private $checkout;

    public function __construct()
    {
        $this->name = 'voucherly';
        $this->tab = 'payments_gateways';
        $this->version = '2.3.1';
        $this->author = 'Voucherly';
        $this->need_instance = 1;
        $this->module_key = '812ed8ea2509dd2146ef979a6af24ee5';
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Voucherly');
        $this->description = $this->l('Accept meal vouchers directly on your e-commerce. Secure every sale with safe and flexible online payments.');
        $this->ps_versions_compliancy = ['min' => '1.7.8.0', 'max' => '9.99.99'];
    }

    /**
     * The client is created on first use because it rejects an empty key, which is the state of a fresh install.
     */
    public function getVoucherlyClient(): VoucherlyApi\VoucherlyClient
    {
        if (null === $this->voucherlyClient) {
            $this->voucherlyClient = $this->createVoucherlyClient($this->getApiKey());
        }

        return $this->voucherlyClient;
    }

    // One per request, so the balances and the cart's Payment it reads are shared by every hook of the checkout.
    public function getCheckout(): VoucherlyCheckout
    {
        if (null === $this->checkout) {
            $this->checkout = new VoucherlyCheckout($this, $this->context);
        }

        return $this->checkout;
    }

    public static function isPaidOrConfirmed(VoucherlyApi\Model\Payment $payment): bool
    {
        return in_array($payment->status, [VoucherlyApi\Enum\PaymentStatus::PAID, VoucherlyApi\Enum\PaymentStatus::CONFIRMED], true);
    }

    private function getApiKey(): string
    {
        return (string) Configuration::get(Configuration::get('VOUCHERLY_SANDBOX') ? 'VOUCHERLY_SAND_KEY' : 'VOUCHERLY_LIVE_KEY');
    }

    private function createVoucherlyClient(string $apiKey, array $timeouts = []): VoucherlyApi\VoucherlyClient
    {
        /** @var array<string, mixed> $options */
        $options = [
            'apiKey' => $apiKey,
            'os' => 'PrestaShop',
            'osVersion' => _PS_VERSION_,
            'app' => 'voucherly-prestashop',
            'appVersion' => $this->version,
            'appHouse' => 'Voucherly',
            'deviceType' => 'ECOMMERCE-PLUGIN',
        ];

        // Lets a development environment point the module at a local Voucherly API, with baseUrl and transport.
        Hook::exec('actionVoucherlyClientOptions', ['options' => &$options]);

        // The timeouts apply to the default transport only: VoucherlyClient refuses them next to a transport of its own.
        if (!isset($options['transport'])) {
            $options = array_merge($options, $timeouts);
        }

        return new VoucherlyApi\VoucherlyClient($options);
    }

    // The checkout of the cart is read while PrestaShop draws the payment step, so a slow answer must not hold the page: without it every row is shown.
    public function getCheckoutClient(): VoucherlyApi\VoucherlyClient
    {
        if (null === $this->checkoutClient) {
            $this->checkoutClient = $this->createVoucherlyClient($this->getApiKey(), ['connectTimeout' => 3, 'timeout' => 5]);
        }

        return $this->checkoutClient;
    }

    /**
     * Where Voucherly.js is served from, and the checkout it loads the component from; a development environment can change both.
     *
     * @return array{scriptUrl: string, baseUrl: string|null}
     */
    private function getComponentScriptSettings(): array
    {
        /** @var array<string, mixed> $settings */
        $settings = [
            'scriptUrl' => 'https://js.voucherly.it/embed/v1/voucherly.js',
            'baseUrl' => null,
        ];
        Hook::exec('actionVoucherlyComponentScript', ['settings' => &$settings]);

        return [
            'scriptUrl' => (string) ($settings['scriptUrl'] ?? 'https://js.voucherly.it/embed/v1/voucherly.js'),
            'baseUrl' => isset($settings['baseUrl']) ? (string) $settings['baseUrl'] : null,
        ];
    }

    public function install()
    {
        if (extension_loaded('curl') == false) {
            $this->_errors[] = $this->l('You have to enable the cURL extension on your server to install this module');

            return false;
        }

        Configuration::updateValue('VOUCHERLY_SANDBOX', true);
        Configuration::updateValue('VOUCHERLY_LIVE_KEY', '');
        Configuration::updateValue('VOUCHERLY_SAND_KEY', '');
        Configuration::updateValue('VOUCHERLY_SHIPPING_FOOD', true);
        Configuration::updateValue('VOUCHERLY_FOOD_CATEGORY', '');
        Configuration::updateValue('VOUCHERLY_NON_FOOD_CATEGORIES', '[]');
        Configuration::updateValue('VOUCHERLY_SHOW_ICONS', true);
        Configuration::updateValue('VOUCHERLY_CHECKOUT_MODE', self::CHECKOUT_COMPONENTS);
        Configuration::updateValue('VOUCHERLY_LIVE_PK', '');
        Configuration::updateValue('VOUCHERLY_SAND_PK', '');
        Configuration::updateValue('VOUCHERLY_GATEWAYS_CONFIGURATION', '');
        Configuration::updateValue('VOUCHERLY_CONFIRM_PAYMENT', '');

        include dirname(__FILE__) . '/sql/install.php';

        return parent::install()
        && $this->registerHook('displayHeader')
        && $this->registerHook('paymentOptions')
        && $this->registerHook('displayAdminOrderMainBottom')
        && $this->registerHook('actionOrderStatusPostUpdate')
        && $this->registerHook('displayOrderDetail')
        && $this->registerInvoiceHooks()
        && $this->registerComponentHooks()
        && $this->installAwaitingConfirmationState();
    }

    // As the Stripe module does when it does not capture at once, a payment waiting for its confirmation status gives the order a state of its own, not paid.
    // Uninstall keeps it and its key, because orders keep their states: installing again reuses it.
    public function installAwaitingConfirmationState(): bool
    {
        $state = new OrderState((int) Configuration::get(self::AWAITING_CONFIRMATION_STATE));
        if (Validate::isLoadedObject($state) && !$state->deleted) {
            return true;
        }

        $state = new OrderState();
        foreach (Language::getLanguages(false) as $language) {
            $state->name[(int) $language['id_lang']] = 'it' === $language['iso_code'] ? 'In attesa di conferma Voucherly' : 'Waiting for Voucherly confirmation';
        }
        $state->module_name = $this->name;
        $state->color = '#4169E1';
        $state->logable = true;
        $state->send_email = false;
        $state->invoice = false;
        $state->paid = false;
        $state->unremovable = true;
        if (!$state->add()) {
            return false;
        }

        // The back office shows a state's icon from img/os, and a missing one is a broken image.
        @copy(_PS_MODULE_DIR_ . $this->name . '/views/img/order-state.gif', _PS_ORDER_STATE_IMG_DIR_ . (int) $state->id . '.gif');

        return Configuration::updateValue(self::AWAITING_CONFIRMATION_STATE, (int) $state->id);
    }

    // The order waits in its own state only for a confirmation at an order status; a status that is the one the callback gives confirms at once.
    public function getPaidOrderStateId(VoucherlyApi\Model\Payment $payment): int
    {
        $paidStateId = (int) Configuration::get('PS_OS_WS_PAYMENT');
        $confirmPayment = (string) Configuration::get('VOUCHERLY_CONFIRM_PAYMENT');
        if (!ctype_digit($confirmPayment) || (int) $confirmPayment === $paidStateId || VoucherlyApi\Enum\PaymentStatus::PAID !== $payment->status) {
            return $paidStateId;
        }

        $state = new OrderState((int) Configuration::get(self::AWAITING_CONFIRMATION_STATE));

        return Validate::isLoadedObject($state) && !$state->deleted ? (int) $state->id : $paidStateId;
    }

    public function registerInvoiceHooks(): bool
    {
        return $this->registerHook('additionalCustomerAddressFields')
        && $this->registerHook('actionValidateCustomerAddressForm')
        && $this->registerHook('actionObjectAddressAddAfter')
        && $this->registerHook('actionObjectAddressUpdateAfter');
    }

    public function registerComponentHooks(): bool
    {
        return $this->registerHook('displayPaymentTop')
        && $this->registerHook('displayPaymentByBinaries')
        && $this->registerHook('actionPresentPaymentOptions')
        && $this->registerHook('actionObjectOrderAddBefore');
    }

    public function uninstall()
    {
        Configuration::deleteByName('VOUCHERLY_SANDBOX');
        Configuration::deleteByName('VOUCHERLY_LIVE_KEY');
        Configuration::deleteByName('VOUCHERLY_SAND_KEY');
        Configuration::deleteByName('VOUCHERLY_SHIPPING_FOOD');
        Configuration::deleteByName('VOUCHERLY_FOOD_CATEGORY');
        Configuration::deleteByName('VOUCHERLY_NON_FOOD_CATEGORIES');
        Configuration::deleteByName('VOUCHERLY_SHOW_ICONS');
        Configuration::deleteByName('VOUCHERLY_TITLE');
        Configuration::deleteByName('VOUCHERLY_DESCRIPTION');
        Configuration::deleteByName('VOUCHERLY_CHECKOUT_MODE');
        Configuration::deleteByName('VOUCHERLY_LIVE_PK');
        Configuration::deleteByName('VOUCHERLY_SAND_PK');
        Configuration::deleteByName('VOUCHERLY_GATEWAYS_DATE');
        Configuration::deleteByName('VOUCHERLY_GATEWAYS_CONFIGURATION');
        Configuration::deleteByName('VOUCHERLY_CONFIRM_PAYMENT');
        Configuration::deleteByName('VOUCHERLY_INVOICE_AVAILABILITY');

        return parent::uninstall();
    }

    /**
     * Load the configuration form
     */
    public function getContent()
    {
        $this->context->controller->addJS($this->getPathUri() . 'views/js/admin.js?v=' . $this->version);

        $form = $this->renderForm();

        $this->context->smarty->assign([
            'voucherlyConfigured' => $this->isApiKeyValid(),
            'voucherlyDashboardUrl' => self::DASHBOARD_API_KEY_URL,
        ]);

        return $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl') . $form;
    }

    private function renderForm()
    {
        if (((bool) Tools::isSubmit('submitVoucherlyModuleRefund')) == true && !empty(Tools::getValue('VOUCHERLY_REFUND_PAYMENT_ID'))) {
            $refund = $this->refundVoucherlyPayment((string) Tools::getValue('VOUCHERLY_REFUND_PAYMENT_ID'));
            if (!is_numeric($refund)) {
                return $this->renderRefundForm($refund);
            }

            Tools::redirectAdmin($this->context->link->getAdminLink('AdminOrders', true, [], [
                'id_order' => (int) $refund,
                'vieworder' => '',
            ]));

            return '';
        }

        if (((bool) Tools::isSubmit('submitVoucherlyModuleConfig')) == true) {
            return $this->renderConfigForm($this->postProcessConfig());
        }

        $form = Tools::getValue('form');
        if ($form === 'refund') {
            return $this->renderRefundForm();
        }

        return $this->renderConfigForm();
    }

    private function renderConfigForm($postProcessResult = null)
    {
        $configForm = new HelperForm();

        $configForm->show_toolbar = false;
        $configForm->table = $this->table;
        $configForm->module = $this;
        $configForm->default_form_language = $this->context->language->id;
        $configForm->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $configForm->identifier = $this->identifier;
        $configForm->submit_action = 'submitVoucherlyModuleConfig';
        $configForm->currentIndex = $this->getConfigFormLink();
        $configForm->token = Tools::getAdminTokenLite('AdminModules');

        $configForm->tpl_vars = [
            'fields_value' => [
                'VOUCHERLY_SANDBOX' => Configuration::get('VOUCHERLY_SANDBOX'),
                'VOUCHERLY_LIVE_KEY' => Configuration::get('VOUCHERLY_LIVE_KEY'),
                'VOUCHERLY_SAND_KEY' => Configuration::get('VOUCHERLY_SAND_KEY'),
                'VOUCHERLY_CHECKOUT_MODE' => self::getCheckoutMode(),
                'VOUCHERLY_LIVE_PK' => Configuration::get('VOUCHERLY_LIVE_PK'),
                'VOUCHERLY_SAND_PK' => Configuration::get('VOUCHERLY_SAND_PK'),
                'VOUCHERLY_SHIPPING_FOOD' => Configuration::get('VOUCHERLY_SHIPPING_FOOD'),
                'VOUCHERLY_FOOD_CATEGORY' => Configuration::get('VOUCHERLY_FOOD_CATEGORY'),
                'VOUCHERLY_NON_FOOD_CATEGORIES[]' => self::getNonFoodCategoryIds(),
                'VOUCHERLY_SHOW_ICONS' => Configuration::get('VOUCHERLY_SHOW_ICONS'),
                'VOUCHERLY_CONFIRM_PAYMENT' => (string) Configuration::get('VOUCHERLY_CONFIRM_PAYMENT'),
                'VOUCHERLY_TITLE' => $this->getLanguageValues('VOUCHERLY_TITLE'),
                'VOUCHERLY_DESCRIPTION' => $this->getLanguageValues('VOUCHERLY_DESCRIPTION'),
            ],
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        $categoryOptions = [];
        foreach (Category::getSimpleCategories($this->context->language->id) as $category) {
            $categoryOptions[] = [
                'id_category' => $category['id_category'],
                'name' => $category['name'],
            ];
        }

        return $configForm->generateForm([[
            'form' => [
                'legend' => [
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ],
                'success' => $postProcessResult['success'] ?? '',
                'error' => $postProcessResult['error'] ?? '',
                'input' => [
                    [
                        'col' => 3,
                        'type' => 'text',
                        'label' => 'API key live',
                        'name' => 'VOUCHERLY_LIVE_KEY',
                        'desc' => $this->l('Locate the API key in the developer section of the Voucherly Dashboard.'),
                    ],
                    [
                        'col' => 3,
                        'type' => 'text',
                        'label' => 'API key sandbox',
                        'name' => 'VOUCHERLY_SAND_KEY',
                        'desc' => $this->l('Locate the API key in the developer section of the Voucherly Dashboard.'),
                    ],
                    [
                        'col' => 3,
                        'type' => 'text',
                        'label' => 'Publishable key live',
                        'name' => 'VOUCHERLY_LIVE_PK',
                        'desc' => $this->l('Required by Voucherly components. Locate it in the developer section of the Voucherly Dashboard.'),
                    ],
                    [
                        'col' => 3,
                        'type' => 'text',
                        'label' => 'Publishable key sandbox',
                        'name' => 'VOUCHERLY_SAND_PK',
                        'desc' => $this->l('Required by Voucherly components. Locate it in the developer section of the Voucherly Dashboard.'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Sandbox Mode'),
                        'name' => 'VOUCHERLY_SANDBOX',
                        'is_bool' => true,
                        'desc' => $this->l('Sandbox Mode can be used to test payments.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Checkout'),
                        'name' => 'VOUCHERLY_CHECKOUT_MODE',
                        'desc' => $this->l('With Voucherly components each Voucherly payment method gets its own row at checkout and the customer pays without leaving the shop. With the hosted checkout the customer leaves the shop and pays on the Voucherly page.'),
                        'options' => [
                            'query' => [
                                ['id' => self::CHECKOUT_COMPONENTS, 'name' => $this->l('Voucherly components (recommended)')],
                                ['id' => self::CHECKOUT_HOSTED, 'name' => $this->l('Hosted checkout')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Confirm the payment'),
                        'desc' => $this->l('Leave empty to follow the auto-confirm set on the Voucherly Dashboard. With "On payment" Voucherly confirms the payment as soon as the customer pays. With an order status the payment is confirmed when the order reaches that status, and an order cancelled before cancels the payment and refunds what was already charged. Until then the paid order waits in the "Waiting for Voucherly confirmation" state: the products removed from it and the quantities lowered are not charged. A card authorization expires after a few days: a payment confirmed later is not collected.'),
                        'name' => 'VOUCHERLY_CONFIRM_PAYMENT',
                        'required' => false,
                        'options' => [
                            'query' => $this->getConfirmPaymentOptions(),
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'col' => 6,
                        'type' => 'text',
                        'lang' => true,
                        'label' => $this->l('Title'),
                        'name' => 'VOUCHERLY_TITLE',
                        'form_group_class' => 'voucherly-hosted-setting',
                        'desc' => $this->l('Name of the payment method shown to the customer at checkout. Leave it empty to use the default text.'),
                    ],
                    [
                        'col' => 6,
                        'type' => 'textarea',
                        'lang' => true,
                        'label' => $this->l('Description'),
                        'name' => 'VOUCHERLY_DESCRIPTION',
                        'form_group_class' => 'voucherly-hosted-setting',
                        'desc' => $this->l('Text shown to the customer at checkout when the payment method is selected. Leave it empty to use the default text.'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Payment method logos'),
                        'name' => 'VOUCHERLY_SHOW_ICONS',
                        'form_group_class' => 'voucherly-hosted-setting',
                        'is_bool' => true,
                        'desc' => $this->l('Show the logos of the payment methods at checkout.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Category for food products'),
                        'desc' => $this->l('Select the category that determines whether a product qualifies as food (eligible for meal voucher payment). If no category is selected, all products will be considered food.'),
                        'name' => 'VOUCHERLY_FOOD_CATEGORY',
                        'required' => false,
                        'options' => [
                            'query' => array_merge([['id_category' => '', 'name' => '']], $categoryOptions),
                            'id' => 'id_category',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'size' => 8,
                        'label' => $this->l('Categories excluded from meal vouchers'),
                        'desc' => $this->l('Products in these categories are never considered food, even when they also belong to the category for food products. Hold Ctrl to select more than one.'),
                        'name' => 'VOUCHERLY_NON_FOOD_CATEGORIES[]',
                        'id' => 'VOUCHERLY_NON_FOOD_CATEGORIES',
                        'required' => false,
                        'options' => [
                            'query' => $categoryOptions,
                            'id' => 'id_category',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Shipping as food'),
                        'name' => 'VOUCHERLY_SHIPPING_FOOD',
                        'is_bool' => true,
                        'desc' => $this->l('If shipping is considered food, the customer can pay for it with meal vouchers.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ]]);
    }

    private function renderRefundForm($error = '')
    {
        $refundForm = new HelperForm();

        $refundForm->show_toolbar = false;
        $refundForm->table = $this->table;
        $refundForm->module = $this;
        $refundForm->show_cancel_button = true;
        $refundForm->default_form_language = $this->context->language->id;
        $refundForm->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $refundForm->identifier = $this->identifier;
        $refundForm->submit_action = 'submitVoucherlyModuleRefund';
        $refundForm->currentIndex = $this->getRefundFormLink((string) Tools::getValue('p'), [
            'tab_module' => $this->tab,
            'module_name' => $this->name,
        ]);
        $refundForm->token = Tools::getAdminTokenLite('AdminModules');

        $refundForm->tpl_vars = [
            'fields_value' => [
                'VOUCHERLY_REFUND_PAYMENT_ID' => Tools::getValue('p'),
            ],
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $refundForm->generateForm([[
            'form' => [
                'legend' => [
                    'title' => $this->l('Refund'),
                    'icon' => 'icon-credit-card',
                ],
                'error' => $error,
                'input' => [
                    [
                        'col' => 3,
                        'type' => 'text',
                        'label' => $this->l('Payment ID'),
                        'name' => 'VOUCHERLY_REFUND_PAYMENT_ID',
                        'desc' => $this->l('Get the Payment ID from Order details > Payment > Transaction ID.'),
                        'required' => true,
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Refund'),
                ],
            ],
        ]]);
    }

    protected function postProcessConfig()
    {
        $liveOk = $this->processApiKey('live');
        if (!$liveOk) {
            return [
                'success' => '',
                'error' => sprintf($this->l('The "%s" is invalid.'), 'API key live'),
            ];
        }

        $sandOk = $this->processApiKey('sand');
        if (!$sandOk) {
            return [
                'success' => '',
                'error' => sprintf($this->l('The "%s" is invalid.'), 'API key sandbox'),
            ];
        }

        foreach (['live' => 'Publishable key live', 'sand' => 'Publishable key sandbox'] as $environment => $label) {
            $publishableKey = trim((string) Tools::getValue('VOUCHERLY_' . strtoupper($environment) . '_PK'));
            // A secret key pasted here would end up in the checkout page.
            if ('' !== $publishableKey && 0 !== strpos($publishableKey, 'pk_' . $environment . '_')) {
                return [
                    'success' => '',
                    'error' => sprintf($this->l('The "%s" is invalid.'), $label),
                ];
            }
        }

        $confirmPayment = (string) Tools::getValue('VOUCHERLY_CONFIRM_PAYMENT');
        if (!in_array($confirmPayment, array_column($this->getConfirmPaymentOptions(), 'id'), true)) {
            $confirmPayment = '';
        }

        $checkoutMode = self::CHECKOUT_HOSTED === Tools::getValue('VOUCHERLY_CHECKOUT_MODE') ? self::CHECKOUT_HOSTED : self::CHECKOUT_COMPONENTS;
        $publishableKeyLabel = Tools::getValue('VOUCHERLY_SANDBOX') == '1' ? 'Publishable key sandbox' : 'Publishable key live';
        $publishableKeyName = Tools::getValue('VOUCHERLY_SANDBOX') == '1' ? 'VOUCHERLY_SAND_PK' : 'VOUCHERLY_LIVE_PK';
        if (self::CHECKOUT_COMPONENTS === $checkoutMode && '' === trim((string) Tools::getValue($publishableKeyName))) {
            return [
                'success' => '',
                'error' => sprintf($this->l('Voucherly components need the "%s": enter it, or choose the hosted checkout.'), $publishableKeyLabel),
            ];
        }

        Configuration::updateValue('VOUCHERLY_CHECKOUT_MODE', $checkoutMode);
        Configuration::updateValue('VOUCHERLY_LIVE_PK', trim((string) Tools::getValue('VOUCHERLY_LIVE_PK')));
        Configuration::updateValue('VOUCHERLY_SAND_PK', trim((string) Tools::getValue('VOUCHERLY_SAND_PK')));
        Configuration::updateValue('VOUCHERLY_SANDBOX', Tools::getValue('VOUCHERLY_SANDBOX') == '1');

        // The saved settings can switch between the sandbox and the live key.
        $this->voucherlyClient = null;

        Configuration::updateValue('VOUCHERLY_SHIPPING_FOOD', Tools::getValue('VOUCHERLY_SHIPPING_FOOD') == '1');
        Configuration::updateValue('VOUCHERLY_FOOD_CATEGORY', Tools::getValue('VOUCHERLY_FOOD_CATEGORY'));
        $nonFoodCategoryIds = Tools::getValue('VOUCHERLY_NON_FOOD_CATEGORIES');
        Configuration::updateValue('VOUCHERLY_NON_FOOD_CATEGORIES', json_encode(array_values(array_map('intval', is_array($nonFoodCategoryIds) ? $nonFoodCategoryIds : []))));
        Configuration::updateValue('VOUCHERLY_SHOW_ICONS', Tools::getValue('VOUCHERLY_SHOW_ICONS') == '1');
        Configuration::updateValue('VOUCHERLY_CONFIRM_PAYMENT', $confirmPayment);
        Configuration::updateValue('VOUCHERLY_TITLE', $this->getSubmittedLanguageValues('VOUCHERLY_TITLE'));
        Configuration::updateValue('VOUCHERLY_DESCRIPTION', $this->getSubmittedLanguageValues('VOUCHERLY_DESCRIPTION'));
        // On the first save the per-language keys are new, and Configuration::get() in this request still answers from the cache loaded before them, so the form would show them empty.
        Configuration::loadConfiguration();

        $this->getAndUpdatePaymentGateways();

        return [
            'success' => $this->l('Successfully saved.'),
            'error' => '',
        ];
    }

    public static function getCheckoutMode(): string
    {
        return self::CHECKOUT_HOSTED === Configuration::get('VOUCHERLY_CHECKOUT_MODE') ? self::CHECKOUT_HOSTED : self::CHECKOUT_COMPONENTS;
    }

    /**
     * @return int[]
     */
    public static function getNonFoodCategoryIds(): array
    {
        $categoryIds = json_decode((string) Configuration::get('VOUCHERLY_NON_FOOD_CATEGORIES'), true);

        return is_array($categoryIds) ? array_map('intval', $categoryIds) : [];
    }

    /**
     * @return array<int, string>
     */
    private function getLanguageValues(string $key): array
    {
        $values = [];
        foreach (Language::getLanguages(false) as $language) {
            $values[(int) $language['id_lang']] = (string) Configuration::get($key, (int) $language['id_lang']);
        }

        return $values;
    }

    /**
     * @return array<int, string>
     */
    private function getSubmittedLanguageValues(string $key): array
    {
        $values = [];
        foreach (Language::getLanguages(false) as $language) {
            $values[(int) $language['id_lang']] = trim((string) Tools::getValue($key . '_' . (int) $language['id_lang']));
        }

        return $values;
    }

    private function refundVoucherlyPayment(string $paymentId)
    {
        try {
            $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId);
            $orderId = (int) Order::getIdByCartId((int) $payment->metadata['cartId']);
            $order = new Order($orderId);
            if (false === Validate::isLoadedObject($order)) {
                return sprintf($this->l('Payment "%s" has no order.'), $paymentId);
            }

            $refundedStatuses = [VoucherlyApi\Enum\PaymentStatus::REFUNDED, VoucherlyApi\Enum\PaymentStatus::CANCELLED];
            if (!in_array($payment->status, $refundedStatuses, true)) {
                $payment = $this->getVoucherlyClient()->payments->refund($paymentId);
            }

            if (!in_array($payment->status, $refundedStatuses, true)) {
                return sprintf($this->l('Unable to refund Payment "%s".'), $paymentId);
            }

            if ((int) $order->current_state !== (int) Configuration::get('PS_OS_REFUND')) {
                $orderHistory = new OrderHistory();
                $orderHistory->id_order = $orderId;
                $orderHistory->changeIdOrderState((int) Configuration::get('PS_OS_REFUND'), $order, true);
                $orderHistory->add();
            }

            return $orderId;
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: refund of payment ' . $paymentId . ' failed: ' . $ex->getMessage(), 3, $ex->getCode(), null, null, true);

            return sprintf($this->l('Unable to refund Payment "%s".'), $paymentId);
        }
    }

    private function processApiKey($environment): bool
    {
        $optionKey = 'VOUCHERLY_' . strtoupper($environment) . '_KEY';

        $newApiKey = (string) Tools::getValue($optionKey);

        if (!empty($newApiKey) && !$this->isApiKeyValid($newApiKey)) {
            return false;
        }

        Configuration::updateValue($optionKey, $newApiKey);

        return true;
    }

    private function isApiKeyValid(?string $apiKey = null): bool
    {
        $apiKey = $apiKey ?? $this->getApiKey();

        // VoucherlyClient rejects an empty key, which the API would refuse with 401 anyway.
        if ('' === $apiKey) {
            return false;
        }

        try {
            $this->createVoucherlyClient($apiKey)->payments->checkout(new VoucherlyApi\Request\PaymentCheckoutRequest());
        } catch (VoucherlyApi\Exception\ApiException $ex) {
            return 401 !== $ex->getStatusCode();
        } catch (Exception $ex) {
            return false;
        }

        return true;
    }

    public function getAndUpdatePaymentGateways()
    {
        try {
            $catalog = $this->fetchCatalog(null);
            $gateways = self::formatPaymentGateways($catalog->paymentGateways ?? []);
            $configurationId = (string) self::getPaymentGatewayConfigurationId($catalog);
        } catch (Exception $ex) {
            // Without a working API key the icons of a previous account must not stay on the checkout.
            $gateways = [];
            $configurationId = '';
        }

        $this->saveDefaultPaymentGateways($gateways, $configurationId);
    }

    // The rows follow the payment methods the merchant switches on in the Voucherly Dashboard, read again once a day; a failed read keeps the previous ones.
    private function refreshPaymentGatewaysDaily()
    {
        if ((int) Configuration::get('VOUCHERLY_GATEWAYS_DATE') > time() - 86400 || '' === $this->getApiKey()) {
            return;
        }

        Configuration::updateValue('VOUCHERLY_GATEWAYS_DATE', time());

        try {
            $catalog = $this->fetchCatalog(null);
            $this->saveDefaultPaymentGateways(self::formatPaymentGateways($catalog->paymentGateways ?? []), (string) self::getPaymentGatewayConfigurationId($catalog));
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: unable to update the payment gateways: ' . $ex->getMessage(), 2, $ex->getCode(), null, null, true);
        }
    }

    private function saveDefaultPaymentGateways(array $gateways, string $configurationId)
    {
        Configuration::updateValue('VOUCHERLY_GATEWAYS', json_encode($gateways));
        Configuration::updateValue('VOUCHERLY_GATEWAYS_CONFIGURATION', $configurationId);
        Configuration::updateValue('VOUCHERLY_GATEWAYS_DATE', time());
        // The cached lists of the stores may belong to another key or to a configuration changed since, so they are read again.
        VoucherlyStoreGateways::clear();
    }

    /**
     * The checkout without lines: every method of the configuration the store resolves to, with no limit by amount, and the credit and prepaid quota without their figures.
     * The payment step draws its rows from it and keeps those the checkout of the cart offers.
     *
     * @param VoucherlyApi\Request\CreatePaymentRequestStore|string|null $store
     */
    public function fetchCatalog($store): VoucherlyApi\Model\PaymentCheckout
    {
        $request = new VoucherlyApi\Request\PaymentCheckoutRequest();
        if ($store instanceof VoucherlyApi\Request\CreatePaymentRequestStore) {
            $request->store = $store;
        } elseif (null !== $store) {
            $request->storeId = $store;
        }

        $catalog = $this->getVoucherlyClient()->payments->checkout($request);
        VoucherlyInvoiceFields::rememberAvailability($catalog->invoice);

        return $catalog;
    }

    // Whether Voucherly offers the invoice at checkout comes with the checkout of an empty body; a failed read keeps the last answer.
    public function refreshInvoiceAvailability()
    {
        if ('' === $this->getApiKey()) {
            return;
        }

        try {
            $this->fetchCatalog(null);
        } catch (Exception $ex) {
            PrestaShopLogger::addLog('Voucherly: unable to read whether the invoice is offered: ' . $ex->getMessage(), 2, $ex->getCode(), null, null, true);
        }
    }

    public static function getPaymentGatewayConfigurationId(VoucherlyApi\Model\PaymentCheckout $checkout): ?string
    {
        $configurationId = $checkout->paymentGatewayConfigurationId ?? '';

        return '' === $configurationId ? null : $configurationId;
    }

    /**
     * @param VoucherlyApi\Model\CheckoutPaymentGateway[] $paymentGateways
     */
    public static function formatPaymentGateways(array $paymentGateways): array
    {
        $gateways = [];

        foreach ($paymentGateways as $gateway) {
            // The fallback account is offered only by the component, after a system error.
            if (($gateway->isActive ?? true) && !($gateway->merchantConfiguration->isFallback ?? false)) {
                $formattedGateway = [];
                $formattedGateway['id'] = $gateway->id;
                $formattedGateway['name'] = $gateway->name;
                $formattedGateway['type'] = $gateway->type;
                $formattedGateway['src'] = $gateway->icon ?? $gateway->checkoutImage;
                // The checkout labels of a gateway without modalities, such as the credit, whose own image is internal.
                $formattedGateway['checkoutName'] = $gateway->checkoutName ?? null;
                $formattedGateway['checkoutImages'] = isset($gateway->checkoutImages) ? array_values(array_filter($gateway->checkoutImages, 'is_string')) : null;
                // The modalities the merchant switched on.
                $formattedGateway['methods'] = array_map(static function ($method) {
                    return [
                        'code' => (string) ($method->code ?? ''),
                        'name' => (string) ($method->name ?? ''),
                        'type' => (string) ($method->type ?? ''),
                        'checkoutName' => (string) ($method->checkoutName ?? $method->name ?? ''),
                        'checkoutImages' => array_values(array_filter((array) ($method->checkoutImages ?? []), 'is_string')),
                        'isExpress' => (bool) ($method->isExpress ?? false),
                    ];
                }, $gateway->methods ?? []);

                $gateways[] = $formattedGateway;
            }
        }

        return $gateways;
    }

    /**
     * @param string|false $gatewaysJson
     * @param string[] $customGatewayIds the Custom gateways kept, as the component rows keep the credit and the prepaid quota
     */
    public static function getCheckoutGateways($gatewaysJson, array $customGatewayIds = []): array
    {
        $gateways = json_decode((string) $gatewaysJson);
        if (!is_array($gateways)) {
            return [];
        }

        // Manual payments and merchant-defined methods exist on Voucherly but must not be advertised at checkout.
        return array_values(array_filter($gateways, static function ($gateway) use ($customGatewayIds) {
            if ('Custom' === ($gateway->type ?? '')) {
                return in_array($gateway->id ?? '', $customGatewayIds, true);
            }

            return 'Hidden' !== ($gateway->type ?? '');
        }));
    }

    public function hookDisplayHeader($params)
    {
        // PrestaShop puts no version in asset URLs, so after an upgrade browsers would keep the previous files from their cache.
        $this->context->controller->registerStylesheet(
            'voucherly-css',
            $this->getPathUri() . 'views/css/voucherly-styles.css?v=' . $this->version,
            ['media' => 'all', 'priority' => 150, 'server' => 'remote']
        );

        if (in_array($this->context->controller->php_self ?? '', ['order', 'address'], true) && VoucherlyInvoiceFields::isShown()) {
            $this->context->controller->registerJavascript('voucherly-invoice-fields', $this->getPathUri() . 'views/js/invoice-fields.js?v=' . $this->version, ['server' => 'remote', 'position' => 'bottom', 'priority' => 152]);
        }

        if ('order' !== ($this->context->controller->php_self ?? '') || !Validate::isLoadedObject($this->context->cart)) {
            return;
        }

        $this->refreshPaymentGatewaysDaily();
        $rows = VoucherlyCheckout::getComponentRows($this);
        if ([] === $rows) {
            return;
        }

        $scriptSettings = $this->getComponentScriptSettings();
        $this->context->controller->registerJavascript('voucherly-js', $scriptSettings['scriptUrl'], ['server' => 'remote', 'position' => 'bottom', 'priority' => 150]);
        $this->context->controller->registerJavascript('voucherly-checkout', $this->getPathUri() . 'views/js/checkout.js?v=' . $this->version, ['server' => 'remote', 'position' => 'bottom', 'priority' => 151]);

        $checkout = $this->getCheckout();
        $customer = $this->context->customer;
        $notes = [];
        foreach ($rows as $row) {
            $note = $checkout->getRowNote($row, $this->context->cart);
            if (null !== $note) {
                $notes[$row->id] = $note;
            }
        }

        $componentUrl = $this->context->link->getModuleLink($this->name, 'component', [], true);
        Media::addJsDef(['voucherlyComponent' => [
            'publicKey' => VoucherlyCheckout::getPublishableKey(),
            'baseUrl' => $scriptSettings['baseUrl'],
            'url' => $componentUrl,
            'token' => Tools::getToken(false),
            'returnUrl' => urldecode($this->context->link->getModuleLink($this->name, 'redirect', [], true)),
            'rows' => $rows,
            'notes' => $notes,
            // A guest's card would be saved on a Voucherly customer the shop never sends again, so it would never come back.
            'saveOffer' => Validate::isLoadedObject($customer) && !$customer->is_guest && $customer->isLogged() ? 'auto' : 'never',
            'unavailableMessage' => $checkout->getUnavailableMessage(),
            'orderFailedMessage' => html_entity_decode($this->l('We could not take your order. Check the details on this page.'), ENT_QUOTES, 'UTF-8'),
            'cancelLabel' => html_entity_decode($this->l('Cancel the payment'), ENT_QUOTES, 'UTF-8'),
            'cancelConfirm' => html_entity_decode($this->l('Cancel the payment? We refund what you already paid.'), ENT_QUOTES, 'UTF-8'),
            'walletUnavailableMessage' => html_entity_decode($this->l('This payment method is not available on this device. Choose another method.'), ENT_QUOTES, 'UTF-8'),
        ]]);
    }

    /**
     * @return FormField[]
     */
    public function hookAdditionalCustomerAddressFields(array $params): array
    {
        $invoiceFields = new VoucherlyInvoiceFields($this);
        if (!isset($params['fields']) || !is_array($params['fields'])) {
            return $invoiceFields->getAddressFormFields((int) Tools::getValue('id_address'));
        }

        // PrestaShop appends a module's fields after the address, far from the company and VAT number they go with, so they are placed in the form itself.
        $params['fields'] = $invoiceFields->addToAddressForm($params['fields'], $this->name, (int) Tools::getValue('id_address'));

        return [];
    }

    // PrestaShop treats an empty answer as no answer, so the result travels as '1' or '0'; the errors on the fields stop the form either way.
    public function hookActionValidateCustomerAddressForm(array $params): string
    {
        // The One Page Checkout of PrestaShop 9.2 validates its own forms, which are not a CustomerAddressForm.
        return $params['form'] instanceof AbstractForm && !(new VoucherlyInvoiceFields($this))->validateAddressForm($params['form']) ? '0' : '1';
    }

    public function hookActionObjectAddressAddAfter(array $params)
    {
        if (($params['object'] ?? null) instanceof Address) {
            VoucherlyInvoiceFields::saveFromValidatedForm($params['object']);
        }
    }

    public function hookActionObjectAddressUpdateAfter(array $params)
    {
        $this->hookActionObjectAddressAddAfter($params);
    }

    public function hookPaymentOptions($params)
    {
        $currency_id = $params['cart']->id_currency;
        $currency = new Currency((int) $currency_id);

        if (in_array($currency->iso_code, $this->limited_currencies) == false) {
            return [];
        }

        $this->refreshPaymentGatewaysDaily();

        $rows = VoucherlyCheckout::getComponentRows($this);
        if ([] !== $rows) {
            return $this->getComponentPaymentOptions($rows, $params['cart']);
        }

        $idLang = (int) $this->context->language->id;
        $this->smarty->assign([
            'gateways' => Configuration::get('VOUCHERLY_SHOW_ICONS') ? self::getCheckoutGateways($this->getCheckout()->getGatewaysJson($params['cart'])) : [],
            'voucherlyDescription' => (string) Configuration::get('VOUCHERLY_DESCRIPTION', $idLang),
        ]);
        $title = (string) Configuration::get('VOUCHERLY_TITLE', $idLang);

        $options = [];

        $paymentOption = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $paymentOption
            ->setModuleName($this->name)
            ->setCallToActionText('' !== $title ? $title : $this->l('Debit or credit cards, meal vouchers, and other methods — Pay with Voucherly'))
            ->setAction($this->context->link->getModuleLink($this->name, 'payment', [], true))
            ->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/views/img/payment_logo.png'))
            ->setAdditionalInformation($this->fetch('module:voucherly/views/templates/front/payment_additional.tpl'));

        $options[] = $paymentOption;

        if (empty($this->context->customer->id)) {
            return $options;
        }

        $voucherlyCustomerId = VoucherlyUsers::getVoucherlyId((int) $this->context->customer->id);
        if (empty($voucherlyCustomerId)) {
            return $options;
        }

        try {
            $params = new VoucherlyApi\Request\ListCustomerPaymentMethodParams();
            $params->length = 100;
            /** @var VoucherlyApi\Model\PaymentMethod[] $customerPaymentMethods */
            $customerPaymentMethods = $this->getVoucherlyClient()->paymentMethods->list($voucherlyCustomerId, $params)->items;
        } catch (Exception $ex) {
            // Saved cards are a shortcut: when Voucherly cannot list them the customer still pays through the main option.
            PrestaShopLogger::addLog('Voucherly: unable to load the saved payment methods: ' . $ex->getMessage(), 2, $ex->getCode(), 'Customer', (int) $this->context->customer->id, true);

            return $options;
        }

        if (empty($customerPaymentMethods)) {
            return $options;
        }

        foreach ($customerPaymentMethods as $customerPaymentMethod) {
            if (!isset($customerPaymentMethod->creditCard)) {
                continue;
            }

            $params = [
                'pm' => $customerPaymentMethod->id,
            ];

            $card = $customerPaymentMethod->creditCard;

            if ((int) $card->expirationYear * 100 + (int) $card->expirationMonth < (int) date('Ym')) {
                continue;
            }

            $brand = preg_replace('/[^a-z0-9_-]/', '', Tools::strtolower((string) $card->brand));
            $brandImagePath = _PS_MODULE_DIR_ . $this->name . '/views/img/cards/' . $brand . '.png';
            if ('' === $brand || !file_exists($brandImagePath)) {
                $brandImagePath = _PS_MODULE_DIR_ . $this->name . '/views/img/cards/default.png';
            }

            $option = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
            $option
                ->setModuleName($this->name)
                ->setCallToActionText(Tools::ucfirst((string) $card->brand) . ' ' . $card->pan)
                ->setAction($this->context->link->getModuleLink($this->name, 'payment', $params, true))
                ->setLogo(Media::getMediaPath($brandImagePath));

            $options[] = $option;
        }

        return $options;
    }

    /**
     * One option per row, all paying the cart's Payment in the component; an express row is binary, because its wallet button takes the place of Place order.
     *
     * @param object[] $rows
     *
     * @return PrestaShop\PrestaShop\Core\Payment\PaymentOption[]
     */
    private function getComponentPaymentOptions(array $rows, Cart $cart): array
    {
        $checkout = $this->getCheckout();
        $options = [];

        foreach ($rows as $row) {
            if (!$checkout->isRowAvailable($row, $cart)) {
                continue;
            }

            // The row in the address tells two rows with the same name apart, as the one-page checkout keys the chosen option on its action.
            $action = $this->context->link->getModuleLink($this->name, 'component', ['row' => $row->id], true);
            $this->smarty->assign([
                'voucherlyRowId' => $row->id,
                'voucherlyAction' => $action,
            ]);

            $option = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
            $option
                ->setModuleName($this->name)
                ->setCallToActionText($row->name)
                ->setAction($action)
                ->setBinary($row->express)
                ->setForm($this->fetch('module:voucherly/views/templates/front/component_form.tpl'));

            // An express row draws nothing inside: its button takes the place of Place order.
            if (!$row->express) {
                $option->setAdditionalInformation($this->fetch('module:voucherly/views/templates/front/component_row.tpl'));
            }

            $options[] = $option;
        }

        return $options;
    }

    // What is paid and what is left, above the payment methods, with the way to cancel the payment.
    public function hookDisplayPaymentTop($params)
    {
        if ([] === VoucherlyCheckout::getComponentRows($this) || !Validate::isLoadedObject($this->context->cart)) {
            return '';
        }

        $notice = $this->getCheckout()->getPaymentNotice($this->context->cart);
        $this->smarty->assign([
            'voucherlyNotice' => $notice,
            'voucherlyCancelLabel' => html_entity_decode($this->l('Cancel the payment'), ENT_QUOTES, 'UTF-8'),
        ]);

        return $this->fetch('module:voucherly/views/templates/hook/displayPaymentTop.tpl');
    }

    // PrestaShop shows this in place of Place order when an express row is chosen.
    public function hookDisplayPaymentByBinaries($params)
    {
        $hasExpressRow = false;
        foreach (VoucherlyCheckout::getComponentRows($this) as $row) {
            $hasExpressRow = $hasExpressRow || $row->express;
        }

        if (!$hasExpressRow) {
            return '';
        }

        return $this->fetch('module:voucherly/views/templates/hook/displayPaymentByBinaries.tpl');
    }

    // Once part of the cart is paid with Voucherly, another payment module would charge the whole order again. PrestaShop 1.7 has no such hook, and the checkout script hides the other options there.
    public function hookActionPresentPaymentOptions(array $params)
    {
        if (!isset($params['paymentOptions']) || !is_array($params['paymentOptions']) || [] === VoucherlyCheckout::getComponentRows($this)
            || !Validate::isLoadedObject($this->context->cart) || !$this->getCheckout()->hasPartialPayment($this->context->cart)) {
            return;
        }

        $params['paymentOptions'] = array_intersect_key($params['paymentOptions'], [$this->name => true]);
    }

    // The same rule when another payment module places the order: nothing is written yet, so refusing here leaves the cart as it was.
    public function hookActionObjectOrderAddBefore(array $params)
    {
        $order = $params['object'] ?? null;
        if (!$order instanceof Order || $order->module === $this->name || [] === VoucherlyCheckout::getComponentRows($this)) {
            return;
        }

        $cart = new Cart((int) $order->id_cart);
        if (Validate::isLoadedObject($cart) && $this->getCheckout()->hasPartialPayment($cart)) {
            PrestaShopLogger::addLog('Voucherly: order of module ' . $order->module . ' refused, part of the cart is already paid with Voucherly', 3, null, 'Cart', (int) $cart->id, true);

            throw new PrestaShopException('Part of this cart is already paid with Voucherly, so only Voucherly can take the rest.');
        }
    }

    public function hookActionOrderStatusPostUpdate(array $params)
    {
        $confirmPayment = (string) Configuration::get('VOUCHERLY_CONFIRM_PAYMENT');
        $newStatus = $params['newOrderStatus'] ?? null;
        if ('' === $confirmPayment || self::CONFIRM_ON_PAYMENT === $confirmPayment || !$newStatus instanceof OrderState) {
            return;
        }

        $confirms = (int) $newStatus->id === (int) $confirmPayment;
        if (!$confirms && (int) $newStatus->id !== (int) Configuration::get('PS_OS_CANCELED')) {
            return;
        }

        $order = new Order((int) $params['id_order']);
        if (false === Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return;
        }

        $paymentId = '';
        foreach ($order->getOrderPayments() as $orderPayment) {
            if (!empty($orderPayment->transaction_id)) {
                $paymentId = (string) $orderPayment->transaction_id;
                break;
            }
        }

        if ('' === $paymentId) {
            return;
        }

        if (!$confirms) {
            $this->cancelOrderPayment($order, $paymentId, (int) $confirmPayment);
        } elseif ($this->isEveryOtherOrderOfCartAtStatus($order, (int) $confirmPayment)) {
            $this->confirmOrderPayment($order, $paymentId, array_merge([$order], $this->getOtherActiveOrdersOfCart($order)));
        } else {
            $this->addOrderNote($order, $this->l('This order shares its Voucherly payment with other orders of the same cart: the payment will be confirmed when all of them that are not cancelled reach this status.'));
        }
    }

    // A cart split into several orders, one per carrier, has one Payment, which can be captured only once and in full: it waits for every order that is not cancelled.
    private function isEveryOtherOrderOfCartAtStatus(Order $order, int $statusId): bool
    {
        foreach ($this->getOtherActiveOrdersOfCart($order) as $otherOrder) {
            // The current status is in the history too, and a status reached and then left still counts.
            $reached = (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_history` WHERE `id_order` = ' . (int) $otherOrder->id . ' AND `id_order_state` = ' . $statusId);
            if (0 === $reached) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return Order[]
     */
    private function getOtherActiveOrdersOfCart(Order $order): array
    {
        $orders = [];
        foreach ($order->getBrother() as $otherOrder) {
            if ((int) $otherOrder->current_state !== (int) Configuration::get('PS_OS_CANCELED')) {
                $orders[] = $otherOrder;
            }
        }

        return $orders;
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    private function getConfirmPaymentOptions(): array
    {
        $options = [
            ['id' => '', 'name' => ''],
            ['id' => self::CONFIRM_ON_PAYMENT, 'name' => $this->l('On payment')],
        ];

        // A payment cannot be confirmed by an order that is not going to be delivered, nor by the state that waits for the confirmation.
        $excludedStatusIds = array_map('intval', [Configuration::get('PS_OS_CANCELED'), Configuration::get('PS_OS_REFUND'), Configuration::get('PS_OS_ERROR'), Configuration::get(self::AWAITING_CONFIRMATION_STATE)]);
        foreach (OrderState::getOrderStates((int) $this->context->language->id) as $orderState) {
            if (!in_array((int) $orderState['id_order_state'], $excludedStatusIds, true)) {
                $options[] = ['id' => (string) $orderState['id_order_state'], 'name' => (string) $orderState['name']];
            }
        }

        return $options;
    }

    /**
     * A failed confirmation does not stop the status change: the merchant sees the note and settles the payment on the Voucherly Dashboard.
     *
     * @param Order[] $deliveredOrders the orders of the cart whose products are delivered
     */
    private function confirmOrderPayment(Order $order, string $paymentId, array $deliveredOrders)
    {
        $payment = null;
        $request = null;

        try {
            $params = new VoucherlyApi\Request\RetrievePaymentParams();
            $params->include = [VoucherlyApi\Enum\PaymentInclude::LINES, VoucherlyApi\Enum\PaymentInclude::DISCOUNTS];
            $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId, $params);
            if (VoucherlyApi\Enum\PaymentStatus::CONFIRMED === $payment->status) {
                return;
            }

            $request = $this->getDeliveredLinesRequest($deliveredOrders, $payment);
            $payment = $this->getVoucherlyClient()->payments->confirm($paymentId, $request);
            $error = VoucherlyApi\Enum\PaymentStatus::CONFIRMED === $payment->status ? null : 'Payment status ' . $payment->status;
        } catch (VoucherlyApi\Exception\ApiException $e) {
            if ('ALREADY_CONFIRMED' === $e->getErrorCode()) {
                return;
            }
            $error = $e->getMessage();
        } catch (Exception $e) {
            $error = $e->getMessage();
        }

        if (null === $error && null === $request) {
            $this->addOrderNote($order, $this->l('Voucherly payment confirmed.'));

            return;
        }

        if (null === $error && null !== $payment) {
            // A voucher is captured at payment, so a confirmation below it refunds the difference: the confirmed amount still counts it.
            $refundedAmount = (int) $payment->refundedAmount;
            $note = sprintf($this->l('Voucherly payment confirmed for the products delivered: %s charged.'), $this->formatOrderAmount($order, ((int) $payment->confirmedAmount - $refundedAmount) / 100));
            if ($refundedAmount > 0) {
                $note .= ' ' . sprintf($this->l('%s already charged is refunded.'), $this->formatOrderAmount($order, $refundedAmount / 100));
            }
            $this->addOrderNote($order, $note);

            return;
        }

        PrestaShopLogger::addLog('Voucherly: could not confirm payment ' . $paymentId . ': ' . $error, 3, null, 'Order', (int) $order->id, true);
        $this->addOrderNote($order, sprintf($this->l('Voucherly could not confirm the payment: %s'), $error));
    }

    /**
     * Voucherly takes back every line of the Payment with the quantity delivered, so a product removed from the orders of the cart, or in an order cancelled, goes with 0.
     * A product line is paired by its externalId, which the order line gives back; a Payment created before it was sent pairs by product.externalId in order, as Voucherly pairs lines of the same product.
     * Shipping keeps its quantity, because the Payment has a single shipping line for every carrier of the cart.
     * Null when the orders still match the Payment, so an unchanged order is confirmed in full as before.
     *
     * @param Order[] $orders
     */
    private function getDeliveredLinesRequest(array $orders, VoucherlyApi\Model\Payment $payment): ?VoucherlyApi\Request\ConfirmPaymentRequest
    {
        $quantities = [];
        $names = [];
        $lineIdsByProduct = [];
        foreach ($orders as $order) {
            foreach ($order->getOrderDetailList() as $detail) {
                $lineId = VoucherlyCheckout::getLineExternalId((int) $detail['product_id'], (int) $detail['product_attribute_id'], (int) $detail['id_customization']);
                $quantities[$lineId] = ($quantities[$lineId] ?? 0) + (int) $detail['product_quantity'];
                $names[$lineId] = (string) $detail['product_name'];
                $lineIdsByProduct[(string) $detail['product_id']][] = $lineId;
            }

            if (0 < (float) $order->total_wrapping_tax_incl) {
                $quantities[VoucherlyCheckout::GIFT_WRAPPING_LINE_ID] = 1;
            }
        }

        $lines = [];
        $changed = false;
        $goodsAmount = 0;
        foreach ($payment->lines ?? [] as $paymentLine) {
            if (VoucherlyApi\Enum\LineType::PREAUTHORIZATION_MARGIN === $paymentLine->lineType) {
                continue;
            }

            $key = (string) $paymentLine->productExternalId1;
            $lineId = $paymentLine->externalId;
            if (null === $lineId && '' !== $key && 0 !== strpos($key, 'shipping_') && VoucherlyApi\Enum\LineOrigin::STANDARD === ($paymentLine->origin ?? VoucherlyApi\Enum\LineOrigin::STANDARD)) {
                $lineId = '';
                foreach ($lineIdsByProduct[$key] ?? [] as $index => $candidate) {
                    unset($lineIdsByProduct[$key][$index]);
                    if (isset($quantities[$candidate])) {
                        $lineId = $candidate;
                        break;
                    }
                }
            }

            $quantity = $paymentLine->quantity;
            if (null !== $lineId) {
                $quantity = $quantities[$lineId] ?? 0;
                unset($quantities[$lineId]);
            }
            $changed = $changed || $quantity !== $paymentLine->quantity;
            if (0 !== strpos($key, 'shipping_')) {
                $goodsAmount += self::getDeliveredLineAmount($paymentLine, $quantity);
            }

            $line = new VoucherlyApi\Request\ConfirmPaymentRequestLine();
            $line->quantity = $quantity;
            if (null !== $paymentLine->externalId) {
                $line->externalId = $paymentLine->externalId;
            } elseif (null !== $paymentLine->productId) {
                $line->productId = $paymentLine->productId;
            } else {
                $line->product = new VoucherlyApi\Request\ConfirmPaymentRequestLineProduct();
                if ('' !== $key) {
                    $line->product->externalId = $key;
                } else {
                    $line->product->name = $paymentLine->productName;
                    $line->product->variant = $paymentLine->productVariant;
                }
            }
            $lines[] = $line;
        }

        // A Payment created before the wrapping line had an externalId keeps it whole, as before.
        unset($quantities[VoucherlyCheckout::GIFT_WRAPPING_LINE_ID]);

        $added = [];
        foreach ($quantities as $lineId => $quantity) {
            if (0 < $quantity) {
                $added[] = $names[$lineId];
            }
        }
        if ([] !== $added) {
            throw new Exception(sprintf($this->l('the order has products the Voucherly payment does not have (%s)'), implode(', ', $added)));
        }

        $discounts = $this->getDeliveredDiscounts($orders, $payment, $goodsAmount);
        foreach ($discounts as $discount) {
            $changed = $changed || $discount->amount !== $this->getPaymentDiscountAmount($payment, (string) $discount->promotion->externalId);
        }

        if (!$changed) {
            return null;
        }

        $request = new VoucherlyApi\Request\ConfirmPaymentRequest();
        $request->lines = $lines;
        if ([] !== $discounts) {
            $request->discounts = $discounts;
        }
        // Meal vouchers are captured at payment, so a lower confirmation gives back the excess.
        $request->refundMode = VoucherlyApi\Enum\RefundMode::GATEWAY_OR_CREDIT;

        return $request;
    }

    // As Voucherly prices a line confirmed at a lower quantity: a discount on the whole line follows the quantity, rounded half away from zero.
    private static function getDeliveredLineAmount(VoucherlyApi\Model\PaymentLine $line, int $quantity): int
    {
        $ordered = (int) $line->quantity;
        if ($quantity === $ordered) {
            return (int) $line->finalAmount;
        }

        $lineDiscount = 0 < $ordered ? (int) round((int) $line->discountAmount * $quantity / $ordered) : 0;

        return ((int) $line->unitAmount - (int) $line->unitDiscountAmount) * $quantity - $lineDiscount;
    }

    /**
     * @param array<string, float> $weights
     *
     * @return array<string, int>
     */
    private static function shareInCents(array $weights, int $total): array
    {
        $weightsTotal = array_sum($weights);

        return VoucherlyCheckout::splitInCents(array_map(static function (float $weight) use ($total, $weightsTotal): float {
            return 0.0 < $weightsTotal ? $weight / $weightsTotal * $total : 0.0;
        }, $weights), 0.0 < $weightsTotal ? $total : 0);
    }

    private function getPaymentDiscountAmount(VoucherlyApi\Model\Payment $payment, string $externalId): ?int
    {
        foreach ($payment->discounts ?? [] as $discount) {
            if (null !== $discount->externalId1 && 0 === strcasecmp($discount->externalId1, $externalId)) {
                return (int) $discount->amount;
            }
        }

        return null;
    }

    /**
     * Every cart rule the Payment was created with comes back with what PrestaShop takes off the orders as they are now, 0 when it no longer applies, because Voucherly cannot price a rule of the shop again.
     * As at creation, what the rules take off is the goods of the Payment less the orders' total, so the confirmation charges what the orders say; the shipping stays out, because the Payment keeps its shipping line whole.
     * PrestaShop keeps only the orders' total discount up to date, not the value of each rule: a rule added in the back office takes its value, written when it was added, and the rest is shared among the rules of the Payment in proportion to their amount at creation.
     *
     * @param Order[] $orders
     *
     * @return VoucherlyApi\Request\ConfirmPaymentRequestDiscount[]
     */
    private function getDeliveredDiscounts(array $orders, VoucherlyApi\Model\Payment $payment, int $goodsAmount): array
    {
        $weights = [];
        $addedAmounts = [];
        $promotions = [];
        foreach ($payment->discounts ?? [] as $discount) {
            // A Payment created before the rules had an externalId1 keeps its discounts whole, and its rules must not come back as new discounts.
            if (null === $discount->externalId1) {
                return [];
            }
            if (0 === strpos($discount->externalId1, 'cart_rule_')) {
                $weights[$discount->externalId1] = 0.0;
            }
        }

        $ordersAmount = 0;
        foreach ($orders as $order) {
            $ordersAmount += (int) round(((float) $order->total_paid_tax_incl - (float) $order->total_shipping_tax_incl) * 100);
            foreach ($order->getCartRules() as $rule) {
                $externalId = VoucherlyCheckout::getCartRuleExternalId((int) $rule['id_cart_rule']);
                $creationAmount = $this->getPaymentDiscountAmount($payment, $externalId);
                // A discount added by an earlier confirmation is on the Payment with amount 0.
                if (0 < (int) $creationAmount) {
                    $weights[$externalId] = (float) $creationAmount;
                } else {
                    $addedAmounts[$externalId] = ($addedAmounts[$externalId] ?? 0) + (int) round((float) $rule['value'] * 100);
                    $cartRule = new CartRule((int) $rule['id_cart_rule'], (int) $order->id_lang);
                    $promotions[$externalId] = VoucherlyCheckout::getCartRulePromotion((int) $rule['id_cart_rule'], (string) $rule['name'], (string) $cartRule->description, (string) $cartRule->code);
                }
            }
        }

        if ([] === $weights && [] === $addedAmounts) {
            return [];
        }

        // A cent PrestaShop rounds otherwise than Voucherly may be left, and a negative difference cannot be a discount.
        $weightsTotal = array_sum($weights);
        $addedTotal = array_sum($addedAmounts);
        $discountsAmount = 0.0 < $weightsTotal || 0 < $addedTotal ? max($goodsAmount - $ordersAmount, 0) : 0;

        if (0 < $addedTotal && ($addedTotal >= $discountsAmount || 0.0 >= $weightsTotal)) {
            $addedShares = self::shareInCents(array_map('floatval', $addedAmounts), $discountsAmount);
            $shares = array_merge(array_map(static function (): int {
                return 0;
            }, $weights), $addedShares);
        } else {
            $shares = array_merge(self::shareInCents($weights, $discountsAmount - $addedTotal), $addedAmounts);
        }

        $discounts = [];
        foreach ($shares as $externalId => $amount) {
            if (isset($promotions[$externalId]) && 0 === $amount) {
                continue;
            }

            // Voucherly ignores name and code of a discount the Payment already has.
            if (isset($promotions[$externalId])) {
                $promotion = $promotions[$externalId];
            } else {
                $promotion = new VoucherlyApi\Request\PaymentDiscountPromotion();
                $promotion->externalId = (string) $externalId;
            }

            $discount = new VoucherlyApi\Request\ConfirmPaymentRequestDiscount();
            $discount->amount = $amount;
            $discount->promotion = $promotion;
            $discounts[] = $discount;
        }

        return $discounts;
    }

    // Refund, not void: void takes only a Requested Payment, while refund releases the uncaptured authorizations of a Paid one and gives back what is already captured, such as meal vouchers.
    private function cancelOrderPayment(Order $order, string $paymentId, int $confirmStatusId)
    {
        $payment = null;

        try {
            $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId);
            if (VoucherlyApi\Enum\PaymentStatus::PAID !== $payment->status) {
                return;
            }

            // Refunding a Paid Payment releases its authorizations in full, so while other orders of the cart are still to deliver the confirmation leaves this order's products out.
            $otherOrders = $this->getOtherActiveOrdersOfCart($order);
            if ([] !== $otherOrders) {
                $this->addSplitOrderCancelNote($order, $paymentId);

                // The cancelled order may have been the last one the confirmation was waiting for.
                if ($this->isEveryOtherOrderOfCartAtStatus($order, $confirmStatusId)) {
                    $this->confirmOrderPayment($order, $paymentId, $otherOrders);
                }

                return;
            }

            $payment = $this->getVoucherlyClient()->payments->refund($paymentId);
            $error = null;
        } catch (Exception $e) {
            $error = $e->getMessage();
        }

        // Voucherly closes the Payment as Refunded even when the refund only released authorizations, so the note follows the refunded amount, not the status.
        if (null === $error && in_array($payment->status, [VoucherlyApi\Enum\PaymentStatus::CANCELLED, VoucherlyApi\Enum\PaymentStatus::REFUNDED], true)) {
            $refundedAmount = (int) ($payment->refundedAmount ?? 0);
            if (0 === $refundedAmount) {
                $this->addOrderNote($order, $this->l('Voucherly payment cancelled before the confirmation: nothing was charged.'));
            } else {
                $this->addOrderNote($order, sprintf($this->l('Voucherly payment cancelled before the confirmation: %s already charged is refunded.'), $this->formatOrderAmount($order, $refundedAmount / 100)));
            }

            return;
        }

        $error = $error ?? 'Payment status ' . $payment->status;
        PrestaShopLogger::addLog('Voucherly: could not cancel payment ' . $paymentId . ': ' . $error, 3, null, 'Order', (int) $order->id, true);
        $this->addOrderNote($order, sprintf($this->l('Voucherly could not cancel the payment: %s'), $error));
    }

    private function formatOrderAmount(Order $order, float $amount): string
    {
        $currency = new Currency((int) $order->id_currency);
        $locale = $this->context->getCurrentLocale();

        return null !== $locale ? $locale->formatPrice($amount, $currency->iso_code) : sprintf('%.2f %s', $amount, $currency->iso_code);
    }

    // The Payment has one shipping line for every carrier of the cart, so the confirmation still charges the shipping of a cancelled order: only that is left to the merchant.
    private function addSplitOrderCancelNote(Order $order, string $paymentId)
    {
        $note = $this->l('This order shares its Voucherly payment with other orders of the same cart, so cancelling it does not cancel the payment: its products are not charged when the payment is confirmed, that is when the other orders are fulfilled.');

        $shippingAmount = (float) $order->total_shipping_tax_incl;
        if ($shippingAmount > 0) {
            $amount = $this->formatOrderAmount($order, $shippingAmount);
            PrestaShopLogger::addLog('Voucherly: order cancelled, payment ' . $paymentId . ' is shared with other orders of the cart and needs a manual refund of the shipping, ' . $amount, 2, null, 'Order', (int) $order->id, true);
            $note .= ' ' . sprintf($this->l('Its shipping is charged with the others: once the payment is confirmed, refund %1$s from the payment page on the Voucherly Dashboard: %2$s'), $amount, $this->getDashboardPaymentLink($paymentId));
        }

        $this->addOrderNote($order, $note);
    }

    // The order page shows the messages of the order's customer thread; a private one is seen only by the merchant.
    public function addOrderNote(Order $order, string $note)
    {
        try {
            $customer = new Customer((int) $order->id_customer);
            $threadId = (int) CustomerThread::getIdCustomerThreadByEmailAndIdOrder($customer->email, (int) $order->id);
            if (0 === $threadId) {
                $thread = new CustomerThread();
                $thread->id_contact = 0;
                $thread->id_customer = (int) $order->id_customer;
                $thread->id_shop = (int) $order->id_shop;
                $thread->id_order = (int) $order->id;
                $thread->id_lang = (int) $order->id_lang;
                $thread->email = $customer->email;
                $thread->status = 'open';
                $thread->token = Tools::passwdGen(12);
                $thread->add();
                $threadId = (int) $thread->id;
            }

            $message = new CustomerMessage();
            $message->id_customer_thread = $threadId;
            $message->id_employee = 0;
            $message->message = $note;
            $message->private = true;
            $message->add();
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Voucherly: could not add a note to the order: ' . $e->getMessage(), 3, null, 'Order', (int) $order->id, true);
        }
    }

    public function hookDisplayAdminOrderMainBottom(array $params)
    {
        if (empty($params['id_order'])) {
            return '';
        }

        $order = new Order((int) $params['id_order']);
        if (false === Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }

        $orderPayments = $order->getOrderPayments();
        if (empty($orderPayments)) {
            return '';
        }

        $voucherlyId = $orderPayments[0]->transaction_id;

        $voucherlyDashboardLink = $this->getDashboardPaymentLink($voucherlyId);
        $refundFormLink = $this->getRefundFormLink($voucherlyId, [
            'token' => Tools::getAdminTokenLite('AdminModules'),
        ]);

        $this->context->smarty->assign([
            'moduleName' => $this->name,
            'moduleDisplayName' => $this->displayName,
            'moduleLogoImageSrc' => $this->getPathUri() . 'logo.png',
            'voucherlyDashboardLink' => $voucherlyDashboardLink,
            'refundFormLink' => $refundFormLink,
            'invoiceTitle' => $this->l('Invoice requested'),
            'invoiceFields' => $this->getInvoiceFields((int) $order->id),
        ]);

        return $this->context->smarty->fetch('module:voucherly/views/templates/admin/displayAdminOrderMainBottom.tpl');
    }

    public function hookDisplayOrderDetail(array $params)
    {
        if (!isset($params['order']) || !$params['order'] instanceof Order || $params['order']->module !== $this->name) {
            return '';
        }

        $fields = $this->getInvoiceFields((int) $params['order']->id);
        if ([] === $fields) {
            return '';
        }

        $this->context->smarty->assign([
            'invoiceTitle' => $this->l('Invoice requested'),
            'invoiceFields' => $fields,
        ]);

        return $this->context->smarty->fetch('module:voucherly/views/templates/hook/displayOrderDetail.tpl');
    }

    /**
     * @return array<string, string> label => value, empty when no invoice was requested
     */
    private function getInvoiceFields(int $orderId): array
    {
        $invoice = VoucherlyOrderInvoice::get($orderId);
        if (null === $invoice) {
            return [];
        }

        $holder = '' !== $invoice['company'] ? $invoice['company'] : trim($invoice['first_name'] . ' ' . $invoice['last_name']);
        $street = trim($invoice['address1'] . ' ' . $invoice['address2']);
        $place = trim($invoice['postcode'] . ' ' . $invoice['city'] . ('' !== $invoice['province'] ? ' (' . $invoice['province'] . ')' : ''));
        $address = implode(', ', array_filter([$street, $place, $invoice['country']], static function (string $part): bool {
            return '' !== $part;
        }));

        return array_filter([
            $this->l('Invoice holder') => $holder,
            $this->l('Tax code') => $invoice['tax_code'],
            $this->l('VAT number') => $invoice['vat_number'],
            $this->l('SDI code') => $invoice['sdi'],
            $this->l('PEC') => $invoice['pec'],
            $this->l('Invoice address') => $address,
            $this->l('Invoice email') => $invoice['email'],
        ], static function (string $value): bool {
            return '' !== $value;
        });
    }

    private function getDashboardPaymentLink(string $paymentId): string
    {
        // The dashboard adds the signed-in merchant to the path, but not the environment, so a sandbox payment needs /test.
        $environment = Configuration::get('VOUCHERLY_SANDBOX') ? '/test' : '';

        return self::DASHBOARD_URL . $environment . '/pay/payment/details?id=' . rawurlencode($paymentId);
    }

    private function getConfigFormLink()
    {
        return $this->context->link->getAdminLink('AdminModules', false, [], [
            'configure' => $this->name,
        ]);
    }

    private function getRefundFormLink(string $paymentId, array $additionalQueryParameters = [])
    {
        return $this->context->link->getAdminLink('AdminModules', false, [], array_merge($additionalQueryParameters, [
            'configure' => $this->name,
            'p' => $paymentId,
            'form' => 'refund',
        ]));
    }
}
