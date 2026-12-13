<?php

declare(strict_types=1);

namespace App\Libraries\Nano;

/**
 * Keeps the sale edit form (Sales::postSave) from changing a Nano payment.
 *
 * A Nano payment row is only ever written by the register, after its block was
 * read from the operator's node and claimed in the ledger. The edit form has no
 * node check, so it must neither alter a stored Nano row (its type, amount or
 * refund, including turning it into a non-cash refund or deleting it with a zero
 * amount) nor turn any other row into a Nano one. The form already shows Nano
 * rows read-only; this is the server-side check behind that, since a posted form
 * can carry anything.
 *
 * A row is known as Nano by its type label, or - when the caller passes the
 * claims ledger lookup - by a reference code that is a block hash the register
 * claimed. The second check does not depend on the label, so a Nano row stored
 * under another language's label, or a label renamed later, is still guarded.
 *
 * Pure: it takes the stored rows, the rows about to be saved and an optional
 * lookup, and touches no database, so it is unit tested on its own.
 */
final class SaleEditGuard
{
    /** Amounts are DECIMAL(15,2) in sales_payments; anything closer is equal. */
    private const EPSILON = 0.000001;

    /**
     * @param list<array<string, mixed>> $storedRows     the sale's rows from sales_payments
     * @param list<array<string, mixed>> $postedRows     the rows postSave is about to save (payment_id, payment_type, payment_amount, cash_refund, cash_adjustment, reference_code)
     * @param string                     $nanoType       the Nano payment type label, lang('Sales.nano')
     * @param int                        $newEntry       the id that marks a new row (NEW_ENTRY)
     * @param (callable(string): bool)|null $isClaimedBlock given an upper-case 64-hex block hash, whether the claims ledger holds it
     *
     * @return string|null null when the edit leaves every Nano row as stored, otherwise why it is refused
     */
    public static function refusal(array $storedRows, array $postedRows, string $nanoType, int $newEntry, ?callable $isClaimedBlock = null): ?string
    {
        $stored = [];
        foreach ($storedRows as $row) {
            $stored[(int) $row['payment_id']] = $row;
        }

        foreach ($postedRows as $row) {
            $id = (int) ($row['payment_id'] ?? $newEntry);
            $postedType = (string) ($row['payment_type'] ?? '');
            $before = $id === $newEntry ? null : ($stored[$id] ?? null);

            // An existing id that is not one of this sale's rows is refused
            // whatever its type: Sale::update writes by payment id, so it could
            // otherwise reach a row of another sale, a Nano row included.
            if ($id !== $newEntry && $before === null) {
                return 'payment ' . $id . ' is not a payment of this sale';
            }

            $wasNano = $before !== null && self::isNanoRow($before, $nanoType, $isClaimedBlock);

            if (!$wasNano && !self::isNanoRow($row, $nanoType, $isClaimedBlock)) {
                continue;
            }

            if ($id === $newEntry) {
                if (self::isZero($row['payment_amount'] ?? 0)) {
                    continue; // an empty "new payment" line is never saved
                }
                return 'a Nano payment is only taken in the register, where its block is verified';
            }

            if (!$wasNano) {
                return 'payment ' . $id . ' cannot be changed into a Nano payment without its block';
            }

            // Compared with the stored row, not with today's label: a row saved
            // under another label keeps the label it was saved with.
            if ($postedType !== (string) ($before['payment_type'] ?? '')
                || !self::same($row['payment_amount'] ?? 0, $before['payment_amount'] ?? 0)
                || !self::same($row['cash_refund'] ?? 0, $before['cash_refund'] ?? 0)
                || (int) ($row['cash_adjustment'] ?? 0) !== (int) ($before['cash_adjustment'] ?? 0)) {
                return 'payment ' . $id . ' was verified on the Nano network and cannot be edited here';
            }
        }

        return null;
    }

    /**
     * Whether a payment row is a Nano payment: its type is the Nano label, or
     * its reference code is a block hash held in the claims ledger.
     *
     * @param array<string, mixed>           $row
     * @param (callable(string): bool)|null  $isClaimedBlock
     */
    public static function isNanoRow(array $row, string $nanoType, ?callable $isClaimedBlock = null): bool
    {
        if ((string) ($row['payment_type'] ?? '') === $nanoType) {
            return true;
        }

        if ($isClaimedBlock === null) {
            return false;
        }

        $reference = strtoupper(trim((string) ($row['reference_code'] ?? '')));

        return preg_match('/^[0-9A-F]{64}$/', $reference) === 1 && $isClaimedBlock($reference) === true;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return abs((float) $a - (float) $b) < self::EPSILON;
    }

    private static function isZero(mixed $a): bool
    {
        return abs((float) $a) < self::EPSILON;
    }
}
