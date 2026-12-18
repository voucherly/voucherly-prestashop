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
 * The invoice data of an order whose customer asked Voucherly for an invoice, as the Payment carried them when it was paid.
 * The customer can edit or delete the invoice address afterwards, so the order keeps what Voucherly invoiced.
 */
class VoucherlyOrderInvoice
{
    private const TABLE = 'voucherly_order_invoice';

    private const COLUMNS = ['first_name', 'last_name', 'company', 'email', 'tax_code', 'vat_number', 'sdi', 'pec', 'address1', 'address2', 'postcode', 'city', 'province', 'country'];

    public static function getCreateTableQuery(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . pSQL(_DB_PREFIX_ . self::TABLE) . '` (
            `id_order` int(10) unsigned NOT NULL,
            `first_name` varchar(100) NOT NULL DEFAULT \'\',
            `last_name` varchar(100) NOT NULL DEFAULT \'\',
            `company` varchar(200) NOT NULL DEFAULT \'\',
            `email` varchar(256) NOT NULL DEFAULT \'\',
            `tax_code` varchar(16) NOT NULL DEFAULT \'\',
            `vat_number` varchar(28) NOT NULL DEFAULT \'\',
            `sdi` varchar(7) NOT NULL DEFAULT \'\',
            `pec` varchar(256) NOT NULL DEFAULT \'\',
            `address1` varchar(200) NOT NULL DEFAULT \'\',
            `address2` varchar(200) NOT NULL DEFAULT \'\',
            `postcode` varchar(20) NOT NULL DEFAULT \'\',
            `city` varchar(100) NOT NULL DEFAULT \'\',
            `province` varchar(50) NOT NULL DEFAULT \'\',
            `country` varchar(2) NOT NULL DEFAULT \'\',
            `date_add` datetime NOT NULL,
            PRIMARY KEY (`id_order`)
        ) ENGINE=' . pSQL(_MYSQL_ENGINE_) . ' DEFAULT CHARSET=utf8mb4;';
    }

    public static function save(int $orderId, VoucherlyApi\Model\Payment $payment)
    {
        $billing = $payment->billingDetails;
        if (null === $billing || null === $payment->invoice || true !== $payment->invoice->requested) {
            return;
        }

        $address = $billing->address;
        $values = [
            'first_name' => $billing->firstName,
            'last_name' => $billing->lastName,
            'company' => $billing->company,
            'email' => $billing->email,
            'tax_code' => $billing->taxCode,
            'vat_number' => $billing->vatNumber,
            'sdi' => $billing->sdi,
            'pec' => $billing->pec,
            'address1' => null !== $address ? $address->line1 : null,
            'address2' => null !== $address ? $address->line2 : null,
            'postcode' => null !== $address ? $address->postalCode : null,
            'city' => null !== $address ? $address->city : null,
            'province' => null !== $address ? $address->province : null,
            'country' => null !== $address ? $address->country : null,
        ];

        $row = ['id_order' => (int) $orderId, 'date_add' => date('Y-m-d H:i:s')];
        foreach ($values as $column => $value) {
            $row[$column] = pSQL((string) $value);
        }

        Db::getInstance()->insert(self::TABLE, $row, false, false, Db::REPLACE);
    }

    /**
     * @return array<string, string>|null the columns of the table, null when no invoice was requested
     */
    public static function get(int $orderId): ?array
    {
        $row = Db::getInstance()->getRow('
            SELECT `' . implode('`, `', self::COLUMNS) . '` FROM `' . _DB_PREFIX_ . self::TABLE . '`
            WHERE id_order = ' . (int) $orderId, false);

        if (!is_array($row)) {
            return null;
        }

        return array_map('strval', $row);
    }
}
