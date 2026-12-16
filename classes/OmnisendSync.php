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

require_once dirname(__FILE__) . '/OmnisendTools.php';
require_once dirname(__FILE__) . '/OmnisendSyncEntity.php';

class OmnisendSync
{
    /**
     * Configuration property for the synchronization page cursor.
     */
    public const CONF_SYNC_PAGE = 'PR_OMNISEND_SYNC_PAGE';

    /**
     * Seconds a sync step waits for Omnisend to work off one batch before it reads the report.
     *
     * Omnisend takes about 30 s for a batch of 1000 products, so a chunk of 250 finishes well
     * within this. Items still unprocessed when the wait runs out are left unmarked and go out
     * again with the next sync.
     */
    public const BATCH_WAIT = 40;

    /**
     * Seconds between two batch status reads.
     */
    public const BATCH_POLL_INTERVAL = 2;

    /**
     * Configuration key: the last product the cron's catalog check got to, per shop.
     */
    public const CONF_RECONCILE_CURSOR = 'PR_OMNISEND_RECONCILE_CURSOR';

    /**
     * Products the cron's catalog check reads at a time.
     */
    public const RECONCILE_PAGE = 100;

    /**
     * @var OmnisendTools
     */
    protected $omnisendApi;

    /**
     * @var PrOmnisend
     */
    protected $omnisendModule;

    /**
     * @var int entities per sync step. A step now waits for its batches to finish, so it is kept
     *          small enough to end well inside a proxy timeout (Cloudflare closes after 100 s)
     */
    protected $chunkSize = 250;

    /**
     * @var int the shop this synchronization run belongs to
     */
    protected $idShop;

    public function __construct($idShop = null)
    {
        $this->omnisendApi = new OmnisendTools();
        $this->idShop = (int) $idShop;
    }

    /**
     * @return int the shop this synchronization run belongs to
     */
    public function getIdShop()
    {
        if (!$this->idShop) {
            $context = Context::getContext();
            $this->idShop = isset($context->shop)
                ? (int) $context->shop->id
                : (int) Configuration::get('PS_SHOP_DEFAULT');
        }

        return $this->idShop;
    }

    public function startSync()
    {
        $this->setPage(0);
    }

    public function setPage($page)
    {
        return Configuration::updateValue(self::CONF_SYNC_PAGE, (int) $page, false, null, $this->getIdShop());
    }

    /**
     * @return array
     *
     * @throws PrestaShopDatabaseException
     */
    public function syncCategories()
    {
        $chunkSize = 10;
        $entity = OmnisendSyncEntity::CATEGORY;

        // Effective languages
        $idShop = $this->getIdShop();
        $languages = PrOmnisend::isMultikey($idShop)
            ? $this->omnisendApi->getActiveLanguageIds($idShop)
            : [PrOmnisend::getDefaultLanguage($idShop)];

        // Entities
        $offsetStart = $this->getPage() * $chunkSize;
        $offsetEnd = $offsetStart + $chunkSize;
        $categories = $this->getCategories($languages, $offsetStart, $chunkSize);

        // Check if done
        if (0 == count($categories)) {
            $this->setPage(0);

            return [
                'done' => true,
            ];
        }
        $this->incrementPage();

        // Collect entity identifiers
        $identifiers = array_map(function ($category) {
            return $category['id_category'];
        }, $categories);

        // Collect entity sync status
        $syncCategories = OmnisendDb::getSyncedEntriesByIdentifiers($entity, $identifiers);
        $syncCategoriesArray = [];

        // Organize entities by language
        foreach ($syncCategories as $syncCategory) {
            $syncCategoriesArray[$syncCategory['id_lang']][$syncCategory['identifier']] = $syncCategory;
        }

        // Synchronize entities
        foreach ($categories as $category) {
            $identifier = $category['id_category'];
            $language = $category['id_lang'];
            $apiKey = OmnisendKey::getApiKey($language, $this->getIdShop());
            $require_update = false;

            // Skip if already synchronized, wrong language or no API key provided
            if (isset($syncCategoriesArray[$language][$identifier])) {
                // check if it is synced after last update
                if (self::isSyncedSince($syncCategoriesArray[$language][$identifier], $category['date_upd'])) {
                    continue;
                }
                $require_update = true;
            }

            if (!$apiKey) {
                continue;
            }

            // Collect data and synchronize it
            $object = new Category($identifier, $language);
            $data = json_encode($this->omnisendApi->formatCategoryArray($object));
            if ($require_update) {
                $api_response = $this->omnisendApi->callApi(
                    $apiKey->key,
                    'PUT',
                    $entity . '/' . $object->id,
                    $data
                );
                $result = json_decode($api_response);
            } else {
                $result = json_decode($this->omnisendApi->callApi($apiKey->key, 'POST', $entity, $data));
                $response_error = sprintf(
                    'Category with categoryID %s exists. Use PUT method to overwrite it.',
                    $object->id
                );
                if (!empty($result->isError)
                    && OmnisendTools::responseError($result) === $response_error) {
                    $api_response = $this->omnisendApi->callApi(
                        $apiKey->key,
                        'PUT',
                        $entity . '/' . $object->id,
                        $data
                    );
                    $result = json_decode($api_response);
                }
            }
            OmnisendDb::persistSync($entity, $identifier, !$result->isError, $language);
        }

        // Results
        $total = $this->getCategoryCount($languages);

        return [
            'total' => $total,
            'totalSynced' => $offsetEnd,
            'done' => false,
        ];
    }

