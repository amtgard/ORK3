<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reflects over the plan 3.1 to 3.4 classes and asserts each public signature exists.
 * Method spec: 'name' => [static?, 'params as "type name" list', 'return type'].
 */
final class ContractTest extends TestCase
{
    private const K = 'Ork\\Api\\Kernel\\';
    private const A = 'Ork\\Api\\Auth\\';
    private const P = 'Ork\\Api\\Policy\\';

    public static function methods(): array
    {
        $k = self::K;
        $a = self::A;
        $p = self::P;
        return [
            [$k . 'Request', '__construct', false, 'string method, string path, array query, array headers, string rawBody, array files, string clientIp, string requestId, array form', ''], // form: W-00.1 (P3-02)
            [$k . 'Request', 'fromGlobals', true, '', 'self'],
            [$k . 'Request', 'header', false, 'string name', '?string'],
            [$k . 'Response', '__construct', false, 'int status, array headers, ?string body', ''],
            [$k . 'Response', 'json', true, 'mixed payload, int status, array headers', 'self'],
            [$k . 'Response', 'noContent', true, 'array headers', 'self'],
            [$k . 'Response', 'stream', true, 'string contentType, callable emit, array headers', 'self'],
            [$k . 'Response', 'withHeader', false, 'string name, string value', 'self'],
            [$k . 'Problem', '__construct', false, 'int status, string errorCode, string title, ?string detail, array errors, array headers', ''],
            [$k . 'Problem', 'toArray', false, 'string requestId', 'array'],
            [$k . 'Middleware', 'handle', false, 'Ork\Api\Kernel\Request request, callable next', 'Ork\Api\Kernel\Response'],
            [$k . 'Kernel', '__construct', false, 'array routes, array schemas, array middleware, callable handlerFactory', ''],
            [$k . 'Kernel', 'handle', false, 'Ork\Api\Kernel\Request request', 'Ork\Api\Kernel\Response'],
            [$a . 'Principal', '__construct', false, '?array key, int actorId, string actorVia, ?string sessionToken, array scopes', ''],
            [$a . 'Principal', 'hasKey', false, '', 'bool'],
            [$a . 'Principal', 'hasActor', false, '', 'bool'],
            [$a . 'Principal', 'hasScope', false, 'string scope', 'bool'],
            [$a . 'Principal', 'keyId', false, '', 'int'],
            [$k . 'Context', '__construct', false, 'Ork\Api\Kernel\Request request, Ork\Api\Auth\Principal principal', ''],
            [$k . 'Context', 'actorId', false, '', 'int'],
            [$k . 'Context', 'token', false, '', 'string'],
            [$k . 'Context', 'domain', false, 'string class', 'object'],
            [$k . 'Context', 'tierFor', false, 'Ork\Api\Kernel\Subject subject', 'array'],
            [$k . 'Subject', 'none', true, '', 'self'],
            [$k . 'Subject', 'player', true, 'int playerId', 'self'],
            [$k . 'Subject', 'park', true, 'int parkId', 'self'],
            [$k . 'Subject', 'kingdom', true, 'int kingdomId', 'self'],
            [$k . 'Subject', 'event', true, 'int eventId', 'self'],
            [$k . 'Subject', 'unit', true, 'int unitId', 'self'],
            [$k . 'Result', 'ok', true, 'array data, string schema, ?Ork\Api\Kernel\Subject subject', 'self'],
            [$k . 'Result', 'collection', true, 'array items, string schema, ?string nextCursor, ?callable subjectOf, array meta', 'self'],
            [$k . 'Result', 'created', true, 'array data, string schema, string location, ?Ork\Api\Kernel\Subject subject', 'self'],
            [$k . 'Result', 'noContent', true, '', 'self'],
            [$k . 'Result', 'stream', true, 'string contentType, callable emit, string filename', 'self'],
            [$k . 'Result', 'withEtag', false, 'string etag', 'self'],
            [$k . 'Result', 'withHeader', false, 'string name, string value', 'self'],
            [$k . 'Context', 'useLimiter', true, '?Ork\Api\RateLimit\Limiter limiter', 'void'],
            [$k . 'Context', 'limiter', false, '', 'Ork\Api\RateLimit\Limiter'],
            [$k . 'Presenter', '__construct', false, 'array schemas', ''],
            [$k . 'Presenter', 'present', false, 'array data, string schema, array viewerTiers, array ruleFacts', 'array'],
            [$k . 'DomainResult', 'nested', true, 'mixed r', 'self'],
            [$k . 'DomainResult', 'flat', true, 'mixed r', 'self'],
            [$k . 'DomainResult', 'raw', true, 'mixed r', 'self'],
            [$k . 'DomainResult', 'isOk', false, '', 'bool'],
            [$k . 'DomainResult', 'payload', false, '', 'mixed'],
            [$k . 'DomainResult', 'detail', false, '', 'mixed'],
            [$k . 'DomainResult', 'orThrow', false, '', 'self'],
            [$k . 'Cursor', 'encode', true, 'array position, string operationId, array filters', 'string'],
            [$k . 'Cursor', 'decode', true, 'string cursor, string operationId, array filters', 'array'],
            [$p . 'Decision', 'allow', true, '', 'self'],
            [$p . 'Decision', 'deny', true, 'string errorCode', 'self'],
            [$p . 'Decision', 'notFound', true, '', 'self'],
            [$p . 'Decision', 'unauthenticated', true, 'string errorCode', 'self'],
            [$p . 'Decision', 'isAllowed', false, '', 'bool'],
            [$p . 'Policy', 'decide', false, 'Ork\Api\Auth\Principal principal, array args, Ork\Api\Kernel\Request request', 'Ork\Api\Policy\Decision'],
            [$p . 'PolicyEngine', '__construct', false, 'Ork\Api\Policy\PolicyRegistry registry', ''],
            [$p . 'PolicyEngine', 'enforce', false, 'array routePolicy, Ork\Api\Auth\Principal p, Ork\Api\Kernel\Request r', 'void'],
            [$p . 'PolicyRegistry', 'names', false, '', 'array'],
            [$p . 'PolicyRegistry', 'get', false, 'string name', 'Ork\Api\Policy\Policy'],
        ];
    }

