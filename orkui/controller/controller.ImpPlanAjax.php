<?php

require_once __DIR__ . '/imp_ajax.php';

/**
 * Controller_ImpPlanAjax — JSON actions for the Marketing Planner (IMP suite module 'planner').
 *
 * Envelope (ImpAjaxBase): {status:0, ...} on success; {status:1, error}
 * invalid input; {status:3, error} denied; {status:5, error:'Not logged in.'}.
 * A stale version answers {status:1, conflict:true, by, at, version, error}.
 *
 * Every action is POST, needs login and the session token (Model_Imp::
 * csrf_token()) in the X-CSRF-Token header (none is exempt). Actions that
 * take `scope` ('a' | 'k{id}' | 'p{id}') need a role there with IMP on;
 * actions on an existing item, asset or campaign take its id and the lib
 * checks access against the record's own scope. Lowercase top-level keys;
 * nested lib rows pass through unchanged (PascalCase). planner-design §7.2:
 *
 *   calendar          scope, from, to, rollup                     -> calendar (Items, Rollup, Bands, Events,
 *                                                                    ParkDays, Asks, Cadence, External, Truncated)
 *   list              scope, from, to, status, type (JSON lists), channel_id, assignee_id, campaign_id,
 *                     event_detail_id                             -> items, truncated
 *   upnext            scope                                       -> up_next {Yours, Nobody, AwaitingOk, Asks}, badge
 *   item              item_id                                     -> item, access, can_delete
 *   itemsave          scope, item_id (0 = create), version, force, unlock, item (JSON, <= 60000 bytes)
 *                                                                 -> item_id, version, item_status
 *   itemquick         scope, title, date, time, tz, channel_ids   -> item_id, chip
 *   itemstatus        item_id, to, unlock, via                    -> item_status, awaiting_ok
 *   itemchannel       item_id, channel_id, state, url, via        -> item_status, channel_state
 *   itemsend          item_id, channel_id, version, asset_id (the image shown, 0 = none), again
 *                                                                 -> kind, posted, post_url; a refusal that a second
 *                                                                    yes can pass carries confirm: true
 *   itemmove          item_id, date, time (absent = keep), tz     -> item_id
 *   itemassign        item_id, assignee_id                        -> assignee_persona
 *   itemduplicate     item_id, shift_days                         -> item_id
 *   itemdelete        item_id                                     -> {}
 *   itembulkcampaign  scope, item_ids (JSON), campaign_id         -> changed
 *   itemhistory       item_id                                     -> entries
 *   itemok            item_id, ok ('1' approve | '0' send back), note -> item_status
 *   people            scope                                       -> people
 *   reassign          scope, from_id, to_id, apply ('0' = count only) -> count
 *   attach            multipart: file, item_id, kind, origin, size_key, alt_text, photo_ids (JSON),
 *                     replace_asset_id, design_id, design_rev, attest_no_minors, attest_consent
 *                                                                 -> asset_id, caption_added, count, ready_ok
 *   attachdesign      item_id, design_id, design_rev, label, photo_ids (JSON), format_key
 *                                                                 -> asset_id, ready_ok
 *   attachkit         item_id, kit_item_id, label                 -> kit
 *   assetremove       asset_id                                    -> count
 *   kitlink           item_id, kit (JSON [{Id, Label}])           -> kit
 *   channels          scope, archived                             -> channels
 *   channelsave       scope, channel (JSON)                       -> channel_id
 *   channelstarters   scope, rows (JSON)                          -> created
 *   channelarchive    scope, channel_id, archived                 -> {}
 *   channelremove     scope, channel_id                           -> {}
 *   channelconnect    scope, channel_id, url                      -> kind, label, signing_secret
 *   channeldisconnect scope, channel_id                           -> {}
 *   channeltest       scope, channel_id                           -> {}
 *   settingssave      scope, default_post_time, needs_ok          -> settings
 *   onboardingdismiss scope                                       -> {}
 *   campaigns         scope                                       -> campaigns
 *   campaign          campaign_id                                 -> campaign, access, results (null when refused)
 *   campaignsave      scope, version, force, campaign (JSON)      -> campaign_id, version
 *   campaigndelete    campaign_id                                 -> {}
 *   campaignretro     campaign_id, note, result ('' = unset)      -> campaign_id, version
 *   campaigncopy      campaign_id, new_start, new_name            -> campaign_id, items, skipped, retro_note
 *   anchor            scope, detail_id                            -> panel
 *   suggest           scope, detail_id, template, tz, previous ('1' = last time's plan)
 *                                                                 -> template ('previous' then), templates, rows,
 *                                                                    retro_note, from_date
 *   suggestadd        scope, detail_id, rows (JSON), tz           -> created, item_ids
 *   shift             scope, detail_id                            -> shifted, days
 *   skipremaining     scope, detail_id                            -> skipped
 *   cancelnotice      scope, detail_id, tz                        -> item_id
 *   eventfacts        scope, detail_id                            -> facts
 *   ideas             scope, date, detail_id, parkday_id          -> ideas (starter captions), facts (the event's, or null)
 *   askadopt          scope, source_item_id                       -> item_id, skipped_assets
 *   askdismiss        scope, source_item_id                       -> {}
 *   seriescreate      item_id, rule (JSON)                        -> series_id, created
 *   parkdayseries     scope, parkday_id, channel_ids (JSON), tz   -> series_id, created
 *   seriesstop        series_id                                   -> {}
 *   feed              scope, kind ('mine' | 'scope'), op ('status' | 'enable' | 'reset' | 'disable')
 *                                                                 -> mine {On, Url}, scope_feed {On, Url}
 */
