<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * R-22.1: GET /me/notifications, /me/rsvps and /me/dues-notice through the real kernel.
 * Run `php tools/api-spec/build.php` first (assertBoundary reads the built spec).
 */
final class MeExtrasTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    private ?EventsReadFixture $w = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
        $this->w = null;
        parent::tearDown();
    }

    private function opts(int $actor, array $scopes = ['account']): array
    {
        return ['key' => ['scopes' => $scopes], 'actor' => $actor];
    }

    private function notify(int $player, string $message, string $created, ?string $readAt = null, ?string $dismissedAt = null, ?string $link = null): int
    {
        return $this->fx->insert('notification', [
            'mundane_id' => $player, 'type' => 'test', 'message' => $message, 'link' => $link,
            'read_at' => $readAt, 'dismissed_at' => $dismissedAt, 'created_at' => $created,
        ]);
    }

    private function readCount(int $player): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $player . ' AND read_at IS NOT NULL')->fetchColumn();
    }

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listMyNotifications', []);
        $this->assertBoundary('listMyRsvps', []);
        $this->assertBoundary('getMyDuesNotice', []);
    }

    // ---- notifications ---------------------------------------------------------------------------------------------

    public function testNotificationsPageThroughNewestFirstWithUnreadMeta(): void
    {
        $p = $this->fx->player();
        $other = $this->fx->player();
        $a = $this->notify($p, 'oldest', '2026-11-01 10:00:00');
        $b = $this->notify($p, 'middle', '2026-11-02 10:00:00', '2026-11-03 10:00:00');
        $c = $this->notify($p, 'same-second-low', '2026-11-04 10:00:00', null, null, '/orkui/index.php?Route=Player/profile/1');
        $d = $this->notify($p, 'same-second-high', '2026-11-04 10:00:00');
        $this->notify($p, 'dismissed', '2026-11-05 10:00:00', null, '2026-11-06 10:00:00');
        $this->notify($other, 'not mine', '2026-11-07 10:00:00');

        $r = $this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => ['limit' => 2]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Notification');
        $body = $this->json($r);
        $this->assertSame([$d, $c], array_column($body['data'], 'notification_id'));
        $this->assertSame(3, $body['meta']['unread'], 'unread counts every page and skips dismissed rows');
        $this->assertNotNull($body['meta']['next_cursor']);
        $this->assertFalse($body['data'][0]['read']);
        $this->assertNull($body['data'][0]['link']);
        $this->assertSame('/orkui/index.php?Route=Player/profile/1', $body['data'][1]['link']);
        $this->assertSame('2026-11-04T10:00:00Z', $body['data'][0]['created_at']);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));

        $r2 = $this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => ['limit' => 2, 'cursor' => $body['meta']['next_cursor']]]);
        $this->assertSame(200, $r2->status, (string) $r2->body);
        $b2 = $this->json($r2);
        $this->assertSame([$b, $a], array_column($b2['data'], 'notification_id'));
        $this->assertTrue($b2['data'][0]['read']);
        $this->assertSame('2026-11-03T10:00:00Z', $b2['data'][0]['read_at']);
        $this->assertNull($b2['meta']['next_cursor']);
        $this->assertStringNotContainsString('not mine', (string) $r->body . (string) $r2->body);
    }

    public function testReadingNeverMarksNotificationsRead(): void
    {
        $p = $this->fx->player();
        $ids = [$this->notify($p, 'one', '2026-11-01 10:00:00'), $this->notify($p, 'two', '2026-11-02 10:00:00'), $this->notify($p, 'three', '2026-11-03 10:00:00')];
        $this->assertSame(0, $this->readCount($p));
        $cursor = null;
        for ($i = 0; $i < 3; $i++) { // every page, plus a repeat of the first
            $query = ['limit' => 1] + ($cursor !== null ? ['cursor' => $cursor] : []);
            $r = $this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => $query]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $cursor = $this->json($r)['meta']['next_cursor'];
        }
        $this->call('GET', '/v2/me/notifications', $this->opts($p));
        $this->assertSame(0, $this->readCount($p), 'GET never sets read_at');
        $this->assertSame(3, (int) $this->json($this->call('GET', '/v2/me/notifications', $this->opts($p)))['meta']['unread']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $p . ' AND dismissed_at IS NOT NULL')->fetchColumn());
        $this->assertCount(3, $ids);
    }

    public function testNotificationCursorSurvivesTheAnchorBeingDismissedAndRefusesTampering(): void
    {
        $p = $this->fx->player();
        $a = $this->notify($p, 'a', '2026-11-01 10:00:00');
        $b = $this->notify($p, 'b', '2026-11-02 10:00:00');
        $c = $this->notify($p, 'c', '2026-11-03 10:00:00');
        $first = $this->json($this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => ['limit' => 1]]));
        $this->assertSame([$c], array_column($first['data'], 'notification_id'));
        $cursor = $first['meta']['next_cursor'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'notification SET dismissed_at = NOW() WHERE notification_id = ' . $c); // the anchor row goes away
        $second = $this->json($this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => ['limit' => 5, 'cursor' => $cursor]]));
        $this->assertSame([$b, $a], array_column($second['data'], 'notification_id'));

        $this->assertProblem($this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => ['cursor' => $cursor . 'x']]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => ['limit' => 201]]), 422, 'validation_failed');
        // A cursor minted for another player does not work for this one.
        $q = $this->fx->player();
        $this->notify($q, 'q1', '2026-11-01 10:00:00');
        $this->notify($q, 'q2', '2026-11-02 10:00:00');
        $theirs = $this->json($this->call('GET', '/v2/me/notifications', $this->opts($q) + ['query' => ['limit' => 1]]))['meta']['next_cursor'];
        $this->assertProblem($this->call('GET', '/v2/me/notifications', $this->opts($p) + ['query' => ['cursor' => $theirs]]), 400, 'invalid_cursor');
    }

    // ---- rsvps -----------------------------------------------------------------------------------------------------

    private function rsvpWorld(): EventsReadFixture
    {
        $w = $this->w = new EventsReadFixture($this->fx, $this->pdo);
        $soon = date('Y-m-d', strtotime('+10 days'));
        $later = date('Y-m-d', strtotime('+20 days'));
        $past = date('Y-m-d', strtotime('-20 days'));
        $this->occSoon = $w->occurrence($w->published, "$soon 10:00:00", "$soon 18:00:00");
        $this->occLater = $w->occurrence($w->kingdomEvent, "$later 09:00:00", "$later 12:00:00");
        $this->occPast = $w->occurrence($w->published, "$past 10:00:00", "$past 18:00:00");
        $this->occDraft = $w->occurrence($w->draft, "$soon 12:00:00", "$soon 20:00:00");
        return $w;
    }

    private int $occSoon = 0;
    private int $occLater = 0;
    private int $occPast = 0;
    private int $occDraft = 0;

    public function testRsvpsListUpcomingOnlyAndHideDraftsTheCallerCannotSee(): void
    {
        $w = $this->rsvpWorld();
        foreach ([$this->occLater, $this->occSoon, $this->occPast, $this->occDraft] as $occ) {
            $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $occ, 'mundane_id' => $w->stranger, 'status' => 'going']);
        }
        $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $this->occSoon, 'mundane_id' => $w->creator, 'status' => 'going']);
        $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $this->occDraft, 'mundane_id' => $w->creator, 'status' => 'interested']);
        $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $this->occSoon, 'mundane_id' => $w->farOfficer, 'status' => 'going']);

        // A stranger: the draft is hidden, the past occurrence is over, and nobody else's RSVP shows.
        $r = $this->call('GET', '/v2/me/rsvps', $this->opts($w->stranger));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'UpcomingRsvp');
        $body = $this->json($r);
        $this->assertSame([$this->occSoon, $this->occLater], array_column($body['data'], 'occurrence_id'));
        $this->assertSame(2, $body['meta']['count']);
        $this->assertFalse($body['meta']['truncated']);
        $this->assertSame($w->published, $body['data'][0]['event_id']);
        $this->assertSame(date('Y-m-d', strtotime('+10 days')) . 'T10:00:00', $body['data'][0]['start']);
        $this->assertStringNotContainsString('Secret Draft', (string) $r->body);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));

        // The draft's creator still sees their RSVP to it.
        $mine = $this->json($this->call('GET', '/v2/me/rsvps', $this->opts($w->creator)));
        $this->assertSame([$this->occSoon, $this->occDraft], array_column($mine['data'], 'occurrence_id'));
        $this->assertContains($w->draft, array_column($mine['data'], 'event_id'));
    }

    public function testRsvpsEmptyForAPlayerWithNone(): void
    {
        $p = $this->fx->player();
        $r = $this->call('GET', '/v2/me/rsvps', $this->opts($p));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
        $this->assertSame(0, $this->json($r)['meta']['count']);
    }

    // ---- dues notice -----------------------------------------------------------------------------------------------

    private function dues(int $player, ?string $until, int $forLife = 0, int $revoked = 0): void
    {
        $this->fx->insert('dues', [
            'mundane_id' => $player, 'kingdom_id' => 0, 'park_id' => 0, 'created_on' => date('Y-m-d'), 'created_by' => $player,
            'dues_from' => date('Y-m-d', strtotime('-300 days')), 'terms' => 12, 'dues_until' => $until, 'dues_for_life' => $forLife, 'revoked' => $revoked,
        ]);
    }

    public function testDuesNoticeStates(): void
    {
        $none = $this->fx->player();
        $d = $this->json($this->call('GET', '/v2/me/dues-notice', $this->opts($none)));
        $this->assertSame(['state' => 'none', 'days' => null, 'dues_until' => null, 'for_life' => false, 'message' => null], $d['data']);

        $expiring = $this->fx->player();
        $this->dues($expiring, date('Y-m-d', strtotime('+10 days')));
        $this->dues($expiring, date('Y-m-d', strtotime('+200 days')), 0, 1); // revoked: ignored
        $r = $this->call('GET', '/v2/me/dues-notice', $this->opts($expiring));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'DuesNotice');
        $d = $this->json($r)['data'];
        $this->assertSame('expiring', $d['state']);
        $this->assertSame(10, $d['days']);
        $this->assertSame(date('Y-m-d', strtotime('+10 days')), $d['dues_until']);
        $this->assertStringContainsString('expire in 10 days', $d['message']);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));

        $lapsed = $this->fx->player();
        $this->dues($lapsed, date('Y-m-d', strtotime('-5 days')));
        $d = $this->json($this->call('GET', '/v2/me/dues-notice', $this->opts($lapsed)))['data'];
        $this->assertSame(['lapsed', 5], [$d['state'], $d['days']]);

        $old = $this->fx->player();
        $this->dues($old, date('Y-m-d', strtotime('-90 days')));
        $d = $this->json($this->call('GET', '/v2/me/dues-notice', $this->opts($old)))['data'];
        $this->assertSame('none', $d['state']);
        $this->assertNotNull($d['dues_until'], 'the date is still shown');

        $life = $this->fx->player();
        $this->dues($life, date('Y-m-d', strtotime('+3 days')), 1);
        $d = $this->json($this->call('GET', '/v2/me/dues-notice', $this->opts($life)))['data'];
        $this->assertSame('none', $d['state']);
        $this->assertTrue($d['for_life']);
    }

    public function testDuesNoticeIsReadOnlyAndNeverMentionsOthers(): void
    {
        $p = $this->fx->player();
        $other = $this->fx->player();
        $this->dues($other, date('Y-m-d', strtotime('+2 days')));
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'dues WHERE mundane_id IN (' . $p . ',' . $other . ')')->fetchColumn();
        $d = $this->json($this->call('GET', '/v2/me/dues-notice', $this->opts($p)))['data'];
        $this->assertSame('none', $d['state']);
        $this->assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'dues WHERE mundane_id IN (' . $p . ',' . $other . ')')->fetchColumn());
    }

    public function testActorAndScopeRequired(): void
    {
        $p = $this->fx->player();
        foreach (['/v2/me/notifications', '/v2/me/rsvps', '/v2/me/dues-notice'] as $path) {
            $this->assertProblem($this->call('GET', $path, ['key' => ['scopes' => ['account']]]), 401, 'actor_required');
            $this->assertProblem($this->call('GET', $path, $this->opts($p, ['players:read'])), 403, 'insufficient_scope');
        }
    }
}