    public function getPage()
    {
        return (int) (Configuration::get(self::CONF_SYNC_PAGE, null, null, $this->getIdShop()) ?: 0);
    }

    // ------------------

    /**
     * @return array|false|mysqli_result|PDOStatement|resource|null
     *
     * @throws PrestaShopDatabaseException
     */
    public function getCategories($languages, $offset, $size)
    {
        $id_shop = Context::getContext()->shop->id;
        $sql = (new DbQuery())
            ->select('*')
            ->from('category', 'c')
            ->leftJoin('category_lang', 'cl', 'c.id_category = cl.id_category')
            ->innerJoin('category_shop', 'cs', 'c.id_category=cs.id_category')
            ->where('id_lang IN (' . implode(',', $languages) . ')')
            ->where('cs.id_shop = ' . (int) $id_shop)
            ->where('cs.id_shop = ' . (int) $id_shop)
            ->where('active = 1')
            ->limit($size, $offset);

        return Db::getInstance()->executeS($sql);
    }

    public function incrementPage()
    {
        $this->setPage((int) $this->getPage() + 1);
    }

    /**
     * @return false|string|null
     */
    public function getCategoryCount($languages)
    {
        $id_shop = Context::getContext()->shop->id;
        $sql = (new DbQuery())
            ->select('COUNT(*)')
            ->from('category', 'c')
            ->leftJoin('category_lang', 'cl', 'c.id_category=cl.id_category')
            ->innerJoin('category_shop', 'cs', 'c.id_category=cs.id_category')
            ->where('id_lang IN (' . implode(',', $languages) . ')')
            ->where('cs.id_shop = ' . (int) $id_shop)
            ->where('cs.id_shop = ' . (int) $id_shop)
            ->where('active = 1');

        return Db::getInstance()->getValue($sql);
    }

    // ------------------

    /**
     * @return array
     *
     * @throws PrestaShopDatabaseException
     */
    public function syncContacts()
    {
        $entity = OmnisendSyncEntity::CONTACT;

        // Entities
        $offsetStart = $this->getPage() * $this->chunkSize;
        $offsetEnd = $offsetStart + $this->chunkSize;
        $contacts = $this->getContacts($offsetStart, $this->chunkSize);

        // Check if done
        if (0 == count($contacts)) {
            $this->setPage(0);

            return [
                'done' => true,
            ];
        }
        $this->incrementPage();

        // Collect entity identifiers
        $identifiers = array_map(function ($category) {
            return $category['id_customer'];
        }, $contacts);

        // Collect entity sync status
        $syncContacts = OmnisendDb::getSyncedEntriesByIdentifiers($entity, $identifiers);
        $syncContactsArray = [];

        // Organize entities
        foreach ($syncContacts as $syncContact) {
            $syncContactsArray[$syncContact['identifier']] = $syncContact;
        }

        $dontSyncNonSubscribed = PrOmnisend::shouldCustomerSyncByDefault($this->getIdShop());

        $dataByKey = [];
        foreach ($contacts as $contact) {
            $identifier = $contact['id_customer'];
            // Skip if already synchronized
            if (isset($syncContactsArray[$identifier])) {
                // check if it is synced after last update
                if (self::isSyncedSince($syncContactsArray[$identifier], $contact['date_upd'])) {
                    continue;
                }
            }

            $contact = new Customer($contact['id_customer']);
            if (!Validate::isLoadedObject($contact)) {
                continue;
            }

            $apiKey = OmnisendKey::getApiKey($contact->id_lang, $contact->id_shop);

            if (!$apiKey) {
                continue;
            }

            // Collect data to synchronize it
            if (!isset($dataByKey[$apiKey->key])) {
                $dataByKey[$apiKey->key]['endpoint'] = 'contacts';
                $dataByKey[$apiKey->key]['method'] = 'POST';
            }
            $customerData = $this->omnisendApi->formatContactArray($contact);
            if ($dontSyncNonSubscribed && 'nonSubscribed' == $customerData['status']) {
                continue;
            }
            $dataByKey[$apiKey->key]['items'][] = $customerData;
        }

        foreach ($dataByKey as $key => $data) {
            if (empty($data['items'])) {
                continue;
            }
            // contacts is an upsert endpoint: no "already exists" round
            $report = $this->sendBatch($key, 'contacts', 'POST', $data['items'], function ($item) {
                return $this->contactOfBatchItem($item);
            });
            foreach (['success' => true, 'failed' => false, 'exists' => false, 'missing' => false] as $outcome => $success) {
                foreach ($report[$outcome] as $contact) {
                    OmnisendDb::persistSync($entity, $contact['id_customer'], $success, $contact['id_lang']);
                }
            }
        }

        $total = $this->getContactCount();

        return [
            'total' => $total,
            'totalSynced' => $offsetEnd,
            'done' => false,
        ];
    }

