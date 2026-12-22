<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** SecretBox: the waiver secret encryption and key derivation. No database. */
final class SecretBoxTest extends TestCase
{
    public function testConfiguredUnderTestConfig(): void
    {
        $this->assertTrue(SecretBox::isConfigured());
        $this->assertSame(32, strlen(SecretBox::deriveKey('x')));
    }

    public function testRoundTrip(): void
    {
        $blob = SecretBox::encrypt('sw-api-key-123', 'kingdom:7');
        $this->assertStringNotContainsString('sw-api-key-123', $blob);
        $this->assertSame('sw-api-key-123', SecretBox::decrypt($blob, 'kingdom:7'));
    }

    public function testEncryptionIsRandomized(): void
    {
        $this->assertNotSame(SecretBox::encrypt('a', 'kingdom:1'), SecretBox::encrypt('a', 'kingdom:1'));
    }

    public function testDifferentContextFails(): void
    {
        $blob = SecretBox::encrypt('secret', 'kingdom:7');
        $this->assertNull(SecretBox::decrypt($blob, 'kingdom:8'));
    }

    public function testTamperedBlobGivesNull(): void
    {
        $raw = base64_decode(SecretBox::encrypt('secret', 'kingdom:7'));
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $this->assertNull(SecretBox::decrypt(base64_encode($raw), 'kingdom:7'));
    }

    public function testGarbageGivesNull(): void
    {
        $this->assertNull(SecretBox::decrypt('!!!not base64!!!', 'kingdom:7'));
        $this->assertNull(SecretBox::decrypt('', 'kingdom:7'));
        $this->assertNull(SecretBox::decrypt(base64_encode('short'), 'kingdom:7'));
    }

    public function testDerivedKeysAreSeparatedByContext(): void
    {
        $this->assertNotSame(SecretBox::deriveKey('ork-waiver-sign-token'), SecretBox::deriveKey('ork-waiver-webhook'));
        $this->assertSame(SecretBox::deriveKey('ork-waiver-webhook'), SecretBox::deriveKey('ork-waiver-webhook'));
    }

    public function testMask(): void
    {
        $this->assertSame('', SecretBox::mask(''));
        $this->assertSame('••••', SecretBox::mask('abcd'));
        $this->assertSame('••••', SecretBox::mask('a'));
        $this->assertSame('••••6789', SecretBox::mask('abcdef6789'));
    }
}
