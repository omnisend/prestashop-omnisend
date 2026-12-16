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

include_once dirname(__FILE__) . '/../promnisend.php';

class OmnisendTools
{
    /**
     * Length of an Omnisend contact identifier.
     */
    public const CONTACT_ID_LENGTH = 24;

    protected static $numberOfCurlRepeats = 1;
    protected $maxImages = 10;

    /**
     * @var int[] failures already logged in this request, keyed by method, collection and status
     */
    protected static $loggedFailures = [];

    /**
     * The API endpoint of the shop the call is being made for.
     *
     * Read per call rather than cached on the instance: the module object is constructed once, but
     * payloads are built for one shop after another inside PrOmnisend::runInShopContext(), and the
     * API URL has been a per-shop setting since 2.3.0. A cached endpoint sent every shop's data to
     * whichever shop happened to construct the module.
     *
     * @return string
     */
    protected function getEndPoint()
    {
        return (string) Configuration::get(PrOmnisend::CONF_API_URL);
    }

    /**
     * The decoded body of an API answer, or null when the call produced none.
     *
     * callApi() always hands back a JSON envelope, but its "response" member is null whenever the
     * request never reached Omnisend - DNS failure, firewall, timeout, a proxy answering with HTML -
     * or the answer was not JSON at all. Reading straight through that null is what turned an
     * unreachable API into PHP warnings, and, on a shop running in debug mode, into an HTTP 500 on
     * the configuration page.
     *
     * @param mixed $result the value json_decode() produced from a callApi() return
     *
     * @return object|null
     */
    public static function responseOf($result)
    {
        if (is_object($result) && isset($result->response) && is_object($result->response)) {
            return $result->response;
        }

        return null;
    }

    /**
     * The service's own error text for an API answer, or an empty string when it carries none.
     *
     * @param mixed $result the value json_decode() produced from a callApi() return
     *
     * @return string
     */
    public static function responseError($result)
    {
        $response = self::responseOf($result);

        if ($response && isset($response->error) && is_scalar($response->error)) {
            return (string) $response->error;
        }

        return '';
    }

    public function callApiGet($apiKey, $endpoint)
    {
        return $this->callApi($apiKey, 'GET', $endpoint);
    }

