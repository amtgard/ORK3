<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Records every request and answers from a queue; nothing leaves the machine. */
final class ImpPlanFakeHttp extends ImpHttp
{
    /** @var list<array{method:string, url:string, headers:array, body:string}> */
    public array $sent = [];
    /** @var list<array{Code:int, Body:string, Reached:bool}|Throwable> */
    public array $answers = [];

    public function request(string $method, string $url, array $headers = [], string $body = ''): array
    {
        $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $a = array_shift($this->answers) ?? self::answer(200, 'ok');
        if ($a instanceof Throwable) {
            throw $a;
        }
        return $a;
    }

    public static function answer(int $code, string $body = '', bool $reached = true): array
    {
        return ['Code' => $code, 'Body' => $body, 'Reached' => $reached];
    }
}

/**
 * Connected channels (ImpPlanConnection): who may connect, what is stored,
 * which links are allowed, what Send delivers to Discord and to Zapier or
 * Make, and how a send that failed or may have gone out is handled.
 *
 * Org tree: kingdom K (IMP on) with park Y. yOfficer manages Y, memberY is a
 * member there, outsider has no role.
 */
final class ImpPlanConnectionTest extends TestCase
{
    use ImpPlanFixture;

    private const DISCORD = 'https://discord.com/api/webhooks/123456789012345678/AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-AbCdEfGhIjKlMnOpQrStUvWxYz';
    private const ZAP = 'https://hooks.zapier.com/hooks/catch/111/s3cretpath/';

