<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'waiver/WaiverForeverSignature.php';

final class WaiverForeverSignatureTest extends TestCase
{
    private const SECRET = 'app-secret-xyz';
    private const BODY = '{"type":"pdf_generated","content_type":"waiver","content":{"id":"abc"}}';
    private const NOW = 1700000000;

    private function header(int $t, string $body = self::BODY, string $secret = self::SECRET): string
    {
        return 't=' . $t . ',signature=' . WaiverForeverSignature::expected($t, $body, $secret);
    }

    private function h(string $v): array
    {
        return [WaiverForeverSignature::HEADER => $v];
    }

    public function testExpectedIsPlainSha256OfDocsPayload(): void
    {
        $this->assertSame(hash('sha256', '1700000000,' . self::BODY . ',' . self::SECRET), WaiverForeverSignature::expected(self::NOW, self::BODY, self::SECRET));
    }

    public function testValidVerifies(): void
    {
        $this->assertSame('verified', WaiverForeverSignature::check($this->h($this->header(self::NOW)), self::BODY, self::SECRET, self::NOW));
        $this->assertSame('verified', WaiverForeverSignature::check($this->h($this->header(self::NOW - 600)), self::BODY, self::SECRET, self::NOW));
    }

    public function testFailures(): void
    {
        $good = $this->h($this->header(self::NOW));
        $this->assertSame('failed', WaiverForeverSignature::check($good, self::BODY . ' ', self::SECRET, self::NOW), 'altered body');
        $this->assertSame('failed', WaiverForeverSignature::check($good, self::BODY, 'other', self::NOW), 'wrong secret');
        $this->assertSame('failed', WaiverForeverSignature::check($good, self::BODY, '', self::NOW), 'empty secret');
        $this->assertSame('failed', WaiverForeverSignature::check([], self::BODY, self::SECRET, self::NOW), 'missing header');
        foreach (['', 'garbage', 't=1700000000', 'signature=' . str_repeat('a', 64), 't=abc,signature=' . str_repeat('a', 64),
            't=1700000000,signature=zz', 't=1700000000,signature=' . str_repeat('a', 63), 't=1700000000,t=1700000001,signature=' . str_repeat('a', 64),
            't=1700000000,signature=' . str_repeat('a', 64) . ',extra=1'] as $bad) {
            $this->assertSame('failed', WaiverForeverSignature::check($this->h($bad), self::BODY, self::SECRET, self::NOW), $bad);
        }
    }

    public function testToleranceWindow(): void
    {
        $this->assertSame('failed', WaiverForeverSignature::check($this->h($this->header(self::NOW - 601)), self::BODY, self::SECRET, self::NOW));
        $this->assertSame('failed', WaiverForeverSignature::check($this->h($this->header(self::NOW + 601)), self::BODY, self::SECRET, self::NOW));
        $this->assertSame('verified', WaiverForeverSignature::check($this->h($this->header(self::NOW + 600)), self::BODY, self::SECRET, self::NOW));
    }

    public function testSpacesAndReversedOrderVerify(): void
    {
        $sig = WaiverForeverSignature::expected(self::NOW, self::BODY, self::SECRET);
        foreach (['t=1700000000, signature=' . $sig, ' signature=' . $sig . ' , t=1700000000 ', 'signature=' . $sig . ',t=1700000000'] as $v) {
            $this->assertSame('verified', WaiverForeverSignature::check($this->h($v), self::BODY, self::SECRET, self::NOW), $v);
        }
        $this->assertSame(['T' => self::NOW, 'Signature' => $sig], WaiverForeverSignature::parseHeader('signature=' . $sig . ', t=1700000000'));
    }

    public function testUppercaseHexFailsByDesign(): void
    {
        $sig = strtoupper(WaiverForeverSignature::expected(self::NOW, self::BODY, self::SECRET));
        $this->assertSame('failed', WaiverForeverSignature::check($this->h('t=' . self::NOW . ',signature=' . $sig), self::BODY, self::SECRET, self::NOW));
    }

    public function testHeaderNameIsMatchedCaseInsensitively(): void
    {
        $this->assertSame('verified', WaiverForeverSignature::check(['X-WaiverForever-Signature' => $this->header(self::NOW)], self::BODY, self::SECRET, self::NOW));
    }
}
