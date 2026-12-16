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

class AdminOmnisendConfigurationController extends ModuleAdminController
{
    public function __construct()
    {
        $this->bootstrap = true;
        $this->lang = false;

        parent::__construct();

        Tools::redirectAdmin($this->getAdminLink('AdminModules', ['configure' => 'promnisend']));
    }

    protected function getAdminLink($controller, $params = [], $withToken = true)
    {
        if (version_compare(_PS_VERSION_, '1.7', '>=')) {
            return $this->context->link->getAdminLink($controller, $withToken, [], $params);
        }

        $link = $this->context->link->getAdminLink($controller, $withToken);
        foreach ($params as $key => $value) {
            $link .= '&' . $key . '=' . $value;
        }

        return $link;
    }
}