    private int $K = 0;
    private int $Y = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;
    private int $outsider = 0;
    private ImpPlanFakeHttp $http;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('conK');
        $this->Y = $this->park($this->K, 'conY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('conYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY = $this->player('conYMem', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->outsider = $this->player('conOut', $this->Y, $this->K);
        $this->http = new ImpPlanFakeHttp();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // Connecting
    // -----------------------------------------------------------------------

    public function testOnlyAManagerConnectsAndTheLinkIsNeverStoredOrReturnedInTheClear(): void
    {
        $ch = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        foreach ([$this->memberY, $this->outsider] as $uid) {
            $c = $this->as($uid);
            $this->assertSame(3, $c->connect($this->K, $this->Y, $ch, self::ZAP)['Status']);
            $this->assertSame(3, $c->disconnect($this->K, $this->Y, $ch)['Status']);
            $this->assertSame(3, $c->test($this->K, $this->Y, $ch)['Status']);
            $this->assertSame(3, $c->listing($this->K, $this->Y)['Status']);
        }
        $r = $this->as($this->yOfficer)->connect($this->K, $this->Y, $ch, self::ZAP);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['webhook', 'Zapier'], [$r['Kind'], $r['Label']]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $r['SigningSecret']);

        $row = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "imp_plan_connection WHERE imp_plan_channel_id = {$ch}")->fetch(PDO::FETCH_ASSOC);
        $log = $this->pdo->query('SELECT detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'channel' AND entity_id = {$ch}")->fetchAll(PDO::FETCH_COLUMN);
        $list = $this->as($this->yOfficer)->listing($this->K, $this->Y);
        $this->assertSame([$ch => ['Kind' => 'webhook', 'Label' => 'Zapier']], $list['Connections']);
        $this->assertCount(1, $log);
        foreach ([$row, $log, $list] as $seen) {
            $text = (string) json_encode($seen, JSON_UNESCAPED_SLASHES);
            $this->assertStringNotContainsString('s3cretpath', $text);
            $this->assertStringNotContainsString($r['SigningSecret'], $text);
        }

        $this->assertSame(0, $this->as($this->yOfficer)->disconnect($this->K, $this->Y, $ch)['Status']);
        $this->assertSame(0, $this->as($this->yOfficer)->disconnect($this->K, $this->Y, $ch)['Status'], 'twice is fine');
        $this->assertSame([], $this->as($this->yOfficer)->listing($this->K, $this->Y)['Connections']);
        $other = $this->planChannel($this->K, 0, 'instagram', 'Kingdom Insta');
        $this->assertSame(1, $this->as($this->yOfficer)->connect($this->K, $this->Y, $other, self::ZAP)['Status'], 'a channel of another group');
    }

    public function testDiscordLinksAreCheckedWithDiscordAndOnlyFitDiscordChannels(): void
    {
        $insta = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        $disc = $this->planChannel($this->K, $this->Y, 'discord', 'Disc');
        $c = $this->as($this->yOfficer);
        $this->assertSame(1, $c->connect($this->K, $this->Y, $insta, self::DISCORD)['Status']);
        $this->assertSame([], $this->http->sent);

        $this->http->answers = [ImpPlanFakeHttp::answer(404, '{}'), ImpPlanFakeHttp::answer(0, '', false), $this->hook()];
        $this->assertStringContainsString("doesn't recognize", $c->connect($this->K, $this->Y, $disc, self::DISCORD)['Error']);
        $this->assertStringContainsString("didn't answer", $c->connect($this->K, $this->Y, $disc, self::DISCORD)['Error']);
        $r = $c->connect($this->K, $this->Y, $disc, self::DISCORD);
        $this->assertSame([0, 'discord', 'ORK posts', ''], [$r['Status'], $r['Kind'], $r['Label'], $r['SigningSecret']]);
        $this->assertSame(['GET', 'GET', 'GET'], array_column($this->http->sent, 'method'), 'connecting posts nothing');
        $this->assertStringContainsString('Only a Zapier or Make', $c->test($this->K, $this->Y, $disc)['Error']);
        $this->http->answers = [];
        $this->assertSame('webhook', $c->connect($this->K, $this->Y, $disc, self::ZAP)['Kind'], 'a Discord channel may go through Zapier too');
    }

    public function testWebhookLinksAreHeldToKnownHosts(): void
    {
        foreach ([self::ZAP, 'https://hook.eu1.make.com/abc', 'https://hook.us2.make.com/abc?x=1'] as $ok) {
            $this->assertTrue(ImpPlanConnection::webhookAllowed($ok), $ok);
        }
        foreach ([
            'http://hooks.zapier.com/hooks/catch/1/2/', 'https://hooks.zapier.com', 'https://hooks.zapier.com.evil.test/x',
            'https://evil.test/hooks.zapier.com', 'https://hooks.zapier.com@evil.test/x', 'https://u:p@hooks.zapier.com/x',
            'https://hooks.zapier.com:8443/x', 'https://127.0.0.1/x', 'https://localhost/x', 'https://169.254.169.254/latest',
            'https://evil.test\\@hooks.zapier.com/x', 'https://hooks.zapier.com/x#y', "https://hooks.zapier.com/x\n", 'file:///etc/passwd', '',
        ] as $bad) {
            $this->assertFalse(ImpPlanConnection::webhookAllowed($bad), $bad);
        }
    }

    public function testChangingThePlatformOrRemovingTheChannelForgetsTheConnection(): void
    {
        $channels = new ImpPlanChannel();
        $channels->setActor($this->yOfficer);
        $ch = $this->connected('instagram');
        $this->assertSame(0, $channels->save($this->K, $this->Y, ['ChannelId' => $ch, 'Platform' => 'instagram', 'Name' => 'New name'])['Status']);
        $this->assertSame(1, $this->rowCount('imp_plan_connection', "imp_plan_channel_id = {$ch}"), 'a rename keeps it');
        $this->assertSame(0, $channels->save($this->K, $this->Y, ['ChannelId' => $ch, 'Platform' => 'x', 'Name' => 'New name'])['Status']);
        $this->assertSame(0, $this->rowCount('imp_plan_connection', "imp_plan_channel_id = {$ch}"));
        $two = $this->connected('instagram');
        $this->assertSame(0, $channels->remove($this->K, $this->Y, $two)['Status']);
        $this->assertSame(0, $this->rowCount('imp_plan_connection', "imp_plan_channel_id = {$two}"));
    }

    // -----------------------------------------------------------------------
    // Sending
    // -----------------------------------------------------------------------

    public function testDiscordPostsTheSavedPostWithItsImagePingsNobodyAndIsMarkedPosted(): void
    {
        $ch = $this->connected('discord');
        [$id, $v] = $this->post($ch, 'Come fight @everyone');
        [$asset, $key] = $this->image($id);
        $this->http->answers = [ImpPlanFakeHttp::answer(200, '{"id":"900","channel_id":"800"}')];

        $r = $this->press($this->memberY, $id, $ch, $v);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertTrue($r['Posted']);
        $this->assertSame('https://discord.com/channels/700/800/900', $r['PostUrl']);

        $this->assertCount(1, $this->http->sent);
        $req = $this->http->sent[0];
        $this->assertStringEndsWith('?wait=true', $req['url']);
        $this->assertStringContainsString('"allowed_mentions":{"parse":[]}', $req['body']);
        $this->assertStringContainsString('Come fight @everyone', $req['body']);
        $this->assertStringContainsString((string) file_get_contents((new ImpPlanAsset())->file($asset, 'full')['Path']), $req['body']);
        $this->assertStringNotContainsString('Team only title', $req['body']);

        $row = $this->itemChannel($id, $ch);
        $this->assertSame(['posted', (string) $this->memberY, $r['PostUrl']], [$row['state'], (string) $row['posted_by'], $row['post_url']]);
        $send = $this->lastSend($id);
        $this->assertSame(['sent', 'discord', (string) $asset], [$send['state'], $send['kind'], (string) $send['imp_plan_asset_id']]);
        $this->assertSame(1, $this->rowCount('imp_plan_log', "entity = 'item' AND entity_id = {$id} AND action = 'channel_sent'"));

        $again = $this->press($this->memberY, $id, $ch, (int) $this->item($id)['Version'], true);
        $this->assertSame(1, $again['Status'], 'already posted');
        $this->assertCount(1, $this->http->sent);
    }

    public function testAWebhookGetsASignedPostAndTheChannelWaitsForAPerson(): void
    {
        $ch = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        $secret = $this->as($this->yOfficer)->connect($this->K, $this->Y, $ch, self::ZAP)['SigningSecret'];
        [$id, $v] = $this->post($ch, 'Hello');
        [$asset] = $this->image($id);

        $r = $this->press($this->memberY, $id, $ch, $v);
        $this->assertSame([0, 'webhook', false], [$r['Status'], $r['Kind'], $r['Posted']]);
        $this->assertSame('pending', $this->itemChannel($id, $ch)['state']);

        $req = $this->http->sent[0];
        $this->assertSame(self::ZAP, $req['url']);
        $sig = array_values(preg_grep('/^X-ORK-Signature: /', $req['headers']))[0];
        $this->assertSame(1, preg_match('/^X-ORK-Signature: t=(\d+),v1=([0-9a-f]{64})$/', $sig, $m));
        $this->assertSame(hash_hmac('sha256', $m[1] . '.' . $req['body'], $secret), $m[2]);
        $d = json_decode($req['body'], true);
        $this->assertSame(['post.send', 1, false], [$d['event'], $d['version'], $d['test']]);
        $this->assertSame(['instagram', 'Hello'], [$d['channel']['platform'], $d['post']['caption']]);
        $this->assertStringNotContainsString('Team only title', $req['body']);

        $this->assertSame(1, preg_match('#/imp-post/(.+)\.jpg$#', $d['image']['url'], $u));
        $f = $this->as(0)->sharedImage($u[1]);
        $this->assertNotNull($f, 'the link works with no login');
        $this->assertSame((new ImpPlanAsset())->file($asset, 'full')['Path'], $f['Path']);

        // What the item page is told, for any reader: the kind and the send, never the link.
        $item = $this->item($id);
        $this->assertSame('webhook', $item['Channels'][0]['Connection']);
        $this->assertSame('sent', $item['Channels'][0]['LastSend']['State']);
        $this->assertStringNotContainsString('s3cretpath', (string) json_encode($item));

        // A second press asks first.
        $second = $this->press($this->memberY, $id, $ch, (int) $item['Version']);
        $this->assertSame([1, true], [$second['Status'], $second['Confirm'] ?? false]);
        $this->assertCount(1, $this->http->sent);
        $this->assertSame(0, $this->press($this->memberY, $id, $ch, (int) $item['Version'], true)['Status']);
        $this->assertCount(2, $this->http->sent);
    }

    public function testTheImageLinkCantBeForgedAndStopsWithATakedownOrMarketingOff(): void
    {
        $ch = $this->connected('instagram');
        [$id, $v] = $this->post($ch, 'Hello');
        [$asset] = $this->image($id);
        $this->http->sent = [];
        $this->press($this->memberY, $id, $ch, $v);
        preg_match('#/imp-post/(.+)\.jpg$#', json_decode($this->http->sent[0]['body'], true)['image']['url'], $u);
        [$sendId, $exp, $sig] = explode('-', $u[1]);
        $c = $this->as(0);
        $this->assertNotNull($c->sharedImage($u[1]));
        foreach ([$sendId . '-' . ($exp + 1) . '-' . $sig, ($sendId + 1) . '-' . $exp . '-' . $sig, $sendId . '-' . $exp . '-' . str_repeat('0', 40), '', 'x'] as $bad) {
            $this->assertNull($c->sharedImage($bad), $bad);
        }
        $old = $sendId . '-' . (time() - 5);
        $this->assertNull($c->sharedImage($old . '-' . ImpSecret::sign($old, 'image')), 'expired');

        $photo = $this->impPhoto($this->K, $this->Y, $this->memberY);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES ({$asset}, {$photo})");
        $this->assertNotNull($c->sharedImage($u[1]));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = {$photo}");
        $this->assertNull($c->sharedImage($u[1]), 'taken down');
        $sent = count($this->http->sent);
        $r = $this->press($this->memberY, $id, $ch, (int) $this->item($id)['Version'], true);
        $this->assertStringContainsString('taken down', $r['Error']);
        $this->assertCount($sent, $this->http->sent);

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'active' WHERE imp_photo_id = {$photo}");
        $this->assertNotNull($c->sharedImage($u[1]));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_enabled WHERE kingdom_id = {$this->K}");
        $this->assertNull($this->as(0)->sharedImage($u[1]), 'Marketing off');
    }

    public function testASendThatFailedMayBeRetriedAndOneThatMayHaveGoneOutAsksFirst(): void
    {
        $ch = $this->connected('discord');
        [$id, $v] = $this->post($ch, 'Hello');
        $ok = ImpPlanFakeHttp::answer(200, '{"id":"900","channel_id":"800"}');
        foreach ([ImpPlanFakeHttp::answer(0, '', false), ImpPlanFakeHttp::answer(429), ImpPlanFakeHttp::answer(400), ImpPlanFakeHttp::answer(404), ImpPlanFakeHttp::answer(302)] as $a) {
            $this->http->answers = [$a];
            $r = $this->press($this->memberY, $id, $ch, $v);
            $this->assertSame([1, 'failed'], [$r['Status'], $r['State'] ?? ''], (string) $a['Code']);
            $this->assertSame('pending', $this->itemChannel($id, $ch)['state']);
        }
        foreach ([ImpPlanFakeHttp::answer(502), ImpPlanFakeHttp::answer(0), new RuntimeException('boom')] as $a) {
            $this->http->answers = [$a];
            $r = $this->press($this->memberY, $id, $ch, $v, true);
            $this->assertSame([1, 'unknown'], [$r['Status'], $r['State'] ?? '']);
            $n = count($this->http->sent);
            $this->assertTrue($this->press($this->memberY, $id, $ch, $v)['Confirm'] ?? false);
            $this->assertCount($n, $this->http->sent);
        }
        // A send still under way blocks another, even a confirmed one; a lost one turns unknown.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_send SET state = 'sending', sent_at = UTC_TIMESTAMP() WHERE imp_plan_item_id = {$id}");
        $n = count($this->http->sent);
        $this->assertStringContainsString('right now', $this->press($this->memberY, $id, $ch, $v, true)['Error']);
        $this->assertCount($n, $this->http->sent);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_send SET sent_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE imp_plan_item_id = {$id}");
        $this->assertSame('unknown', $this->item($id)['Channels'][0]['LastSend']['State']);
        $this->http->answers = [$ok];
        $this->assertTrue($this->press($this->memberY, $id, $ch, $v, true)['Posted']);
    }

    public function testSendIsRefusedWhereMarkPostedIsAndForAnOldCopy(): void
    {
        $ch = $this->connected('discord');
        [$id, $v] = $this->post($ch, 'Hello');
        $this->http->sent = [];
        $this->assertSame(3, $this->press($this->outsider, $id, $ch, $v)['Status']);
        $this->assertSame(3, $this->press(0, $id, $ch, $v)['Status']);
        $this->assertSame(1, $this->press($this->memberY, $id, $ch, $v + 1)['Status'], 'not the version they saw');
        $loose = $this->planChannel($this->K, $this->Y, 'discord', 'Loose');
        $this->assertSame(1, $this->press($this->memberY, $id, $loose, $v)['Status'], 'a channel not on the item');
        [$two, $v2] = $this->post($loose, 'Hi');
        $this->assertStringContainsString('not connected', $this->press($this->memberY, $two, $loose, $v2)['Error']);
        [$long, $v3] = $this->post($ch, str_repeat('a', 2001));
        $this->assertStringContainsString('2,000', $this->press($this->memberY, $long, $ch, $v3)['Error']);

        $settings = new ImpPlanChannel();
        $settings->setActor($this->yOfficer);
        $this->assertSame(0, $settings->saveSettings($this->K, $this->Y, ['NeedsOk' => true])['Status']);
        $this->assertSame(1, $this->press($this->memberY, $id, $ch, $v)['Status'], 'waits for an OK');
        $this->assertSame([], $this->http->sent);
        $this->http->answers = [ImpPlanFakeHttp::answer(200, '{}')];
        $r = $this->press($this->yOfficer, $id, $ch, $v);
        $this->assertSame([0, true, ''], [$r['Status'], $r['Posted'], $r['PostUrl']], 'an officer may, and no link is made up');
    }

    public function testAPictureTheSenderDidNotSeeIsNeverSent(): void
    {
        $ch = $this->connected('discord');
        [$id, $v] = $this->post($ch, 'Hello');
        [$a] = $this->image($id);
        [$b] = $this->image($id);
        $photo = $this->impPhoto($this->K, $this->Y, $this->memberY);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES ({$a}, {$photo})");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = {$photo}");
        (new ImpPlanAsset())->onPhotoStatus($photo, 'hidden');
        $this->assertSame($v, (int) $this->item($id)['Version'], 'a draft keeps its version');
        foreach ([$a, 0] as $seen) {
            $this->assertStringContainsString('picture for this post changed', $this->press($this->memberY, $id, $ch, $v, true, $seen)['Error']);
        }
        $this->assertSame([], $this->http->sent);
        $this->http->answers = [ImpPlanFakeHttp::answer(200, '{"id":"900","channel_id":"800"}')];
        $this->assertTrue($this->press($this->memberY, $id, $ch, $v, false, $b)['Posted']);
    }

