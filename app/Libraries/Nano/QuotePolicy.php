<?php

declare(strict_types=1);

namespace App\Libraries\Nano;

/**
 * Two register decisions about a Nano quote, kept apart from the controller
 * so they unit-test with no framework, database or session.
 *
 * - A quote already stored with the sale is shown again unchanged while the
 *   amount due is the same: the payer may already have sent that exact block,
 *   so pricing it again at a newer XNO price would orphan it.
 * - A sale takes one Nano payment. The register keys payments by type, so a
 *   second Nano block would be added into the first row and its hash lost; it
 *   is refused before the node read and the durable claim, so no block is
 *   ever claimed without being recorded on the sale.
 */
final class QuotePolicy
{
    /**
     * True when $quote is a complete stored quote for exactly $amountDue.
     *
     * @param array<string, mixed>|null $quote
     */
    public static function reusable(?array $quote, string $amountDue): bool
    {
        if ($quote === null || !isset($quote['order_ref'], $quote['price_raw'], $quote['amount_due'])) {
            return false;
        }

        if ((string) $quote['order_ref'] === '' || !Amount::isRaw((string) $quote['price_raw'])) {
            return false;
        }

        $stored = self::normalizeDecimal((string) $quote['amount_due']);
        $current = self::normalizeDecimal($amountDue);

        return $stored !== null && $stored === $current;
    }

    /**
     * True when the sale's payments already hold a Nano payment.
     *
     * @param array<string, array<string, mixed>> $payments the register's payments, keyed by type
     */
    public static function hasNanoPayment(array $payments, string $nanoType): bool
    {
        foreach ($payments as $key => $payment) {
            if ((string) $key === $nanoType || (string) ($payment['payment_type'] ?? '') === $nanoType) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the Nano quote saved with a suspended sale may be forgotten after
     * the sale was cancelled or discarded. Only when the sale's status, read
     * back after the change, is known and is no longer suspended: if the status
     * change did not land, or the row could not be read, the sale can still be
     * unsuspended, and a payer's block needs its quote then.
     */
    public static function mayDiscardSavedQuote(?int $statusAfter, int $suspended): bool
    {
        return $statusAfter !== null && $statusAfter !== $suspended;
    }

    /**
     * A non-negative plain decimal with leading and trailing zeros removed
     * ("01.50" -> "1.5", "2.00" -> "2"), or null for anything else, so two
     * amounts compare exactly with no float.
     */
    private static function normalizeDecimal(string $value): ?string
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?$/', trim($value), $m) !== 1) {
            return null;
        }

        $int = ltrim($m[1], '0');
        $frac = rtrim($m[2] ?? '', '0');
        $int = $int === '' ? '0' : $int;

        return $frac === '' ? $int : $int . '.' . $frac;
    }
}
