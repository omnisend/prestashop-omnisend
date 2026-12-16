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

/**
 * Pulls the contacts Omnisend holds as unsubscribed and clears their newsletter consent in
 * PrestaShop, so that an opt-out made on the Omnisend side is not overwritten by the next contact
 * synchronization. Run through the module/promnisend/unsubscribed front controller.
 */
class PrOmnisendUnsubscribeSync
{
    /** @var int contacts requested per page */
    public const PAGE_SIZE = 250;

    /** @var int */
    public const MAX_RETRIES = 3;

    /** @var int seconds between retries */
    public const RETRY_DELAY = 3;

    /** @var int microseconds between pages, to stay friendly to the API */
    public const PAGE_DELAY = 200000;

    /** @var int[] */
    protected $shopIds;

    /** @var array<string, int> */
    protected $totals = [
        'contacts' => 0,
        'emails' => 0,
        'customers' => 0,
        'subscriptions' => 0,
    ];

    /**
     * @param int[] $shopIds
     */
    public function __construct(array $shopIds)
    {
        $this->shopIds = $shopIds;
    }

    /**
     * @return array<string, int>
     *
     * @throws PrestaShopException
     */
    public function run()
    {
        foreach ($this->shopIds as $idShop) {
            foreach ($this->getApiKeys($idShop) as $apiKey) {
                $this->syncAccount($idShop, $apiKey);
            }
        }

        return $this->totals;
    }

    /**
     * Every Omnisend account configured for one shop: one per language when the module runs in
     * multilanguage mode, a single one otherwise.
     *
     * @param int $idShop
     *
     * @return OmnisendKey[]
     *
     * @throws PrestaShopException
     */
    protected function getApiKeys($idShop)
    {
        if (PrOmnisend::isMultikey($idShop)) {
            return OmnisendKey::getApiKeys($idShop);
        }

        $apiKey = OmnisendKey::getApiKey(PrOmnisend::getDefaultLanguage($idShop), $idShop);

        return $apiKey ? [$apiKey] : [];
    }

    /**
     * @param int $idShop
     * @param OmnisendKey $apiKey
     *
     * @throws PrestaShopException
     */
    protected function syncAccount($idShop, OmnisendKey $apiKey)
    {
        $url = $this->getBaseUrl($idShop) . 'contacts?status=unsubscribed&limit=' . (int) self::PAGE_SIZE;
        $seen = [];

        while ($url) {
            $page = $this->fetch($url, $apiKey->key);
            $contacts = isset($page['contacts']) && is_array($page['contacts']) ? $page['contacts'] : [];

            foreach ($contacts as $contact) {
                ++$this->totals['contacts'];
                $email = $this->extractEmail($contact);

                if (null === $email || isset($seen[Tools::strtolower($email)])) {
                    continue;
                }

                $seen[Tools::strtolower($email)] = true;
                ++$this->totals['emails'];
                $this->unsubscribe($email, $idShop);
            }

            $url = $this->getNextPageUrl($page);
            usleep(self::PAGE_DELAY);
        }
    }

    /**
     * The API URL of one shop, as configured in the module.
     *
     * @param int $idShop
     *
     * @return string
     */
    protected function getBaseUrl($idShop)
    {
        $url = (string) Configuration::get(PrOmnisend::CONF_API_URL, null, null, (int) $idShop);

        return '' === $url ? 'https://api.omnisend.com/v3/' : rtrim($url, '/') . '/';
    }

    /**
     * @param array $page
     *
     * @return string|null
     */
    protected function getNextPageUrl(array $page)
    {
        $next = isset($page['paging']['next']) ? $page['paging']['next'] : null;

        return is_string($next) && 0 === stripos($next, 'https://') ? $next : null;
    }

    /**
     * @param string $url
     * @param string $apiKey
     *
     * @return array the decoded page
     *
     * @throws RuntimeException when the page could not be read
     */
    protected function fetch($url, $apiKey)
    {
        $attempt = 0;
        $status = 0;
        $errno = 0;

        while ($attempt < self::MAX_RETRIES) {
            ++$attempt;

            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => [
                    'accept: application/json',
                    'X-API-KEY: ' . $apiKey,
                ],
            ]);
            $body = curl_exec($curl);
            $errno = curl_errno($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);

            if (0 === $errno && $status >= 200 && $status < 300 && false !== $body) {
                $page = json_decode($body, true);

                if (is_array($page)) {
                    return $page;
                }
            }

            if ($attempt < self::MAX_RETRIES) {
                sleep(self::RETRY_DELAY);
            }
        }

        // The URL is not part of the message: it carries the paging cursor, and the key never is.
        throw new RuntimeException(sprintf('Reading the unsubscribed contacts failed after %d attempts (HTTP %d, cURL %d).', self::MAX_RETRIES, $status, $errno));
    }

    /**
     * Omnisend carries the address either at the top level, under the e-mail channel or among the
     * identifiers, depending on how the contact was created.
     *
     * @param array $contact
     *
     * @return string|null
     */
    protected function extractEmail(array $contact)
    {
        $candidates = [];

        if (isset($contact['email'])) {
            $candidates[] = $contact['email'];
        }

        if (isset($contact['channels']['email']['address'])) {
            $candidates[] = $contact['channels']['email']['address'];
        }

        if (isset($contact['identifiers']) && is_array($contact['identifiers'])) {
            foreach ($contact['identifiers'] as $identifier) {
                if (isset($identifier['type'], $identifier['id']) && 'email' === $identifier['type']) {
                    $candidates[] = $identifier['id'];
                }
            }
        }

        foreach ($candidates as $candidate) {
            if (Validate::isEmail($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Clear the consent of one address, in one shop only: an account belongs to a single shop, and
     * the same address can be subscribed in another one.
     *
     * @param string $email
     * @param int $idShop
     */
    protected function unsubscribe($email, $idShop)
    {
        $db = Db::getInstance();
        $where = "email = '" . pSQL($email) . "' AND id_shop = " . (int) $idShop;

        if ($db->update('customer', ['newsletter' => 0], $where)) {
            $this->totals['customers'] += (int) $db->Affected_Rows();
        }

        if (!$this->hasNewsletterTable()) {
            return;
        }

        if ($db->update('emailsubscription', ['active' => 0], $where)) {
            $this->totals['subscriptions'] += (int) $db->Affected_Rows();
        }
    }

    /**
     * @return bool whether the newsletter module's table is installed
     */
    protected function hasNewsletterTable()
    {
        static $exists = null;

        if (null === $exists) {
            $exists = (bool) Db::getInstance()->executeS(
                "SHOW TABLES LIKE '" . pSQL(_DB_PREFIX_ . 'emailsubscription') . "'"
            );
        }

        return $exists;
    }
}
