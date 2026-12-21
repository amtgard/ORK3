<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'waiver/LinkProvider.php';

final class LinkProviderTest extends TestCase
{
    private function signer(array $o = []): array
    {
        return $o + [
            'MundaneId' => 42, 'KingdomId' => 7, 'ParkId' => 9, 'Persona' => 'Sir Lancelot', 'GivenName' => 'Lance',
            'Surname' => 'Lot', 'Email' => 'l@example.com', 'KingdomName' => 'Crystal Groves', 'ParkName' => 'Shire of Oaks',
        ];
    }

    private function intent(): array
    {
        return ['IntentId' => 5, 'Nonce' => '0123456789abcdef', 'Reference' => 'ork_42_0123456789abcdef', 'ReturnUrl' => 'https://ork.test/index.php?Route=Waiver/done'];
    }

    public function testEveryPlaceholderIsFilled(): void
    {
        $p = new LinkProvider();
        $tpl = 'https://f.test/x?' . implode('&', array_map(static fn ($k) => $k . '={' . $k . '}', LinkProvider::PLACEHOLDERS));
        $url = $p->render($tpl, $this->signer(), $this->intent());
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('42', $q['mundane_id']);
        $this->assertSame('Sir Lancelot', $q['persona']);
        $this->assertSame('Lance', $q['given_name']);
        $this->assertSame('Lot', $q['surname']);
        $this->assertSame('l@example.com', $q['email']);
        $this->assertSame('7', $q['kingdom_id']);
        $this->assertSame('Crystal Groves', $q['kingdom_name']);
        $this->assertSame('9', $q['park_id']);
        $this->assertSame('Shire of Oaks', $q['park_name']);
        $this->assertSame('ork_42_0123456789abcdef', $q['ork_ref']);
        $this->assertSame('https://ork.test/index.php?Route=Waiver/done', $q['return_url']);
        $this->assertStringNotContainsString('{', $url);
    }

    public function testEncoding(): void
    {
        $p = new LinkProvider();
        $url = $p->render('https://f.test/?n={persona}', $this->signer(['Persona' => 'A&B=C #1 Zoë']), $this->intent());
        $this->assertSame('https://f.test/?n=A%26B%3DC%20%231%20Zo%C3%AB', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('A&B=C #1 Zoë', $q['n']);
    }

    public function testAbsentPlaceholdersSendNothing(): void
    {
        $p = new LinkProvider();
        $url = $p->render('https://f.test/form.pdf', $this->signer(), $this->intent());
        $this->assertSame('https://f.test/form.pdf', $url);
        $this->assertStringNotContainsString('l@example.com', $url);
    }

    public function testUnknownPlaceholderIsAValidationError(): void
    {
        $p = new LinkProvider();
        $errs = $p->validateSettings(['url_template' => 'https://f.test/?a={foo}&b={persona}'], []);
        $this->assertCount(1, $errs);
        $this->assertStringContainsString('{foo}', $errs[0]);
        $this->assertSame([], $p->validateSettings(['url_template' => 'https://f.test/?b={persona}'], []));
    }

    public function testNonHttpUrlIsRefused(): void
    {
        $p = new LinkProvider();
        foreach (['javascript:alert(1)', 'ftp://x.test/a', '//x.test/a', 'file:///etc/passwd', 'x.test/a', '', 'https://'] as $bad) {
            $this->assertNotSame([], $p->validateSettings(['url_template' => $bad], []), $bad);
        }
        $this->assertNotSame([], $p->validateSettings(['url_template' => 'https://x.test/' . str_repeat('a', 1000)], []));
        $this->expectException(RuntimeException::class);
        $p->beginSigning(['url_template' => 'javascript:alert(1)'], [], $this->signer(), $this->intent());
    }

    public function testBeginSigningRedirectsOnly(): void
    {
        $r = (new LinkProvider())->beginSigning(['url_template' => 'http://f.test/?id={mundane_id}'], [], $this->signer(), $this->intent());
        $this->assertSame('http://f.test/?id=42', $r['Url']);
        $this->assertNull($r['ExpiresAt']);
        $this->assertSame('link', $r['ConfirmKind']);
    }

    public function testDisclosure(): void
    {
        $p = new LinkProvider();
        $this->assertSame(['SendsName' => false, 'SendsEmail' => false], $p->disclosure(['url_template' => 'https://x.test/f?id={mundane_id}'], []));
        $this->assertSame(['SendsName' => true, 'SendsEmail' => false], $p->disclosure(['url_template' => 'https://x.test/f?n={persona}'], []));
        $this->assertSame(['SendsName' => true, 'SendsEmail' => true], $p->disclosure(['url_template' => 'https://x.test/f?n={surname}&e={email}'], []));
    }

    public function testBeginSigningReturnsNoProviderReference(): void
    {
        $r = (new LinkProvider())->beginSigning(['url_template' => 'https://x.test/f'], [], ['MundaneId' => 1], ['Reference' => 'ork_1_0123456789abcdef', 'ReturnUrl' => '']);
        $this->assertArrayHasKey('ProviderReference', $r);
        $this->assertNull($r['ProviderReference']);
    }

    public function testNoPull(): void
    {
        $p = new LinkProvider();
        $this->assertFalse($p->supportsPull());
        $this->assertSame('link', $p->id());
        $this->assertNull($p->fetchWaiver([], [], 'abc'));
        $this->assertNull($p->findByReference([], [], 'ork_1_a'));
        $this->assertSame(['Waivers' => [], 'More' => false], $p->listSince([], [], '2026-01-01T00:00:00+00:00', 0));
        $this->assertNull($p->parseWebhook('unique_id=abc', ['unique_id' => 'abc'], [], []));
        $this->assertNull($p->consoleUrl('abc'));
    }

    public function testSchemaAndTestConnection(): void
    {
        $p = new LinkProvider();
        $keys = array_column($p->settingsSchema(), 'Key');
        $this->assertSame(['url_template'], $keys);
        $this->assertTrue($p->testConnection(['url_template' => 'https://f.test/'], [], [])['Ok']);
        $this->assertFalse($p->testConnection(['url_template' => ''], [], [])['Ok']);
    }
}
