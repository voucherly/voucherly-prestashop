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
 * The Voucherly Payment of a cart paid with the component, per environment, with what it was built from.
 */
class VoucherlyCartPayment
{
    private const TABLE = 'voucherly_cart_payment';

    public static function getCreateTableQuery(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . pSQL(_DB_PREFIX_ . self::TABLE) . '` (
            `id_cart` int(10) unsigned NOT NULL,
            `ambient` varchar(1) NOT NULL,
            `id_payment` varchar(64) NOT NULL,
            `id_customer` int(10) unsigned NOT NULL DEFAULT 0,
            `hash` varchar(32) NOT NULL,
            `amount` int(11) NOT NULL,
            `store_key` text,
            `company_key` text,
            `configuration_key` varchar(64) NOT NULL DEFAULT \'\',
            `details_key` varchar(32) NOT NULL DEFAULT \'\',
            `date_upd` datetime NOT NULL,
            PRIMARY KEY (`id_cart`, `ambient`)
        ) ENGINE=' . pSQL(_MYSQL_ENGINE_) . ' DEFAULT CHARSET=utf8;';
    }

    /**
     * @return array{id_payment: string, id_customer: int, hash: string, amount: int, store_key: string, company_key: string, configuration_key: string, details_key: string}|null
     */
    public static function get(int $cartId): ?array
    {
        $row = Db::getInstance()->getRow('
            SELECT id_payment, id_customer, hash, amount, store_key, company_key, configuration_key, details_key FROM `' . _DB_PREFIX_ . self::TABLE . '`
            WHERE id_cart = ' . (int) $cartId . ' AND ambient = \'' . pSQL(self::getAmbient()) . '\'', false);

        if (!is_array($row) || empty($row['id_payment'])) {
            return null;
        }

        return [
            'id_payment' => (string) $row['id_payment'],
            'id_customer' => (int) $row['id_customer'],
            'hash' => (string) $row['hash'],
            'amount' => (int) $row['amount'],
            'store_key' => (string) $row['store_key'],
            'company_key' => (string) $row['company_key'],
            'configuration_key' => (string) $row['configuration_key'],
            'details_key' => (string) $row['details_key'],
        ];
    }

    public static function save(int $cartId, string $paymentId, int $customerId, string $hash, int $amount, string $storeKey, string $companyKey, string $configurationKey, string $detailsKey)
    {
        Db::getInstance()->insert(self::TABLE, [
            'id_cart' => (int) $cartId,
            'ambient' => pSQL(self::getAmbient()),
            'id_payment' => pSQL($paymentId),
            'id_customer' => (int) $customerId,
            'hash' => pSQL($hash),
            'amount' => (int) $amount,
            'store_key' => pSQL($storeKey),
            'company_key' => pSQL($companyKey),
            'configuration_key' => pSQL($configurationKey),
            'details_key' => pSQL($detailsKey),
            'date_upd' => date('Y-m-d H:i:s'),
        ], false, false, Db::REPLACE);
    }

    public static function delete(int $cartId)
    {
        Db::getInstance()->delete(self::TABLE, 'id_cart = ' . (int) $cartId . ' AND ambient = \'' . pSQL(self::getAmbient()) . '\'');
    }

    public static function lock(int $cartId, int $timeoutSeconds = 10): bool
    {
        try {
            $acquired = Db::getInstance()->getValue('SELECT GET_LOCK(\'' . pSQL(self::getLockName($cartId)) . '\', ' . (int) $timeoutSeconds . ')', false);
        } catch (Exception $ex) {
            $acquired = null;
        }

        // Only a timeout means another request holds the lock; databases without GET_LOCK keep working unlocked instead of rejecting every request.
        return '0' !== (string) $acquired;
    }

    public static function unlock(int $cartId)
    {
        try {
            Db::getInstance()->getValue('SELECT RELEASE_LOCK(\'' . pSQL(self::getLockName($cartId)) . '\')', false);
        } catch (Exception $ex) {
            // The lock also ends with the database connection.
        }
    }

    private static function getLockName(int $cartId): string
    {
        // MySQL named locks are shared by every database on the server and limited to 64 characters.
        return 'voucherly_cart_' . md5(_DB_NAME_ . _DB_PREFIX_ . $cartId);
    }

    private static function getAmbient(): string
    {
        return Configuration::get('VOUCHERLY_SANDBOX') ? 't' : 'p';
    }
}
