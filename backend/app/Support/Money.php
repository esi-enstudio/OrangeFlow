<?php

namespace App\Support;

final class Money
{
    public static function toCents(string $amount): int
    {
        $normalized = self::normalize($amount);

        return (int) bcmul($normalized, '100', 0);
    }

    public static function fromCents(int $cents): string
    {
        return bcdiv((string) $cents, '100', 2);
    }

    public static function normalize(string $amount): string
    {
        $normalized = trim($amount);

        if ($normalized === '') {
            return '0.00';
        }

        if (str_starts_with($normalized, '+')) {
            $normalized = substr($normalized, 1);
        }

        if (str_starts_with($normalized, '.')) {
            $normalized = '0'.$normalized;
        } elseif (str_starts_with($normalized, '-.')) {
            $normalized = '-0'.substr($normalized, 1);
        }

        return bcadd($normalized, '0', 2);
    }

    public static function compare(string $first, string $second): int
    {
        return bccomp(self::normalize($first), self::normalize($second), 2);
    }

    public static function subtract(string $amount, string $subtract): string
    {
        return bcsub(self::normalize($amount), self::normalize($subtract), 2);
    }

    public static function add(string $first, string $second): string
    {
        return bcadd(self::normalize($first), self::normalize($second), 2);
    }

    public static function percentageOf(string $amount, string $percentage): string
    {
        return self::proportionOf($amount, $percentage, '100');
    }

    public static function proportionOf(string $amount, string $numerator, string $denominator): string
    {
        $divisor = self::normalize($denominator);

        if (bccomp($divisor, '0', 2) === 0) {
            throw new \InvalidArgumentException('The denominator must not be zero.');
        }

        $raw = bcdiv(bcmul(self::normalize($amount), self::normalize($numerator), 6), $divisor, 6);
        $rounded = bcadd($raw, '0.005', 6);

        return bcdiv($rounded, '1', 2);
    }
}
