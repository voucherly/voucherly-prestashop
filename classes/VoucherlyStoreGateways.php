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
 * The payment gateways of each store and the configuration they belong to, per environment, kept for a short time.
 */
class VoucherlyStoreGateways
{
    private const TABLE = 'voucherly_store_gateways';

    public static function getCreateTableQuery(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . pSQL(_DB_PREFIX_ . self::TABLE) . '` (
            `store_key` varchar(32) NOT NULL,
            `ambient` varchar(1) NOT NULL,
            `configuration_id` varchar(64) NOT NULL DEFAULT \'\',
            `gateways` mediumtext NOT NULL,
            `date_exp` int(10) unsigned NOT NULL,
            PRIMARY KEY (`store_key`, `ambient`)
        ) ENGINE=' . pSQL(_MYSQL_ENGINE_) . ' DEFAULT CHARSET=utf8;';
    }

    /**
     * @return array{configurationId: ?string, gateways: string}|null null when missing or expired
     */
    public static function get(string $storeKey): ?array
    {
        $row = Db::getInstance()->getRow('
            SELECT configuration_id, gateways FROM `' . _DB_PREFIX_ . self::TABLE . '`
            WHERE store_key = \'' . pSQL($storeKey) . '\' AND ambient = \'' . pSQL(self::getAmbient()) . '\' AND date_exp > ' . time(), false);

        if (!is_array($row)) {
            return null;
        }

        return [
            'configurationId' => '' === (string) $row['configuration_id'] ? null : (string) $row['configuration_id'],
            'gateways' => (string) $row['gateways'],
        ];
    }

    public static function save(string $storeKey, ?string $configurationId, string $gateways, int $ttlSeconds)
    {
        Db::getInstance()->insert(self::TABLE, [
            'store_key' => pSQL($storeKey),
            'ambient' => pSQL(self::getAmbient()),
            'configuration_id' => pSQL((string) $configurationId),
            'gateways' => pSQL($gateways, true),
            'date_exp' => time() + $ttlSeconds,
        ], false, false, Db::REPLACE);
    }

    public static function clear()
    {
        Db::getInstance()->delete(self::TABLE);
    }

    private static function getAmbient(): string
    {
        return Configuration::get('VOUCHERLY_SANDBOX') ? 't' : 'p';
    }
}