    public function testATakedownTellsWhoeverSentAPostNobodyMarkedPosted(): void
    {
        $ch = $this->connected('instagram');
        [$id, $v] = $this->post($ch, 'Hello');
        [$asset] = $this->image($id);
        $photo = $this->impPhoto($this->K, $this->Y, $this->memberY);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES ({$asset}, {$photo})");
        $status = function (string $to) use ($photo): int {
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = '{$to}' WHERE imp_photo_id = {$photo}");
            return (int) (new ImpPlanAsset())->onPhotoStatus($photo, $to)['Notified'];
        };
        $this->assertSame(0, $status('hidden'), 'never sent');
        $status('active');
        $this->http->answers = [ImpPlanFakeHttp::answer(400)];
        $this->press($this->memberY, $id, $ch, $v);
        $this->assertSame(0, $status('hidden'), 'a send that failed never went out');
        $status('active');
        $this->http->answers = [];
        $this->assertSame(0, $this->press($this->memberY, $id, $ch, $v)['Status']);
        $this->assertSame(1, $status('hidden'));
        $this->assertSame(0, $status('hidden'), 'once');
        $notes = $this->pdo->query('SELECT message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$this->memberY} AND type = 'imp_plan'")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('A photo you sent to Our instagram on', $notes[0]['message']);
        $this->assertStringContainsString('&id=' . $id, $notes[0]['link']);

        // Marked posted by someone else: the poster is told, not the sender as well.
        $status('active');
        $items = new ImpPlanItem();
        $items->setActor($this->yOfficer);
        $this->assertSame(0, $items->markChannel($id, $ch, 'posted', '', 'kit')['Status']);
        $this->assertSame(1, $status('hidden'));
        $this->assertSame(1, $this->rowCount('notification', "mundane_id = {$this->yOfficer} AND type = 'imp_plan'"));
    }

    public function testATestSendIsMarkedAsOne(): void
    {
        $ch = $this->connected('instagram');
        $this->assertSame(0, $this->as($this->yOfficer)->test($this->K, $this->Y, $ch)['Status']);
        $d = json_decode($this->http->sent[0]['body'], true);
        $this->assertSame([true, 0], [$d['test'], $d['send_id']]);
        $this->assertSame(['url', 'alt_text', 'width', 'height', 'credit'], array_keys($d['image']), 'every field a real post has');
        $this->assertSame(1, preg_match('#^http://[^/]+/imp-post/(0-\d+-[0-9a-f]{40})\.jpg$#', $d['image']['url'], $u));
        $f = $this->as(0)->sharedImage($u[1]);
        $size = getimagesize((string) $f['Path']);
        $this->assertSame([$d['image']['width'], $d['image']['height'], 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        $this->http->answers = [ImpPlanFakeHttp::answer(410)];
        $this->assertStringContainsString('connect the channel again', $this->as($this->yOfficer)->test($this->K, $this->Y, $ch)['Error']);
        $this->assertSame(0, $this->rowCount('imp_plan_send', "imp_plan_channel_id = {$ch}"));
    }

    public function testDeletingAnItemDropsItsSends(): void
    {
        $ch = $this->connected('website');
        [$id, $v] = $this->post($ch, 'Hello');
        $this->assertSame(0, $this->press($this->memberY, $id, $ch, $v)['Status']);
        $this->assertSame(1, $this->rowCount('imp_plan_send', "imp_plan_item_id = {$id}"));
        $items = new ImpPlanItem();
        $items->setActor($this->yOfficer);
        $this->assertSame(0, $items->delete($id)['Status']);
        $this->assertSame(0, $this->rowCount('imp_plan_send', "imp_plan_item_id = {$id}"));
    }

    public function testASecretOpensOnlyInItsOwnContext(): void
    {
        $blob = ImpSecret::encrypt('hello', 'channel:1');
        $this->assertSame('hello', ImpSecret::decrypt($blob, 'channel:1'));
        $this->assertNull(ImpSecret::decrypt($blob, 'channel:2'));
        $this->assertNull(ImpSecret::decrypt('garbage', 'channel:1'));
        $this->assertNotSame($blob, ImpSecret::encrypt('hello', 'channel:1'));
        $this->assertNotSame(ImpSecret::sign('a', 'image'), ImpSecret::sign('a', 'other'));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function as(int $uid): ImpPlanConnection
    {
        $c = new ImpPlanConnection();
        $c->setActor($uid);
        $c->setHttp($this->http);
        return $c;
    }

    /** Press Send with the image the kit shows now, unless $assetId says otherwise. */
    private function press(int $uid, int $id, int $ch, int $version, bool $again = false, ?int $assetId = null): array
    {
        foreach ($assetId === null ? (new ImpPlanAsset())->forItem($id) : [] as $a) {
            $assetId ??= $a['Kind'] === 'image' && !$a['Blocked'] ? (int) $a['AssetId'] : null;
        }
        return $this->as($uid)->send($id, $ch, $version, $assetId ?? 0, $again);
    }

    /** What Discord says about a good webhook link. */
    private function hook(): array
    {
        return ImpPlanFakeHttp::answer(200, '{"type":1,"name":"ORK posts","guild_id":"700"}');
    }

    /** A new channel at Y, connected: to Discord when it is a Discord channel, else to Zapier. */
    private function connected(string $platform): int
    {
        $ch = $this->planChannel($this->K, $this->Y, $platform, 'Our ' . $platform);
        $this->http->answers = $platform === 'discord' ? [$this->hook()] : [];
        $r = $this->as($this->yOfficer)->connect($this->K, $this->Y, $ch, $platform === 'discord' ? self::DISCORD : self::ZAP);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->http->sent = $this->http->answers = [];
        return $ch;
    }

    /** @return array{0:int, 1:int} [itemId, version] */
    private function post(int $channelId, string $caption): array
    {
        $items = new ImpPlanItem();
        $items->setActor($this->memberY);
        $r = $items->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => 'Team only title', 'Date' => gmdate('Y-m-d', time() + 86400), 'Caption' => $caption, 'ChannelIds' => [$channelId],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return [(int) $r['ItemId'], (int) $r['Version']];
    }

    /** @return array{0:int, 1:string} [assetId, fileKey] */
    private function image(int $itemId): array
    {
        $s = (new ImpPlanFile())->storeImage($this->planJpeg(300, 200), 'image/jpeg');
        $this->assertSame(0, $s['Status']);
        $this->planFx['files'][] = $s['FileKey'];
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_asset (imp_plan_item_id, kind, origin, file_key, width, height, created_by, created_at)
             VALUES (?, 'image', 'studio', ?, 300, 200, 0, UTC_TIMESTAMP())"
        )->execute([$itemId, $s['FileKey']]);
        return [(int) $this->pdo->lastInsertId(), $s['FileKey']];
    }

    private function item(int $id): array
    {
        $items = new ImpPlanItem();
        $items->setActor($this->memberY);
        return $items->get($id)['Item'];
    }

    private function itemChannel(int $id, int $ch): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "imp_plan_item_channel WHERE imp_plan_item_id = {$id} AND imp_plan_channel_id = {$ch}")->fetch(PDO::FETCH_ASSOC);
    }

    private function lastSend(int $id): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "imp_plan_send WHERE imp_plan_item_id = {$id} ORDER BY imp_plan_send_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    }

    private function rowCount(string $table, string $where): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "{$table} WHERE {$where}")->fetchColumn();
    }
}
