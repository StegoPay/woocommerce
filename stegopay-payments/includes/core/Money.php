<?php
/**
 * Decimal money maths on strings (bcmath), so amounts never pass through floats.
 */

namespace StegoPay\Woo;

final class Money
{
    /** "12.3" -> "12.30"; refuses anything that isn't a plain non-negative decimal. */
    public static function norm($v, int $dp = 2): string
    {
        $s = trim((string) $v);
        if (!preg_match('/^\d+(\.\d+)?$/', $s)) {
            throw new \InvalidArgumentException("not an amount: " . $s);
        }
        return self::round($s, $dp);
    }

    /** Half-up rounding to $dp decimals. */
    public static function round(string $v, int $dp = 2): string
    {
        $neg = strpos($v, '-') === 0;
        $abs = $neg ? substr($v, 1) : $v;
        $half = '0.' . str_repeat('0', $dp) . '5';
        $r = bcadd($abs, $half, $dp);
        if ($neg && bccomp($r, '0', $dp) !== 0) {
            return '-' . $r;
        }
        return $r;
    }

    public static function cmp(string $a, string $b, int $dp = 2): int
    {
        return bccomp($a, $b, $dp);
    }

    /** amount × rate (US dollars per unit of the store currency), rounded half-up. */
    public static function toUsd(string $amount, string $rate, int $dp = 2): string
    {
        if (!preg_match('/^\d+(\.\d+)?$/', $rate) || bccomp($rate, '0', 10) <= 0) {
            throw new \InvalidArgumentException("bad exchange rate");
        }
        return self::round(bcmul($amount, $rate, 20), $dp);
    }
}
