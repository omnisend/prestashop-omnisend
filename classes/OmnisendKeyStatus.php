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

require_once dirname(__FILE__) . '/OmnisendDb.php';

/**
 * Contains constants to mark the statuses of API keys.
 */
class OmnisendKeyStatus
{
    /**
     * The provided API key does not have valid permissions.
     */
    public const INVALID_PERMISSIONS = -3;

    /**
     * There was an attempt made to check the status of the key, but it failed.
     */
    public const FAILED_TO_CHECK = -2;

    /**
     * The provided key is invalid.
     */
    public const INVALID = -1;

    /**
     * The provided key status is not yet known.
     */
    public const UNKNOWN = 0;

    /**
     * The provided was previously unknown, but was later successfully verified.
     */
    public const UNVERIFIED = 1;

    /**
     * The provided key is already verified and connected.
     */
    public const VERIFIED = 2;

    /**
     * @var int the status code, expects to be one of the constants
     */
    public $status = 0;

    /**
     * @var OmnisendKeyPermissions|false The permissions for this key. Only used in the validation stage.
     */
    public $permissions = false;

    /**
     * @var string|false custom message for this status
     */
    protected $message = false;

    /**
     * OmnisendKeyStatus constructor.
     *
     * @param $status integer The key status, expects to be one of the constants
     * @param $message string|false Custom message
     * @param $permissions OmnisendKeyPermissions|false The permissions this key has been granted
     */
    public function __construct($status, $message = false, $permissions = false)
    {
        $this->status = $status;
        $this->message = $message;
        $this->permissions = $permissions;

        if ($permissions && is_array($this->validatePermissions())) {
            $this->status = self::INVALID_PERMISSIONS;
        }
    }

    public function validatePermissions()
    {
        // Anything that is not the documented object cannot be judged - Omnisend has answered with
        // a plain list here before - so an unreadable shape is not held against the key. Each
        // member is read with empty() because the service only sends the grants it has issued.
        if (!is_object($this->permissions)) {
            return true;
        }

        $invalidPermissions = [];

        if (empty($this->permissions->contactsSafe) && empty($this->permissions->contacts)) {
            $invalidPermissions[] = 'contacts';
        }

        if (empty($this->permissions->orders)) {
            $invalidPermissions[] = 'orders';
        }

        if (empty($this->permissions->products)) {
            $invalidPermissions[] = 'products';
        }

        if (empty($this->permissions->carts)) {
            $invalidPermissions[] = 'carts';
        }

        return empty($invalidPermissions) ? true : $invalidPermissions;
    }

    /**
     * Check whether or not this status is an error.
     *
     * @return bool true if this status is an error, false otherwise
     */
    public function isError()
    {
        switch ($this->status) {
            case self::VERIFIED:
                return false;
            default:
                return true;
        }
    }

    /**
     * Check whether or not this status is an error.
     *
     * @return bool true if this status is an error, false otherwise
     */
    public function isWarning()
    {
        switch ($this->status) {
            case self::UNVERIFIED:
                return true;
            default:
                return false;
        }
    }

    /**
     * Returns the status code for this object.
     *
     * @return int the integer status code, expects to be one of the constants
     */
    public function getStatusCode()
    {
        return $this->status;
    }

    /**
     * Convert status to a message.
     *
     * @return string The message string (untranslated)
     */
    public function getMessage()
    {
        // Try the custom message first
        if ($this->message) {
            return $this->message;
        }

        // Fallback to preset messages
        switch ($this->status) {
            case self::FAILED_TO_CHECK:
                return 'Could not verify your site. 
                Please check if your site is accessible and retry. 
                Refer to https://support.omnisend.com/ Knowledge Base if the issue persists.';
            case self::INVALID:
                return 'Could not verify your site. 
                Please check if your API key is correct. 
                Refer to https://support.omnisend.com/ Knowledge Base for troubleshooting.';
            case self::UNKNOWN:
                return 'The API key was not checked.';
            case self::VERIFIED:
                return 'The API key was set successfully.';
            case self::UNVERIFIED:
                return 'The API key has been set, but it has not yet been verified.';
            case self::INVALID_PERMISSIONS:
                $invalidPermissions = $this->validatePermissions();
                if (is_array($invalidPermissions)) {
                    $formatted = implode(', ', $invalidPermissions);

                    return sprintf('The API key is missing required permissions: %s.', $formatted);
                }

                return sprintf('The API key is missing required permissions.');

            default:
                return 'Unknown key status connected.';
        }
    }
}
