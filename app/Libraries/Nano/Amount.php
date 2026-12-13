<?php

declare(strict_types=1);

namespace App\Libraries\Nano;

use InvalidArgumentException;

/**
 * Nano amounts in raw, the only integer unit the protocol settles in:
 * 1 XNO = 10^30 raw. Every amount the adapter checks is derived here from the
 * sale total and the operator's price, never a restated constant, and every
 * comparison is integer string math so no amount is ever rounded through a
 * float. Pure: no dependency and no network, so it unit-tests on its own.
 */
final class Amount
{
    public const RAW_DECIMALS = 30;

    /**
     * Raw for a decimal XNO amount ("0.05" -> "50000000000000000000000000000").
     * More than 30 fractional digits is below one raw and is refused rather
     * than silently truncated.
     */
    public static function xnoToRaw(string $xno): string
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?$/', trim($xno), $m) !== 1) {
            throw new InvalidArgumentException('A XNO amount is a non-negative decimal.');
        }

        $fraction = $m[2] ?? '';
        if (strlen($fraction) > self::RAW_DECIMALS) {
            throw new InvalidArgumentException('A XNO amount cannot be finer than one raw (10^-30 XNO).');
        }

        $digits = $m[1] . str_pad($fraction, self::RAW_DECIMALS, '0');
        $digits = ltrim($digits, '0');

        return $digits === '' ? '0' : $digits;
    }

    /**
     * The decimal XNO amount for an integer raw amount, the exact inverse of
     * xnoToRaw() ("50000000000000000000000000000" -> "0.05"), with no float.
     * Used to show a stored quote again without pricing it a second time.
     */
    public static function rawToXno(string $raw): string
    {
        $digits = str_pad(self::normalizeRaw($raw), self::RAW_DECIMALS + 1, '0', STR_PAD_LEFT);
        $intPart = ltrim(substr($digits, 0, -self::RAW_DECIMALS), '0');
        $fracPart = rtrim(substr($digits, -self::RAW_DECIMALS), '0');

        $intPart = $intPart === '' ? '0' : $intPart;

        return $fracPart === '' ? $intPart : $intPart . '.' . $fracPart;
    }

    /**
     * Exact product of two non-negative decimal strings, returned as a decimal
     * string with no float anywhere. Used to turn a sale total and a price
     * (XNO per one unit of the sale currency) into the XNO amount owed.
     */
    public static function multiplyDecimals(string $a, string $b): string
    {
        [$ai, $af] = self::split($a);
        [$bi, $bf] = self::split($b);

        $product = self::multiplyIntegers($ai . $af, $bi . $bf);
        $scale = strlen($af) + strlen($bf);

        if ($scale === 0) {
            return $product;
        }

        $product = str_pad($product, $scale + 1, '0', STR_PAD_LEFT);
        $intPart = ltrim(substr($product, 0, -$scale), '0');
        $fracPart = rtrim(substr($product, -$scale), '0');

        $intPart = $intPart === '' ? '0' : $intPart;

        return $fracPart === '' ? $intPart : $intPart . '.' . $fracPart;
    }

    /**
     * True when the integer raw string $paid is >= $required, both validated.
     */
    public static function atLeast(string $paid, string $required): bool
    {
        return self::compareIntegers(self::normalizeRaw($paid), self::normalizeRaw($required)) >= 0;
    }

    public static function equals(string $a, string $b): bool
    {
        return self::normalizeRaw($a) === self::normalizeRaw($b);
    }

    /**
     * A node reports an amount as an integer raw string of up to 39 digits.
     * Anything else (a float, a negative, over 39 digits) is not a raw amount.
     */
    public static function isRaw(string $value): bool
    {
        return preg_match('/^\d{1,39}$/', trim($value)) === 1;
    }

    public static function normalizeRaw(string $value): string
    {
        if (!self::isRaw($value)) {
            throw new InvalidArgumentException('A raw amount is an integer of 1 to 39 digits.');
        }

        $digits = ltrim(trim($value), '0');

        return $digits === '' ? '0' : $digits;
    }

    /**
     * @return array{0: string, 1: string} integer part, fractional part
     */
    private static function split(string $value): array
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?$/', trim($value), $m) !== 1) {
            throw new InvalidArgumentException('A decimal amount is a non-negative decimal.');
        }

        return [$m[1], $m[2] ?? ''];
    }

    private static function multiplyIntegers(string $a, string $b): string
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if ($a === '' || $b === '') {
            return '0';
        }

        $result = array_fill(0, strlen($a) + strlen($b), 0);
        $aDigits = array_reverse(str_split($a));
        $bDigits = array_reverse(str_split($b));

        foreach ($aDigits as $i => $da) {
            foreach ($bDigits as $j => $db) {
                $result[$i + $j] += (int) $da * (int) $db;
                $result[$i + $j + 1] += intdiv($result[$i + $j], 10);
                $result[$i + $j] %= 10;
            }
        }

        $out = ltrim(implode('', array_reverse($result)), '0');

        return $out === '' ? '0' : $out;
    }

    private static function compareIntegers(string $a, string $b): int
    {
        if (strlen($a) !== strlen($b)) {
            return strlen($a) <=> strlen($b);
        }

        return strcmp($a, $b);
    }
}
