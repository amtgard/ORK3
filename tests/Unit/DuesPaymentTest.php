<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * DuesPayment: validation/normalization of a park's dues-payment settings and
 * the button the member sees. No database.
 */
final class DuesPaymentTest extends TestCase
{
    public function testOffAndPrimeMinisterKeepTheOfficersLink(): void
    {
        // No value sent: the caller keeps the stored link untouched.
        foreach (['None', 'PrimeMinister'] as $type) {
            $n = DuesPayment::normalize($type, '', 'hi');
            $this->assertTrue($n['Ok'], $type);
            $this->assertTrue($n['KeepValue'], $type);
        }
        // A value sent with these types is kept as typed (trimmed, capped), not wiped.
        $n = DuesPayment::normalize('None', '  https://paypal.me/x ', '');
        $this->assertTrue($n['Ok']);
        $this->assertFalse($n['KeepValue']);
        $this->assertSame('https://paypal.me/x', $n['Value']);
        $n = DuesPayment::normalize('PrimeMinister', str_repeat('a', DuesPayment::MAX_VALUE + 50), '');
        $this->assertTrue($n['Ok']);
        $this->assertSame(DuesPayment::MAX_VALUE, mb_strlen($n['Value']));
        // ...but never presented as a link for these types.
        $p = DuesPayment::present('PrimeMinister', 'https://paypal.me/x', '');
        $this->assertSame('', $p['Href']);
        $this->assertSame('disabled', $p['Mode']);
        $this->assertSame('', DuesPayment::present('None', 'https://paypal.me/x', '')['Href']);
        // Link types never set KeepValue.
        $this->assertFalse(DuesPayment::normalize('PayPal', 'mypark', '')['KeepValue']);
    }

    public function testUnknownTypeIsRejected(): void
    {
        $this->assertFalse(DuesPayment::normalize('Bitcoin', 'x', '')['Ok']);
        $this->assertFalse(DuesPayment::normalize('', '', '')['Ok']);
    }

    public function testHandlesBecomeHttpsLinks(): void
    {
        $this->assertSame('https://www.paypal.me/mypark', DuesPayment::normalize('PayPal', 'mypark', '')['Value']);
        $this->assertSame('https://cash.app/$mypark', DuesPayment::normalize('CashApp', '$mypark', '')['Value']);
        $this->assertSame('https://venmo.com/u/mypark', DuesPayment::normalize('Venmo', '@mypark', '')['Value']);
        $this->assertSame('https://paypal.me/mypark', DuesPayment::normalize('PayPal', 'paypal.me/mypark', '')['Value']);
        $this->assertSame('https://account.venmo.com/u/mypark', DuesPayment::normalize('Venmo', 'https://account.venmo.com/u/mypark', '')['Value']);
        $this->assertSame('https://www.cash.app/$x', DuesPayment::normalize('CashApp', 'www.cash.app/$x', '')['Value']);
    }

    public function testHttpIsUpgradedToHttps(): void
    {
        $this->assertSame('https://paypal.me/mypark', DuesPayment::normalize('PayPal', 'http://paypal.me/mypark', '')['Value']);
        $this->assertSame('https://venmo.com/u/x', DuesPayment::normalize('Venmo', 'HTTP://venmo.com/u/x', '')['Value']);
    }

    public function testUppercaseHostIsLowercased(): void
    {
        $this->assertSame('https://paypal.me/MyPark', DuesPayment::normalize('PayPal', 'https://PayPal.ME/MyPark', '')['Value']);
        $this->assertSame('https://cash.app/$X', DuesPayment::normalize('CashApp', 'CASH.APP/$X', '')['Value']);
    }

    public function testOffAllowlistHostsAreRejected(): void
    {
        $bad = [
            'PayPal'  => [
                'http://example.com/pay', 'https://example.com/pay', 'example.com/pay',
                'https://paypal.me.evil.com/x', 'paypal.me.evil.com/x', 'https://evilpaypal.me/x',
                'https://evil.paypal.me/x', 'https://venmo.com/u/x', 'https://paypal.me./x', 'paypal.me./x',
                'https://paypal.me', 'https://paypal.me/', 'my.park',
            ],
            'Venmo'   => ['https://venmo.com.evil.com/u/x', 'https://evilvenmo.com/u/x', 'https://paypal.me/x'],
            'CashApp' => ['https://cash.app.evil.com/$x', 'https://notcash.app/$x', 'https://cash.app./$x'],
        ];
        foreach ($bad as $type => $values) {
            foreach ($values as $v) {
                $this->assertFalse(DuesPayment::normalize($type, $v, '')['Ok'], "$type: $v");
            }
        }
    }

