<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The one CSV sanitiser the Treasury and Inventory exports share. */
final class CsvSafeRowTest extends TestCase
{
    public function testFormulaCellsAreQuotedAndOthersAreLeftAlone(): void
    {
        $controller = (new ReflectionClass(Controller::class))->newInstanceWithoutConstructor();
        $safe = (new ReflectionMethod(Controller::class, 'csv_safe_row'))
            ->invoke($controller, ['=1+1', '+1', '-1', '@SUM(A1)', "\t=1", "\r=1", 'Foam = tape', '', null, 5, -5.5]);
        $this->assertSame(["'=1+1", "'+1", "'-1", "'@SUM(A1)", "'\t=1", "'\r=1", 'Foam = tape', '', null, 5, -5.5], $safe);
    }
}
