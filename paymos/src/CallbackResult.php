<?php
/**
 * Value object representing the HTTP outcome of a Paymos webhook callback.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class CallbackResult
{
    /** @var int */
    private $statusCode;

    /** @var string */
    private $body;

    /** @var bool */
    private $duplicate;

    public function __construct($statusCode, $body, $duplicate = false)
    {
        $this->statusCode = (int) $statusCode;
        $this->body = (string) $body;
        $this->duplicate = (bool) $duplicate;
    }

    public function statusCode()
    {
        return $this->statusCode;
    }

    public function body()
    {
        return $this->body;
    }

    public function isDuplicate()
    {
        return $this->duplicate;
    }
}