    #[DataProvider('methods')]
    public function testPublicMethodSignature(string $class, string $method, bool $static, string $params, string $return): void
    {
        $this->assertTrue(class_exists($class) || interface_exists($class), "$class exists");
        $m = new \ReflectionMethod($class, $method);
        $this->assertTrue($m->isPublic(), "$class::$method is public");
        $this->assertSame($static, $m->isStatic(), "$class::$method static");

        $actual = [];
        foreach ($m->getParameters() as $p) {
            $actual[] = self::typeName($p->getType()) . ' ' . $p->getName();
        }
        $expected = $params === '' ? [] : array_map(
            static fn (string $s): string => ltrim(' ' . $s),
            explode(', ', $params)
        );
        $this->assertSame($expected, array_map('trim', $actual), "$class::$method params");

        if ($return !== '') {
            $rt = self::typeName($m->getReturnType());
            $rt = $rt === 'self' ? $class : $rt;
            $expectedReturn = $return === 'self' ? $class : $return;
            $this->assertSame($expectedReturn, $rt, "$class::$method return type");
        }
    }

    private static function typeName(?\ReflectionType $t): string
    {
        if ($t === null) {
            return '';
        }
        return (string) $t;
    }

    public function testClassKinds(): void
    {
        foreach (['Request', 'Response', 'Problem', 'ErrorCodes', 'Kernel', 'Context', 'Subject', 'Tier', 'Result', 'Presenter', 'DomainResult', 'Cursor'] as $c) {
            $r = new \ReflectionClass(self::K . $c);
            $this->assertTrue($r->isFinal(), "$c is final");
        }
        $this->assertTrue(interface_exists(self::K . 'Middleware'));
        $this->assertTrue(interface_exists(self::P . 'Policy'));
        $this->assertTrue((new \ReflectionClass(self::K . 'Problem'))->isSubclassOf(\RuntimeException::class));
    }

    public function testRequestProperties(): void
    {
        $r = new \ReflectionClass(self::K . 'Request');
        foreach (['method', 'path', 'query', 'headers', 'rawBody', 'files', 'clientIp', 'requestId'] as $n) {
            $this->assertTrue($r->getProperty($n)->isReadOnly(), $n);
        }
        $req = new (self::K . 'Request')('GET', '/v2/ping', [], [], '', [], '127.0.0.1', str_repeat('0', 26));
        $this->assertSame([], $req->params);
        $this->assertSame(['query' => [], 'body' => []], $req->input);
        $this->assertNull($req->route);
        $this->assertNull($req->principal);
        $this->assertNull($req->body);
        $this->assertSame([], $req->queryCredentials);
    }

    public function testProblemProperties(): void
    {
        $cls = self::K . 'Problem';
        $p = new $cls(404, 'not_found', 'Not found', 'x', [['field' => 'a']], ['X' => 'y']);
        $this->assertSame(404, $p->status);
        $this->assertSame('not_found', $p->errorCode);
        $this->assertSame('Not found', $p->getMessage());
        $this->assertSame('x', $p->detail);
        $this->assertSame([['field' => 'a']], $p->errors);
        $this->assertSame(['X' => 'y'], $p->headers);
    }

    public function testResultAndSubjectAndDecisionProperties(): void
    {
        foreach (['kind', 'data', 'schema', 'subject', 'subjectOf', 'nextCursor', 'meta', 'location', 'etag', 'contentType', 'emit', 'filename', 'headers'] as $n) {
            $this->assertTrue((new \ReflectionProperty(self::K . 'Result', $n))->isReadOnly(), "Result::$n");
        }
        foreach (['kind', 'id'] as $n) {
            $this->assertTrue((new \ReflectionProperty(self::K . 'Subject', $n))->isReadOnly());
        }
        foreach (['outcome', 'errorCode'] as $n) {
            $this->assertTrue((new \ReflectionProperty(self::P . 'Decision', $n))->isReadOnly());
        }
    }

    public function testPolicyConstantAndScopesConstants(): void
    {
        $this->assertSame('', constant(self::P . 'Policy::NAME'));
        $this->assertSame(['admin:read', 'admin:write', 'idp:integration'], constant(self::A . 'Scopes::PUBLISHABLE_FORBIDDEN'));
        $this->assertSame(['admin:write', 'idp:integration'], constant(self::A . 'Scopes::ACTS_AS_OWNER_FORBIDDEN'));
    }
}
