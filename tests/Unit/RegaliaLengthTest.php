<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Typed lengths: what is read, what is refused, and that it reads back. */
final class RegaliaLengthTest extends TestCase
{
    private const INCH = 254000;

    public function testAcceptedForms(): void
    {
        $half = 22 * self::INCH + intdiv(self::INCH, 2);
        foreach (['22.5', '22,5', '22 1/2', '22-1/2', '22½', '22 1/2"', '22 1/2 in', '22 1/2in.', '22.5 inches'] as $raw) {
            $this->assertSame($half, RegaliaLength::parse($raw, 'in'), $raw);
        }
        $this->assertSame(22 * self::INCH, RegaliaLength::parse('22', 'in'));
        $this->assertSame(intdiv(self::INCH, 2), RegaliaLength::parse('1/2', 'in'));
        $this->assertSame(intdiv(self::INCH, 16), RegaliaLength::parse('1/16', 'in'));
        $this->assertSame($half, RegaliaLength::parse('22 1/2"', 'cm'), 'the mark overrides the unit');
        $this->assertSame(5700000, RegaliaLength::parse('57 cm', 'in'), 'cm overrides inches');
        $this->assertSame(5700000, RegaliaLength::parse('57', 'cm'));
    }

    public function testFeet(): void
    {
        $five4 = 64 * self::INCH;
        foreach (["5' 4\"", "5'4", "5’ 4″", '5 ft 4', '5 feet 4'] as $raw) {
            $this->assertSame($five4, RegaliaLength::parse($raw, 'in'), $raw);
            $this->assertSame($five4, RegaliaLength::parse($raw, 'cm'), $raw);
        }
        $this->assertSame($five4 + intdiv(self::INCH, 2), RegaliaLength::parse('5 ft 4 1/2', 'in'));
        $this->assertSame(60 * self::INCH, RegaliaLength::parse("5'", 'in'));
    }

    public function testRefused(): void
    {
        foreach (['221/2', '21/2', "5' 13", '0', "0'", '-3', 'abc', '1000', '', '22 2/2', '1.2345'] as $raw) {
            $this->assertNull(RegaliaLength::parse($raw, 'in'), $raw);
        }
        $this->assertNull(RegaliaLength::parse('10', 'ft'));
    }

    public function testSixteenthsSurviveARoundTrip(): void
    {
        for ($n = 1; $n <= 16 * 70; $n += 7) {
            $units = $n * 15875;
            $text = RegaliaLength::format($units, 'in');
            $this->assertSame($units, RegaliaLength::parse($text, 'in'), $text);
            $this->assertSame($units, RegaliaLength::fromCm(RegaliaLength::toCm($units)), $text);
        }
        $this->assertSame('22 1/2', RegaliaLength::format(22 * self::INCH + 127000, 'in'));
        $this->assertSame('1/16', RegaliaLength::format(15875, 'in'));
    }

    public function testDisplayAndColumnForm(): void
    {
        $this->assertSame('57.15', RegaliaLength::format(5715000, 'cm'));
        $this->assertSame('57', RegaliaLength::format(5700000, 'cm'));
        $this->assertSame('12 1/8', RegaliaLength::format(RegaliaLength::fromCm('30.79750'), 'in'));
        $this->assertSame('1.001', RegaliaLength::format(254254, 'in'));
        $this->assertSame('30.79750', RegaliaLength::toCm(3079750));
        $this->assertSame(3079750, RegaliaLength::fromCm('30.79750'));
        $this->assertSame(3000000, RegaliaLength::fromCm('30'));
    }
}
