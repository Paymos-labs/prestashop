<?php
/**
 * User-facing exception for intercepted native PrestaShop refund commands.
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

if (interface_exists('PrestaShop\\PrestaShop\\Core\\Module\\Exception\\ModuleErrorInterface')) {
    if (class_exists('PrestaShop\\PrestaShop\\Core\\Domain\\Order\\Exception\\OrderException')) {
        /**
         * Implements ModuleErrorInterface and extends OrderException so
         * PrestaShop 8/9 Back Office OrderController displays the real message
         * instead of a generic "[RuntimeException code 0]" alert.
         */
        class RefundBlockedException extends \PrestaShop\PrestaShop\Core\Domain\Order\Exception\OrderException implements \PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorInterface
        {
        }
    } else {
        class RefundBlockedException extends \RuntimeException implements \PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorInterface
        {
        }
    }
} elseif (class_exists('PrestaShop\\PrestaShop\\Core\\Domain\\Order\\Exception\\OrderException')) {
    class RefundBlockedException extends \PrestaShop\PrestaShop\Core\Domain\Order\Exception\OrderException
    {
    }
} else {
    class RefundBlockedException extends \RuntimeException
    {
    }
}