    public function testUserinfoAndPortsAreRejected(): void
    {
        foreach ([
            'https://paypal.me@evil.example/x', 'https://user:pw@paypal.me/x', 'https://paypal.me:443/x',
            'paypal.me:8080/x', 'https://evil.example\\@paypal.me/x', 'https://a@paypal.me/x', '//evil.example/x',
        ] as $v) {
            $this->assertFalse(DuesPayment::normalize('PayPal', $v, '')['Ok'], $v);
        }
    }

    public function testDangerousOrMalformedLinksAreRejected(): void
    {
        foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,x', 'ftp://x.com/y', 'has space', 'a b', "https://paypal.me/\nx", "https://paypal.me/\tx", "https://paypal.me/\x00x", 'https:paypal.me/x'] as $bad) {
            foreach (['PayPal', 'Venmo', 'CashApp', 'Other'] as $type) {
                $this->assertFalse(DuesPayment::normalize($type, $bad, '')['Ok'], "$type: $bad");
            }
        }
        $this->assertFalse(DuesPayment::normalize('PayPal', '', '')['Ok']);
        $this->assertFalse(DuesPayment::normalize('Venmo', str_repeat('a', 600) . '.com', '')['Ok']);
    }

    public function testZelleTakesEmailOrPhoneOnly(): void
    {
        $this->assertSame('pm@example.com', DuesPayment::normalize('Zelle', 'pm@example.com', '')['Value']);
        $this->assertSame('(555) 123-4567', DuesPayment::normalize('Zelle', '(555) 123-4567', '')['Value']);
        $this->assertFalse(DuesPayment::normalize('Zelle', 'https://zelle.com', '')['Ok']);
        $this->assertFalse(DuesPayment::normalize('Zelle', '', '')['Ok']);
    }

    public function testInstructionsLengthCap(): void
    {
        $this->assertFalse(DuesPayment::normalize('None', '', str_repeat('x', DuesPayment::MAX_INSTRUCTIONS + 1))['Ok']);
        $this->assertSame("a\nb", DuesPayment::normalize('None', '', "  a\r\nb  ")['Instructions']);
    }

    public function testPresentLinkButton(): void
    {
        $p = DuesPayment::present('PayPal', 'https://www.paypal.me/mypark', 'Pay up');
        $this->assertTrue($p['Configured']);
        $this->assertSame('Pay via PayPal', $p['Label']);
        $this->assertSame('link', $p['Mode']);
        $this->assertFalse($p['Disabled']);
        $this->assertSame('Pay via Cash App', DuesPayment::present('CashApp', 'https://cash.app/$x', '')['Label']);
    }

    public function testPresentZelleCopiesAddress(): void
    {
        $p = DuesPayment::present('Zelle', 'pm@example.com', '');
        $this->assertSame('copy', $p['Mode']);
        $this->assertSame('pm@example.com', $p['Copy']);
        $this->assertSame('Pay via Zelle', $p['Label']);
    }

    public function testPresentPrimeMinisterIsDisabledAndNamesThem(): void
    {
        $p = DuesPayment::present('PrimeMinister', '', '', 'Sir Reginald');
        $this->assertTrue($p['Disabled']);
        $this->assertSame('Reach out to your local Prime Minister, Sir Reginald', $p['Label']);
        $this->assertSame('Reach out to your local Prime Minister', DuesPayment::present('PrimeMinister', '', '', null)['Label']);
    }

    public function testPresentOffOrBrokenStoredLinkIsNotUsable(): void
    {
        $this->assertFalse(DuesPayment::present('None', '', '')['Configured']);
        $this->assertFalse(DuesPayment::present('bogus', 'x', '')['Configured']);
        $this->assertTrue(DuesPayment::present('PayPal', 'javascript:alert(1)', '')['Disabled']);
        // A legacy off-allowlist value stored before hosts were checked is not offered.
        $p = DuesPayment::present('PayPal', 'http://example.com/pay', '');
        $this->assertTrue($p['Disabled']);
        $this->assertSame('', $p['Href']);
    }

    public function testPresentKeysAreStable(): void
    {
        $keys = ['Configured', 'Type', 'Label', 'Mode', 'Href', 'Copy', 'Disabled', 'Instructions', 'PmName', 'PmId', 'PmUrl', 'Icon'];
        foreach (['None', 'PayPal', 'Zelle', 'CashApp', 'Venmo', 'PrimeMinister', 'Other'] as $type) {
            $this->assertSame($keys, array_keys(DuesPayment::present($type, '', '')), $type);
        }
    }

    public function testPresentIconPerType(): void
    {
        $expect = [
            'PayPal' => 'fa-brands fa-paypal', 'CashApp' => 'fa-brands fa-cash-app', 'Other' => 'fa-solid fa-globe',
            'Zelle' => 'fa-solid fa-copy', 'Venmo' => '', 'PrimeMinister' => '', 'None' => '', 'bogus' => '',
        ];
        foreach ($expect as $type => $icon) {
            $this->assertSame($icon, DuesPayment::present($type, '', '')['Icon'], $type);
            $this->assertSame($icon, DuesPayment::icon($type), $type);
        }
    }

    public function testPresentPrimeMinisterProfileLink(): void
    {
        $p = DuesPayment::present('PrimeMinister', '', '', 'Sir Reginald', 42);
        $this->assertSame(42, $p['PmId']);
        $this->assertSame(defined('UIR') ? UIR . 'Player/profile/42' : '', $p['PmUrl']);
        $this->assertSame('', DuesPayment::present('PrimeMinister', '', '', null)['PmUrl']);
        $this->assertSame(0, DuesPayment::present('PrimeMinister', '', '', null, -3)['PmId']);
    }

    public function testOtherAcceptsAnyHttpsHost(): void
    {
        $this->assertSame('Other website', DuesPayment::typeLabel('Other'));
        $this->assertContains('Other', DuesPayment::TYPES);
        $this->assertSame('https://pay.example.com/dues', DuesPayment::normalize('Other', 'https://pay.example.com/dues', '')['Value']);
        $this->assertSame('https://pay.example.com/dues?park=7', DuesPayment::normalize('Other', 'pay.example.com/dues?park=7', '')['Value']);
        $this->assertSame('https://pay.example.com/dues', DuesPayment::normalize('Other', 'http://Pay.Example.com/dues', '')['Value']);
        $this->assertSame('https://paypal.me/x', DuesPayment::normalize('Other', 'https://paypal.me/x', '')['Value']);
    }

    public function testOtherRejectsUnsafeOrImplausibleLinks(): void
    {
        foreach ([
            '', 'javascript:alert(1)', 'data:text/html,x', 'ftp://pay.example.com/x', 'https://user@pay.example.com/x',
            'https://pay.example.com@evil.example/x', 'https://pay.example.com:8443/x', 'pay.example.com:8443/x',
            'https://pay example.com/x', 'https://pay.example.com/a b', 'https://localhost/x', 'https://192.168.1.1/x',
            'https://[::1]/x', 'https://pay.example.com', 'https://pay.example.com./x', 'mypark', '@mypark',
            'https://pay.example.com/' . str_repeat('a', DuesPayment::MAX_VALUE),
        ] as $v) {
            $this->assertFalse(DuesPayment::normalize('Other', $v, '')['Ok'], $v);
        }
    }

    public function testPresentOtherOpensTheSite(): void
    {
        $p = DuesPayment::present('Other', 'https://pay.example.com/dues', 'Pay on our site');
        $this->assertTrue($p['Configured']);
        $this->assertSame('Open Dues Payment Site', $p['Label']);
        $this->assertSame('link', $p['Mode']);
        $this->assertSame('https://pay.example.com/dues', $p['Href']);
        $this->assertFalse($p['Disabled']);
        $this->assertTrue(DuesPayment::present('Other', 'javascript:alert(1)', '')['Disabled']);
    }

    public function testParkDuesPaymentIsNotAGatewayMethod(): void
    {
        $this->assertFalse(JsonServer::IsExposed('Park', 'GetParkDuesPayment'));
        // The officer/member-scoped dues methods stay exposed and check the token themselves.
        $this->assertTrue(JsonServer::IsExposed('Park', 'SetParkDuesPayment'));
        $this->assertTrue(JsonServer::IsExposed('Park', 'LogDuesPayClick'));
        $this->assertTrue(JsonServer::IsExposed('Park', 'GetDuesPayStats'));
    }
}