    /**
     * @return array|false|mysqli_result|PDOStatement|resource|null
     *
     * @throws PrestaShopDatabaseException
     */
    public function getContacts($offset, $size)
    {
        $sql = (new DbQuery())
            ->select('*')
            ->from('customer', 'c')
            ->where('id_shop = ' . (int) Context::getContext()->shop->id)
            ->limit($size, $offset);

        return Db::getInstance()->executeS($sql);
    }

    /**
     * Send items with POST, then the ones Omnisend already has with PUT, and record the outcome.
     *
     * Omnisend's products and orders endpoints only create on POST and refuse an existing entity
     * with "already exists"; PUT replaces it. Only what Omnisend reports as done is marked synced,
     * so an item left unprocessed goes out again with the next sync.
     *
     * @param string $key API key
     * @param string $entity one of the OmnisendSyncEntity constants, also the endpoint
     * @param string $idField the identifier member of the payload (productID, orderID)
     * @param array[] $items payloads
     * @param int $idLang the language the sync rows are written for
     */
    protected function createOrReplace($key, $entity, $idField, array $items, $idLang)
    {
        $payloads = [];
        foreach ($items as $item) {
            if (is_array($item) && isset($item[$idField])) {
                $payloads[(string) $item[$idField]] = $item;
            }
        }
        $idOf = function ($batchItem) use ($idField) {
            return self::batchEntityId($batchItem, $idField);
        };

        $created = $this->sendBatch($key, $entity, 'POST', $payloads, $idOf);
        $replaced = $this->sendBatch(
            $key,
            $entity,
            'PUT',
            array_intersect_key($payloads, array_flip(array_map('strval', $created['exists']))),
            $idOf
        );

        $synced = array_merge($created['success'], $replaced['success']);
        $failed = array_merge(
            $created['failed'],
            $created['missing'],
            $replaced['failed'],
            $replaced['exists'],
            $replaced['missing']
        );
        if ($synced) {
            OmnisendDb::persistSync($entity, $synced, true, $idLang, $this->getIdShop());
        }
        if ($failed) {
            OmnisendDb::persistSync($entity, $failed, false, $idLang, $this->getIdShop());
        }
    }

    /**
     * Send one batch and read its report once Omnisend has worked it off.
     *
     * Omnisend processes a batch in the background. Its item report lists every item from the
     * start: one not processed yet sits under `responses` with status "pending" and code 0, and an
     * item shows its real answer only once processed - under `errors` when refused. The report used
     * to be read right after the POST, so nearly the whole batch was taken from `responses` as sent,
     * while Omnisend went on to refuse every product it already had with "already exists". Those
     * products were marked synced, never re-sent with PUT, and kept the price they were first sent
     * with (ASANA-1220931793552460).
     *
     * @param string $key API key
     * @param string $endpoint products, orders, contacts
     * @param string $method POST or PUT
     * @param array[] $items payloads
     * @param callable $idOf report item => what the outcome lists hold for it; null or false skips it
     *
     * @return array<string, array> success, failed, exists (refused as already there), missing
     *                              (refused as not there), unfinished (not processed in time)
     */
    protected function sendBatch($key, $endpoint, $method, array $items, callable $idOf)
    {
        $report = ['success' => [], 'failed' => [], 'exists' => [], 'missing' => [], 'unfinished' => []];
        if (empty($items)) {
            return $report;
        }

        $batch = OmnisendTools::responseOf(json_decode($this->omnisendApi->callApi(
            $key,
            'POST',
            'batches',
            json_encode(['endpoint' => $endpoint, 'method' => $method, 'items' => array_values($items)])
        )));
        if (!$batch || empty($batch->batchID)) {
            // Nothing known about the items: none is marked, the next sync sends them again
            return $report;
        }

        $finished = $this->waitForBatch($key, $batch->batchID);

        $listed = OmnisendTools::responseOf(json_decode(
            $this->omnisendApi->callApi($key, 'GET', 'batches/' . $batch->batchID . '/items')
        ));
        foreach (['responses', 'errors'] as $list) {
            if (!$listed || !isset($listed->$list) || !is_array($listed->$list)) {
                continue;
            }
            foreach ($listed->$list as $item) {
                $id = $idOf($item);
                if (null !== $id && false !== $id) {
                    $report[self::batchItemOutcome($item)][] = $id;
                }
            }
        }

        if (!$finished && class_exists('PrestaShopLogger')) {
            PrestaShopLogger::addLog(sprintf(
                'promnisend: Omnisend did not finish a %s %s batch within %d s, %d of %d items left for the next sync',
                $method,
                $endpoint,
                self::BATCH_WAIT,
                count($report['unfinished']),
                count($items)
            ), 2);
        }

        return $report;
    }

