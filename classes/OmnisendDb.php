<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 *
 * @author    PrestaRock
 * @copyright 2008-2026 PrestaRock
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/OmnisendKey.php';

class OmnisendDb
{
    /**
     * The cache prefix for API key storage.
     */
    public const API_CACHE_KEY_PREFIX = 'PR-OMNISEND-KEY-';

    /**
     * The table for API key storage.
     */
    public const KEY_TABLE = 'pr_omnisend_key';

    /**
     * The table for synchronization status.
     */
    public const SYNC_STATUS_TABLE = 'pr_omnisend_sync';

    /**
     * @var bool|null whether the sync table has payload_hash yet (added by upgrade 2.3.8)
     */
    protected static $hasPayloadHash;

    /**
     * Get the API key from database, given a language and a shop.
     *
     * @param $idLang integer The language ID
     * @param $idShop integer The shop ID
     *
     * @return array|false api key string or false, if not set
     */
    public static function getApiKey($idLang, $idShop)
    {
        $idLang = (int) $idLang;
        $idShop = (int) $idShop;

        if (!$idLang || $idLang < 0) {
            throw new InvalidArgumentException('$idLang has to be a positive integer.');
        }

        if (!$idShop || $idShop < 0) {
            throw new InvalidArgumentException('$idShop has to be a positive integer.');
        }

        $cacheKey = self::API_CACHE_KEY_PREFIX . "$idLang-$idShop";
        if (!Cache::isStored($cacheKey)) {
            $result = Db::getInstance()->getRow((new DbQuery())
                ->from(self::KEY_TABLE)
                ->select('*')
                ->where('id_shop=' . $idShop)
                ->where('id_lang=' . $idLang));

            Cache::store($cacheKey, $result);

            return $result;
        }

        return Cache::retrieve($cacheKey);
    }

    /**
     * Get the API keys from database, given a shop.
     *
     * @param $idShop integer The shop ID
     *
     * @return array|false api key string or false, if not set
     *
     * @throws PrestaShopDatabaseException
     */
    public static function getApiKeys($idShop)
    {
        $idShop = (int) $idShop;

        if (!$idShop || $idShop < 0) {
            throw new InvalidArgumentException('$idShop has to be a positive integer.');
        }

        return Db::getInstance()->executeS((new DbQuery())
            ->from(self::KEY_TABLE)
            ->select('*')
            ->where('id_shop=' . $idShop));
    }

    /**
     * Get the API key from database, given a language and a shop.
     *
     * @param $idLang integer The language ID
     * @param $idShop integer The shop ID
     * @param $apiKey string The API key to save
     * @param $statusCode integer The status code for the API key
     *
     * @return bool true if successfully added/updated, false otherwise
     *
     * @throws PrestaShopDatabaseException
     */
    public static function setApiKey($idLang, $idShop, $apiKey, $statusCode)
    {
        $idLang = (int) $idLang;
        $idShop = (int) $idShop;
        $statusCode = (int) $statusCode;

        if (!$idLang || $idLang < 0) {
            throw new InvalidArgumentException('$idLang has to be a positive integer.');
        }

        if (!$idShop || $idShop < 0) {
            throw new InvalidArgumentException('$idShop has to be a positive integer.');
        }

        if (!is_string($apiKey)) {
            throw new InvalidArgumentException('$apiKey has to be a string.');
        }
        // Db::update()/insert() do not escape values
        $apiKey = pSQL($apiKey);

        $query = (new DbQuery())
            ->select('api_key')
            ->from(self::KEY_TABLE)
            ->where('id_shop=' . (int) $idShop . ' AND id_lang=' . (int) $idLang);

        if (Db::getInstance()->getRow($query)) {
            // Update row if it exists
            return Db::getInstance()->update(self::KEY_TABLE, [
                'api_key' => $apiKey,
                'status_code' => $statusCode,
            ], 'id_shop=' . (int) $idShop . ' AND id_lang=' . (int) $idLang);
        }

        // Insert the row if it doesn't exist.
        return Db::getInstance()->insert(self::KEY_TABLE, [
            'id_lang' => $idLang,
            'id_shop' => $idShop,
            'api_key' => $apiKey,
            'status_code' => $statusCode,
        ]);
    }

