<?php
/**
 * Buyer status page decision helper.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

use Paymos\Plugin\EnvironmentGuard;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * What the buyer's status page (controllers/front/pending.php) shows.
 *
 * Three cases, and the order state cannot tell all of them apart:
 *   - failed: the hand-off to Paymos failed (PS_OS_ERROR or FAILED_PARAM from
 *     validation.php when invoice creation failed before redirect);
 *   - review: validation.php refused to replace an invoice it could not prove
 *     closed (BUG-166) and says so with REVIEW_PARAM. The order is in
 *     PAYMOS_OS_MANUAL_REVIEW, but OrderMapper puts orders there too when a
 *     completed payment fails the amount guard, so the flag decides (BUG-190);
 *   - processing: everything else.
 *
 * The resume link re-offers the stored invoice to a buyer who closed the
 * Paymos checkout too soon. It is never offered on the review or failed branch
 * or for an order under manual review.
 */
final class PendingPage
{
    /** Query parameter validation.php adds on a blocked replacement. */
    const REVIEW_PARAM = 'paymos_review';

    /** Query parameter validation.php adds when invoice creation failed. */
    const FAILED_PARAM = 'paymos_failed';

    const VIEW_FAILED = 'failed';
    const VIEW_REVIEW = 'review';
    const VIEW_PROCESSING = 'processing';

    /**
     * @param int                       $currentStateId      The order's current state.
     * @param int                       $errorStateId        PS_OS_ERROR.
     * @param int                       $manualReviewStateId PAYMOS_OS_MANUAL_REVIEW.
     * @param bool                      $replacementBlocked  REVIEW_PARAM was set.
     * @param array<string, mixed>|null $invoice             The stored invoice row, if any.
     * @param bool                      $checkoutFailed      FAILED_PARAM was set.
     * @param string|null               $activeMode          Active shop PAYMOS_MODE ('sandbox'|'live'|''); null skips environment check for legacy callers.
     * @return array{view: string, resume_url: string}
     */
    public static function decide($currentStateId, $errorStateId, $manualReviewStateId, $replacementBlocked, $invoice, $checkoutFailed = false, $activeMode = null)
    {
        if ($replacementBlocked) {
            return array('view' => self::VIEW_REVIEW, 'resume_url' => '');
        }

        if ($checkoutFailed || ((int) $errorStateId > 0 && (int) $currentStateId === (int) $errorStateId)) {
            return array('view' => self::VIEW_FAILED, 'resume_url' => '');
        }

        $resumeUrl = '';
        $environmentAllowed = $activeMode === null
            || EnvironmentGuard::isSettlementAllowed(
                is_array($invoice) && array_key_exists('environment', $invoice) ? $invoice['environment'] : null,
                $activeMode
            );
        if ($environmentAllowed
            && (int) $currentStateId !== (int) $manualReviewStateId
            && is_array($invoice)
            && !empty($invoice['payment_url'])
            && self::isResumable(isset($invoice['status']) ? (string) $invoice['status'] : '')) {
            $resumeUrl = (string) $invoice['payment_url'];
        }

        return array('view' => self::VIEW_PROCESSING, 'resume_url' => $resumeUrl);
    }

    /**
     * A stored invoice is resumable only while it is still open — not in any
     * final status. Once paid/underpaid/expired/cancelled, re-offering the pay
     * URL would be misleading.
     */
    private static function isResumable($status)
    {
        $final = array('paid', 'paid_over', 'underpaid', 'expired', 'cancelled', 'creating');

        return $status !== '' && !in_array(strtolower(trim($status)), $final, true);
    }
}
