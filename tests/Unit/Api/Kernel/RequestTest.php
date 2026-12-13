<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    private array $server;
    private array $get;
    private array $post;
    private array $files;
    private string|false $env;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->get = $_GET;
        $this->post = $_POST;
        $this->files = $_FILES;
        $this->env = getenv('ENVIRONMENT');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->get;
        $_POST = $this->post;
        $_FILES = $this->files;
        putenv($this->env === false ? 'ENVIRONMENT' : 'ENVIRONMENT=' . $this->env);
    }

    private function build(string $uri, array $get = [], array $server = []): Request
    {
        $_SERVER = array_merge(['REQUEST_METHOD' => 'get', 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '203.0.113.9'], $server);
        $_GET = $get;
        return Request::fromGlobals();
    }

    public function testHeadersAreLowerCasedAndAuthorizationRead(): void
    {
        $r = $this->build('/api/v2/ping', [], [
            'HTTP_X_ORK_KEY' => 'k', 'HTTP_AUTHORIZATION' => 'Bearer abc', 'CONTENT_TYPE' => 'application/json',
        ]);
        $this->assertSame('GET', $r->method);
        $this->assertSame('Bearer abc', $r->headers['authorization']);
        $this->assertSame('k', $r->header('X-ORK-Key'));
        $this->assertSame('application/json', $r->header('Content-Type'));
        $this->assertNull($r->header('x-missing'));
    }

    public function testClientIpIsRemoteAddrOnly(): void
    {
        $r = $this->build('/api/v2/ping', [], ['HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_CLIENT_IP' => '5.6.7.8']);
        $this->assertSame('203.0.113.9', $r->clientIp);
    }

    public function testRequestIdIsUlid(): void
    {
        $r = $this->build('/api/v2/ping');
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $r->requestId);
        $this->assertNotSame($r->requestId, Request::newRequestId());
    }

    public function testApiPrefixStrippedAndQueryDropped(): void
    {
        putenv('ENVIRONMENT=PROD');
        $this->assertSame('/v2/ping', $this->build('/api/v2/ping?a=1', ['a' => '1'])->path);
        $this->assertSame('/v2/players/12', $this->build('/v2/players/12')->path);
        $this->assertSame('/apix/v2', $this->build('/apix/v2')->path);
    }

    public function testPathFallbackOnlyInDevAndTest(): void
    {
        putenv('ENVIRONMENT=TEST');
        $this->assertSame('/v2/ping', $this->build('/orkservice/Api/index.php?_path=/v2/ping', ['_path' => '/v2/ping'])->path);
        putenv('ENVIRONMENT=DEV');
        $this->assertSame('/v2/ping', $this->build('/x?_path=/v2/ping', ['_path' => '/v2/ping'])->path);
        putenv('ENVIRONMENT');
        $this->assertSame('/orkservice/Api/index.php', $this->build('/orkservice/Api/index.php?_path=/v2/ping', ['_path' => '/v2/ping'])->path);
        putenv('ENVIRONMENT=PROD');
        $this->assertSame('/x', $this->build('/x?_path=/v2/ping', ['_path' => '/v2/ping'])->path);
    }

    public function testCredentialNamesRecordedNotThrown(): void
    {
        $r = $this->build('/api/v2/ping?token=x&key=y', ['token' => 'x', 'key' => 'y', 'other' => '1']);
        $this->assertSame(['token', 'key'], $r->queryCredentials);
        $r = $this->build('/api/v2/ping?x-ork-key=1&Token=2', ['x-ork-key' => '1', 'Token' => '2']);
        $this->assertSame(['Token', 'x-ork-key'], $r->queryCredentials);
        $this->assertSame([], $this->build('/api/v2/ping')->queryCredentials);
    }

    public function testRedactedPathHidesCapabilityTokens(): void
    {
        $token = str_repeat('Zq9', 8);
        $r = $this->build("/api/v2/attendance-links/by-token/$token/sign-ins/me");
        $r->params = ['link_token' => $token];
        $this->assertSame('/v2/attendance-links/by-token/{link_token}/sign-ins/me', $r->redactedPath());
        // before the route matched (no params) the by-token segment is still hidden
        $bare = $this->build("/api/v2/attendance-links/by-token/$token");
        $this->assertSame('/v2/attendance-links/by-token/{link_token}', $bare->redactedPath());
        $plain = $this->build('/api/v2/players/12/attendance');
        $plain->params = ['player_id' => 12];
        $this->assertSame('/v2/players/12/attendance', $plain->redactedPath());
    }

    public function testFormFieldsAreKeptForMultipartOnly(): void
    {
        $_POST = ['waivered' => '1', 'note' => 'x'];
        $_FILES = ['file' => ['name' => 'a', 'type' => 'image/png', 'tmp_name' => '/tmp/x', 'error' => 0, 'size' => 1]];
        $r = $this->build('/api/v2/players/1/waiver', [], ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'Multipart/Form-Data; boundary=abc']);
        $this->assertSame(['waivered' => '1', 'note' => 'x'], $r->form);
        $this->assertSame($_FILES, $r->files);

        // PHP fills $_POST for url-encoded bodies too; only multipart form fields reach the request
        $r = $this->build('/api/v2/players/1', [], ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        $this->assertSame([], $r->form);
        $r = $this->build('/api/v2/players/1', [], ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json']);
        $this->assertSame([], $r->form);
    }

    public function testFormDefaultsToEmptyForDirectConstruction(): void
    {
        $r = new Request('PUT', '/v2/x', [], [], '', [], '127.0.0.1', Request::newRequestId());
        $this->assertSame([], $r->form);
        $r = new Request('POST', '/v2/x', [], [], '', [], '127.0.0.1', Request::newRequestId(), ['a' => 'b']);
        $this->assertSame(['a' => 'b'], $r->form);
    }

    public function testRawBodyReadIsBoundedAboveTheGlobalCap(): void
    {
        $this->assertSame(\Ork\Api\Kernel\Middleware\BodyCap::MAX_BYTES + 1, Request::RAW_BODY_READ_LIMIT);

        // php://input replaced by an endless stream: fromGlobals must stop at the limit, not read until memory runs out
        EndlessInputStream::$served = 0;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', EndlessInputStream::class);
        try {
            $r = $this->build('/api/v2/players/1/heraldry', [], ['REQUEST_METHOD' => 'PUT', 'CONTENT_TYPE' => 'multipart/form-data; boundary=b']);
        } finally {
            stream_wrapper_restore('php');
        }
        $this->assertSame(Request::RAW_BODY_READ_LIMIT, strlen($r->rawBody));
        $this->assertLessThan(Request::RAW_BODY_READ_LIMIT + 65536, EndlessInputStream::$served, 'read stops near the limit');
    }
}

/** A `php://` stand-in whose `input` never ends (RequestTest::testRawBodyReadIsBoundedAboveTheGlobalCap). */
final class EndlessInputStream
{
    public static int $served = 0;
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return $path === 'php://input';
    }

    public function stream_read(int $count): string
    {
        self::$served += $count;
        return str_repeat('a', $count);
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_stat(): array
    {
        return [];
    }
}