    /**
     * Poll a batch until Omnisend reports it finished or stopped, or BATCH_WAIT runs out.
     *
     * @param string $key API key
     * @param string $batchID
     *
     * @return bool whether the batch ended in time
     */
    protected function waitForBatch($key, $batchID)
    {
        $deadline = time() + self::BATCH_WAIT;
        while (true) {
            $batch = OmnisendTools::responseOf(json_decode(
                $this->omnisendApi->callApi($key, 'GET', 'batches/' . $batchID)
            ));
            if ($batch && isset($batch->status) && in_array($batch->status, ['finished', 'stopped'], true)) {
                return true;
            }
            if (time() + self::BATCH_POLL_INTERVAL > $deadline) {
                return false;
            }
            sleep(self::BATCH_POLL_INTERVAL);
        }
    }

    /**
     * Classify one item of a batch report.
     *
     * @param mixed $item one entry of `responses` or `errors`
     *
     * @return string success, failed, exists, missing or unfinished
     */
    protected static function batchItemOutcome($item)
    {
        $code = (is_object($item) && isset($item->responseCode)) ? (int) $item->responseCode : 0;
        $finished = (is_object($item) && isset($item->status)) ? 'finished' === $item->status : $code > 0;
        if (!$finished || $code <= 0) {
            return 'unfinished';
        }
        if ($code >= 200 && $code < 300) {
            return 'success';
        }
        $error = strtolower(OmnisendTools::responseError($item));
        if (409 === $code || false !== strpos($error, 'already exists')) {
            return 'exists';
        }
        if (404 === $code || false !== strpos($error, 'not found')) {
            return 'missing';
        }

        return 'failed';
    }

    /**
     * The entity identifier a batch report item echoes back, or null when it names none.
     *
     * Omnisend answers a batch with one entry per item, each quoting the request it was built from.
     * Nothing guarantees a given entry still carries that request - a rejected item can come back
     * with the reason alone - and an entry read through blindly used to put a null into the list of
     * identifiers that is then written to the sync table.
     *
     * @param mixed $batchItem one entry of a batch report
     * @param string $field the identifier member Omnisend echoes for this entity type
     *
     * @return string|null
     */
    protected static function batchEntityId($batchItem, $field)
    {
        return (is_object($batchItem) && isset($batchItem->request->$field))
            ? $batchItem->request->$field
            : null;
    }

    /**
     * Was the entity sent successfully after it last changed?
     *
     * A failed call is stored with the value 'error' and the time of the attempt, so comparing the
     * dates alone made a failed entity look synced and the next sync skipped it for good.
     *
     * @param array<string, mixed> $syncRow a row of the sync table
     * @param string $updatedAt the entity's date_upd
     *
     * @return bool
     */
    protected static function isSyncedSince($syncRow, $updatedAt)
    {
        if (!isset($syncRow['value'], $syncRow['send_date']) || 'error' === $syncRow['value']) {
            return false;
        }

        return new DateTime($syncRow['send_date']) > new DateTime($updatedAt);
    }

    /**
     * The customer a batch report item refers to, or false when it names none this shop knows.
     *
     * A report entry is only as good as the request Omnisend echoes back in it: without an e-mail
     * there is nobody to mark, and an address that no longer resolves to a customer would otherwise
     * be written into the sync table as a row of nulls.
     *
     * @param mixed $batchItem one entry of a batch report
     *
     * @return array<string, mixed>|false
     */
    protected function contactOfBatchItem($batchItem)
    {
        if (!is_object($batchItem) || !isset($batchItem->request->email)) {
            return false;
        }

        $contact = $this->getContactByEmail($batchItem->request->email);

        return (is_array($contact) && isset($contact['id_customer'], $contact['id_lang'])) ? $contact : false;
    }

    public function getContactByEmail($email)
    {
        $sql = (new DbQuery())
            ->select('*')
            ->from('customer', 'c')
            ->where('id_shop = ' . (int) Context::getContext()->shop->id)
            ->where('c.email = "' . pSQL($email) . '"');

        return Db::getInstance()->getRow($sql);
    }

    /**
     * @return false|string|null
     */
    public function getContactCount()
    {
        $sql = (new DbQuery())
            ->select('COUNT(*)')
            ->from('customer', 'c')
            ->where('id_shop = ' . (int) Context::getContext()->shop->id);

        return Db::getInstance()->getValue($sql);
    }

    // ------------------

