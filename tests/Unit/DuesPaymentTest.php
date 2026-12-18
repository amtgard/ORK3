<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * DuesPayment: validation/normalization of a park's dues-payment settings and
 * the button the member sees. No database.
 */
final class DuesPaymentTest extends TestCase
{
    public function testOffAndPrimeMinisterDropAnyValue(): void
    {
        $n = DuesPayment::normalize('None', 'https://paypal.me/x', 'hi');
        $this->assertTrue($n['Ok']);
        $this->assertSame('', $n['Value']);
        $n = DuesPayment::normalize('PrimeMinister', 'junk', '');
        $this->assertTrue($n['Ok']);
        $this->assertSame('', $n['Value']);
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
        $this->assertSame('http://example.com/pay', DuesPayment::normalize('PayPal', 'http://example.com/pay', '')['Value']);
    }

    public function testDangerousOrMalformedLinksAreRejected(): void
    {
        foreach (['javascript:alert(1)', 'data:text/html,x', 'ftp://x.com/y', 'has space', 'a b'] as $bad) {
            $this->assertFalse(DuesPayment::normalize('PayPal', $bad, '')['Ok'], $bad);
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
    }
}
