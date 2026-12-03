<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W25WriteFixture.php';

/**
 * W-25.1: notification writes (POST /v2/me/notifications/read, DELETE /v2/me/notifications[/{notification_id}]) through
 * the real kernel and the compiled routes (run `php tools/api-spec/build.php` first). Every route acts only on the
 * signed-in player's own notifications; counts are scoped to the two fixture players.
 */
final class MeNotificationsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['account']];

    private W25WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W25WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function me(array $extra = []): array
    {
        return ['key' => self::KEY, 'actor' => $this->w->me] + $extra;
    }

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('markMyNotificationsRead', []);
        $this->assertBoundary('deleteMyNotification', ['notification_id' => $this->w->mine[0]]);
        $this->assertBoundary('deleteMyNotifications', []);
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->me));
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->other));
    }

    public function testMarkAllReadMarksOnlyMyUnreadAndNeverTheirs(): void
    {
        $r = $this->call('POST', '/v2/me/notifications/read', $this->me());
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame(['request.write'], array_column($this->auditRows($this->lastRequest->requestId), 'event'));
        $this->assertSame(['read' => 3, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->me));
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->other), 'no other player\'s row changed');
        $list = $this->json($this->call('GET', '/v2/me/notifications', $this->me()));
        $this->assertSame(0, $list['meta']['unread']);
        $this->assertCount(3, $list['data'], 'reading is not dismissing');
        $this->assertSame(204, $this->call('POST', '/v2/me/notifications/read', $this->me())->status, 'marking again is harmless');
    }

    public function testDismissOneOfMine(): void
    {
        $id = $this->w->mine[1];
        $this->assertSame(204, $this->call('DELETE', '/v2/me/notifications/' . $id, $this->me())->status);
        $this->assertSame(['read' => false, 'dismissed' => true], $this->w->state($id));
        $this->assertSame(2, $this->w->counts($this->w->me)['total'] - $this->w->counts($this->w->me)['dismissed']);
        $ids = array_column($this->json($this->call('GET', '/v2/me/notifications', $this->me()))['data'], 'notification_id');
        $this->assertNotContains($id, $ids);
        $this->assertSame(204, $this->call('DELETE', '/v2/me/notifications/' . $id, $this->me())->status, 'dismissing again is harmless');
    }

    public function testAnotherPlayersNotificationIs404AndUnchanged(): void
    {
        foreach ([$this->w->theirs[0], 2147000000] as $id) {
            $this->assertProblem($this->call('DELETE', '/v2/me/notifications/' . $id, $this->me()), 404, 'not_found');
        }
        $this->assertSame(['read' => false, 'dismissed' => false], $this->w->state($this->w->theirs[0]));
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->other));
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->me));
    }

    public function testDismissAllIsMineOnly(): void
    {
        $this->assertSame(204, $this->call('DELETE', '/v2/me/notifications', $this->me())->status);
        $this->assertSame(['read' => 0, 'dismissed' => 3, 'total' => 3], $this->w->counts($this->w->me));
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->other));
        $this->assertSame([], $this->json($this->call('GET', '/v2/me/notifications', $this->me()))['data']);
        $this->assertSame(204, $this->call('DELETE', '/v2/me/notifications', $this->me())->status, 'dismissing nothing is harmless');
    }

    public function testAnUnknownBodyPropertyIsRefused(): void
    {
        foreach ([['POST', '/v2/me/notifications/read'], ['DELETE', '/v2/me/notifications'], ['DELETE', '/v2/me/notifications/' . $this->w->mine[0]]] as [$method, $path]) {
            $r = $this->call($method, $path, $this->me(['body' => ['player_id' => $this->w->other]]));
            // These routes take no body at all: any JSON body is refused before the handler runs (415), so no property can reach it.
            $this->assertSame(415, $r->status, $method . ' ' . $path . ': ' . $r->body);
        }
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->me));
        $this->assertSame(['read' => 0, 'dismissed' => 0, 'total' => 3], $this->w->counts($this->w->other));
    }

    public function testAnActingKeyActsAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->me, 'scopes' => ['account'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('POST', '/v2/me/notifications/read', ['key' => $acting]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame((string) $this->w->me, (string) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
        $this->assertSame(3, $this->w->counts($this->w->me)['read']);
        $this->assertSame(0, $this->w->counts($this->w->other)['read']);
        $r = $this->call('DELETE', '/v2/me/notifications/' . $this->w->theirs[0], ['key' => $acting]);
        $this->assertProblem($r, 404, 'not_found');
    }
}