    /**
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function syncProducts()
    {
        $languages = $this->getProductLanguages();

        // Entities
        $offsetStart = $this->getPage() * $this->chunkSize;
        $offsetEnd = $offsetStart + $this->chunkSize;
        $products = $this->getProducts($languages, $offsetStart, $this->chunkSize);

        // Check if done
        if (0 == count($products)) {
            $this->setPage(0);

            return [
                'done' => true,
            ];
        }
        $this->incrementPage();

        $this->pushProducts($products);

        // Results
        $total = $this->getProductCount($languages);

        return [
            'total' => $total,
            'totalSynced' => $offsetEnd,
            'done' => false,
        ];
    }

    /**
     * Check the shop's products against what Omnisend last took, a page at a time, and send the
     * ones that differ - until $deadline. The next call carries on where this one stopped.
     *
     * This is what keeps prices right between product saves: a catalog price rule or a dated
     * specific price starts or ends without saving any product, so no hook fires and no date_upd
     * moves, and Omnisend kept showing the old price (ASANA-1220931793552460).
     *
     * @param int $deadline unix time after which no new page is started
     *
     * @return array<string, int|bool> checked, sent (products x languages), done (the pass reached
     *                                 the last product; the next call starts from the first)
     */
    public function reconcileProducts($deadline)
    {
        $idShop = $this->getIdShop();
        $result = ['checked' => 0, 'sent' => 0, 'done' => false];
        if (!OmnisendDb::hasPayloadHash()) {
            // Without stored hashes every product looks changed: the check waits for the upgrade
            return $result;
        }
        $languages = $this->getProductLanguages();
        $cursor = (int) Configuration::get(self::CONF_RECONCILE_CURSOR, null, null, $idShop);

        while (time() < $deadline) {
            $ids = $this->getProductIdsAfter($languages, $cursor, self::RECONCILE_PAGE);
            if (!$ids) {
                $cursor = 0;
                $result['done'] = true;
                break;
            }
            $pushed = $this->pushProducts($this->getProductRows($languages, $ids));
            $result['checked'] += $pushed['checked'];
            $result['sent'] += $pushed['sent'];
            $cursor = (int) end($ids);
            Configuration::updateValue(self::CONF_RECONCILE_CURSOR, $cursor, false, null, $idShop);
        }
        Configuration::updateValue(self::CONF_RECONCILE_CURSOR, $cursor, false, null, $idShop);

        return $result;
    }

    /**
     * Send the products of the given rows whose payload is not the one Omnisend last took.
     *
     * "Changed" is decided on the payload itself, against the hash stored when Omnisend took it:
     * a product's date_upd misses every price change that comes from a catalog price rule or a
     * dated specific price.
     *
     * @param array[] $rows id_product, id_lang
     *
     * @return array<string, int> checked, sent (products x languages)
     */
    protected function pushProducts(array $rows)
    {
        $entity = OmnisendSyncEntity::PRODUCT;
        $idShop = $this->getIdShop();

        $ids = array_values(array_unique(array_map(function ($row) {
            return (int) $row['id_product'];
        }, $rows)));
        $synced = [];
        foreach (OmnisendDb::getSyncedEntriesByIdentifiers($entity, $ids, null, $idShop) as $syncRow) {
            $synced[(int) $syncRow['id_lang']][(string) $syncRow['identifier']] = $syncRow;
        }

        // Built in the same shop context as the product hook builds it, or the hashes would differ
        // and every product saved in the back office would be sent again by the next check.
        $build = function () use ($rows, $synced, $idShop) {
            $byLang = [];
            $checked = 0;
            foreach ($rows as $row) {
                $apiKey = OmnisendKey::getApiKey((int) $row['id_lang'], $idShop);
                if (!$apiKey) {
                    continue;
                }
                $idProduct = (int) $row['id_product'];
                try {
                    $product = new Product($idProduct);
                    if (!Validate::isLoadedObject($product)) {
                        continue;
                    }
                    $payload = $this->omnisendApi->formatProductArray($product, false, (int) $row['id_lang'], $idShop);
                } catch (Throwable $e) {
                    // One product that cannot be built must not stop the rest, nor hold the cron's cursor
                    if (class_exists('PrestaShopLogger')) {
                        PrestaShopLogger::addLog(
                            'promnisend: product ' . $idProduct . ' not sent to Omnisend: ' . $e->getMessage(),
                            2
                        );
                    }
                    continue;
                }
                ++$checked;

                $hash = OmnisendTools::payloadHash($payload);
                $id = (string) $idProduct;
                // Grouped by language, not by key: two languages sharing a key must keep their own rows
                $idLang = (int) $apiKey->idLang;
                $syncRow = isset($synced[$idLang][$id]) ? $synced[$idLang][$id] : null;
                $taken = $syncRow && 'error' !== $syncRow['value'];
                if ($taken && isset($syncRow['payload_hash']) && $syncRow['payload_hash'] === $hash) {
                    continue;
                }

                if (!isset($byLang[$idLang])) {
                    $byLang[$idLang] = ['key' => $apiKey->key, 'payloads' => [], 'hashes' => [], 'known' => []];
                }
                $byLang[$idLang]['payloads'][$id] = $payload;
                $byLang[$idLang]['hashes'][$id] = $hash;
                if ($taken) {
                    $byLang[$idLang]['known'][$id] = true;
                }
            }

            return [$byLang, $checked];
        };
        list($byLang, $checked) = PrOmnisend::runInShopContext($idShop, $build);

        $sent = 0;
        foreach ($byLang as $idLang => $group) {
            $sent += $this->upsertProducts($group['key'], $idLang, $group['payloads'], $group['hashes'], $group['known']);
        }

        return ['checked' => $checked, 'sent' => $sent];
    }

