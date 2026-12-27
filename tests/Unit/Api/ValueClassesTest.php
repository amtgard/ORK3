<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use Ork\Api\Auth\Principal;
use Ork\Api\Auth\Scopes;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicyRegistry;
use PHPUnit\Framework\TestCase;

final class ValueClassesTest extends TestCase
{
    public function testResultOk(): void
    {
        $s = Subject::player(5);
        $r = Result::ok(['a' => 1], 'Player', $s);
        $this->assertSame('ok', $r->kind);
        $this->assertSame(['a' => 1], $r->data);
        $this->assertSame('Player', $r->schema);
        $this->assertSame($s, $r->subject);
        $this->assertNull($r->etag);
        $this->assertNull(Result::ok([], 'Player')->subject);
    }

    public function testResultCollection(): void
    {
        $fn = static fn (array $i): Subject => Subject::player((int) $i['id']);
        $r = Result::collection([['id' => 1]], 'Player', 'cur', $fn, ['total' => 1]);
        $this->assertSame('collection', $r->kind);
        $this->assertSame([['id' => 1]], $r->data);
        $this->assertSame('cur', $r->nextCursor);
        $this->assertSame($fn, $r->subjectOf);
        $this->assertSame(['total' => 1], $r->meta);
        $d = Result::collection([], 'Player');
        $this->assertNull($d->nextCursor);
        $this->assertNull($d->subjectOf);
        $this->assertSame([], $d->meta);
    }

    public function testResultCreatedNoContentStream(): void
    {
        $c = Result::created(['id' => 9], 'Player', '/v2/players/9');
        $this->assertSame('created', $c->kind);
        $this->assertSame('/v2/players/9', $c->location);
        $this->assertSame(['id' => 9], $c->data);

        $n = Result::noContent();
        $this->assertSame('noContent', $n->kind);
        $this->assertNull($n->data);

        $emit = static function (): void {
        };
        $st = Result::stream('text/csv', $emit, 'a.csv');
        $this->assertSame('stream', $st->kind);
        $this->assertSame('text/csv', $st->contentType);
        $this->assertSame($emit, $st->emit);
        $this->assertSame('a.csv', $st->filename);
        $this->assertSame('', Result::stream('text/csv', $emit)->filename);
    }

    public function testWithEtagReturnsCopy(): void
    {
        $r = Result::created(['id' => 1], 'Player', '/x', Subject::park(3));
        $e = $r->withEtag('"abc"');
        $this->assertNotSame($r, $e);
        $this->assertNull($r->etag);
        $this->assertSame('"abc"', $e->etag);
        $this->assertSame($r->kind, $e->kind);
        $this->assertSame($r->data, $e->data);
        $this->assertSame($r->schema, $e->schema);
        $this->assertSame($r->subject, $e->subject);
        $this->assertSame($r->location, $e->location);
    }

    public function testSubject(): void
    {
        $this->assertSame(['none', 0], [Subject::none()->kind, Subject::none()->id]);
        $this->assertSame(['player', 4], [Subject::player(4)->kind, Subject::player(4)->id]);
        $this->assertSame('park', Subject::park(1)->kind);
        $this->assertSame('kingdom', Subject::kingdom(1)->kind);
        $this->assertSame('event', Subject::event(1)->kind);
        $this->assertSame('unit', Subject::unit(1)->kind);
    }

    public function testTier(): void
    {
        $this->assertSame('public', Tier::PUBLIC);
        $this->assertSame('authenticated', Tier::AUTHENTICATED);
        $this->assertSame('self', Tier::SELF);
        $this->assertSame('officer', Tier::OFFICER);
        $this->assertSame('admin', Tier::ADMIN);
    }