    /**
     * Get synchronized entities.
     *
     * @param $entityType string The entry type
     * @param $idLang integer The target language ID
     * @param $idShop null|integer The target shop ID
     *
     * @return array<string, string> the result as an associative array mapping an identifier to sync status
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public static function getSyncedEntries($entityType, $idLang = null, $idShop = null, $count = false)
    {
        $idShop = $idShop ?: Context::getContext()->shop->id;

        $query = (new DbQuery())
            ->select('`identifier`, `value`')
            ->from(self::SYNC_STATUS_TABLE)
            ->where('type="' . pSQL($entityType) . '"')
            ->where('id_shop=' . (int) $idShop);

        if ($idLang) {
            $query->where('id_lang=' . (int) $idLang);
        }

        $syncData = Db::getInstance()->executeS($query->build());

        if ($count) {
            return count($syncData);
        }

        $syncDataArray = [];
        foreach ($syncData as $syncUnit) {
            $syncDataArray[$syncUnit['identifier']] = $syncUnit['value'];
        }

        return $syncDataArray;
    }

    public static function getSyncedEntriesByIdentifiers($entityType, $identifiers, $idLang = null, $idShop = null)
    {
        $idShop = $idShop ?: Context::getContext()->shop->id;

        if (0 == count($identifiers)) {
            return [];
        }

        $identifierQuery = implode(',', array_map(function ($item) {
            return '"' . pSQL($item) . '"';
        }, $identifiers));

        $query = (new DbQuery())
            // payload_hash only exists once upgrade 2.3.8 ran; * keeps the other syncs working before
            ->select('*')
            ->from(self::SYNC_STATUS_TABLE)
            ->where('type="' . pSQL($entityType) . '"')
            ->where('id_shop=' . (int) $idShop)
            ->where("identifier in ($identifierQuery)");

        if ($idLang) {
            $query->where('id_lang=' . (int) $idLang);
        }

        return Db::getInstance()->executeS($query);
    }

    /**
     * Has the entity been sent to Omnisend successfully at least once, in any language?
     *
     * @param string $entityType one of the OmnisendSyncEntity constants
     * @param int|string $identifier the entity identifier
     * @param int|null $idShop defaults to the current shop
     *
     * @return bool
     */
    public static function isSynced($entityType, $identifier, $idShop = null)
    {
        foreach (self::getSyncedEntriesByIdentifiers($entityType, [$identifier], null, $idShop) as $row) {
            if ('error' !== $row['value']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Persist entity synchronization.
     *
     * @param $entityType String The entity type, expected to be one of the constants from OmnisendSyncEntity
     * @param $identifier int|string The entity identifier
     * @param $success boolean Was the entity syncronized successfully
     * @param $idLang int The language ID this entity belongs to
     * @param int|bool $idShop int|bool The target shop ID. Defaults to the current context.
     * @param string[]|null $hashes identifier => hash of the payload sent; null leaves the stored hashes alone
     *
     * @throws PrestaShopDatabaseException
     */
    public static function persistSync($entityType, $identifier, $success, $idLang, $idShop = false, $hashes = null)
    {
        if (!is_array($identifier)) {
            $identifier = [$identifier];
        }
        $idShop = $idShop ?: Context::getContext()->shop->id;
        $withHash = is_array($hashes) && self::hasPayloadHash();

        $sql = 'INSERT INTO ' . _DB_PREFIX_ .
            self::SYNC_STATUS_TABLE . ' (id_shop, id_lang, identifier, `type`, `value`, send_date' .
            ($withHash ? ', payload_hash' : '') . ') VALUES ';
        $status = $success ? pSQL(date('Y-m-d H:i:s')) : 'error';
        foreach ($identifier as $element) {
            $sql .=
                "('" .
                (int) $idShop . "', '" .
                (int) $idLang . "', '" .
                pSQL($element) . "', '" .
                pSQL($entityType) . "', '" .
                $status . "', '" .
                pSQL(date('Y-m-d H:i:s')) . "'" .
                ($withHash ? ', ' . (isset($hashes[$element]) ? "'" . pSQL($hashes[$element]) . "'" : 'NULL') : '') .
                '),';
        }
        $sql = rtrim($sql, ',');
        $sql .= ' ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `send_date` = VALUES(`send_date`)' .
            ($withHash ? ', `payload_hash` = VALUES(`payload_hash`)' : '');

        $result = Db::getInstance()->execute($sql);

        return $result;
    }

    /**
     * Has the upgrade to 2.3.8 added payload_hash to the sync table yet?
     *
     * Files deployed at 2.3.8 run before the upgrade does - PrestaShop runs module upgrades from the
     * back office only - and an INSERT naming the missing column fails as a whole: nothing would be
     * recorded, and in debug mode saving a product would throw.
     *
     * @return bool
     */
    public static function hasPayloadHash()
    {
        if (null === self::$hasPayloadHash) {
            self::$hasPayloadHash = (bool) Db::getInstance()->executeS(
                'SHOW COLUMNS FROM `' . _DB_PREFIX_ . self::SYNC_STATUS_TABLE . '` LIKE "payload_hash"'
            );
        }

        return self::$hasPayloadHash;
    }

    /**
     * Delete the synchronization entry.
     *
     * @param $entity String The entity type
     * @param $id int The entity identifier
     * @param $idLang int The language ID this entity belongs to
     * @param int|bool $idShop int|bool The target shop ID. Defaults to the current context.
     */
    public static function deleteSync($entity, $id, $idLang, $idShop = false)
    {
        $idShop = $idShop ?: Context::getContext()->shop->id;
        $where = '`type`="' . pSQL($entity) .
            '" AND `identifier`="' . pSQL($id) .
            '" AND `id_lang`=' . (int) $idLang .
            ' AND `id_shop`=' . (int) $idShop;
        Db::getInstance()->delete(self::SYNC_STATUS_TABLE, $where);
    }
}