    /**
     * Send product payloads and record what Omnisend took, with each payload's hash.
     *
     * Products Omnisend took before go out with PUT, the others with POST; whatever one method
     * gets refused ("not found" / "already exists") gets a second round with the other.
     *
     * @param string $key API key
     * @param int $idLang the language the sync rows are written for
     * @param array[] $payloads productID => payload
     * @param string[] $hashes productID => payload hash
     * @param bool[] $known productID => true for the products Omnisend took before
     *
     * @return int products Omnisend took
     */
    protected function upsertProducts($key, $idLang, array $payloads, array $hashes, array $known)
    {
        $entity = OmnisendSyncEntity::PRODUCT;
        $idOf = function ($batchItem) {
            return self::batchEntityId($batchItem, 'productID');
        };
        $only = function (array $ids) use ($payloads) {
            return array_intersect_key($payloads, array_flip(array_map('strval', $ids)));
        };

        $replaced = $this->sendBatch($key, $entity, 'PUT', array_intersect_key($payloads, $known), $idOf);
        $created = $this->sendBatch($key, $entity, 'POST', array_diff_key($payloads, $known), $idOf);
        $createdAfterAll = $this->sendBatch($key, $entity, 'POST', $only($replaced['missing']), $idOf);
        $replacedAfterAll = $this->sendBatch($key, $entity, 'PUT', $only($created['exists']), $idOf);

        $synced = array_merge(
            $replaced['success'],
            $created['success'],
            $createdAfterAll['success'],
            $replacedAfterAll['success']
        );
        $failed = array_merge(
            $replaced['failed'],
            $replaced['exists'],
            $created['failed'],
            $created['missing'],
            $createdAfterAll['failed'],
            $createdAfterAll['exists'],
            $createdAfterAll['missing'],
            $replacedAfterAll['failed'],
            $replacedAfterAll['exists'],
            $replacedAfterAll['missing']
        );
        if ($synced) {
            OmnisendDb::persistSync($entity, $synced, true, $idLang, $this->getIdShop(), $hashes);
        }
        if ($failed) {
            OmnisendDb::persistSync($entity, $failed, false, $idLang, $this->getIdShop());
        }

        return count($synced);
    }

    /**
     * @return int[] the languages products are sent in: every active one with its own key, or the default
     */
    protected function getProductLanguages()
    {
        $idShop = $this->getIdShop();

        return PrOmnisend::isMultikey($idShop)
            ? $this->omnisendApi->getActiveLanguageIds($idShop)
            : [PrOmnisend::getDefaultLanguage($idShop)];
    }

    /**
     * The products a sync sends: active in the shop, not opted out, with an image.
     *
     * @param int[] $languages
     *
     * @return DbQuery
     */
    protected function productQuery(array $languages)
    {
        $idShop = (int) $this->getIdShop();

        return (new DbQuery())
            ->from('product', 'p')
            ->leftJoin('pr_omnisend_product', 'op', 'p.id_product=op.id_product')
            ->leftJoin('product_lang', 'pl', 'p.id_product=pl.id_product')
            ->innerJoin('product_shop', 'ps', 'p.id_product=ps.id_product')
            ->where('pl.id_lang IN (' . implode(',', array_map('intval', $languages)) . ')')
            ->where('pl.id_shop = ' . $idShop)
            ->where('ps.id_shop = ' . $idShop)
            ->where('ps.active = 1')
            ->where('op.disabled != 1 OR op.disabled IS NULL')
            // Omnisend rejects a product without an image, which is why the hook checks
            // hasImages() before pushing. The synchronisation has to skip them as well, otherwise
            // every imageless product is retried on every run and lands in pr_omnisend_sync as an
            // error.
            ->where('EXISTS (
                SELECT 1 FROM ' . _DB_PREFIX_ . 'image i
                INNER JOIN ' . _DB_PREFIX_ . 'image_lang il
                    ON il.id_image = i.id_image AND il.id_lang = pl.id_lang
                WHERE i.id_product = p.id_product
            )');
    }

