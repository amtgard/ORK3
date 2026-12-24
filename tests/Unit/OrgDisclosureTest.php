<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class OrgDisclosureTest extends TestCase
{
    /** @dataProvider nameMatrix */
    public function testResolveName(string $persona, ?int $consent, bool $pub, string $primary, string $secondary, bool $real): void
    {
        $r = OrgDisclosure::ResolveName($persona, 'Jane', 'Doe', $consent, $pub);
        $this->assertSame(['primary' => $primary, 'secondary' => $secondary, 'real_shown' => $real], $r);
    }

    public static function nameMatrix(): array
    {
        return [
            'null pub persona'     => ['Sir Bob', null, true, 'Sir Bob', 'Jane Doe', true],
            'null pub nopersona'   => ['', null, true, 'Jane Doe', '', true],
            'null nopub persona'   => ['Sir Bob', null, false, 'Sir Bob', '', false],
            'null nopub nopersona' => ['', null, false, '', '', false],
            '0 pub persona'        => ['Sir Bob', 0, true, 'Sir Bob', '', false],
            '0 pub nopersona'      => ['', 0, true, '', '', false],
            '0 nopub persona'      => ['Sir Bob', 0, false, 'Sir Bob', '', false],
            '1 nopub persona'      => ['Sir Bob', 1, false, 'Sir Bob', 'Jane Doe', true],
            '1 nopub nopersona'    => ['', 1, false, 'Jane Doe', '', true],
            '1 pub persona'        => ['Sir Bob', 1, true, 'Sir Bob', 'Jane Doe', true],
        ];
    }

    public function testRealNameIsTrimmed(): void
    {
        $r = OrgDisclosure::ResolveName('', 'Jane', '', 1, false);
        $this->assertSame('Jane', $r['primary']);
    }

    public function testContactNone(): void
    {
        $this->assertSame('', OrgDisclosure::ResolveContact('none', 's@x.org', 'p@x.org', 1));
    }

    public function testContactSeat(): void
    {
        $this->assertSame('s@x.org', OrgDisclosure::ResolveContact('seat', 's@x.org', 'p@x.org', 1));
    }

    public function testContactPersonalWithConsent(): void
    {
        $this->assertSame('p@x.org', OrgDisclosure::ResolveContact('personal', 's@x.org', 'p@x.org', 1));
    }

    /** @dataProvider noConsent */
    public function testContactPersonalWithoutConsentFallsBack(?int $consent): void
    {
        $r = OrgDisclosure::ResolveContact('personal', 's@x.org', 'p@x.org', $consent);
        $this->assertSame('s@x.org', $r);
        $this->assertSame('', OrgDisclosure::ResolveContact('personal', '', 'p@x.org', $consent));
    }

    public static function noConsent(): array
    {
        return [[null], [0]];
    }

    public function testContactUnknownMode(): void
    {
        $this->assertSame('', OrgDisclosure::ResolveContact('bogus', 's@x.org', 'p@x.org', 1));
    }

    public function testEncodeEmailHasNoLiteralAt(): void
    {
        $e = OrgDisclosure::EncodeEmail('a.b@x.org');
        $this->assertStringNotContainsString('@', $e);
        $this->assertSame('a.b@x.org', html_entity_decode($e, ENT_QUOTES | ENT_HTML5));
        $this->assertSame('', OrgDisclosure::EncodeEmail(''));
    }
}