class Controller_ImpPlanAjax extends Controller
{
    use ImpAjaxBase;

    /** The largest `item` JSON itemsave accepts. */
    private const ITEM_MAX_BYTES = 60000;

    private const E_DESIGN = 'Save the design first.';

    private const FEED_OPS = ['status', 'enable', 'reset', 'disable'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        $this->load_model('ImpPlan');
        $this->requireCsrf(strtolower((string) $this->method));
    }

    // -----------------------------------------------------------------------
    // Helpers (the rest come from ImpAjaxBase)
    // -----------------------------------------------------------------------

    /** The posted scope as [k, p] after the shared scope check. */
    private function kp(int $uid, string $need = 'view'): array
    {
        $s = $this->requireScope($uid, $need);
        return [(int) $s['kingdom_id'], (int) $s['park_id']];
    }

    /** A lib envelope: a Conflict answers {status:1, conflict:true, ...}; any other failure fails; else it is returned. */
    private function okOrConflict(array $r): array
    {
        if ((int) ($r['Status'] ?? 1) !== 0 && !empty($r['Conflict'])) {
            $this->jsonOut([
                'status'   => 1,
                'conflict' => true,
                'by'       => (string) ($r['By'] ?? ''),
                'at'       => (string) ($r['At'] ?? ''),
                'version'  => (int) ($r['Version'] ?? 0),
                'error'    => (string) (($r['Error'] ?? '') !== '' ? $r['Error'] : 'Someone else changed this.'),
            ]);
        }
        return $this->ok($r);
    }

    /** Whether $path is a file PHP received with this request (protected: a test probe replaces it). */
    protected function uploaded(string $path): bool
    {
        return $path !== '' && is_uploaded_file($path);
    }

    /** POST $key when it was sent (an empty string counts), else null. */
    private function present(string $key): ?string
    {
        if (!array_key_exists($key, $_POST) || !is_scalar($_POST[$key])) {
            return null;
        }
        return (string) $_POST[$key];
    }

