<?php

declare(strict_types=1);

use Ork\Api\V2\Support\Csv;
use PHPUnit\Framework\TestCase;

/** The one CSV formula-injection escaper (wave 2C review M-10), shared by the recommendations and survey exports. */
final class CsvTest extends TestCase
{
    public function testEveryOwaspPrefixAndTheFullWidthFormsGetAQuote(): void
    {
        foreach (['=1+1', '+1+1', '-1+1', '@SUM(A1)', "\tx", "\rx", "\nx", "\n=LF", '＝x', '＋x', '－x', '＠x', "-5\n"] as $v) {
            $this->assertSame("'" . $v, Csv::safe($v), json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    public function testInvalidUtf8CannotSkipTheEscape(): void
    {
        foreach (["=x\xFF", "=HYPERLINK(\"http://x\")\xC3", "\xFF=x", "＝\xFF"] as $v) {
            $want = $v[0] === "\xFF" ? $v : "'" . $v; // a leading invalid byte is not a formula prefix
            $this->assertSame($want, Csv::safe($v), bin2hex($v));
        }
    }

    public function testLeadingLineFeedIsEscaped(): void
    {
        $this->assertSame("'\n=cmd", Csv::safe("\n=cmd"));
        $this->assertSame("'\nplain", Csv::safe("\nplain"));
    }

    public function testPlainValuesAndNumbersPassThrough(): void
    {
        foreach (['', 'plain', '-5', '3.25', '-0.5', '12', "'=already", 'a=b', ' =x', '語'] as $v) {
            $this->assertSame($v, Csv::safe($v));
        }
        $this->assertSame('-5', Csv::safe(-5));
        $this->assertSame('', Csv::safe(null));
    }
}
