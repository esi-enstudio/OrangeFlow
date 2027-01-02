<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_amounts_are_normalized_to_two_decimal_strings(): void
    {
        $this->assertSame('0.00', Money::normalize(''));
        $this->assertSame('1000.00', Money::normalize(' 1000 '));
        $this->assertSame('1000.50', Money::normalize('1000.5'));
        $this->assertSame('0.01', Money::normalize('0.01'));
        $this->assertSame('9999999999.99', Money::normalize('9999999999.99'));
        $this->assertSame('0.50', Money::normalize('.5'));
        $this->assertSame('1000.00', Money::normalize('+1000'));
        $this->assertSame('-0.50', Money::normalize('-.5'));
    }

    public function test_add_and_subtract_use_exact_decimal_math(): void
    {
        $this->assertSame('0.30', Money::add('0.10', '0.20'));
        $this->assertSame('1000.00', Money::add('999.99', '0.01'));
        $this->assertSame('900.00', Money::subtract('1000.00', '100.00'));
        $this->assertSame('1166.67', Money::subtract('1500.00', '333.33'));
        $this->assertSame('0.00', Money::subtract('850.00', '850.00'));
    }

    public function test_compare_handles_scale_differences_and_ordering(): void
    {
        $this->assertSame(0, Money::compare('1000', '1000.00'));
        $this->assertSame(0, Money::compare('1000.0', '1000.00'));
        $this->assertSame(-1, Money::compare('0.01', '0.02'));
        $this->assertSame(1, Money::compare('2.00', '1.99'));
        $this->assertSame(-1, Money::compare('999.99', '1000.00'));
    }

    public function test_percentage_discount_rounds_half_up_to_two_decimals(): void
    {
        $this->assertSame('100.00', Money::percentageOf('1000.00', '10'));
        $this->assertSame('0.00', Money::percentageOf('1000.00', '0'));
        $this->assertSame('1000.00', Money::percentageOf('1000.00', '100'));
        $this->assertSame('75.00', Money::percentageOf('999.99', '7.5'));
        $this->assertSame('100.01', Money::percentageOf('1000.05', '10'));
        $this->assertSame('90.00', Money::percentageOf('900.00', '10'));
        $this->assertSame('112.50', Money::percentageOf('900.00', '12.5'));
    }

    public function test_cents_conversion_round_trips_without_float_error(): void
    {
        $this->assertSame(100000, Money::toCents('1000.00'));
        $this->assertSame(5, Money::toCents('0.05'));
        $this->assertSame('0.05', Money::fromCents(5));
        $this->assertSame('1000.00', Money::fromCents(100000));
        $this->assertSame('8.36', Money::fromCents(836));
    }
}
