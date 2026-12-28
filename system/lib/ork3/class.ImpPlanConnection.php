<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Connected channels: a manager links a Planner channel to an outside service
 * and anyone who may post the item can then press Send.
 *
 *   discord   the channel's own Discord webhook. Discord confirms the message,
 *             so the channel is marked posted with a link to it.
 *   webhook   Zapier or Make. They only confirm that they received the post,
 *             so the channel stays pending until a person marks it posted.
 *
 * Nothing here runs by itself: each delivery is one press of Send by a person,
 * under the same rules as Mark posted (ImpPlanItem::outgoing).
 *
 * The stored link lets anyone who holds it post, so it is encrypted
 * (ImpSecret), never returned by any method and never logged. Links are held to
 * a list of hosts, so the server can't be pointed at an address of its own network.
 *
 * Each send is recorded before the request leaves. When no clear answer comes
 * back the row says 'unknown', and sending again takes a second, explicit yes.
 */
class ImpPlanConnection
{
    use ImpPlanBase;

    /** A 'sending' row older than this lost its request (the server stopped): treated as unknown. */
    private const SENDING_SECONDS = 120;

    /** How long an image link handed to a webhook works. */
    private const IMAGE_SECONDS = 3 * 86400;

    /** The picture in a test post, 1080 x 1080. It ships with the code, so it is there on every server. */
    private const SAMPLE_IMAGE = '/assets/images/imp-sample-post.jpg';
    private const SAMPLE_SIZE = 1080;

    private const DISCORD_URL = '#^https://(?:(?:canary|ptb)\.)?discord(?:app)?\.com/api/(?:v\d{1,2}/)?webhooks/(\d{15,22})/([A-Za-z0-9_-]{40,100})/?$#D';
    private const DISCORD_API = 'https://discord.com/api/v10/webhooks/';
    private const DISCORD_CAPTION_MAX = 2000;
    private const DISCORD_ALT_MAX = 1024;

    /** Zapier's and Make's webhook hosts; IMP_WEBHOOK_HOSTS adds exact names. */
    private const WEBHOOK_HOST = '/^(?:hooks\.zapier\.com|hook\.(?:[a-z0-9-]+\.)?make\.com)$/D';
    private const WEBHOOK_URL_MAX = 500;

    private const E_OFF = 'Connecting channels is not set up on this server. An ORK admin has to turn it on first.';
    private const E_BROKEN = 'This connection stopped working. An officer needs to connect the channel again.';

    private ?ImpHttp $http = null;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** The transport (tests); null = the real one. */
    public function setHttp(?ImpHttp $http): void
    {
        $this->http = $http;
    }

    // -----------------------------------------------------------------------
    // Managing connections
    // -----------------------------------------------------------------------

