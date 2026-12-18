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
 * @param Voucherly $module
 */
function upgrade_module_2_3_0($module)
{
    // Every key added after 2.1.0 gets the default install() gives it, because a missing key reads as false.
    // Shops that update keep the hosted checkout; only a new install starts with Voucherly components.
    return Configuration::updateValue('VOUCHERLY_CHECKOUT_MODE', Voucherly::CHECKOUT_HOSTED)
        && Configuration::updateValue('VOUCHERLY_LIVE_PK', '')
        && Configuration::updateValue('VOUCHERLY_SAND_PK', '')
        && Configuration::updateValue('VOUCHERLY_GATEWAYS_CONFIGURATION', '')
        && Configuration::updateValue('VOUCHERLY_CONFIRM_PAYMENT', '')
        && $module->registerHook('actionOrderStatusPostUpdate')
        && $module->registerHook('displayOrderDetail')
        && Db::getInstance()->execute(VoucherlyCartPayment::getCreateTableQuery())
        && Db::getInstance()->execute(VoucherlyStoreGateways::getCreateTableQuery())
        && Db::getInstance()->execute(VoucherlyOrderInvoice::getCreateTableQuery())
        && Db::getInstance()->execute(VoucherlyInvoiceFields::getCreateTableQuery())
        && $module->registerInvoiceHooks()
        && $module->registerComponentHooks();
}
