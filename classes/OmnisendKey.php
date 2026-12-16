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

class OmnisendKey
{
    /**
     * @var int the key language ID for this key
     */
    public $idLang;

    /**
     * @var int the shop ID for this key
     */
    public $idShop;

    /**
     * @var string the Omnisend API key
     */
    public $key;

    /**
     * @var OmnisendKeyStatus the key status
     */
    public $status;

    /**
     * OmnisendKey constructor.
     *
     * @param $idLang integer The language ID
     * @param $idShop integer The shop ID
     * @param $key string The Omnisend API key
     * @param $status OmnisendKeyStatus The key status
     */
    public function __construct($idLang, $idShop, $key, $status)
    {
        $this->idLang = $idLang;
        $this->idShop = $idShop;
        $this->key = $key;
        $this->status = $status;
    }

    /**
     * @param bool $idLang the target language ID
     * @param int|bool $idShop the target shop ID
     *
     * @return string|false the account ID string if it is configured, false otherwise
     */
    public static function getAccountId($idLang = false, $idShop = false)
    {
        $idLang = $idLang ?: Context::getContext()->language->id;
        $idShop = $idShop ?: Context::getContext()->shop->id;
        $apiKey = OmnisendKey::getAPIKey($idLang, $idShop);

        return $apiKey ? self::accountIdOf($apiKey->key) : false;
    }

    /**
     * The account ID an API key belongs to: the key's first part.
     *
     * Without a separator there is no account ID to expose - returning the whole key here would
     * print it into the shop front-office.
     *
     * @param string $key the API key
     *
     * @return string|false
     */
    public static function accountIdOf($key)
    {
        if (false === strpos((string) $key, '-')) {
            return false;
        }

        return explode('-', (string) $key)[0];
    }

    /**
     * @param int|null $idLang the target language ID
     * @param int|null $idShop the target shop ID
     *
     * @return OmnisendKey|false the API key if it is configured, false otherwise
     */
    public static function getApiKey($idLang = null, $idShop = null)
    {
        $idShop = (int) ($idShop ? $idShop : Context::getContext()->shop->id);
        $idLang = (int) ($idLang ? $idLang : Context::getContext()->language->id);

        if (!PrOmnisend::isMultikey($idShop)) {
            $idLang = PrOmnisend::getDefaultLanguage($idShop);
        }

        if (!$idLang || !$idShop) {
            return false;
        }

        if ($result = OmnisendDb::getApiKey($idLang, $idShop)) {
            return new OmnisendKey(
                (int) $result['id_lang'],
                (int) $result['id_shop'],
                $result['api_key'],
                new OmnisendKeyStatus((int) $result['status_code'])
            );
        }

        return false;
    }

    /**
     * Get API keys for all languages.
     *
     * @param int|null $idShop the target shop ID
     *
     * @return OmnisendKey[]|false the API keys if it is configured, false otherwise
     *
     * @throws PrestaShopDatabaseException
     */
    public static function getApiKeys($idShop = null)
    {
        $idShop = (int) ($idShop ? $idShop : Context::getContext()->shop->id);
        $result = [];

        if (!$idShop) {
            return $result;
        }

        if ($results = OmnisendDb::getApiKeys($idShop)) {
            foreach ($results as $row) {
                $result[(int) $row['id_lang']] = new OmnisendKey(
                    (int) $row['id_lang'],
                    (int) $row['id_shop'],
                    $row['api_key'],
                    new OmnisendKeyStatus((int) $row['status_code'])
                );
            }
        }

        return $result;
    }

    public function setStatus($status)
    {
        $this->status = $status;
        $this->save();
    }

    public function save()
    {
        return OmnisendDb::setApiKey($this->idLang, $this->idShop, $this->key, $this->status->getStatusCode());
    }
}
