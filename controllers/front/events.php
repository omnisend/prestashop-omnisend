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

include_once dirname(__FILE__) . '/../../classes/OmnisendSyncEntity.php';
include_once dirname(__FILE__) . '/../../classes/OmnisendSync.php';

class PrOmnisendEventsModuleFrontController extends ModuleFrontController
{
    /**
     * The events this controller answers, mapped to their handler.
     *
     * Dispatching on the raw 'action' parameter allowed any method name to be built from user input.
     */
    protected const ACTIONS = [
        'viewedProduct' => 'ajaxProcessViewedProduct',
        'startedCheckout' => 'ajaxProcessStartedCheckout',
    ];

    protected $omnisendApi;

    public function postProcess()
    {
        $this->omnisendApi = new OmnisendTools();

        $action = (string) Tools::getValue('action');

        if (Tools::isSubmit('ajax') && isset(self::ACTIONS[$action])) {
            $this->{self::ACTIONS[$action]}();
        }
        exit;
    }

    public function ajaxProcessViewedProduct()
    {
        try {
            $idProduct = Tools::getValue('id_product');
            if (!Validate::isInt($idProduct)) {
                throw new InvalidArgumentException('Invalid id product');
            }

            $eventArray = $this->omnisendApi->formatViewedProductArray($idProduct);
            exit(json_encode([
                'errors' => false,
                // Omnisend reads properties.product, so this must be the object itself, not a list
                'properties' => $eventArray,
            ]));
        } catch (InvalidArgumentException $e) {
            exit(json_encode([
                'errors' => true,
                'message' => $e->getMessage(),
            ]));
        }
    }

    public function ajaxProcessStartedCheckout()
    {
        try {
            $email = Tools::getValue('email');
            if (!Validate::isEmail($email)) {
                throw new InvalidArgumentException('Invalid email');
            }

            if (!Validate::isLoadedObject($this->context->cart)) {
                throw new InvalidArgumentException('No cart');
            }

            if (!$this->mayTrackCheckout($this->context->cart)) {
                throw new InvalidArgumentException('Contact is not synced');
            }

            $eventArray = $this->omnisendApi->formatStartedCheckoutArray($this->context->cart);
            exit(json_encode([
                'errors' => false,
                'properties' => $eventArray,
                'contact' => [
                    'email' => $email,
                ],
            ]));
        } catch (InvalidArgumentException $e) {
            exit(json_encode([
                'errors' => true,
                'message' => $e->getMessage(),
            ]));
        }
    }

    /**
     * Whether "Disable sync for nonSubscribed contacts" lets this checkout reach Omnisend.
     *
     * The same rule as the cart sync: with the setting on, only a known customer who is not
     * nonSubscribed is tracked. A guest typing an e-mail has no subscription status yet, so the
     * checkout is not sent for them.
     *
     * @param Cart $cart
     *
     * @return bool
     */
    protected function mayTrackCheckout(Cart $cart)
    {
        if (!PrOmnisend::shouldCustomerSyncByDefault((int) $cart->id_shop)) {
            return true;
        }

        $customer = new Customer((int) $cart->id_customer);

        return Validate::isLoadedObject($customer)
            && 'nonSubscribed' !== $this->omnisendApi->formatContactArray($customer)['status'];
    }
}