    /** Need manage. → Ready (the server can store connections), Connections {channelId: {Kind, Label}}. */
    public function listing(int $k, int $p): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $px = DB_PREFIX;
        $out = [];
        foreach ($this->rows(
            "SELECT x.imp_plan_channel_id, x.kind, x.label
               FROM {$px}imp_plan_connection x
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = x.imp_plan_channel_id
              WHERE c.kingdom_id = :k AND c.park_id = :p",
            ['k' => $k, 'p' => $p]
        ) as $r) {
            $out[(int) $r['imp_plan_channel_id']] = ['Kind' => (string) $r['kind'], 'Label' => (string) $r['label']];
        }
        return $this->ok(['Ready' => ImpSecret::isConfigured(), 'Connections' => $out]);
    }

    /**
     * Need manage. Connect a channel, replacing any connection it has. A
     * Discord link (Discord channels only) is checked with Discord first; that
     * posts nothing. → Kind, Label, SigningSecret (webhook only: shown this
     * once, '' for Discord).
     */
    public function connect(int $k, int $p, int $channelId, string $url): array
    {
        [$channel, $refusal] = $this->managed($k, $p, $channelId);
        if ($refusal !== null) {
            return $refusal;
        }
        if (!ImpSecret::isConfigured()) {
            return $this->fail(self::E_OFF);
        }
        $url = trim($url);
        $sign = '';
        if (preg_match(self::DISCORD_URL, $url, $m) === 1) {
            if ((string) $channel['platform'] !== 'discord') {
                return $this->fail('That is a Discord link, but this channel is not a Discord channel.');
            }
            $found = $this->askDiscord(self::DISCORD_API . $m[1] . '/' . $m[2]);
            if (isset($found['Error'])) {
                return $this->fail($found['Error']);
            }
            $kind = 'discord';
            $label = $found['Name'];
            $secret = ['url' => self::DISCORD_API . $m[1] . '/' . $m[2], 'guild' => $found['Guild']];
        } elseif (self::webhookAllowed($url)) {
            $kind = 'webhook';
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $label = preg_match(self::WEBHOOK_HOST, $host) !== 1 ? $host : (str_ends_with($host, '.zapier.com') ? 'Zapier' : 'Make');
            $sign = bin2hex(random_bytes(24));
            $secret = ['url' => $url, 'sign' => $sign];
        } else {
            return $this->fail((string) $channel['platform'] === 'discord'
                ? 'Paste a Discord webhook link, or a webhook link from Zapier or Make.'
                : 'Paste a webhook link from Zapier or Make.');
        }
        $ok = $this->exec(
            'REPLACE INTO ' . DB_PREFIX . 'imp_plan_connection (imp_plan_channel_id, kind, label, secret, created_by, created_at)
             VALUES (:c, :kind, :label, :secret, :actor, :now)',
            [
                'c' => $channelId, 'kind' => $kind, 'label' => $this->clip($label, 120),
                'secret' => ImpSecret::encrypt((string) json_encode($secret), self::context($channelId)),
                'actor' => $this->actor, 'now' => $this->nowUtc(),
            ]
        );
        if (!$ok) {
            return $this->fail("The connection couldn't be saved. Please try again.");
        }
        $this->planLog('channel', $channelId, 'channel_connect', ['title' => (string) $channel['name'], 'kind' => $kind, 'label' => $label], $k, $p);
        return $this->ok(['Kind' => $kind, 'Label' => $label, 'SigningSecret' => $sign]);
    }

    /** Need manage. Forget the channel's connection; not an error when it has none. */
    public function disconnect(int $k, int $p, int $channelId): array
    {
        [$channel, $refusal] = $this->managed($k, $p, $channelId);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->connectionOf($channelId) === null) {
            return $this->ok();
        }
        if (!$this->forget($channelId)) {
            return $this->fail("The channel couldn't be disconnected. Please try again.");
        }
        $this->planLog('channel', $channelId, 'channel_disconnect', ['title' => (string) $channel['name']], $k, $p);
        return $this->ok();
    }

    /** Delete a channel's connection (a removed channel, or one now for another site). No access check: callers made it. */
    public function forget(int $channelId): bool
    {
        return $this->exec('DELETE FROM ' . DB_PREFIX . 'imp_plan_connection WHERE imp_plan_channel_id = :c', ['c' => $channelId]);
    }

    /**
     * Need manage. Send a webhook channel a made-up post marked "test": true,
     * so Zapier or Make has every field to set up with.
     */
    public function test(int $k, int $p, int $channelId): array
    {
        [$channel, $refusal] = $this->managed($k, $p, $channelId);
        if ($refusal !== null) {
            return $refusal;
        }
        $conn = $this->connectionOf($channelId);
        if ($conn === null || $conn['kind'] !== 'webhook') {
            return $this->fail('Only a Zapier or Make connection takes a test.');
        }
        $secret = $this->secretOf($conn);
        if ($secret === null) {
            return $this->fail(self::E_BROKEN);
        }
        $body = self::payload([
            'test' => true,
            'send_id' => 0,
            'group' => $this->scopeName($k, $p),
            'channel' => ['id' => $channelId, 'name' => (string) $channel['name'], 'platform' => (string) $channel['platform'], 'link' => (string) $channel['link']],
            'post' => ['id' => 0, 'caption' => 'This is a test from ORK Marketing.', 'date' => gmdate('Y-m-d'), 'time' => '18:00', 'time_zone' => 'UTC'],
            'image' => ['url' => self::imageUrl(0), 'alt_text' => 'A sample picture', 'width' => self::SAMPLE_SIZE, 'height' => self::SAMPLE_SIZE, 'credit' => ''],
        ]);
        $sent = $this->deliverWebhook($secret, $body);
        return $sent['State'] === 'sent' ? $this->ok() : $this->fail($sent['Error']);
    }

    // -----------------------------------------------------------------------
    // Sending
    // -----------------------------------------------------------------------

    /**
     * Send the item, as saved at $version, to one of its connected channels.
     * Refused exactly where Mark posted is (ImpPlanItem::outgoing), and when
     * the image that would go is not $assetId, the one the sender was looking
     * at (0 = none): a takedown can swap it without a new version.
     *
     * When an earlier send went out, or may have, the answer is Status 1 with
     * Confirm = true; the same call with $again sends anyway.
     * → State 'sent', Kind, Posted (the channel was marked posted), PostUrl.
     */
    public function send(int $itemId, int $channelId, int $version, int $assetId, bool $again = false): array
    {
        $items = new ImpPlanItem();
        $items->setActor($this->actor);
        $px = DB_PREFIX;

        // The claim: the item row is locked, so two presses at once can't both send.
        $this->db->BeginTrans();
        try {
            $this->row("SELECT imp_plan_item_id FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $itemId]);
            $post = $items->outgoing($itemId, $channelId, $version);
            $refusal = (int) $post['Status'] !== 0 ? $post : null;
            $conn = $refusal === null ? $this->connectionOf($channelId) : null;
            $secret = $conn === null ? null : $this->secretOf($conn);
            if ($refusal === null) {
                $refusal = $this->sendRefusal($post, $conn, $secret, $assetId, $again);
            }
            $sendId = 0;
            if ($refusal === null) {
                $sendId = $this->exec(
                    "INSERT INTO {$px}imp_plan_send
                        (imp_plan_item_id, imp_plan_channel_id, imp_plan_asset_id, kind, state, error, sent_by, sent_at)
                     VALUES (:i, :c, :a, :kind, 'sending', '', :actor, :now)",
                    [
                        'i' => $itemId, 'c' => $channelId, 'a' => (int) ($post['Image']['AssetId'] ?? 0),
                        'kind' => $conn['kind'], 'actor' => $this->actor, 'now' => $this->nowUtc(),
                    ]
                ) ? $this->lastId() : 0;
            }
            if ($refusal !== null || $sendId <= 0 || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $refusal ?? $this->fail("The post couldn't be sent. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanConnection::send: ' . $e->getMessage());
            return $this->fail("The post couldn't be sent. Please try again.");
        }

        try {
            $out = $conn['kind'] === 'discord'
                ? $this->deliverDiscord($secret, $post)
                : $this->deliverWebhook($secret, $this->postPayload($sendId, $post));
        } catch (Throwable $e) {
            error_log('ImpPlanConnection::send ' . $sendId . ': ' . get_class($e));
            $out = self::outcome('unknown', self::unsure((string) $post['ChannelName']));
        }
        $this->exec(
            "UPDATE {$px}imp_plan_send SET state = :s, error = :e WHERE imp_plan_send_id = :id",
            ['s' => $out['State'], 'e' => $this->clip($out['Error'], 255), 'id' => $sendId]
        );
        $this->planLog(
            'item',
            $itemId,
            $out['State'] === 'sent' ? 'channel_sent' : 'channel_send_failed',
            ['title' => (string) $post['Title'], 'channel' => (string) $post['ChannelName'], 'channel_id' => $channelId, 'kind' => $conn['kind'], 'state' => $out['State']],
            (int) $post['KingdomId'],
            (int) $post['ParkId']
        );
        if ($out['State'] !== 'sent') {
            return $this->fail($out['Error']) + ['State' => $out['State']];
        }
        $posted = false;
        if ($conn['kind'] === 'discord') {
            // The message is up whatever happens here; a mark that fails can still be made by hand.
            $mark = $items->markChannel($itemId, $channelId, 'posted', $out['PostUrl'], 'send');
            $posted = (int) $mark['Status'] === 0;
        }
        return $this->ok(['State' => 'sent', 'Kind' => $conn['kind'], 'Posted' => $posted, 'PostUrl' => $out['PostUrl']]);
    }

    /**
     * For an item's channels: {channelId: {Kind '' | 'discord' | 'webhook',
     * LastSend null | {State, At (UTC), By}}}. No access check: ImpPlanItem
     * has made it. Never the link or its label.
     *
     * @return array<int, array{Kind:string, LastSend:?array}>
     */
    public function forItem(int $itemId): array
    {
        $px = DB_PREFIX;
        $on = ImpSecret::isConfigured();
        $out = [];
        foreach ($this->rows(
            "SELECT ic.imp_plan_channel_id AS channel_id, x.kind, s.state, s.sent_at, s.sent_by
               FROM {$px}imp_plan_item_channel ic
               LEFT JOIN {$px}imp_plan_connection x ON x.imp_plan_channel_id = ic.imp_plan_channel_id
               LEFT JOIN {$px}imp_plan_send s ON s.imp_plan_send_id = (
                    SELECT MAX(l.imp_plan_send_id) FROM {$px}imp_plan_send l
                     WHERE l.imp_plan_item_id = ic.imp_plan_item_id AND l.imp_plan_channel_id = ic.imp_plan_channel_id)
              WHERE ic.imp_plan_item_id = :id",
            ['id' => $itemId]
        ) as $r) {
            $out[(int) $r['channel_id']] = [
                'Kind' => $on ? (string) ($r['kind'] ?? '') : '',
                'LastSend' => ($r['state'] ?? null) === null ? null : [
                    'State' => $this->stateNow($r),
                    'At' => (string) $r['sent_at'],
                    'By' => $this->personaOf((int) $r['sent_by']),
                ],
            ];
        }
        return $out;
    }

    /**
     * The image behind a signed link given to a webhook, for a caller with no
     * session: {sendId}-{expires}-{signature}, where send 0 is a test post's
     * sample picture. Null once the link has
     * expired, the item or image is gone, a photo in it was taken down or
     * Marketing is off for the group, so a takedown stops the link at once.
     *
     * @return array{Path:string, Mime:string, Name:string}|null
     */
    public function sharedImage(string $token): ?array
    {
        if (!ImpSecret::isConfigured() || preg_match('/^(\d{1,10})-(\d{10})-([0-9a-f]{40})$/D', $token, $m) !== 1
            || !hash_equals(ImpSecret::sign($m[1] . '-' . $m[2], 'image'), $m[3]) || (int) $m[2] < time()) {
            return null;
        }
        if ((int) $m[1] === 0) {
            return ['Path' => dirname(__DIR__, 3) . self::SAMPLE_IMAGE, 'Mime' => 'image/jpeg', 'Name' => 'sample.jpg'];
        }
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT s.imp_plan_item_id, s.imp_plan_asset_id, i.kingdom_id, i.park_id
               FROM {$px}imp_plan_send s
               JOIN {$px}imp_plan_item i ON i.imp_plan_item_id = s.imp_plan_item_id
              WHERE s.imp_plan_send_id = :id",
            ['id' => (int) $m[1]]
        );
        if ($r === null || !Ork3::$Lib->impaccess->isEnabled((int) $r['kingdom_id'], (int) $r['park_id'])) {
            return null;
        }
        $assets = new ImpPlanAsset();
        foreach ($assets->forItem((int) $r['imp_plan_item_id']) as $a) {
            if ((int) $a['AssetId'] === (int) $r['imp_plan_asset_id'] && $a['Kind'] === 'image' && !$a['Blocked']) {
                return $assets->file((int) $a['AssetId'], 'full');
            }
        }
        return null;
    }

    /** Whether $url may be a webhook: https on a known host, no user, port or fragment. */
    public static function webhookAllowed(string $url): bool
    {
        if (strlen($url) > self::WEBHOOK_URL_MAX || preg_match('/^[\x21-\x7e]+$/D', $url) !== 1 || strpbrk($url, '<>"\\') !== false) {
            return false;
        }
        $u = parse_url($url);
        if (!is_array($u) || strtolower($u['scheme'] ?? '') !== 'https' || strlen($u['path'] ?? '') < 2
            || isset($u['user']) || isset($u['pass']) || isset($u['port']) || isset($u['fragment'])) {
            return false;
        }
        $host = strtolower($u['host'] ?? '');
        $extra = defined('IMP_WEBHOOK_HOSTS') ? array_filter(array_map('trim', explode(',', strtolower((string) constant('IMP_WEBHOOK_HOSTS'))))) : [];
        return preg_match(self::WEBHOOK_HOST, $host) === 1 || in_array($host, $extra, true);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** Why this post can't go to this connection now, or null. $post: ImpPlanItem::outgoing(). */
    private function sendRefusal(array $post, ?array $conn, ?array $secret, int $assetId, bool $again): ?array
    {
        if ($conn === null) {
            return $this->fail('This channel is not connected. Copy the post and publish it yourself.');
        }
        if ($secret === null) {
            return $this->fail(self::E_BROKEN);
        }
        $caption = (string) $post['Caption'];
        if ($post['ImageProblem'] !== '') {
            return $this->fail($post['ImageProblem']);
        }
        if ((int) ($post['Image']['AssetId'] ?? 0) !== $assetId) {
            return $this->fail('The picture for this post changed since you opened it. Check the new one, then send it.');
        }
        if (trim($caption) === '' && $post['Image'] === null) {
            return $this->fail('Write a caption or add an image first.');
        }
        if ($conn['kind'] === 'discord' && mb_strlen($caption) > self::DISCORD_CAPTION_MAX) {
            return $this->fail('Discord allows ' . number_format(self::DISCORD_CAPTION_MAX) . ' characters. Shorten the caption for this channel.');
        }
        $last = $this->row(
            'SELECT state, sent_at FROM ' . DB_PREFIX . 'imp_plan_send
              WHERE imp_plan_item_id = :i AND imp_plan_channel_id = :c ORDER BY imp_plan_send_id DESC LIMIT 1',
            ['i' => (int) $post['ItemId'], 'c' => (int) $post['ChannelId']]
        );
        $state = $last === null ? '' : $this->stateNow($last);
        if ($state === 'sending') {
            return $this->fail('This post is being sent right now. Give it a minute.');
        }
        if (!$again && ($state === 'sent' || $state === 'unknown')) {
            return $this->fail($state === 'sent'
                ? 'This post was already sent to ' . $post['ChannelName'] . '. Send it again?'
                : 'The last try may have gone out. Look at ' . $post['ChannelName'] . ' first. Send it again?') + ['Confirm' => true];
        }
        return null;
    }

    /** A send row's state; one still 'sending' long after it began is unknown. */
    private function stateNow(array $r): string
    {
        $state = (string) $r['state'];
        return $state === 'sending' && strtotime($r['sent_at'] . ' UTC') < time() - self::SENDING_SECONDS ? 'unknown' : $state;
    }

    /** @return array{Name:string, Guild:string}|array{Error:string} */
    private function askDiscord(string $url): array
    {
        $r = $this->http()->request('GET', $url);
        $d = $r['Code'] === 200 ? json_decode($r['Body'], true) : null;
        // Type 1 is an incoming webhook, the kind that can post.
        if (is_array($d) && (int) ($d['type'] ?? 0) === 1) {
            $guild = (string) ($d['guild_id'] ?? '');
            return [
                'Name' => trim((string) ($d['name'] ?? '')) ?: 'Discord',
                'Guild' => ctype_digit($guild) ? $guild : '',
            ];
        }
        return ['Error' => $r['Code'] >= 400 && $r['Code'] < 500 && $r['Code'] !== 429
            ? "Discord doesn't recognize that link. Copy it again from the channel's settings, under Integrations, Webhooks."
            : "Discord didn't answer. Try again in a minute."];
    }

    /** @return array{State:string, Error:string, PostUrl:string} */
    private function deliverDiscord(array $secret, array $post): array
    {
        $caption = (string) $post['Caption'];
        // No mention in a caption may ping anyone: a member could otherwise reach @everyone.
        $message = ['content' => $caption, 'allowed_mentions' => ['parse' => []]];
        $url = $secret['url'] . '?wait=true';
        if ($post['Image'] === null) {
            $r = $this->http()->request('POST', $url, ['Content-Type: application/json'], self::json($message));
        } else {
            $file = $this->imageFile((int) $post['Image']['AssetId']);
            if ($file === null) {
                return self::outcome('failed', "The image couldn't be read. Make a new image.");
            }
            $message['attachments'] = [[
                'id' => 0, 'filename' => 'post.jpg', 'description' => mb_substr((string) $post['Image']['AltText'], 0, self::DISCORD_ALT_MAX),
            ]];
            $b = 'ork-' . bin2hex(random_bytes(16));
            $body = "--{$b}\r\nContent-Disposition: form-data; name=\"payload_json\"\r\nContent-Type: application/json\r\n\r\n" . self::json($message)
                . "\r\n--{$b}\r\nContent-Disposition: form-data; name=\"files[0]\"; filename=\"post.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n" . $file
                . "\r\n--{$b}--\r\n";
            $r = $this->http()->request('POST', $url, ['Content-Type: multipart/form-data; boundary=' . $b], $body);
        }
        $out = self::judge($r, (string) $post['ChannelName']);
        $d = $out['State'] === 'sent' ? json_decode($r['Body'], true) : null;
        if (is_array($d) && ($secret['guild'] ?? '') !== '' && ctype_digit((string) ($d['id'] ?? '')) && ctype_digit((string) ($d['channel_id'] ?? ''))) {
            $out['PostUrl'] = 'https://discord.com/channels/' . $secret['guild'] . '/' . $d['channel_id'] . '/' . $d['id'];
        }
        return $out;
    }

    /**
     * POST a signed JSON body: X-ORK-Signature: t={unix time},v1={hex
     * HMAC-SHA256 of "{t}.{body}" with the channel's signing secret}.
     *
     * @return array{State:string, Error:string, PostUrl:string}
     */
    private function deliverWebhook(array $secret, string $body): array
    {
        $t = time();
        return self::judge($this->http()->request('POST', $secret['url'], [
            'Content-Type: application/json',
            'X-ORK-Signature: t=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, (string) ($secret['sign'] ?? '')),
        ], $body), 'the webhook');
    }

    /**
     * What an answer means. A refusal (3xx, 4xx) or a request that never left
     * is failed and safe to retry; silence or a 5xx may have gone out.
     */
    private static function judge(array $r, string $where): array
    {
        $code = $r['Code'];
        if ($code >= 200 && $code < 300) {
            return self::outcome('sent');
        }
        if (!$r['Reached']) {
            return self::outcome('failed', "Couldn't reach " . $where . '. Nothing was sent. Try again in a minute.');
        }
        if ($code === 0 || $code >= 500) {
            return self::outcome('unknown', self::unsure($where));
        }
        if ($code === 429) {
            return self::outcome('failed', 'Too many posts at once. Nothing was sent. Try again in a minute.');
        }
        return in_array($code, [401, 403, 404, 410], true)
            ? self::outcome('failed', self::E_BROKEN)
            : self::outcome('failed', ucfirst($where) . ' refused the post (code ' . $code . '). Nothing was sent.');
    }

    private static function unsure(string $where): string
    {
        return 'No clear answer came back, so it may have gone out. Look at ' . $where . ' before you send it again.';
    }

    /** @return array{State:string, Error:string, PostUrl:string} */
    private static function outcome(string $state, string $error = ''): array
    {
        return ['State' => $state, 'Error' => $error, 'PostUrl' => ''];
    }

    /** The webhook body of a real post. The title stays out: the Planner promises that only the team sees it. */
    private function postPayload(int $sendId, array $post): string
    {
        $image = null;
        if ($post['Image'] !== null) {
            $image = [
                'url' => self::imageUrl($sendId),
                'alt_text' => (string) $post['Image']['AltText'],
                'width' => (int) $post['Image']['Width'],
                'height' => (int) $post['Image']['Height'],
                'credit' => (string) $post['Image']['CreditLine'],
            ];
        }
        return self::payload([
            'test' => false,
            'send_id' => $sendId,
            'group' => $this->scopeName((int) $post['KingdomId'], (int) $post['ParkId']),
            'channel' => ['id' => (int) $post['ChannelId'], 'name' => (string) $post['ChannelName'], 'platform' => (string) $post['Platform'], 'link' => (string) $post['Link']],
            'post' => [
                'id' => (int) $post['ItemId'], 'caption' => (string) $post['Caption'],
                'date' => (string) $post['Date'], 'time' => (string) $post['Time'], 'time_zone' => (string) $post['Tz'],
            ],
            'image' => $image,
        ]);
    }

    /** The signed link sharedImage() answers. */
    private static function imageUrl(int $sendId): string
    {
        $link = $sendId . '-' . (time() + self::IMAGE_SECONDS);
        return ImpSuite::postImageUrl($link . '-' . ImpSecret::sign($link, 'image'));
    }

    private static function payload(array $data): string
    {
        return self::json(['event' => 'post.send', 'version' => 1] + $data);
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function imageFile(int $assetId): ?string
    {
        $f = (new ImpPlanAsset())->file($assetId, 'full');
        $bytes = $f === null || !is_readable($f['Path']) ? false : file_get_contents($f['Path']);
        return $bytes === false || $bytes === '' ? null : $bytes;
    }

    /** [channel row, null] for a manager of [k,p] and a channel there, else [null, refusal]. */
    private function managed(int $k, int $p, int $channelId): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return [null, $gate];
        }
        $row = $this->row(
            'SELECT name, platform, link FROM ' . DB_PREFIX . 'imp_plan_channel WHERE imp_plan_channel_id = :c AND kingdom_id = :k AND park_id = :p',
            ['c' => $channelId, 'k' => $k, 'p' => $p]
        );
        return $row === null ? [null, $this->fail('Unknown channel.')] : [$row, null];
    }

    private function connectionOf(int $channelId): ?array
    {
        return $this->row(
            'SELECT imp_plan_channel_id, kind, label, secret FROM ' . DB_PREFIX . 'imp_plan_connection WHERE imp_plan_channel_id = :c',
            ['c' => $channelId]
        );
    }

    /** The decrypted {url, guild | sign}, or null when it can't be read. */
    private function secretOf(array $conn): ?array
    {
        $json = ImpSecret::decrypt((string) $conn['secret'], self::context((int) $conn['imp_plan_channel_id']));
        $d = $json === null ? null : json_decode($json, true);
        return is_array($d) && is_string($d['url'] ?? null) ? $d : null;
    }

    private static function context(int $channelId): string
    {
        return 'channel:' . $channelId;
    }

    private function http(): ImpHttp
    {
        return $this->http ??= new ImpHttp();
    }
}