    public function callApi($apiKey, $method, $path, $data = [])
    {
        ++OmnisendTools::$numberOfCurlRepeats;

        $result = [];

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $this->getEndPoint() . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => [
                'X-API-KEY: ' . $apiKey,
                'Content-Type: application/json',
            ],
        ]);

        $result['response'] = json_decode(curl_exec($curl));
        $result['code'] = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $result['error'] = curl_error($curl);
        // Any 2xx is a success. Accepting only a literal 200 also flagged a successful DELETE
        // (204 No Content) as an error, which is what the flag's name promises it is not.
        $result['isError'] = $result['code'] < 200 || $result['code'] >= 300;

        if ($result['isError'] && !self::isUpsertProbe($method, $result['code'])) {
            self::logApiFailure($method, $path, $result['code'], $result['error']);
        }

        if (1 == OmnisendTools::$numberOfCurlRepeats && (
            408 == (int) $result['code']
            || 429 == (int) $result['code']
            || 503 == (int) $result['code']
        )
        ) {
            $result = json_decode(OmnisendTools::callApi($apiKey, $method, $path, $data));
        } else {
            OmnisendTools::$numberOfCurlRepeats = 0;
        }

        curl_close($curl);

        return json_encode($result);
    }

    public function callApiPost($apiKey, $endpoint, $data)
    {
        return $this->callApi($apiKey, 'POST', $endpoint, $data);
    }

    /**
     * Is this failure the first half of the module's upsert, rather than something gone wrong?
     *
     * Entities are sent with PUT first and re-sent with POST on any 4xx. A 404 from that PUT is how
     * the module discovers the entity is new - Omnisend answers 404 for an unknown productID,
     * cartID or categoryID - so recording it would put one log entry behind every new entity.
     *
     * @param string $method
     * @param int $code
     *
     * @return bool
     */
    protected static function isUpsertProbe($method, $code)
    {
        return 'PUT' === $method && 404 === (int) $code;
    }

    /**
     * Record a failed API call, so that a synchronization that silently stops leaves a trail.
     *
     * Logged per collection rather than per entity: a run that pushes a thousand products against a
     * broken endpoint should leave one line saying so, not a thousand. Which entities failed is
     * already recorded per entity in the sync table.
     *
     * Neither the entity id nor the query string reaches the log - contact lookups carry the
     * customer's e-mail address - and the API key is never part of the message.
     *
     * @param string $method
     * @param string $path
     * @param int $code
     * @param string $curlError
     */
    protected static function logApiFailure($method, $path, $code, $curlError)
    {
        if (!class_exists('PrestaShopLogger')) {
            return;
        }

        $collection = strtok(strtok((string) $path, '?'), '/');
        $code = (int) $code;
        $key = $method . ' ' . $collection . ' ' . $code;

        // PrestaShopLogger's own duplicate check does not hold here (it compares error_code = 0
        // against the NULL it stored), so the request keeps its own record of what it already said.
        if (isset(self::$loggedFailures[$key])) {
            ++self::$loggedFailures[$key];

            return;
        }

        self::$loggedFailures[$key] = 1;

        $message = sprintf('Omnisend %s %s failed: HTTP %s', $method, $collection, $code);

        if ($curlError) {
            $message .= ' (' . $curlError . ')';
        }

        PrestaShopLogger::addLog($message, 3, null, 'PrOmnisend', null, true);
    }

    /**
     * @param int|null $idShop only the languages enabled for this shop, all of them when null
     *
     * @return int[]
     */
    public function getActiveLanguageIds($idShop = null)
    {
        $langs = Language::getLanguages(true, null === $idShop ? false : (int) $idShop);
        $result = [];
        foreach ($langs as $lang) {
            $result[] = (int) $lang['id_lang'];
        }

        return $result;
    }

    /**
     * @param $category Category
     *
     * @return array
     */
    public function formatCategoryArray($category)
    {
        return [
            'categoryID' => (string) $category->id,
            'title' => $category->name,
        ];
    }

    public function formatContactArray($contact)
    {
        $address = $contact->getAddresses(Context::getContext()->language->id);
        if (!empty($address[0]['id_address'])) {
            $address = new Address($address[0]['id_address'], Context::getContext()->language->id);
            $addressArray = $this->formatAddress($address);
        }

        if (isset($contact->id_gender)) {
            if (1 == $contact->id_gender) {
                $gender = 'm';
            } elseif (2 == $contact->id_gender) {
                $gender = 'f';
            } else {
                $gender = null;
            }
        }

        if ($contact->newsletter) {
            $status = 'subscribed';
        } elseif (isset($contact->newsletter_date_add)
            && null != $contact->newsletter_date_add
            && '0000-00-00 00:00:00' != $contact->newsletter_date_add
        ) {
            $status = 'unsubscribed';
        } else {
            $status = 'nonSubscribed';
        }
        $createdAt = $this->formatDate($contact->date_add);
        $statusDate = $this->formatDate($contact->date_upd);

        if (!empty($contact->birthday)
            && !preg_match('/0{4}/', $contact->birthday)
        ) {
            $birthday = date('Y-m-d', strtotime($contact->birthday));
        } else {
            $birthday = null;
        }

        $data = [
            'email' => (string) $contact->email,
            'createdAt' => (string) $createdAt,
            'firstName' => (string) $contact->firstname,
            'lastName' => (string) $contact->lastname,
            // 'lists' => array (
            //  'listID' => ''
            // ),
            'country' => isset($addressArray) ? (string) $addressArray['country'] : null,
            'countryCode' => isset($addressArray) ? (string) $addressArray['countryCode'] : null,
            'state' => isset($addressArray) ? (string) $addressArray['state'] : null,
            'city' => isset($addressArray) ? (string) $addressArray['city'] : null,
            'address' => isset($addressArray) ? $addressArray['address'] . ' ' . $addressArray['address2'] : null,
            'postalCode' => isset($addressArray) ? (string) $addressArray['postalCode'] : null,
            'gender' => isset($gender) ? (string) $gender : null,
            'phone' => isset($addressArray) ? $addressArray['phone'] : null,
            'birthdate' => $birthday,
            // 'optInDate' => (string) '',
            // 'optInIP' => (string) '',
            'status' => (string) $status,
            'statusDate' => (string) $statusDate,
            // 'customFields' => (object) array (
            //  'key1' => (string)''
            // ),
            // 'sendWelcomeEmail' => (boolean)''
        ];

        $registrationTag = Configuration::get(
            PrOmnisend::CONF_TAG_REGISTRATION,
            null,
            null,
            (int) $contact->id_shop ?: null
        );

        if ($registrationTag) {
            $data['tags'] = [$registrationTag];
        }

        return $data;
    }

    public function formatAddress($address)
    {
        $countryIso = (new Country())->getIsoById($address->id_country);
        $stateName = (new State())->getNameById($address->id_state);
        $stateIso = (new State($address->id_state))->iso_code;
        if (!$stateName) {
            $stateName = null;
        }

        $addressArray = [
            'firstName' => $address->firstname,
            'lastName' => $address->lastname,
            'company' => $address->company,
            'phone' => !empty($address->phone) ? $address->phone : $address->phone_mobile,
            'country' => $address->country,
            'countryCode' => $countryIso,
            'state' => $stateName,
            'stateCode' => $stateIso,
            'city' => $address->city,
            'address' => $address->address1,
            'address2' => $address->address2,
            'postalCode' => $address->postcode,
        ];

        return $addressArray;
    }

    public function formatDate($date)
    {
        if (!is_string($date)) {
            return null;
        }
        if (strtotime($date) > 0) {
            $datetime = new DateTime($date);

            return $datetime->format(DateTime::ATOM);
        }

        return null;
    }

    public function getCategoriesArray($langId)
    {
        $categories = Category::getCategories($langId);
        $categoriesArray = [];
        foreach ($categories as $category) {
            foreach ($category as $categoryInfos) {
                $categoriesArray[$categoryInfos['infos']['id_category']] = [
                    'id_parent' => $categoryInfos['infos']['id_parent'],
                    'id_category' => $categoryInfos['infos']['id_category'],
                    'name' => $categoryInfos['infos']['name']];
            }
        }

        return $categoriesArray;
    }

    public function formatCategoryTree($categoriesArray, $categoryId, $categoryPath = '')
    {
        $categoryPath = $categoriesArray[$categoryId]['name'] . $categoryPath;

        if ((int) $categoriesArray[$categoryId]['id_parent'] > 1) {
            $categoryPath = '/' . $categoryPath;
            $categoryPath = $this->formatCategoryTree(
                $categoriesArray,
                $categoriesArray[$categoryId]['id_parent'],
                $categoryPath
            );
        }

        return $categoryPath;
    }

    /**
     * @param $product Product
     * @param bool $forPicker
     * @param int|false $language
     * @param int|null $idShop the shop the payload is built for, current context when null
     *
     * @return array
     */
    /**
     * Is there stock for this product, or for one of its combinations?
     *
     * Product::checkQty() answers this for whatever combination happens to sit in
     * $product->id_product_attribute - a property ProductCore does not declare, so a caller
     * wanting a per-combination answer has to create it dynamically, which PHP 8.2 deprecates.
     * The two questions core asks are asked here instead, for an explicit combination and an
     * explicit shop.
     *
     * @param Product $product
     * @param int|null $idProductAttribute null for the product as a whole
     * @param int $shopId
     *
     * @return bool
     */
    protected function hasEnoughStock($product, $idProductAttribute, $shopId)
    {
        if (Product::isAvailableWhenOutOfStock(StockAvailable::outOfStock($product->id, $shopId))) {
            return true;
        }

        $available = StockAvailable::getQuantityAvailableByProduct(
            $product->id,
            $idProductAttribute ?: null,
            $shopId
        );

        return $product->minimal_quantity <= $available;
    }

    /**
     * The hash a payload is stored with once Omnisend took it; equal hashes mean nothing to resend.
     *
     * @param array $payload
     *
     * @return string
     */
    public static function payloadHash($payload)
    {
        return sha1((string) json_encode($payload));
    }

    /**
     * The oldPrice member of a variant: present only when it is above the price.
     *
     * Omnisend shows a variant's oldPrice struck through next to its price whenever one is set, so
     * every product without a discount went into campaigns with its own price crossed out
     * ("€74.95 €74.95"). A variant sent without it is stored with oldPrice 0 and shows the price alone.
     *
     * @param int $price price in cents
     * @param int $oldPrice price before reductions, in cents
     *
     * @return array<string, int>
     */
    protected static function oldPriceMember($price, $oldPrice)
    {
        return $oldPrice > $price ? ['oldPrice' => $oldPrice] : [];
    }

    /**
     * An image id the payload can actually resolve.
     *
     * variants[].imageID is a key into the images map this method's caller builds, both for
     * Omnisend and for the product page JS. An id missing from that map leaves the variant
     * without an image, and getCover() does return such ids - a product can be covered by an
     * image getImages() leaves out. Prefer the requested image, then the map's default one,
     * then its first entry, and only give up when there is no image at all.
     *
     * @param array<int|string, array<string, mixed>> $imagesArray images keyed by image id
     * @param int|string|null $preferredId
     *
     * @return string
     */
    protected function resolveImageId(array $imagesArray, $preferredId = null)
    {
        if (null !== $preferredId && isset($imagesArray[$preferredId])) {
            return (string) $preferredId;
        }

        foreach ($imagesArray as $id => $image) {
            if (!empty($image['isDefault'])) {
                return (string) $id;
            }
        }

        $ids = array_keys($imagesArray);

        return $ids ? (string) $ids[0] : '';
    }

    public function formatProductArray($product, $forPicker = false, $language = false, $idShop = null)
    {
        $shopId = (int) ($idShop ?: Context::getContext()->shop->id);
        if (!$language) {
            $shopLang = Context::getContext()->language->id;
        } else {
            $shopLang = $language;
        }
        $currency = Currency::getDefaultCurrency();
        $manufacturer = (new Manufacturer($product->id_manufacturer));
        $productUrl = $this->getProductUrl($product, $product->getDefaultIdProductAttribute(), $shopId, $shopLang);
        $tags = $product->getTags($shopLang);
        $tagsTrimmed = array_map('trim', explode(',', $tags));

        if ($this->hasEnoughStock($product, null, $shopId)) {
            $status = 'inStock';
        } elseif (Product::isAvailableWhenOutOfStock(StockAvailable::outOfStock($product->id, $shopId))) {
            $status = 'outOfStock';
        } else {
            $status = 'notAvailable';
        }

        $imagesArray = [];
        // if ((new Image)->hasImages($shopLang, $product->id)) {
        $productImages = $product->getImages($shopLang);
        foreach ($productImages as $productImage) {
            if (count($imagesArray) < $this->maxImages || $forPicker) {
                if (empty($productImage)) {
                    $productImage = $product->getCover($product->id);
                }
                $imagesArray[$productImage['id_image']] = [
                    'imageID' => (string) $productImage['id_image'],
                    'url' => $this->getImageUrl($product->link_rewrite[$shopLang], $productImage['id_image']),
                ];
                if ($productImage['cover']) {
                    $imagesArray[$productImage['id_image']]['isDefault'] = true;
                } else {
                    $imagesArray[$productImage['id_image']]['isDefault'] = false;
                }
            }
        }

        $variants = $product->getAttributeCombinations($shopLang, true, 0, 100);

        $variantsArray = [];
        if (!empty($variants)) {
            foreach ($variants as $variant) {
                $variantImage = $this->getCombinationImageById($variant['id_product_attribute'], $shopLang);
                if (empty($variantImage)) {
                    $variantImage = $product->getCover($product->id);
                }
                $currentVariantPrice = $product->getPriceStatic(
                    $product->id,
                    true,
                    $variant['id_product_attribute'],
                    2
                );
                $oldVariantPrice = $product->getPriceStatic(
                    $product->id,
                    true,
                    $variant['id_product_attribute'],
                    2,
                    null,
                    false,
                    false
                );
                $variantUrl = $this->getProductUrl($product, $variant['id_product_attribute'], $shopId, $shopLang);

                if ($this->hasEnoughStock($product, (int) $variant['id_product_attribute'], $shopId)) {
                    $statusVariant = 'inStock';
                } elseif (Product::isAvailableWhenOutOfStock(StockAvailable::outOfStock($product->id, $shopId))) {
                    $statusVariant = 'outOfStock';
                } else {
                    $statusVariant = 'notAvailable';
                }

                $variantsArray[$variant['id_product_attribute']] = [
                    'variantID' => (string) $variant['id_product_attribute'],
                    'title' => $product->getProductName($product->id, $variant['id_product_attribute'], $shopLang),
                    'sku' => $variant['upc'],
                    'status' => $statusVariant,
                    'price' => (int) $this->convertToCents($currentVariantPrice),
                    'productUrl' => $variantUrl,
                    'imageID' => $this->resolveImageId(
                        $imagesArray,
                        is_array($variantImage) && isset($variantImage['id_image'])
                            ? $variantImage['id_image']
                            : null
                    ),
                ] + self::oldPriceMember(
                    (int) $this->convertToCents($currentVariantPrice),
                    (int) $this->convertToCents($oldVariantPrice)
                );

                if (
                    is_array($variantImage)
                    && isset($variantImage['id_image'])
                    && is_array($imagesArray)
                    && isset($imagesArray[$variantImage['id_image']])
                ) {
                    $imagesArray[$variantImage['id_image']]['variants'][] = (string) $variant['id_product_attribute'];
                }
            }
        } else {
            $oldProductPrice = $product->getPriceStatic(
                $product->id,
                true,
                null,
                2,
                null,
                false,
                false
            );
            $currentPrice = $product->getPriceStatic(
                $product->id,
                true,
                0,
                2
            );
            $cover = $product->getCover($product->id);
            $variantsArray[] = [
                'variantID' => (string) $product->id,
                'title' => $product->name[$shopLang],
                'sku' => $product->upc,
                'status' => $status,
                'price' => (int) $this->convertToCents($currentPrice),
                'productUrl' => $productUrl,
                'imageID' => $this->resolveImageId(
                    $imagesArray,
                    isset($cover['id_image']) ? $cover['id_image'] : null
                ),
            ] + self::oldPriceMember(
                (int) $this->convertToCents($currentPrice),
                (int) $this->convertToCents($oldProductPrice)
            );
        }

        $variantsObjectArray = [];
        if ($forPicker) {
            $variantsObjectArray = $variantsArray;
        } else {
            foreach ($variantsArray as $variant) {
                $variantsObjectArray[] = (object) $variant;
            }
        }

        $imagesObjectArray = [];
        if ($forPicker) {
            $imagesObjectArray = $imagesArray;
        } else {
            foreach ($imagesArray as $image) {
                $imagesObjectArray[] = (object) $image;
            }
        }

        if ($forPicker) {
            $data = [
                'productID' => (string) $product->id,
                'title' => $product->name[$shopLang],
                'description' => strip_tags($product->description_short[$shopLang]),
                'currency' => $currency->iso_code,
                'productUrl' => $productUrl,
                'vendor' => $manufacturer->name,
                'images' => (!empty($imagesObjectArray) ? $imagesObjectArray : ''),
                'variants' => (!empty($variantsObjectArray) ? $variantsObjectArray : ''),
                'tags' => $tagsTrimmed,
            ];
        } else {
            $categories = Product::getProductCategories($product->id);
            $categories = array_map('strval', $categories);

            $data = [
                'productID' => (string) $product->id,
                'title' => $product->name[$shopLang],
                'status' => $status,
                'description' => strip_tags($product->description[$shopLang]),
                'currency' => $currency->iso_code,
                'productUrl' => $productUrl,
                'vendor' => $manufacturer->name,
                'type' => '',
                'createdAt' => $this->formatDate($product->date_add),
                'updatedAt' => $this->formatDate($product->date_upd),
                'tags' => $tagsTrimmed,
                'categoryIDs' => $categories,
                'images' => (!empty($imagesObjectArray) ? $imagesObjectArray : ''),
                'variants' => (!empty($variantsObjectArray) ? $variantsObjectArray : ''),
            ];
        }

        return $data;
    }

    public function getProductUrl($product, $attributeId, $shopId = null, $shopLang = null)
    {
        if (is_null($shopId)) {
            $shopId = Context::getContext()->shop->id;
        }
        if (is_null($shopLang)) {
            $shopLang = Context::getContext()->language->id;
        }
        $linkCategory = (new Category())->getLinkRewrite($product->id_category_default, $shopLang);
        $productUrl = (new Link())->getProductLink(
            $product,
            null,
            $linkCategory,
            null,
            $shopLang,
            $shopId,
            $attributeId
        );

        return $productUrl;
    }

    public function getImageUrl($linkRewrite, $imageId)
    {
        if (is_null($imageId)) {
            return '';
        }

        return Tools::getCurrentUrlProtocolPrefix() . (new Link())->getImageLink($linkRewrite, $imageId);
    }

    public function getCombinationImageById($id_product_attribute, $id_lang)
    {
        if (!Combination::isFeatureActive() || !$id_product_attribute) {
            return false;
        }

        $query = (new DbQuery())
            ->select('pai.`id_image`')
            ->select('pai.`id_product_attribute`')
            ->select('il.`legend`')
            ->from('product_attribute_image', 'pai')
            ->leftJoin('image_lang', 'il', 'il.`id_image` = pai.`id_image`')
            ->leftJoin('image', 'i', 'i.`id_image` = pai.`id_image`')
            ->where('pai.`id_product_attribute` = ' . (int) $id_product_attribute)
            ->where('il.`id_lang` = ' . (int) $id_lang)
            ->orderBy('i.`position`')
            ->limit(1)
        ;

        $result = Db::getInstance()->executeS($query);

        if (!$result) {
            return false;
        }

        return $result[0];
    }

    public function convertToCents($value)
    {
        return number_format((float) $value * 100., 0, '.', '');
    }

    /**
     * @param array<string, mixed> $order the order fields
     * @param bool $initialSync
     * @param bool $statusChange
     * @param int|false $id_lang
     * @param bool $fromBuyer whether this request comes from the buyer's own browser; only then do the
     *                        Omnisend cookies identify the buyer. A batch sync or a back-office action runs
     *                        in the employee's browser, whose cookies would tie the order to the employee.
     *
     * @return array<string, mixed>
     */
    public function formatOrderArray($order, $initialSync, $statusChange = false, $id_lang = false, $fromBuyer = true)
    {
        if (!$id_lang) {
            $shopLang = Context::getContext()->language->id;
        } else {
            $shopLang = $id_lang;
        }
        $shopId = isset($order['id_shop'])
            ? (int) $order['id_shop']
            : (int) Context::getContext()->shop->id;

        $customer = new Customer($order['id_customer']);
        $carrier = new Carrier($order['id_carrier'], $shopLang);

        $shippingAddress = new Address($order['id_address_delivery']);
        $billingAddress = new Address($order['id_address_invoice']);

        $taxSum = $order['total_paid_tax_incl'] - $order['total_paid_tax_excl'];

        $cartRule = new CartRule($order['id_customer']);
        if ($cartRule->reduction_percent > 0) {
            $discountValue = $cartRule->reduction_percent;
            $discountType = 'percentage';
        } elseif ($cartRule->reduction_amount > 0) {
            $discountValue = $this->convertToCents($cartRule->reduction_amount);
            $discountType = 'fixedAmount';
        } elseif ($cartRule->free_shipping) {
            $discountValue = '';
            $discountType = 'freeShipping';
        } else {
            $discountValue = null;
            $discountType = null;
        }

        $orderStateObject = new OrderState($order['current_state']);
        $paymentStatus = $this->formatPaymentStatus($orderStateObject);
        $fulfillmentStatus = $this->formatFulfillmentStatus($orderStateObject, $initialSync);

        if ($initialSync || !$fromBuyer) {
            $contactId = null;
            $attributionId = null;
        } else {
            $contactId = $this->resolveContactId();
            $attributionId = $this->resolveAttributionId();
        }

        $products = (new Order($order['id_order']))->getProducts(
            false,
            false,
            false,
            true
        );
        $productArray = [];
        foreach ($products as $product) {
            $productObject = (new Product($product['product_id']));
            $manufacturer = (new Manufacturer($productObject->id_manufacturer));
            $productUrl = $this->getProductUrl($productObject, $product['product_attribute_id'], $shopId, $shopLang);
            $imageUrl = @$this->getImageUrl($productObject->link_rewrite[$shopLang], $product['image']->id_image);
            $tags = $productObject->getTags($shopLang);
            $tagsTrimmed = array_map('trim', explode(',', $tags));
            $categories = Product::getProductCategories($productObject->id);
            $categories = array_map('strval', $categories);

            $originalPrice = $product['original_product_price'];
            /** @var TaxCalculator $taxCalculator */
            $taxCalculator = $product['tax_calculator'];
            $originalPriceWithTax = $taxCalculator->addTaxes($originalPrice);
            $discount = $originalPriceWithTax - $product['total_price_tax_incl'];

            $productArray[] = [
                'productID' => (string) $product['product_id'],
                'sku' => (string) $product['upc'],
                'variantID' => (string) $product['product_attribute_id'],
                'variantTitle' => (string) $product['product_name'],
                'title' => (string) $product['product_name'],
                'vendor' => (string) $manufacturer->name,
                'quantity' => (int) $product['product_quantity'],
                'price' => (int) $this->convertToCents($product['total_price_tax_incl']),
                'discount' => (int) $this->convertToCents($discount),
                'weight' => (int) $product['product_weight'],
                'imageUrl' => (string) $imageUrl,
                'productUrl' => (string) $productUrl,
                'tags' => $tagsTrimmed,
                'categoryIDs' => $categories,
            ];
        }

        $orderUrl = (new Link())->getPageLink(
            '',
            Tools::usingSecureMode(),
            Context::getContext()->language->id
        );

        $orderUrl .= '?controller=order-detail&id_order=' . $order['id_order'];

        $tracking_url = '';
        $trackingNumber = '';
        $orderObj = new Order($order['id_order']);
        $id_order_carrier = $orderObj->getIdOrderCarrier();
        if ($id_order_carrier) {
            $order_carrier = new OrderCarrier($id_order_carrier);
            $trackingNumber = $order_carrier->tracking_number;
            if ($trackingNumber) {
                if (!empty($carrier->url)) {
                    $tracking_url = str_replace('@', $trackingNumber, $carrier->url);
                } else {
                    $tracking_url = $trackingNumber;
                }
            }
        }

        if ($statusChange) {
            if ('refunded' === $fulfillmentStatus) {
                $data = [
                    'orderID' => (string) $order['id_order'],
                    'email' => (string) $customer->email,
                    // 'orderNumber' => (integer)'',//reference - string...
                    'cartID' => (string) $order['id_cart'],
                    'shippingMethod' => (string) $carrier->delay,
                    'trackingCode' => $trackingNumber,
                    'courierTitle' => (string) $carrier->name,
                    'courierUrl' => $tracking_url ? (string) $tracking_url : null,
                    'orderUrl' => (string) $orderUrl,
                    // 'source' => (string)'', //??
                    'tags' => [Tools::strtolower($order['payment'])],
                    'discountCode' => (string) $cartRule->code,
                    'discountValue' => $discountValue ? (int) $discountValue : null,
                    'discountType' => $discountType ? (string) $discountType : null,
                    'currency' => (string) (new Currency($order['id_currency'], null, $shopId))->iso_code,
                    'orderSum' => (int) $this->convertToCents($order['total_paid']),
                    'subTotalSum' => (int) $this->convertToCents($order['total_products_wt']),
                    'discountSum' => (int) $this->convertToCents($order['total_discounts']),
                    'taxSum' => (int) $this->convertToCents($taxSum),
                    'shippingSum' => (int) $order['total_shipping_tax_incl'],
                    'createdAt' => (string) $this->formatDate($order['date_add']),
                    'updatedAt' => (string) $this->formatDate($order['date_upd']),
                    'canceledDate' => 6 == $order['current_state'] ?
                        (string) $this->formatDate($order['date_upd']) : null,
                    'cancelReason' => (string) isset($order['note']) ? $order['note'] : null,
                    'paymentMethod' => (string) $order['payment'],
                    'paymentStatus' => (string) $paymentStatus,
                    'paymentStatusDate' => $order['invoice_date'] ?
                        (string) $this->formatDate($order['invoice_date']) : null,
                    'contactNote' => (string) (new Order($order['id_order']))->getFirstMessage(),
                    'billingAddress' => (object) $this->formatAddress($billingAddress),
                    'shippingAddress' => (object) $this->formatAddress($shippingAddress),
                    'products' => $productArray,
                ];
            } else {
                $data = [
                    'orderID' => (string) $order['id_order'],
                    'email' => (string) $customer->email,
                    // 'orderNumber' => (integer)'',//reference - string...
                    'cartID' => (string) $order['id_cart'],
                    'shippingMethod' => (string) $carrier->delay,
                    'trackingCode' => (string) $trackingNumber,
                    'courierTitle' => (string) $carrier->name,
                    'courierUrl' => $tracking_url ? (string) $tracking_url : null,
                    'orderUrl' => (string) $orderUrl,
                    // 'source' => (string)'', //??
                    'tags' => [Tools::strtolower($order['payment'])],
                    'discountCode' => (string) $cartRule->code,
                    'discountValue' => $discountValue ? (int) $discountValue : null,
                    'discountType' => $discountType ? (string) $discountType : null,
                    'currency' => (string) (new Currency($order['id_currency'], null, $shopId))->iso_code,
                    'orderSum' => (int) $this->convertToCents($order['total_paid']),
                    'subTotalSum' => (int) $this->convertToCents($order['total_products_wt']),
                    'discountSum' => (int) $this->convertToCents($order['total_discounts']),
                    'taxSum' => (int) $this->convertToCents($taxSum),
                    'shippingSum' => (int) $this->convertToCents($order['total_shipping_tax_incl']),
                    'createdAt' => (string) $this->formatDate($order['date_add']),
                    'updatedAt' => (string) $this->formatDate($order['date_upd']),
                    'canceledDate' => 6 == $order['current_state'] ?
                        (string) $this->formatDate($order['date_upd']) : null,
                    'cancelReason' => (string) isset($order['note']) ? $order['note'] : null,
                    'paymentMethod' => (string) $order['payment'],
                    'paymentStatus' => (string) $paymentStatus,
                    'paymentStatusDate' => (string) $order['invoice_date'] ?
                        $this->formatDate($order['invoice_date']) : null,
                    'fulfillmentStatus' => (string) $fulfillmentStatus,
                    'fulfillmentStatusDate' => $order['delivery_date'] ?
                        (string) $this->formatDate($order['delivery_date']) : null,
                    'contactNote' => (string) (new Order($order['id_order']))->getFirstMessage(),
                    'billingAddress' => (object) $this->formatAddress($billingAddress),
                    'shippingAddress' => (object) $this->formatAddress($shippingAddress),
                    'products' => $productArray,
                ];
            }
        } else {
            $data = [
                'orderID' => (string) $order['id_order'],
                'email' => (string) $customer->email,
                'contactID' => $contactId,
                // 'orderNumber' => (integer)'',//reference - string...
                'cartID' => (string) $order['id_cart'],
                'attributionID' => $attributionId,
                'shippingMethod' => (string) $carrier->delay,
                'trackingCode' => (string) $trackingNumber,
                'courierTitle' => (string) $carrier->name,
                'courierUrl' => $tracking_url ? (string) $tracking_url : null,
                'orderUrl' => (string) $orderUrl, // ??
                // 'source' => (string)'', //??
                'tags' => [Tools::strtolower($order['payment'])],
                'discountCode' => (string) $cartRule->code,
                'discountValue' => $discountValue ? (int) $discountValue : null,
                'discountType' => $discountType ? (string) $discountType : null,
                'currency' => (string) (new Currency($order['id_currency'], null, $shopId))->iso_code,
                'orderSum' => (int) $this->convertToCents($order['total_paid']),
                'subTotalSum' => (int) $this->convertToCents($order['total_products_wt']),
                'discountSum' => (int) $this->convertToCents($order['total_discounts']),
                'taxSum' => (int) $this->convertToCents($taxSum),
                'shippingSum' => (int) $this->convertToCents($order['total_shipping_tax_incl']),
                'createdAt' => (string) $this->formatDate($order['date_add']),
                'updatedAt' => (string) $this->formatDate($order['date_upd']),
                'canceledDate' => 6 == (string) $order['current_state'] ? $this->formatDate($order['date_upd']) : null,
                'cancelReason' => (string) isset($order['note']) ? $order['note'] : null,
                'paymentMethod' => (string) $order['payment'],
                'paymentStatus' => (string) $paymentStatus,
                'paymentStatusDate' => (string) $order['invoice_date'] ?
                    $this->formatDate($order['invoice_date']) : null,
                'fulfillmentStatus' => (string) $fulfillmentStatus,
                'fulfillmentStatusDate' => (string) $order['delivery_date'] ?
                    $this->formatDate($order['delivery_date']) : null,
                'contactNote' => (string) (new Order($order['id_order']))->getFirstMessage(),
                'billingAddress' => (object) $this->formatAddress($billingAddress),
                'shippingAddress' => (object) $this->formatAddress($shippingAddress),
                'products' => $productArray,
            ];
        }

        return $data;
    }

    public function formatPaymentStatus($orderStateObject)
    {
        if ($orderStateObject->paid) {
            $paymentStatus = 'paid';
        } else {
            if ($orderStateObject->id == Configuration::get('PS_OS_CANCELED')
                || $orderStateObject->id == Configuration::get('PS_OS_ERROR')
            ) {
                $paymentStatus = 'voided';
            } elseif ($orderStateObject->id == Configuration::get('PS_OS_REFUND')) {
                $paymentStatus = 'refunded';
            } else {
                $paymentStatus = 'awaitingPayment';
            }
        }

        return $paymentStatus;
    }

    public function formatFulfillmentStatus($orderStateObject, $initialSync)
    {
        if ($orderStateObject->delivery) {
            if ($orderStateObject->id == Configuration::get('PS_OS_PREPARATION')) {
                $fulfillmentStatus = 'inProgress';
            } elseif ($orderStateObject->id == Configuration::get('PS_OS_SHIPPING')) {
                $fulfillmentStatus = 'fulfilled';
            } else {
                $fulfillmentStatus = 'delivered';
            }

            return $fulfillmentStatus;
        }
        if ($initialSync) {
            $fulfillmentStatus = 'unfulfilled';

            return $fulfillmentStatus;
        }
        if ($orderStateObject->id == Configuration::get('PS_OS_REFUND')) {
            return 'refunded';
        }
        $fulfillmentStatus = 'unfulfilled';

        return $fulfillmentStatus;
    }

    public function formatCartArray($cartEmail, $cartObject)
    {
        $cartProducts = $cartObject->getProducts(false, false, false, false);

        $currency = Currency::getDefaultCurrency()->iso_code;

        $cartUrl = (new Link())->getPageLink(
            '',
            Tools::usingSecureMode(),
            Context::getContext()->language->id
        );

        if (version_compare(_PS_VERSION_, '1.7', '>=')) {
            /* @phpstan-ignore-next-line */
            $secureKey = Tools::hashIV(Tools::hash($cartObject->id));
        } else {
            /* @phpstan-ignore-next-line */
            $secureKey = Tools::encryptIV(Tools::encrypt($cartObject->id));
        }
        $cartUrl .= '?action=restoreCart&cartID=' . $cartObject->id . '&secureKey=' . $secureKey;

        $cartProductArray = [];
        if (!empty($cartProducts)) {
            foreach ($cartProducts as $key => $cartProduct) {
                $cartProductObject = (new Product($cartProduct['id_product']));
                $productUrl = $this->getProductUrl($cartProductObject, $cartProduct['id_product_attribute']);
                $imageUrl = $this->getImageUrl($cartProduct['link_rewrite'], $cartProduct['id_image']);
                $priceWithTaxTotal = $cartProductObject->getPriceStatic(
                    $cartProduct['id_product'],
                    true,
                    $cartProduct['id_product_attribute'],
                    2,
                    null,
                    false,
                    true,
                    1,
                    false,
                    $cartObject->id_customer,
                    $cartObject->id
                ) * $cartProduct['cart_quantity'];
                $discountTotal = $cartProductObject->getPriceStatic(
                    $cartProduct['id_product'],
                    true,
                    $cartProduct['id_product_attribute'],
                    2,
                    null,
                    true,
                    true,
                    1,
                    false,
                    $cartObject->id_customer,
                    $cartObject->id
                ) * $cartProduct['cart_quantity'];
                $cartProductArray[] = [
                    'cartProductID' => (string) $key,
                    'productID' => (string) $cartProduct['id_product'],
                    'variantID' => (string) $cartProduct['id_product_attribute'],
                    'sku' => (string) $cartProduct['upc'],
                    'title' => (string) $cartProduct['name'],
                    'description' => (string) strip_tags($cartProduct['description_short']),
                    'quantity' => (int) $cartProduct['cart_quantity'],
                    'price' => (int) $this->convertToCents($priceWithTaxTotal),
                    'oldPrice' => (int) $this->convertToCents($priceWithTaxTotal + $discountTotal),
                    'discount' => (int) $this->convertToCents($discountTotal),
                    'imageUrl' => (string) $imageUrl,
                    'productUrl' => (string) $productUrl,
                ];
            }
        }

        $data = [
            'cartID' => (string) $cartObject->id,
            'email' => $cartEmail ? (string) $cartEmail : null,
            'contactID' => $this->resolveContactId(),
            'createdAt' => (string) $this->formatDate($cartObject->date_add),
            'updatedAt' => (string) $this->formatDate($cartObject->date_upd),
            'attributionID' => $this->resolveAttributionId(),
            'currency' => $currency,
            'cartSum' => (int) $this->convertToCents($cartObject->getOrderTotal()),
            'cartRecoveryUrl' => (string) $cartUrl,
            'products' => !empty($cartProductArray) ? $cartProductArray : null,
        ];

        return $data;
    }

    public function formatViewedProductArray($idProduct)
    {
        $cartObject = Context::getContext()->cart;
        $currency = (new Currency($cartObject->id_currency))->iso_code;
        $language = (new Language($cartObject->id_lang));

        $productObject = new Product($idProduct, false, $language->id);

        $productUrl = $this->getProductUrl($productObject, $productObject->cache_default_attribute);
        $cover = Product::getCover($idProduct);
        if ($cover && isset($cover['id_image'])) {
            $imageUrl = $this->getImageUrl($productObject->link_rewrite, $cover['id_image']);
        } else {
            $imageUrl = '';
        }
        $priceWithTaxTotal = $productObject->getPriceStatic(
            $idProduct,
            true,
            $productObject->cache_default_attribute,
            2,
            null,
            false,
            true,
            1,
            false
        );
        $fullPrice = $productObject->getPriceStatic(
            $idProduct,
            true,
            $productObject->cache_default_attribute,
            2,
            null,
            false,
            false,
            1,
            false
        );

        $data = [
            'product' => [
                'id' => $idProduct,
                'currency' => $currency,
                'price' => $priceWithTaxTotal,
                'oldPrice' => $fullPrice,
                'title' => $productObject->name,
                'imageUrl' => $imageUrl,
                'url' => $productUrl,
            ],
        ];

        return $data;
    }

    public function formatStartedCheckoutArray($cartObject)
    {
        $cartProducts = $cartObject->getProducts(false, false, false, false);
        $currency = (new Currency($cartObject->id_currency))->iso_code;

        $cartUrl = (new Link())->getPageLink(
            '',
            Tools::usingSecureMode(),
            Context::getContext()->language->id
        );

        $secureKey = Tools::hashIV(Tools::hash($cartObject->id));
        $cartUrl .= '?action=restoreCart&cartID=' . $cartObject->id . '&secureKey=' . $secureKey;

        $cartProductArray = [];
        if (!empty($cartProducts)) {
            foreach ($cartProducts as $key => $cartProduct) {
                $cartProductObject = (new Product($cartProduct['id_product']));
                $productUrl = $this->getProductUrl($cartProductObject, $cartProduct['id_product_attribute']);
                $imageUrl = $this->getImageUrl($cartProduct['link_rewrite'], $cartProduct['id_image']);
                $priceWithTaxTotal = $cartProductObject->getPriceStatic(
                    $cartProduct['id_product'],
                    true,
                    $cartProduct['id_product_attribute'],
                    2,
                    null,
                    false,
                    true,
                    1,
                    false,
                    $cartObject->id_customer,
                    $cartObject->id
                ) * $cartProduct['cart_quantity'];
                $discountTotal = $cartProductObject->getPriceStatic(
                    $cartProduct['id_product'],
                    true,
                    $cartProduct['id_product_attribute'],
                    2,
                    null,
                    true,
                    true,
                    1,
                    false,
                    $cartObject->id_customer,
                    $cartObject->id
                ) * $cartProduct['cart_quantity'];

                $cartProductArray[] = [
                    'productDescription' => (string) strip_tags($cartProduct['description_short']),
                    'productDiscount' => $discountTotal,
                    'productID' => (string) $cartProduct['id_product'],
                    'productImageURL' => (string) $imageUrl,
                    'productPrice' => (int) $priceWithTaxTotal,
                    'productQuantity' => (int) $cartProduct['cart_quantity'],
                    'productSKU' => $cartProduct['reference'],
                    'productStrikeThroughPrice' => '',
                    'productTitle' => (string) $cartProduct['name'],
                    'productURL' => (string) $productUrl,
                    'productVariantID' => (string) $cartProduct['id_product_attribute'],
                    'productVariantImageURL' => (string) $imageUrl,
                ];
            }
        }

        $data = [
            'abandonedCheckoutURL' => $cartUrl,
            'cartID' => (string) $cartObject->id,
            'currency' => $currency,
            'lineItems' => !empty($cartProductArray) ? (array) $cartProductArray : null,
            'value' => (int) $cartObject->getOrderTotal(),
        ];

        return $data;
    }

    public function restoreCart()
    {
        if ('restoreCart' === Tools::getValue('action')) {
            $oldCartId = Tools::getValue('cartID');
            $oldCartSecureKey = Tools::getValue('secureKey');
            $secureKey = Tools::hashIV(Tools::hash($oldCartId));

            if (!empty($secureKey) && !empty($oldCartSecureKey)) {
                if ($secureKey === $oldCartSecureKey) {
                    $cookie = Context::getContext()->cookie;
                    /* @phpstan-ignore-next-line */
                    $cookie->id_cart = $oldCartId;
                    $url = $_SERVER['QUERY_STRING'];
                    parse_str($url, $urlArray);
                    $urlArray['action'] = 'show';
                    $url = http_build_query($urlArray);
                    Tools::redirect('cart?' . $url);
                }
            }
        }
    }

    public function setCookies()
    {
        // Only write when the PrestaShop cookie does not hold the value yet, so a plain page
        // view does not put a Set-Cookie header on every response.
        $contactId = $this->resolveContactId();
        if (null !== $contactId && $contactId !== $this->getMirroredCookie('omnisendContactID')) {
            $this->setContactCookie($contactId);
        }

        $attributionId = $this->resolveAttributionId();
        if (null !== $attributionId && $attributionId !== $this->getMirroredCookie('omnisendAttributionID')) {
            $this->setAttributionCookie($attributionId);
        }
    }

    /**
     * Value currently mirrored in the PrestaShop cookie, empty string when there is none.
     *
     * @param string $name
     *
     * @return string
     */
    protected function getMirroredCookie($name)
    {
        $context = Context::getContext();

        return isset($context->cookie->{$name}) ? (string) $context->cookie->{$name} : '';
    }

    /**
     * Resolve the Omnisend contact ID of the current visitor.
     *
     * The Omnisend snippet writes `omnisendContactID` into a plain browser cookie the moment
     * the visitor becomes identifiable (popup subscribe, form, e-mail click). setCookies()
     * mirrors that value into the PrestaShop cookie, but it only runs in displayHeader - which
     * happens after postProcess - so anything reacting to a cart change in the same request
     * (actionCartSave) did not see the mirrored value yet, and the first cart action after
     * subscribing was treated as anonymous. Reading the request cookie as well makes the
     * identity usable straight away.
     *
     * @return string|null contact ID, or null when the visitor is not identifiable
     */
    public function resolveContactId()
    {
        $context = Context::getContext();

        $candidates = [
            Tools::getValue('omnisendContactID'),
            isset($context->cookie->omnisendContactID) ? $context->cookie->omnisendContactID : null,
            filter_input(INPUT_COOKIE, 'omnisendContactID'),
        ];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $candidate = trim($candidate);
            if (preg_match('/^[a-zA-Z0-9_-]{' . self::CONTACT_ID_LENGTH . '}$/', $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolve the Omnisend attribution ID of the current visitor.
     *
     * Same one-request delay as the contact ID, see resolveContactId().
     *
     * @return string|null attribution ID, or null when there is none
     */
    public function resolveAttributionId()
    {
        $context = Context::getContext();

        $candidates = [
            Tools::getValue('omnisendAttributionID'),
            isset($context->cookie->omnisendAttributionID) ? $context->cookie->omnisendAttributionID : null,
            filter_input(INPUT_COOKIE, 'omnisendAttributionID'),
        ];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $candidate = trim($candidate);
            if (preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/', $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function setContactCookie($contact_id)
    {
        $context = Context::getContext();
        /* @phpstan-ignore-next-line */
        $context->cookie->omnisendContactID = $contact_id;
        // The path has to be explicit: without it the browser scopes the cookie to the
        // directory of the current URL, so a product page would create a second, narrower
        // `omnisendContactID` next to the one the snippet set for the whole domain.
        setcookie('omnisendContactID', $contact_id, $this->getCookieExpiration(), '/');
    }

    public function getCookieExpiration()
    {
        return time() + 1728000;
    }

    public function setAttributionCookie($attribution_id)
    {
        $context = Context::getContext();
        /* @phpstan-ignore-next-line */
        $context->cookie->omnisendAttributionID = $attribution_id;
        setcookie('omnisendAttributionID', $attribution_id, $this->getCookieExpiration(), '/');
    }

    public function resetCookies()
    {
        $context = Context::getContext();
        $expire = time() - 3600;
        $path = '/';
        $domain = '.' . $context->shop->domain;

        unset($context->cookie->omnisendContactID);
        setcookie('omnisendContactID', '', $expire, $path, $domain);
        // Host-only, path '/': what setContactCookie() writes. A cookie is only replaced when
        // the name, the path and the domain all match, so the domain-wide delete above does
        // not reach it.
        setcookie('omnisendContactID', '', $expire, $path);
        setcookie('omnisendContactID', '', $expire);

        unset($context->cookie->omnisendAttributionID);
        setcookie('omnisendAttributionID', '', $expire, $path, $domain);
        setcookie('omnisendAttributionID', '', $expire, $path);
        setcookie('omnisendAttributionID', '', $expire);

        setcookie('omnisendAnonymousID', '', $expire, $path, $domain);
        setcookie('omnisendSessionID', '', $expire, $path, $domain);
        setcookie('soundest-views', '', $expire, $path, $domain);
        setcookie('soundestID', '', $expire, $path, $domain);
    }
}
