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

    /** How many earlier quotes of one sale stay creditable after a re-price. */
    public const KEEP_EARLIER = 3;

    /**
     * The quote to store when $new replaces $old for the same sale: $new, with
     * the quotes the payer was shown before it under 'earlier' (newest first,
     * at most KEEP_EARLIER, malformed ones dropped). A payer may already have
     * sent the block an earlier quote asked for, so a re-price (the sale's
     * amount changed, or the XNO price did) must not orphan it.
     *
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>      $new
     * @return array<string, mixed>
     */
    public static function supersede(?array $old, array $new): array
    {
        $earlier = [];
        // Earlier quotes are kept only for the same order reference: the
        // representative of each block commits to it, so a quote of another
        // order could never be paid under this one.
        if ($old !== null && isset($old['order_ref'], $new['order_ref']) && (string) $old['order_ref'] === (string) $new['order_ref']) {
            $own = self::entry($old);
            if ($own !== null) {
                $earlier[] = $own;
            }
            foreach (self::earlierOf($old) as $entry) {
                $earlier[] = $entry;
            }
        }

        $kept = [];
        $newEntry = self::entry($new);
        foreach ($earlier as $entry) {
            if ($newEntry !== null && self::sameQuote($entry, $newEntry)) {
                continue;
            }
            foreach ($kept as $k) {
                if (self::sameQuote($k, $entry)) {
                    continue 2;
                }
            }
            $kept[] = $entry;
            if (count($kept) >= self::KEEP_EARLIER) {
                break;
            }
        }

        unset($new['earlier']);
        if ($kept !== []) {
            $new['earlier'] = $kept;
        }

        return $new;
    }

    /**
     * The valid earlier quotes stored with $quote (see supersede()).
     *
     * @param array<string, mixed> $quote
     * @return list<array{price_raw: string, amount_due: string, account?: string}>
     */
    public static function earlierOf(array $quote): array
    {
        if (!isset($quote['earlier']) || !is_array($quote['earlier'])) {
            return [];
        }

        $out = [];
        foreach ($quote['earlier'] as $item) {
            $entry = is_array($item) ? self::entry($item) : null;
            if ($entry !== null) {
                $out[] = $entry;
            }
            if (count($out) >= self::KEEP_EARLIER) {
                break;
            }
        }

        return $out;
    }

    /**
     * The quotes a block entered for this sale may pay, in the order they are
     * checked: the current one, then the earlier ones, newest first. Each is
     * credited at its own sale-currency amount, the value its block carries.
     *
     * @param array<string, mixed> $quote
     * @return list<array{price_raw: string, amount_due: string, account?: string}>
     */
    public static function candidates(array $quote): array
    {
        $out = [];
        $own = self::entry($quote);
        if ($own !== null) {
            $out[] = $own;
        }

        return array_merge($out, self::earlierOf($quote));
    }

    /**
     * One quote reduced to what verifies and credits it, or null when it is
     * not a usable quote.
     *
     * @param array<string, mixed> $quote
     * @return array{price_raw: string, amount_due: string, account?: string}|null
     */
    private static function entry(array $quote): ?array
    {
        if (!isset($quote['price_raw'], $quote['amount_due']) || !is_scalar($quote['price_raw']) || !is_scalar($quote['amount_due'])) {
            return null;
        }

        $raw = (string) $quote['price_raw'];
        $due = (string) $quote['amount_due'];
        if (!Amount::isRaw($raw) || Amount::normalizeRaw($raw) === '0' || self::normalizeDecimal($due) === null) {
            return null;
        }

        $entry = ['price_raw' => Amount::normalizeRaw($raw), 'amount_due' => $due];
        if (isset($quote['account']) && is_string($quote['account']) && $quote['account'] !== '') {
            $entry['account'] = $quote['account'];
        }

        return $entry;
    }

    /**
     * @param array{price_raw: string, amount_due: string, account?: string} $a
     * @param array{price_raw: string, amount_due: string, account?: string} $b
     */
    private static function sameQuote(array $a, array $b): bool
    {
        return $a['price_raw'] === $b['price_raw'] && ($a['account'] ?? null) === ($b['account'] ?? null);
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