    public function testDecision(): void
    {
        $a = Decision::allow();
        $this->assertTrue($a->isAllowed());
        $this->assertSame(['allow', ''], [$a->outcome, $a->errorCode]);

        $d = Decision::deny();
        $this->assertFalse($d->isAllowed());
        $this->assertSame(['deny', 'forbidden'], [$d->outcome, $d->errorCode]);
        $this->assertSame('account_restricted', Decision::deny('account_restricted')->errorCode);

        $n = Decision::notFound();
        $this->assertFalse($n->isAllowed());
        $this->assertSame(['not_found', 'not_found'], [$n->outcome, $n->errorCode]);

        $u = Decision::unauthenticated();
        $this->assertFalse($u->isAllowed());
        $this->assertSame(['unauthenticated', 'actor_required'], [$u->outcome, $u->errorCode]);
        $this->assertSame('invalid_token', Decision::unauthenticated('invalid_token')->errorCode);
    }

    public function testPrincipalHelpers(): void
    {
        $none = new Principal(null, 0, 'none', null, []);
        $this->assertFalse($none->hasKey());
        $this->assertFalse($none->hasActor());
        $this->assertFalse($none->hasScope('account'));
        $this->assertSame(0, $none->keyId());

        $p = new Principal(['api_key_id' => '7'], 12, 'session', 'tok', ['account', 'players:read']);
        $this->assertTrue($p->hasKey());
        $this->assertTrue($p->hasActor());
        $this->assertTrue($p->hasScope('account'));
        $this->assertFalse($p->hasScope('admin:read'));
        $this->assertSame(7, $p->keyId());
        $this->assertSame('tok', $p->sessionToken);
    }

    public function testScopesAll(): void
    {
        $this->assertNotContains('public', Scopes::ALL);
        $this->assertCount(28, Scopes::ALL);
        $this->assertSame(count(Scopes::ALL), count(array_unique(Scopes::ALL)));
        $this->assertContains('idp:integration', Scopes::ALL);
        foreach (Scopes::PUBLISHABLE_FORBIDDEN as $s) {
            $this->assertContains($s, Scopes::ALL);
        }
    }

    public function testEveryErrorCodeHasATitle(): void
    {
        $expected = ['bad_request', 'credentials_in_query', 'invalid_cursor', 'unsupported_media_type', 'payload_too_large', 'key_required', 'invalid_key', 'key_revoked', 'key_expired', 'key_suspended', 'origin_not_allowed', 'ip_not_allowed', 'invalid_token', 'token_expired', 'actor_required', 'invalid_credentials', 'account_restricted', 'insufficient_scope', 'forbidden', 'not_found', 'method_not_allowed', 'conflict', 'stale_resource', 'precondition_required', 'validation_failed', 'idempotency_key_required', 'idempotency_key_reuse', 'idempotency_in_progress', 'idempotency_outcome_unknown', 'rate_limited', 'quota_exceeded', 'busy', 'timeout', 'internal_error', 'unavailable', 'gone'];
        $this->assertSame($expected, array_keys(ErrorCodes::TITLES));
        $consts = (new \ReflectionClass(ErrorCodes::class))->getConstants();
        unset($consts['TITLES']);
        $this->assertEqualsCanonicalizing($expected, array_values($consts));
        foreach (ErrorCodes::TITLES as $code => $title) {
            $this->assertNotSame('', $title, $code);
        }
        $this->assertSame(count(ErrorCodes::TITLES), count(array_unique(ErrorCodes::TITLES)), 'titles unique');
    }

    public function testPolicyRegistryNames(): void
    {
        $expected = ['public', 'key', 'authenticated', 'self', 'self_or_officer', 'player.officer', 'park', 'kingdom', 'event', 'unit', 'org', 'unit.officer', 'event.cap', 'attendance.scope', 'court.manage', 'court.scope', 'calendar_item.manage', 'calendar_item.view', 'survey.manage', 'survey.create', 'survey.results', 'qualtest.manage', 'qualtest.attempt', 'domain', 'link_token', 'admin'];
        $this->assertSame($expected, PolicyRegistry::NAMES);
        $this->assertSame($expected, (new PolicyRegistry())->names());
        $this->expectException(\InvalidArgumentException::class);
        (new PolicyRegistry())->get('nope');
    }
}