    public function getProducts($languages, $offset, $size)
    {
        $sql = $this->productQuery($languages)
            ->select('*')
            // Paging by offset needs a fixed order, or a page can repeat or skip rows
            ->orderBy('p.id_product, pl.id_lang')
            ->limit($size, $offset);

        return Db::getInstance()->executeS($sql);
    }

    /**
     * @param int[] $languages
     * @param int $afterId
     * @param int $size
     *
     * @return int[] the next product IDs after $afterId, ascending
     */
    protected function getProductIdsAfter(array $languages, $afterId, $size)
    {
        $sql = $this->productQuery($languages)
            ->select('DISTINCT p.id_product')
            ->where('p.id_product > ' . (int) $afterId)
            ->orderBy('p.id_product')
            ->limit((int) $size);

        return array_map('intval', array_column(Db::getInstance()->executeS($sql) ?: [], 'id_product'));
    }

    /**
     * @param int[] $languages
     * @param int[] $ids
     *
     * @return array[] id_product, id_lang of the given products in every language they are sent in
     */
    protected function getProductRows(array $languages, array $ids)
    {
        $sql = $this->productQuery($languages)
            ->select('p.id_product, pl.id_lang')
            ->where('p.id_product IN (' . implode(',', array_map('intval', $ids)) . ')')
            ->orderBy('p.id_product, pl.id_lang');

        return Db::getInstance()->executeS($sql) ?: [];
    }

    public function findKey($key_to_find)
    {
        $keys = OmnisendKey::getApiKeys($this->getIdShop());
        foreach ($keys as $key) {
            if ($key->key == $key_to_find) {
                return $key;
            }
        }

        return false;
    }

    // --------------

    public function getProductCount($languages)
    {
        $id_shop = $this->getIdShop();
        $sql = (new DbQuery())
            ->select('COUNT(*)')
            ->from('product', 'p')
            ->leftJoin('product_lang', 'pl', 'p.id_product=pl.id_product')
            ->innerJoin('product_shop', 'ps', 'p.id_product=ps.id_product')
            ->where('id_lang IN (' . implode(',', $languages) . ')')
            ->where('pl.id_shop = ' . (int) $id_shop)
            ->where('ps.id_shop = ' . (int) $id_shop)
            ->where('ps.active = 1')
            // Omnisend rejects a product without an image, which is why the hook checks
            // hasImages() before pushing. The synchronisation has to skip them as well, otherwise
            // every imageless product is retried on every run and lands in pr_omnisend_sync as an
            // error.
            ->where('EXISTS (
                SELECT 1 FROM ' . _DB_PREFIX_ . 'image i
                INNER JOIN ' . _DB_PREFIX_ . 'image_lang il
                    ON il.id_image = i.id_image AND il.id_lang = pl.id_lang
                WHERE i.id_product = p.id_product
            )')
        ;

        return Db::getInstance()->getValue($sql);
    }

    /**
     * @param bool $initialSync
     *
     * @return array|int
     *
     * @throws PrestaShopDatabaseException
     */
    public function syncOrders($initialSync = false)
    {
        $entity = OmnisendSyncEntity::ORDER;

        // Entities
        $offsetStart = $this->getPage() * $this->chunkSize;
        $offsetEnd = $offsetStart + $this->chunkSize;
        $orders = $this->getOrders($offsetStart, $this->chunkSize);

        // Check if done
        if (0 == count($orders)) {
            $this->setPage(0);

            return [
                'done' => true,
            ];
        }
        $this->incrementPage();

        // Collect entity identifiers
        $identifiers = array_map(function ($category) {
            return $category['id_order'];
        }, $orders);

        // Collect entity sync status
        $syncOrders = OmnisendDb::getSyncedEntriesByIdentifiers($entity, $identifiers);
        $syncOrdersArray = [];

        // Organize entities by language
        foreach ($syncOrders as $syncOrder) {
            $syncOrdersArray[$syncOrder['identifier']] = $syncOrder;
        }

        $dataByKey = [];
        $dontSyncNonSubscribed = PrOmnisend::shouldCustomerSyncByDefault($this->getIdShop());

        foreach ($orders as $order) {
            try {
                if (isset($syncOrdersArray[$order['id_order']])) {
                    // check if it is synced after last update
                    if (self::isSyncedSince($syncOrdersArray[$order['id_order']], $order['date_upd'])) {
                        continue;
                    }
                }

                $customer = new Customer($order['id_customer']);
                $customerData = $this->omnisendApi->formatContactArray($customer);
                if ($dontSyncNonSubscribed && 'nonSubscribed' == $customerData['status']) {
                    continue;
                }
                $apiKey = OmnisendKey::getApiKey($customer->id_lang, $customer->id_shop);

                if (!$apiKey) {
                    continue;
                }

                // Collect data to synchronize it
                if (!isset($dataByKey[$apiKey->key])) {
                    $dataByKey[$apiKey->key]['endpoint'] = 'orders';
                    $dataByKey[$apiKey->key]['method'] = 'POST';
                }
                // The sync runs in the employee's browser, not the buyer's
                $order_array = $this->omnisendApi->formatOrderArray(
                    $order,
                    $initialSync,
                    false,
                    $customer->id_lang,
                    false
                );
                $dataByKey[$apiKey->key]['items'][] = $order_array;
            } catch (Exception $e) {
                continue;
            }
        }

        foreach ($dataByKey as $key => $data) {
            $keyObj = $this->findKey($key);
            if (!$keyObj) {
                continue;
            }
            $this->createOrReplace($key, $entity, 'orderID', $data['items'], $keyObj->idLang);
        }

        $total = $this->getOrderCount();

        return [
            'total' => $total,
            'totalSynced' => $offsetEnd,
            'done' => false,
        ];
    }

