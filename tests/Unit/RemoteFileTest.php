<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** RemoteFile must never let a caller's URL reach the server's own network. */
final class RemoteFileTest extends TestCase
{
    /** @dataProvider refusedUrls */
    public function testRefuses(string $url): void
    {
        $this->assertNull(RemoteFile::target($url));
        $this->assertNull(RemoteFile::get($url, 1000));
    }

    public static function refusedUrls(): array
    {
        return array_map(fn ($u) => [$u], [
            '', 'nonsense', '/etc/hosts', 'file:///etc/hosts', 'ftp://93.184.216.34/a.png', 'php://filter/resource=x',
            'http://127.0.0.1/', 'http://localhost/', 'http://2130706433/', 'http://0.0.0.0/', 'http://10.1.2.3/',
            'http://172.16.0.1/', 'http://192.168.1.1/', 'http://169.254.169.254/latest/', 'http://100.64.0.1/',
            'http://224.0.0.1/', 'http://[::1]/', 'http://93.184.216.34:8080/', 'http://user:pw@93.184.216.34/',
        ]);
    }

    public function testAcceptsAPublicAddressOnTheUsualPorts(): void
    {
        $this->assertSame(['Host' => '93.184.216.34', 'Port' => 80, 'Ip' => '93.184.216.34'], RemoteFile::target('http://93.184.216.34/a.png'));
        $this->assertSame(443, RemoteFile::target('HTTPS://93.184.216.34/a.png')['Port']);
    }
}