    // -----------------------------------------------------------------------
    // Calendar reads
    // -----------------------------------------------------------------------
    public function calendar($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->calendar_page($k, $p, $this->strPost('from'), $this->strPost('to'), ['rollup' => $this->boolPost('rollup')]));
        unset($r['Status'], $r['Error']);
        $this->jsonOut(['status' => 0, 'calendar' => $r]);
    }

    public function list($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $filter = [
            'from'   => $this->strPost('from'),
            'to'     => $this->strPost('to'),
            'status' => $this->stringList('status'),
            'type'   => $this->stringList('type'),
        ];
        foreach (['channel_id', 'assignee_id', 'campaign_id', 'event_detail_id'] as $key) {
            $v = $this->present($key);
            if ($v !== null && $v !== '') {
                $filter[$key] = $v;
            }
        }
        $r = $this->ok($this->ImpPlan->item_list($k, $p, $filter));
        $this->jsonOut(['status' => 0, 'items' => $r['Items'], 'truncated' => (bool) $r['Truncated']]);
    }

    public function upnext($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->reminder_up_next($k, $p));
        unset($r['Status'], $r['Error']);
        $this->jsonOut(['status' => 0, 'up_next' => $r, 'badge' => $this->ImpPlan->reminder_badge($uid, $k, $p)]);
    }

    public function people($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->item_people($k, $p));
        $this->jsonOut(['status' => 0, 'people' => $r['People']]);
    }

    // -----------------------------------------------------------------------
    // Items
    // -----------------------------------------------------------------------
    public function item($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->item_get($this->intPost('item_id')));
        $this->jsonOut(['status' => 0, 'item' => $r['Item'], 'access' => (string) $r['Access'], 'can_delete' => (bool) $r['CanDelete']]);
    }

    public function itemsave($a = null)
    {
        $uid = $this->requireLogin();
        $in = $this->jsonPost('item', [], self::ITEM_MAX_BYTES);
        $itemId = $this->intPost('item_id');
        if ($itemId > 0) {
            $r = $this->okOrConflict($this->ImpPlan->item_update(
                $itemId,
                $in,
                $this->intPost('version'),
                $this->boolPost('force'),
                $this->boolPost('unlock')
            ));
        } else {
            [$k, $p] = $this->kp($uid);
            $r = $this->ok($this->ImpPlan->item_create($k, $p, $in));
        }
        $this->jsonOut([
            'status'      => 0,
            'item_id'     => (int) $r['ItemId'],
            'version'     => (int) $r['Version'],
            'item_status' => (string) $r['ItemStatus'],
        ]);
    }

    public function itemquick($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $date = $this->strPost('date');
        $r = $this->ok($this->ImpPlan->item_create($k, $p, [
            'Type'       => 'social',
            'Title'      => $this->strPost('title'),
            'Date'       => $date,
            'Time'       => $this->strPost('time'),
            'Tz'         => $this->strPost('tz'),
            'ChannelIds' => $this->intList('channel_ids'),
            'AssigneeId' => $this->ImpPlan->item_new_defaults($k, $p)['AssigneeId'],
        ]));
        $id = (int) $r['ItemId'];
        $chip = null;
        $cal = $this->ImpPlan->item_calendar($k, $p, $date, $date);
        foreach ((int) $cal['Status'] === 0 ? $cal['Items'] : [] as $c) {
            if ((int) ($c['ItemId'] ?? 0) === $id) {
                $chip = $c;
                break;
            }
        }
        $this->jsonOut(['status' => 0, 'item_id' => $id, 'chip' => $chip]);
    }

    public function itemstatus($a = null)
    {
        $this->requireLogin();
        $via = $this->strPost('via');
        $r = $this->ok($this->ImpPlan->item_set_status(
            $this->intPost('item_id'),
            $this->strPost('to'),
            $this->boolPost('unlock'),
            $via !== '' ? $via : 'item'
        ));
        $this->jsonOut(['status' => 0, 'item_status' => (string) $r['ItemStatus'], 'awaiting_ok' => (bool) ($r['AwaitingOk'] ?? false)]);
    }

    public function itemchannel($a = null)
    {
        $this->requireLogin();
        $via = $this->strPost('via');
        $r = $this->ok($this->ImpPlan->item_mark_channel(
            $this->intPost('item_id'),
            $this->intPost('channel_id'),
            $this->strPost('state'),
            $this->strPost('url'),
            $via !== '' ? $via : 'item'
        ));
        $this->jsonOut(['status' => 0, 'item_status' => (string) $r['ItemStatus'], 'channel_state' => (string) $r['ChannelState']]);
    }

    public function itemsend($a = null)
    {
        $this->requireLogin();
        // The other end may take seconds: don't hold the session, and finish even if the person leaves.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        $r = $this->ImpPlan->item_send($this->intPost('item_id'), $this->intPost('channel_id'), $this->intPost('version'), $this->intPost('asset_id'), $this->boolPost('again'));
        if ((int) $r['Status'] !== 0 && !empty($r['Confirm'])) {
            $this->jsonOut(['status' => 1, 'confirm' => true, 'error' => (string) $r['Error']]);
        }
        $this->ok($r);
        $this->jsonOut(['status' => 0, 'kind' => (string) $r['Kind'], 'posted' => (bool) $r['Posted'], 'post_url' => (string) $r['PostUrl']]);
    }

    public function itemmove($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->item_move(
            $this->intPost('item_id'),
            $this->strPost('date'),
            $this->present('time'),
            $this->strPost('tz')
        ));
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId']]);
    }

    public function itemassign($a = null)
    {
        $this->requireLogin();
        $itemId = $this->intPost('item_id');
        $this->ok($this->ImpPlan->item_assign($itemId, $this->intPost('assignee_id')));
        $g = $this->ImpPlan->item_get($itemId);
        $persona = (int) $g['Status'] === 0 ? (string) ($g['Item']['AssigneePersona'] ?? '') : '';
        $this->jsonOut(['status' => 0, 'assignee_persona' => $persona]);
    }

    public function itemduplicate($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->item_duplicate($this->intPost('item_id'), $this->intPost('shift_days')));
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId']]);
    }

    public function itemdelete($a = null)
    {
        $this->requireLogin();
        $this->ok($this->ImpPlan->item_delete($this->intPost('item_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function itembulkcampaign($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->item_bulk_campaign($k, $p, $this->intList('item_ids'), $this->intPost('campaign_id')));
        $this->jsonOut(['status' => 0, 'changed' => (int) $r['Changed']]);
    }

    public function itemhistory($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->item_history($this->intPost('item_id')));
        $this->jsonOut(['status' => 0, 'entries' => $r['Entries']]);
    }

    public function itemok($a = null)
    {
        $this->requireLogin();
        $itemId = $this->intPost('item_id');
        $r = $this->ok($this->boolPost('ok')
            ? $this->ImpPlan->item_approve($itemId)
            : $this->ImpPlan->item_send_back($itemId, $this->strPost('note')));
        $this->jsonOut(['status' => 0, 'item_status' => (string) $r['ItemStatus']]);
    }

    public function reassign($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $r = $this->ok($this->ImpPlan->item_reassign_all(
            $k,
            $p,
            $this->intPost('from_id'),
            $this->intPost('to_id'),
            !$this->boolPost('apply')
        ));
        $this->jsonOut(['status' => 0, 'count' => (int) $r['Count']]);
    }

    // -----------------------------------------------------------------------
    // Asks to share from above (PL-S1)
    // -----------------------------------------------------------------------
    public function askadopt($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->item_adopt($this->intPost('source_item_id'), $k, $p));
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId'], 'skipped_assets' => (int) ($r['SkippedAssets'] ?? 0)]);
    }

    public function askdismiss($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $this->ok($this->ImpPlan->item_dismiss_ask($this->intPost('source_item_id'), $k, $p));
        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // Recurring items (PL-S3) and calendar feeds (PL-S6)
    // -----------------------------------------------------------------------
    public function seriescreate($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->series_create_from_item($this->intPost('item_id'), $this->jsonPost('rule')));
        $this->jsonOut(['status' => 0, 'series_id' => (int) $r['SeriesId'], 'created' => (int) ($r['Created'] ?? 0)]);
    }

    public function parkdayseries($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->series_create_for_park_day(
            $k,
            $p,
            $this->intPost('parkday_id'),
            $this->intList('channel_ids') ?: $this->ImpPlan->item_new_defaults($k, $p)['ChannelIds'],
            $this->strPost('tz')
        ));
        $this->jsonOut(['status' => 0, 'series_id' => (int) $r['SeriesId'], 'created' => (int) ($r['Created'] ?? 0)]);
    }

    public function seriesstop($a = null)
    {
        $this->requireLogin();
        $this->ok($this->ImpPlan->series_stop($this->intPost('series_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function feed($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $op = $this->strPost('op');
        if (!in_array($op, self::FEED_OPS, true)) {
            $this->jsonOut(['status' => 1, 'error' => 'Choose what to do with the calendar link.']);
        }
        $kind = $this->strPost('kind');
        if ($op === 'enable') {
            $this->ok($this->ImpPlan->feed_enable($kind, $k, $p));
        } elseif ($op === 'reset') {
            $this->ok($this->ImpPlan->feed_reset($kind, $k, $p));
        } elseif ($op === 'disable') {
            $this->ok($this->ImpPlan->feed_disable($kind, $k, $p));
        }
        $r = $this->ok($this->ImpPlan->feed_status($k, $p));
        $this->jsonOut(['status' => 0, 'mine' => $r['Mine'], 'scope_feed' => $r['Scope']]);
    }

    // -----------------------------------------------------------------------
    // Attachments and Press Kit links
    // -----------------------------------------------------------------------
    public function attach($a = null)
    {
        $this->requireLogin();
        $this->bodyNotDropped('file', $this->ImpPlan->asset_size_error());
        $file = $_FILES['file'] ?? null;
        $err = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_OK) : UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $this->jsonOut(['status' => 1, 'error' => $this->ImpPlan->asset_size_error()]);
        }
        $origin = $this->strPost('origin');
        // A file made from a design names the saved design and its rev (spec Ruling R43).
        if ($origin === 'print' && ($this->intPost('design_id') <= 0 || $this->intPost('design_rev') <= 0)) {
            $this->jsonOut(['status' => 1, 'error' => self::E_DESIGN]);
        }
        if ($err !== UPLOAD_ERR_OK && $err !== UPLOAD_ERR_NO_FILE) {
            $this->jsonOut(['status' => 1, 'error' => 'The upload failed. Please try again.']);
        }
        if ($err === UPLOAD_ERR_NO_FILE || !is_array($file) || !$this->uploaded((string) ($file['tmp_name'] ?? ''))) {
            $this->jsonOut(['status' => 1, 'error' => 'Choose a file to attach.']);
        }
        $r = $this->ok($this->ImpPlan->asset_attach_file(
            $this->intPost('item_id'),
            (string) $file['tmp_name'],
            (string) ($file['type'] ?? ''),
            [
                'Kind'           => $this->strPost('kind'),
                'Origin'         => $origin,
                'SizeKey'        => $this->strPost('size_key'),
                'AltText'        => $this->strPost('alt_text'),
                'PhotoIds'       => $this->intList('photo_ids'),
                'ReplaceAssetId' => $this->intPost('replace_asset_id'),
                'DesignId'       => $this->intPost('design_id'),
                'DesignRev'      => $this->intPost('design_rev'),
                // An image made elsewhere (origin 'upload'): the lib's rule needs both ticks (PL-S11).
                'AttestNoMinors' => $this->boolPost('attest_no_minors'),
                'AttestConsent'  => $this->boolPost('attest_consent'),
            ]
        ));
        $this->jsonOut([
            'status'        => 0,
            'asset_id'      => (int) $r['AssetId'],
            'caption_added' => (bool) $r['CaptionAdded'],
            'count'         => (int) $r['Count'],
            'ready_ok'      => (bool) ($r['ReadyOk'] ?? false),
        ]);
    }

    public function attachdesign($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->asset_attach_design(
            $this->intPost('item_id'),
            $this->intPost('design_id'),
            $this->intPost('design_rev'),
            $this->strPost('label'),
            $this->intList('photo_ids'),
            $this->strPost('format_key')
        ));
        $this->jsonOut(['status' => 0, 'asset_id' => (int) $r['AssetId'], 'ready_ok' => (bool) ($r['ReadyOk'] ?? false)]);
    }

    public function attachkit($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->item_add_kit($this->intPost('item_id'), $this->intPost('kit_item_id'), $this->strPost('label')));
        $this->jsonOut(['status' => 0, 'kit' => $r['Kit']]);
    }

    public function assetremove($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->asset_remove($this->intPost('asset_id')));
        $this->jsonOut(['status' => 0, 'count' => (int) ($r['Count'] ?? 0)]);
    }

    public function kitlink($a = null)
    {
        $this->requireLogin();
        $kit = [];
        foreach ($this->jsonPost('kit') as $e) {
            if (is_array($e)) {
                $kit[] = ['Id' => (int) ($e['Id'] ?? 0), 'Label' => is_scalar($e['Label'] ?? null) ? (string) $e['Label'] : ''];
            }
        }
        $r = $this->ok($this->ImpPlan->item_link_kit($this->intPost('item_id'), $kit));
        $this->jsonOut(['status' => 0, 'kit' => $r['Kit']]);
    }

    // -----------------------------------------------------------------------
    // Channels and scope settings
    // -----------------------------------------------------------------------
    public function channels($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->channel_list($k, $p, $this->boolPost('archived')));
        $this->jsonOut(['status' => 0, 'channels' => $r['Channels']]);
    }

    public function channelsave($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $r = $this->ok($this->ImpPlan->channel_save($k, $p, $this->jsonPost('channel')));
        $this->jsonOut(['status' => 0, 'channel_id' => (int) $r['ChannelId']]);
    }

    public function channelstarters($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $rows = array_values(array_filter($this->jsonPost('rows'), 'is_array'));
        $r = $this->ok($this->ImpPlan->channel_add_starters($k, $p, $rows));
        $this->jsonOut(['status' => 0, 'created' => (int) $r['Created']]);
    }

    public function channelarchive($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $this->ok($this->ImpPlan->channel_set_archived($k, $p, $this->intPost('channel_id'), $this->boolPost('archived')));
        $this->jsonOut(['status' => 0]);
    }

    public function channelremove($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $this->ok($this->ImpPlan->channel_remove($k, $p, $this->intPost('channel_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function channelconnect($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $r = $this->ok($this->ImpPlan->connection_connect($k, $p, $this->intPost('channel_id'), $this->strPost('url')));
        $this->jsonOut(['status' => 0, 'kind' => (string) $r['Kind'], 'label' => (string) $r['Label'], 'signing_secret' => (string) $r['SigningSecret']]);
    }

    public function channeldisconnect($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $this->ok($this->ImpPlan->connection_disconnect($k, $p, $this->intPost('channel_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function channeltest($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $this->ok($this->ImpPlan->connection_test($k, $p, $this->intPost('channel_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function settingssave($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid, 'manage');
        $in = [];
        $time = $this->present('default_post_time');
        if ($time !== null) {
            $in['DefaultPostTime'] = $time;
        }
        if ($this->present('needs_ok') !== null) {
            $in['NeedsOk'] = $this->boolPost('needs_ok');
        }
        $r = $this->ok($this->ImpPlan->channel_save_settings($k, $p, $in));
        $this->jsonOut(['status' => 0, 'settings' => $r['Settings'] ?? null]);
    }

    public function onboardingdismiss($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $this->ok($this->ImpPlan->channel_dismiss_onboarding($k, $p));
        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // Campaigns
    // -----------------------------------------------------------------------
    public function campaigns($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->campaign_list($k, $p));
        $this->jsonOut(['status' => 0, 'campaigns' => $r['Campaigns']]);
    }

    public function campaign($a = null)
    {
        $this->requireLogin();
        $id = $this->intPost('campaign_id');
        $r = $this->ok($this->ImpPlan->campaign_get($id));
        $res = $this->ImpPlan->campaign_results($id);
        if ((int) ($res['Status'] ?? 1) === 0) {
            unset($res['Status'], $res['Error']);
        } else {
            $res = null;
        }
        $this->jsonOut(['status' => 0, 'campaign' => $r['Campaign'], 'access' => (string) ($r['Access'] ?? ''), 'results' => $res]);
    }

    public function campaignsave($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->okOrConflict($this->ImpPlan->campaign_save(
            $k,
            $p,
            $this->jsonPost('campaign'),
            $this->intPost('version'),
            $this->boolPost('force')
        ));
        $this->jsonOut(['status' => 0, 'campaign_id' => (int) $r['CampaignId'], 'version' => (int) $r['Version']]);
    }

    public function campaigndelete($a = null)
    {
        $this->requireLogin();
        $this->ok($this->ImpPlan->campaign_delete($this->intPost('campaign_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function campaignretro($a = null)
    {
        $this->requireLogin();
        $result = $this->strPost('result');
        if ($result !== '' && !preg_match('/^-?[0-9]{1,10}$/', trim($result))) {
            $this->jsonOut(['status' => 1, 'error' => 'Enter the result as a whole number.']);
        }
        $r = $this->ok($this->ImpPlan->campaign_save_retro(
            $this->intPost('campaign_id'),
            $this->strPost('note'),
            $result === '' ? null : (int) $result
        ));
        $this->jsonOut(['status' => 0, 'campaign_id' => (int) $r['CampaignId'], 'version' => (int) ($r['Version'] ?? 0)]);
    }

    public function campaigncopy($a = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPlan->campaign_copy($this->intPost('campaign_id'), $this->strPost('new_start'), $this->strPost('new_name')));
        $this->jsonOut([
            'status'      => 0,
            'campaign_id' => (int) $r['CampaignId'],
            'items'       => (int) $r['Items'],
            'skipped'     => (int) ($r['Skipped'] ?? 0),
            'retro_note'  => (string) ($r['RetroNote'] ?? ''),
        ]);
    }

    // -----------------------------------------------------------------------
    // Event anchors and promotion
    // -----------------------------------------------------------------------
    public function anchor($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->anchor_panel($this->intPost('detail_id'), $k, $p));
        $this->jsonOut(['status' => 0, 'panel' => $r['Panel']]);
    }

    public function suggest($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        if ($this->boolPost('previous')) {
            $r = $this->ok($this->ImpPlan->anchor_suggest_from_previous($this->intPost('detail_id'), $k, $p));
            $this->jsonOut([
                'status'     => 0,
                'template'   => 'previous',
                'templates'  => [],
                'rows'       => $r['Rows'],
                'retro_note' => (string) ($r['RetroNote'] ?? ''),
                'from_date'  => (string) ($r['FromDate'] ?? ''),
            ]);
        }
        $r = $this->ok($this->ImpPlan->anchor_suggest(
            $this->intPost('detail_id'),
            $k,
            $p,
            $this->strPost('template'),
            $this->strPost('tz')
        ));
        $this->jsonOut([
            'status'     => 0,
            'template'   => (string) $r['Template'],
            'templates'  => $r['Templates'],
            'rows'       => $r['Rows'],
            'retro_note' => '',
        ]);
    }

    public function suggestadd($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $rows = array_values(array_filter($this->jsonPost('rows'), 'is_array'));
        $r = $this->ok($this->ImpPlan->anchor_add_suggested($this->intPost('detail_id'), $k, $p, $rows, $this->strPost('tz')));
        $this->jsonOut(['status' => 0, 'created' => (int) $r['Created'], 'item_ids' => array_map('intval', $r['ItemIds'])]);
    }

    public function shift($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->anchor_shift($this->intPost('detail_id'), $k, $p));
        $this->jsonOut(['status' => 0, 'shifted' => (int) $r['Shifted'], 'days' => (int) $r['Days']]);
    }

    public function skipremaining($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->anchor_skip_remaining($this->intPost('detail_id'), $k, $p));
        $this->jsonOut(['status' => 0, 'skipped' => (int) $r['Skipped']]);
    }

    public function cancelnotice($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->anchor_cancellation_notice($this->intPost('detail_id'), $k, $p, $this->strPost('tz')));
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId']]);
    }

    public function ideas($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $detailId = $this->intPost('detail_id');
        $r = $this->ok($this->ImpPlan->anchor_ideas($k, $p, $this->strPost('date'), $detailId, $this->intPost('parkday_id')));
        $f = $detailId > 0 ? $this->ImpPlan->anchor_event_facts($detailId, $k, $p) : null;
        $this->jsonOut(['status' => 0, 'ideas' => $r['Ideas'], 'facts' => $f !== null && (int) $f['Status'] === 0 ? $f['Facts'] : null]);
    }

    public function eventfacts($a = null)
    {
        $uid = $this->requireLogin();
        [$k, $p] = $this->kp($uid);
        $r = $this->ok($this->ImpPlan->anchor_event_facts($this->intPost('detail_id'), $k, $p));
        $this->jsonOut(['status' => 0, 'facts' => $r['Facts']]);
    }
}