    /**
     * @return array|false|mysqli_result|PDOStatement|resource|null
     *
     * @throws PrestaShopDatabaseException
     */
    public function getOrders($offset, $size)
    {
        $sql = (new DbQuery())
            ->select('*')
            ->select('o.date_add as date_add')
            ->select('o.date_upd as date_upd')
            ->from('orders', 'o')
            ->leftJoin(
                'order_state_lang',
                'osl',
                'osl.id_order_state = o.current_state AND osl.id_lang = o.id_lang'
            )
            ->leftJoin('customer', 'c', 'c.id_customer=o.id_customer')
            ->where('o.id_shop = ' . (int) Context::getContext()->shop->id)
            ->limit($size, $offset);

        return Db::getInstance()->executeS($sql);
    }

    // -------------------

    /**
     * @return false|string|null
     */
    public function getOrderCount()
    {
        $sql = (new DbQuery())
            ->select('COUNT(*)')
            ->from('orders')
            ->where('id_shop = ' . (int) Context::getContext()->shop->id);

        return Db::getInstance()->getValue($sql);
    }

    /**
     * @return array|int
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function syncSubscribers()
    {
        if (PrOmnisend::isMultikey($this->getIdShop()) || !Module::isInstalled('ps_emailsubscription')) {
            return [
                'done' => true,
            ];
        }

        $chunkSize = 10;
        $entity = OmnisendSyncEntity::SUBSCRIBER;

        // Entities
        $offsetStart = $this->getPage() * $chunkSize;
        $offsetEnd = $offsetStart + $chunkSize;
        $contacts = $this->getSubscribers($offsetStart, $chunkSize);

        // Check if done
        if (0 == count($contacts)) {
            $this->setPage(0);

            return [
                'done' => true,
            ];
        }
        $this->incrementPage();

        // Collect entity identifiers
        $identifiers = array_map(function ($contact) {
            return $contact['email'];
        }, $contacts);

        // Collect entity sync status
        $syncContacts = OmnisendDb::getSyncedEntriesByIdentifiers($entity, $identifiers);
        $syncContactsArray = [];

        // Organize entities by language
        foreach ($syncContacts as $syncContact) {
            $syncContactsArray[$syncContact['identifier']] = $syncContact;
        }

        foreach ($contacts as $contact) {
            $identifier = $contact['email'];
            $apiKey = OmnisendKey::getApiKey(null, $this->getIdShop());

            if (isset($syncContactsArray[$identifier])) {
                // check if it is synced after last update
                if (self::isSyncedSince($syncContactsArray[$identifier], $contact['newsletter_date_add'])) {
                    continue;
                }
            }

            if (!$apiKey) {
                continue;
            }

            $data = [
                'email' => $contact['email'],
                'statusDate' => $this->omnisendApi->formatDate($contact['newsletter_date_add']),
                'status' => 'subscribed',
            ];

            $data = json_encode($data);
            $result = json_decode($this->omnisendApi->callApi($apiKey->key, 'POST', $entity, $data));
            OmnisendDb::persistSync($entity, $contact['email'], !$result->isError, $apiKey->idLang);
        }

        // Results
        $total = $this->getSubscriberCount();

        return [
            'total' => $total,
            'totalSynced' => $offsetEnd,
            'done' => false,
        ];
    }

    /**
     * @return array|false|mysqli_result|PDOStatement|resource|null
     *
     * @throws PrestaShopDatabaseException
     */
    public function getSubscribers($offset, $size)
    {
        $sql = (new DbQuery())
            ->select('*')
            ->from('emailsubscription')
            ->where('active = 1')
            ->where('id_shop=' . (int) Context::getContext()->shop->id)
            ->limit($size, $offset);

        return Db::getInstance()->executeS($sql);
    }

    /**
     * @return false|string|null
     */
    public function getSubscriberCount()
    {
        $sql = (new DbQuery())
            ->select('COUNT(*)')
            ->from('emailsubscription')
            ->where('active = 1')
            ->where('id_shop=' . (int) Context::getContext()->shop->id);

        return Db::getInstance()->getValue($sql);
    }
}
