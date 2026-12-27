<?php

/**
 * Model_ImpPlan — thin snake_case facade over the Marketing Planner lib
 * (planner-design §6; spec §5.7): ImpPlanChannel, ImpPlanItem, ImpPlanAsset,
 * ImpPlanFile, ImpPlanCampaign, ImpPlanAnchor, ImpPlanReminder,
 * ImpPlanSeries, ImpPlanFeed and the ImpPlan export (item_csv). No domain
 * logic: every method delegates after setting the acting user from the
 * session. It is the only file under orkui/ that names the ImpPlan* classes.
 *
 * Closed (Global Constraints, "Module models are closed"): Model::__call
 * would forward any unknown method to a fresh, actor-less ImpPlan, so it is
 * overridden to throw. The suite hooks (suiteWeek, suiteMarkPosted, ...)
 * belong to the shell, not this model.
 *
 * The composing methods (page_boot, sweep, calendar_page, kit_picker,
 * external_entries, event_next_detail) only call the lib and merge arrays.
 *
 * page_boot also makes recurring items; calendar_page fills Asks and
 * Cadence.
 */
class Model_ImpPlan extends Model
{
    /** page_boot() and sweep() run their lazy jobs at most this often per session (and scope). */
    private const BOOT_EVERY = 60;

    public function __call($m, $a)
    {
        throw new BadMethodCallException($m);
    }

    // -----------------------------------------------------------------------
    // Channels and scope settings (ImpPlanChannel)
    // -----------------------------------------------------------------------

    /** ['Status', 'Error', 'Channels'] */
    public function channel_list(int $k, int $p, bool $includeArchived = false): array
    {
        return $this->channels()->listing($k, $p, $includeArchived);
    }

    /** Managers. $in: ChannelId, Name, Platform, Link, DefaultSize, CadencePerWeek, SortOrder. → ChannelId. */
    public function channel_save(int $k, int $p, array $in): array
    {
        return $this->channels()->save($k, $p, $in);
    }

    /** Managers. $rows: [{Platform, Name, Link?}]. → Created. */
    public function channel_add_starters(int $k, int $p, array $rows): array
    {
        return $this->channels()->addStarters($k, $p, $rows);
    }

    public function channel_set_archived(int $k, int $p, int $channelId, bool $archived): array
    {
        return $this->channels()->setArchived($k, $p, $channelId, $archived);
    }

    public function channel_remove(int $k, int $p, int $channelId): array
    {
        return $this->channels()->remove($k, $p, $channelId);
    }

    /** ['Status', 'Error', 'Settings' => {DefaultPostTime, NeedsOk, OnboardingDismissed}] */
    public function channel_settings(int $k, int $p): array
    {
        return $this->channels()->settings($k, $p);
    }

    /** Managers. $in: DefaultPostTime ('H:i'), NeedsOk. → Settings. */
    public function channel_save_settings(int $k, int $p, array $in): array
    {
        return $this->channels()->saveSettings($k, $p, $in);
    }

    /** Any role (PL-S15): put the getting-started card away for the scope. → Settings. */
    public function channel_dismiss_onboarding(int $k, int $p): array
    {
        return $this->channels()->dismissOnboarding($k, $p);
    }

    /** → Weeks [{WeekStart, ChannelId, Name, Platform, Planned, Target}] under target. */
    public function channel_cadence(int $k, int $p, string $from, string $to): array
    {
        return $this->channels()->cadence($k, $p, $from, $to);
    }

    /** The one platform limits table (ImpPlanChannel::PLATFORMS). */
    public function channel_platforms(): array
    {
        return ImpPlanChannel::PLATFORMS;
    }

    /** @return list<string> Image Studio size keys a channel may default to */
    public function channel_size_keys(): array
    {
        return ImpPlanChannel::SIZE_KEYS;
    }

    // -----------------------------------------------------------------------
    // Connected channels (ImpPlanConnection)
    // -----------------------------------------------------------------------

    /** Managers. → Ready, Connections {channelId: {Kind, Label}}. */
    public function connection_list(int $k, int $p): array
    {
        return $this->connections()->listing($k, $p);
    }

    /** Managers. → Kind, Label, SigningSecret (a webhook's, shown once). */
    public function connection_connect(int $k, int $p, int $channelId, string $url): array
    {
        return $this->connections()->connect($k, $p, $channelId, $url);
    }

    public function connection_disconnect(int $k, int $p, int $channelId): array
    {
        return $this->connections()->disconnect($k, $p, $channelId);
    }

    public function connection_test(int $k, int $p, int $channelId): array
    {
        return $this->connections()->test($k, $p, $channelId);
    }

    /** → State, Kind, Posted, PostUrl; Status 1 with Confirm when it needs a second yes ($again). */
    public function item_send(int $itemId, int $channelId, int $version, int $assetId, bool $again = false): array
    {
        return $this->connections()->send($itemId, $channelId, $version, $assetId, $again);
    }

    /** The image behind a webhook's signed link: Path, Mime, Name; null when the link no longer works. */
    public function send_image(string $token): ?array
    {
        return $this->connections()->sharedImage($token);
    }

    // -----------------------------------------------------------------------
    // Items (ImpPlanItem)
    // -----------------------------------------------------------------------

    /** → ItemId, Version, ItemStatus. */
    public function item_create(int $k, int $p, array $in): array
    {
        return $this->items()->create($k, $p, $in);
    }

    /** → ItemId, Version, ItemStatus; a stale $version answers Conflict, By, At, Version. */
    public function item_update(int $itemId, array $in, int $version, bool $force = false, bool $unlock = false): array
    {
        return $this->items()->update($itemId, $in, $version, $force, $unlock);
    }

    /** → ItemId, Version, ItemStatus, AwaitingOk. */
    public function item_set_status(int $itemId, string $status, bool $unlock = false, string $via = 'item'): array
    {
        return $this->items()->setStatus($itemId, $status, $unlock, $via);
    }

    /** → ItemId, Version, ItemStatus, ChannelState. */
    public function item_mark_channel(int $itemId, int $channelId, string $state, string $url = '', string $via = 'item'): array
    {
        return $this->items()->markChannel($itemId, $channelId, $state, $url, $via);
    }

    /** $time null keeps the item's time. → ItemId, Version, Date. */
    public function item_move(int $itemId, string $date, ?string $time = null, string $tz = ''): array
    {
        return $this->items()->move($itemId, $date, $time, $tz);
    }

    /** → ItemId, Version, AssigneeId. */
    public function item_assign(int $itemId, int $assigneeId): array
    {
        return $this->items()->assign($itemId, $assigneeId);
    }

    /** → ItemId, Version, ItemStatus (the copy). */
    public function item_duplicate(int $itemId, int $shiftDays = 0): array
    {
        return $this->items()->duplicate($itemId, $shiftDays);
    }

    public function item_delete(int $itemId): array
    {
        return $this->items()->delete($itemId);
    }

    /** → Changed. */
    public function item_bulk_campaign(int $k, int $p, array $itemIds, int $campaignId): array
    {
        return $this->items()->bulkCampaign($k, $p, $itemIds, $campaignId);
    }

    /** A manager gives the OK. → ItemId, Version, ItemStatus. */
    public function item_approve(int $itemId): array
    {
        return $this->items()->approve($itemId);
    }

    /** A manager sends it back with a note (required). → ItemId, Version, ItemStatus. */
    public function item_send_back(int $itemId, string $note): array
    {
        return $this->items()->sendBack($itemId, $note);
    }

    /** Managers. $dryRun only counts. → Count, DryRun. */
    public function item_reassign_all(int $k, int $p, int $fromId, int $toId, bool $dryRun = true): array
    {
        return $this->items()->reassignAll($k, $p, $fromId, $toId, $dryRun);
    }

    /** Take an ask from above into [k,p]. → ItemId, SkippedAssets, ItemStatus. */
    public function item_adopt(int $sourceItemId, int $k, int $p): array
    {
        return $this->items()->adopt($sourceItemId, $k, $p);
    }

    /** Decline an ask from above for [k,p]. */
    public function item_dismiss_ask(int $sourceItemId, int $k, int $p): array
    {
        return $this->items()->dismissAsk($sourceItemId, $k, $p);
    }

    /** → Groups [{Token, ScopeName, Items}], Truncated. */
    public function item_mine(): array
    {
        return $this->items()->mine();
    }

    /** → Entries [{At, ActorId, ActorPersona, Action, Detail}]. */
    public function item_history(int $itemId): array
    {
        return $this->items()->history($itemId);
    }

    /** → Asks [{SourceItemId, FromToken, FromName, Title, Date, Note, HasImage}]. */
    public function item_asks(int $k, int $p, string $from, string $to): array
    {
        return $this->items()->asks($k, $p, $from, $to);
    }

    /** The plan export for the CSV route. $filter as item_list. → Csv (with BOM), Filename, Truncated. */
    public function item_csv(int $k, int $p, array $filter): array
    {
        return $this->plan()->csv($k, $p, $filter);
    }

    /** $kit: [{Id, Label}]. → Kit. */
    public function item_link_kit(int $itemId, array $kit): array
    {
        return $this->items()->linkKit($itemId, $kit);
    }

    /** → Kit. */
    public function item_add_kit(int $itemId, int $kitItemId, string $label): array
    {
        return $this->items()->addKit($itemId, $kitItemId, $label);
    }

    /**
     * ['Status', 'Error', 'Item', 'Access', 'CanDelete']. Each Item.Kit row
     * gains Available and PublicUrl from ImpPress::itemRef() when the Press
     * Kit is shipped (else Available false, PublicUrl '').
     */
    public function item_get(int $itemId): array
    {
        $r = $this->items()->get($itemId);
        if ((int) ($r['Status'] ?? 1) !== 0 || !isset($r['Item']['Kit']) || !is_array($r['Item']['Kit'])) {
            return $r;
        }
        $press = ImpSuite::shipped('press') ? $this->press() : null;
        foreach ($r['Item']['Kit'] as $i => $row) {
            $ref = null;
            if ($press !== null) {
                try {
                    $ref = $press->itemRef((int) $row['Id']);
                } catch (\Throwable $e) {
                    error_log('Model_ImpPlan::item_get: ' . $e->getMessage());
                    $ref = null;
                }
            }
            $r['Item']['Kit'][$i]['Available'] = $ref !== null && !empty($ref['Available']);
            $r['Item']['Kit'][$i]['PublicUrl'] = $ref !== null ? (string) ($ref['PublicUrl'] ?? '') : '';
        }
        return $r;
    }

    /** $opt: rollup (true | 'children' | 'all'). → Items, Rollup, Truncated. */
    public function item_calendar(int $k, int $p, string $from, string $to, array $opt = []): array
    {
        return $this->items()->calendar($k, $p, $from, $to, $opt);
    }

    /** $filter: from, to, status[], type[], channel_id, assignee_id, campaign_id, event_detail_id. → Items, Truncated. */
    public function item_list(int $k, int $p, array $filter): array
    {
        return $this->items()->listing($k, $p, $filter);
    }

    /** → Any: has the scope planned anything, at any date? */
    public function item_any(int $k, int $p): array
    {
        return $this->items()->anyItems($k, $p);
    }

    /** → People [{MundaneId, Persona, Role}]. */
    public function item_people(int $k, int $p): array
    {
        return $this->items()->people($k, $p);
    }

    /** @return list<array{ItemId:int, Token:string, Title:string, Outlet:string, Date:string}> */
    public function item_kit_uses(int $kitItemId): array
    {
        return $this->items()->kitUses($kitItemId);
    }

    /**
     * The studio handoff object (spec §7.4 item 3) with BackUrl = UIR .
     * BackRoute; null when the item is not in [k,p], the viewer can't edit
     * it, or it is locked.
     */
    public function item_handoff(int $itemId, int $k, int $p, int $replaceAssetId = 0): ?array
    {
        $h = $this->items()->handoff($itemId, $k, $p, $replaceAssetId);
        if ($h === null) {
            return null;
        }
        $h['BackUrl'] = UIR . (string) $h['BackRoute'];
        return $h;
    }

    // -----------------------------------------------------------------------
    // Attachments (ImpPlanAsset, ImpPlanFile)
    // -----------------------------------------------------------------------

    /** $meta: Kind, Origin, SizeKey, AltText, PhotoIds, ReplaceAssetId, DesignId, DesignRev. → AssetId, CaptionAdded, Count, ReadyOk. */
    public function asset_attach_file(int $itemId, string $tmpPath, string $clientMime, array $meta): array
    {
        return $this->assets()->attachFile($itemId, $tmpPath, $clientMime, $meta);
    }

    /** → AssetId, ReadyOk. */
    public function asset_attach_design(int $itemId, int $designId, int $rev, string $label, array $photoIds, string $formatKey = ''): array
    {
        return $this->assets()->attachDesign($itemId, $designId, $rev, $label, $photoIds, $formatKey);
    }

    /** → AssetId, Count. */
    public function asset_remove(int $assetId): array
    {
        return $this->assets()->remove($assetId);
    }

    public function asset_can_serve(int $uid, int $assetId): bool
    {
        return $this->assets()->canServe($uid, $assetId);
    }

    /** @return array{Path:string, Mime:string, Name:string}|null */
    public function asset_file(int $assetId, string $variant): ?array
    {
        return $this->assets()->file($assetId, $variant);
    }

    public function asset_uses_of_photo(int $photoId): array
    {
        return $this->assets()->usesOfPhoto($photoId);
    }

    /** The one sentence for an attachment over the size ceiling. */
    public function asset_size_error(): string
    {
        return ImpPlanFile::sizeError();
    }

    // -----------------------------------------------------------------------
    // Campaigns (ImpPlanCampaign)
    // -----------------------------------------------------------------------

    /** → CampaignId, Version; a stale $version answers Conflict, By, At, Version. */
    public function campaign_save(int $k, int $p, array $in, int $version = 0, bool $force = false): array
    {
        return $this->campaigns()->save($k, $p, $in, $version, $force);
    }

    /** → Campaign, Access. */
    public function campaign_get(int $campaignId): array
    {
        return $this->campaigns()->get($campaignId);
    }

    /** → Campaigns. */
    public function campaign_list(int $k, int $p): array
    {
        return $this->campaigns()->listing($k, $p);
    }

    /** → Bands. */
    public function campaign_bands(int $k, int $p, string $from, string $to): array
    {
        return $this->campaigns()->bands($k, $p, $from, $to);
    }

    public function campaign_delete(int $campaignId): array
    {
        return $this->campaigns()->delete($campaignId);
    }

    /** $result null leaves the stored result. → CampaignId, Version. */
    public function campaign_save_retro(int $campaignId, string $note, ?int $result): array
    {
        return $this->campaigns()->saveRetro($campaignId, $note, $result);
    }

    /** → CampaignId, Items, Skipped, RetroNote. */
    public function campaign_copy(int $campaignId, string $newStart, string $newName = ''): array
    {
        return $this->campaigns()->copy($campaignId, $newStart, $newName);
    }

    /** What the ORK saw (PL-S9). → Started, Attendance, FirstTimers, FirstTimersLastYear, Through. */
    public function campaign_results(int $campaignId): array
    {
        return $this->campaigns()->results($campaignId);
    }

    // -----------------------------------------------------------------------
    // Event anchors and promotion (ImpPlanAnchor)
    // -----------------------------------------------------------------------

    /** → Events, ParkDays. */
    public function anchor_list(int $k, int $p, string $from, string $to, bool $rollup = false): array
    {
        return $this->anchors()->anchors($k, $p, $from, $to, $rollup);
    }

    /** → Panel. */
    public function anchor_panel(int $detailId, int $k, int $p): array
    {
        return $this->anchors()->panel($detailId, $k, $p);
    }

    /** → Template, Templates, Rows. */
    public function anchor_suggest(int $detailId, int $k, int $p, string $templateKey = '', string $tz = ''): array
    {
        return $this->anchors()->suggest($detailId, $k, $p, $templateKey, null, $tz);
    }

    /** → Created, ItemIds. */
    public function anchor_add_suggested(int $detailId, int $k, int $p, array $rows, string $tz): array
    {
        return $this->anchors()->addSuggested($detailId, $k, $p, $rows, $tz);
    }

    /** → Shifted, Days. */
    public function anchor_shift(int $detailId, int $k, int $p): array
    {
        return $this->anchors()->shift($detailId, $k, $p);
    }

    /** → Skipped. */
    public function anchor_skip_remaining(int $detailId, int $k, int $p): array
    {
        return $this->anchors()->skipRemaining($detailId, $k, $p);
    }

    /** → ItemId. */
    public function anchor_cancellation_notice(int $detailId, int $k, int $p, string $tz): array
    {
        return $this->anchors()->cancellationNotice($detailId, $k, $p, $tz);
    }

    /** → Facts. */
    public function anchor_event_facts(int $detailId, int $k, int $p): array
    {
        return $this->anchors()->eventFacts($detailId, $k, $p);
    }

    /** Starter captions for a post dated $date. → Ideas [{Key, Group, GroupLabel, Label, Title, Caption, Tip}]. */
    public function anchor_ideas(int $k, int $p, string $date, int $detailId = 0, int $parkdayId = 0): array
    {
        return $this->anchors()->ideas($k, $p, $date, $detailId, $parkdayId);
    }

    /** What a post about one park day starts with: Title, Caption, Date; null when there is no such park day. */
    public function anchor_parkday_post(int $k, int $p, int $parkdayId, string $day, string $today): ?array
    {
        return $this->anchors()->parkdayPost($k, $p, $parkdayId, $day, $today);
    }

    /** What a new post starts with: ChannelIds, Time, AssigneeId. */
    public function item_new_defaults(int $k, int $p): array
    {
        return $this->items()->newDefaults($k, $p);
    }

    /** → Events [{DetailId, EventId, Name, Start, Place}]. */
    public function anchor_unplanned(int $k, int $p, int $days = 30): array
    {
        return $this->anchors()->unplanned($k, $p, $days);
    }

    /** Last time's plan for this occurrence, as suggestions. → Rows, RetroNote, FromDate, Truncated. */
    public function anchor_suggest_from_previous(int $detailId, int $k, int $p): array
    {
        return $this->anchors()->suggestFromPrevious($detailId, $k, $p);
    }

    /** → Quiet, EventNoPlan, NotUsing. */
    public function anchor_quiet_groups(int $k, int $p): array
    {
        return $this->anchors()->quietGroups($k, $p);
    }

    /** @return array<int, int> eventId => items linked */
    public function anchor_planned_counts(int $k, int $p, array $eventIds): array
    {
        return $this->anchors()->plannedCounts($k, $p, $eventIds);
    }

    // -----------------------------------------------------------------------
    // Reminders (ImpPlanReminder)
    // -----------------------------------------------------------------------

    /** → Yours, Nobody, AwaitingOk. */
    public function reminder_up_next(int $k, int $p): array
    {
        return $this->reminders()->upNext($k, $p);
    }

    public function reminder_badge(int $uid, int $k, int $p): int
    {
        return $this->reminders()->badge($uid, $k, $p);
    }

    // -----------------------------------------------------------------------
    // Recurring items (ImpPlanSeries)
    // -----------------------------------------------------------------------

    /** $rule: Rule, IntervalWeeks, Weekday, WeekOfMonth, Until. → SeriesId, Created. */
    public function series_create_from_item(int $itemId, array $rule): array
    {
        return $this->series()->createFromItem($itemId, $rule);
    }

    /** → SeriesId, Created. */
    public function series_create_for_park_day(int $k, int $p, int $parkdayId, array $channelIds, string $tz): array
    {
        return $this->series()->createForParkDay($k, $p, $parkdayId, $channelIds, $tz);
    }

    public function series_stop(int $seriesId): array
    {
        return $this->series()->stop($seriesId);
    }

    /** → Series. */
    public function series_list(int $k, int $p): array
    {
        return $this->series()->listing($k, $p);
    }

    // -----------------------------------------------------------------------
    // Private calendar feeds (ImpPlanFeed)
    // -----------------------------------------------------------------------

    /** → Mine {On, Url}, Scope {On, Url}. */
    public function feed_status(int $k, int $p): array
    {
        return $this->feeds()->status($k, $p);
    }

    /** $kind 'mine' | 'scope'. → Kind, On, Url. */
    public function feed_enable(string $kind, int $k, int $p): array
    {
        return $this->feeds()->enable($kind, $k, $p);
    }

    /** → Kind, On, Url (a new URL). */
    public function feed_reset(string $kind, int $k, int $p): array
    {
        return $this->feeds()->reset($kind, $k, $p);
    }

    /** → Kind, On. */
    public function feed_disable(string $kind, int $k, int $p): array
    {
        return $this->feeds()->disable($kind, $k, $p);
    }

    /** No session: the token names the owner, whose access the lib re-checks. ICS text, or null (404). */
    public function feed_render(string $token): ?string
    {
        $o = Ork3::$Lib->impplanfeed;
        $o->setActor(0);
        return $o->render($token);
    }

    // -----------------------------------------------------------------------
    // Composing methods
    // -----------------------------------------------------------------------

    /**
     * The lazy jobs of a Planner page: reconcile the scope's takedowns, make
     * the scope's recurring items (ImpPlanSeries::materialize) and sweep the
     * viewer's reminders, at most once per BOOT_EVERY seconds per session
     * and scope ($this->session->imp_plan_boot). Never throws.
     */
    public function page_boot(int $k, int $p): void
    {
        try {
            $uid = $this->uid();
            if ($uid <= 0) {
                return;
            }
            $key = $k . ':' . $p;
            $seen = $this->session->imp_plan_boot ?? null;
            $seen = is_array($seen) ? $seen : [];
            $now = time();
            if (isset($seen[$key]) && $now - (int) $seen[$key] < self::BOOT_EVERY) {
                return;
            }
            foreach ($seen as $sk => $at) {
                if ($now - (int) $at >= self::BOOT_EVERY) {
                    unset($seen[$sk]);
                }
            }
            $seen[$key] = $now;
            $this->session->imp_plan_boot = $seen;
            $this->assets()->reconcile($k, $p);
            $this->series()->materialize($k, $p);
            $this->reminders()->sweepFor($uid);
        } catch (\Throwable $e) {
            error_log('Model_ImpPlan::page_boot: ' . $e->getMessage());
        }
    }

    /**
     * The bell hook (Controller_Player, own profile): sweep the session
     * user's reminders, at most once per BOOT_EVERY seconds
     * ($this->session->imp_plan_sweep). Never throws.
     */
    public function sweep(): void
    {
        try {
            $uid = $this->uid();
            if ($uid <= 0) {
                return;
            }
            $now = time();
            $last = $this->session->imp_plan_sweep ?? 0;
            if (is_numeric($last) && $now - (int) $last < self::BOOT_EVERY) {
                return;
            }
            $this->session->imp_plan_sweep = $now;
            $this->reminders()->sweepFor($uid);
        } catch (\Throwable $e) {
            error_log('Model_ImpPlan::sweep: ' . $e->getMessage());
        }
    }

    /**
     * One calendar payload for [$from, $to]: ['Status', 'Error', 'Items',
     * 'Rollup', 'Bands', 'Events', 'ParkDays', 'Asks', 'Cadence',
     * 'External', 'Truncated']. The items' refusal (no role, bad range) is
     * the answer; a refused band, anchor, ask or cadence read leaves its
     * list empty. Asks are the asks to share from the scopes above (PL-S1);
     * Cadence the weeks a channel falls short of its weekly target (PL-S8).
     * $opt: rollup (bool).
     */
    public function calendar_page(int $k, int $p, string $from, string $to, array $opt = []): array
    {
        $rollup = !empty($opt['rollup']);
        $items = $this->item_calendar($k, $p, $from, $to, ['rollup' => $rollup]);
        if ((int) ($items['Status'] ?? 1) !== 0) {
            return $items;
        }
        $bands = $this->campaign_bands($k, $p, $from, $to);
        $anchors = $this->anchor_list($k, $p, $from, $to, $rollup);
        $anchorsOk = (int) ($anchors['Status'] ?? 1) === 0;
        $asks = $this->item_asks($k, $p, $from, $to);
        $cadence = $this->channel_cadence($k, $p, $from, $to);
        return [
            'Status' => 0,
            'Error' => '',
            'Items' => $items['Items'],
            'Rollup' => $items['Rollup'],
            'Bands' => (int) ($bands['Status'] ?? 1) === 0 ? $bands['Bands'] : [],
            'Events' => $anchorsOk ? $anchors['Events'] : [],
            'ParkDays' => $anchorsOk ? $anchors['ParkDays'] : [],
            'Asks' => (int) ($asks['Status'] ?? 1) === 0 ? $asks['Asks'] : [],
            'Cadence' => (int) ($cadence['Status'] ?? 1) === 0 ? $cadence['Weeks'] : [],
            'External' => $this->external_entries($k, $p, $from, $to),
            'Truncated' => (bool) $items['Truncated'],
        ];
    }

    /**
     * Press Kit entries a press, listing or newsletter item can link
     * (ImpPress::pickerItems): [{Id, Title, Kind, Audience, PublicUrl}];
     * [] when the Press Kit is not shipped.
     */
    public function kit_picker(int $k, int $p): array
    {
        if (!ImpSuite::shipped('press')) {
            return [];
        }
        try {
            return $this->press()->pickerItems($k, $p);
        } catch (\Throwable $e) {
            error_log('Model_ImpPlan::kit_picker: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Read-only calendar entries other shipped modules publish for [k,p]
     * (their suiteCalendarEntries), each row as given plus Source (the
     * module key) and Url (UIR . Route). A module that fails adds nothing.
     *
     * @return list<array<string, mixed>>
     */
    public function external_entries(int $k, int $p, string $from, string $to): array
    {
        $out = [];
        foreach (ImpSuite::shippedKeys() as $key) {
            $class = (string) (ImpSuite::MODULES[$key]['provider'] ?? '');
            if ($key === 'planner' || $class === '') {
                continue;
            }
            $name = strtolower($class);
            $obj = isset(Ork3::$Lib->$name) ? Ork3::$Lib->$name : null;
            if (!is_object($obj) || !method_exists($obj, 'suiteCalendarEntries')) {
                continue;
            }
            $prev = method_exists($obj, 'actor') ? (int) $obj->actor() : 0;
            try {
                if (method_exists($obj, 'setActor')) {
                    $obj->setActor($this->uid());
                }
                $rows = $obj->suiteCalendarEntries($k, $p, $from, $to);
            } catch (\Throwable $e) {
                error_log('Model_ImpPlan::external_entries: ' . $class . ': ' . $e->getMessage());
                $rows = [];
            } finally {
                if (method_exists($obj, 'setActor')) {
                    $obj->setActor($prev);
                }
            }
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $route = (string) ($row['Route'] ?? '');
                $out[] = $row + ['Source' => $key, 'Url' => $route !== '' ? UIR . $route : ''];
            }
        }
        return $out;
    }

    /**
     * The occurrence of ork_event $eventId that a Planner link opens: the
     * first one visible from [k,p] (its children's too, from a kingdom or
     * Amtgard) that ends today or later, within a year; 0 when there is none.
     *
     * @return array{DetailId:int, Date:string}
     */
    public function event_next_detail(int $k, int $p, int $eventId): array
    {
        $none = ['DetailId' => 0, 'Date' => ''];
        if ($eventId <= 0) {
            return $none;
        }
        $from = gmdate('Y-m-d');
        $to = gmdate('Y-m-d', time() + 364 * 86400);
        foreach ($p > 0 ? [false] : [false, true] as $rollup) {
            $r = $this->anchor_list($k, $p, $from, $to, $rollup);
            if ((int) ($r['Status'] ?? 1) !== 0) {
                return $none;
            }
            $best = null;
            foreach ($r['Events'] as $e) {
                if ((int) ($e['EventId'] ?? 0) !== $eventId) {
                    continue;
                }
                if ($best === null || (string) $e['Start'] < (string) $best['Start']) {
                    $best = $e;
                }
            }
            if ($best !== null) {
                return ['DetailId' => (int) $best['DetailId'], 'Date' => substr((string) $best['Start'], 0, 10)];
            }
        }
        return $none;
    }

    // -----------------------------------------------------------------------
    // The lib singletons, handed the session user as actor before use
    // -----------------------------------------------------------------------

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    private function channels(): ImpPlanChannel
    {
        $o = Ork3::$Lib->impplanchannel;
        $o->setActor($this->uid());
        return $o;
    }

    private function connections(): ImpPlanConnection
    {
        $o = Ork3::$Lib->impplanconnection;
        $o->setActor($this->uid());
        return $o;
    }

    private function items(): ImpPlanItem
    {
        $o = Ork3::$Lib->impplanitem;
        $o->setActor($this->uid());
        return $o;
    }

    private function assets(): ImpPlanAsset
    {
        $o = Ork3::$Lib->impplanasset;
        $o->setActor($this->uid());
        return $o;
    }

    private function campaigns(): ImpPlanCampaign
    {
        $o = Ork3::$Lib->impplancampaign;
        $o->setActor($this->uid());
        return $o;
    }

    private function anchors(): ImpPlanAnchor
    {
        $o = Ork3::$Lib->impplananchor;
        $o->setActor($this->uid());
        return $o;
    }

    private function reminders(): ImpPlanReminder
    {
        $o = Ork3::$Lib->impplanreminder;
        $o->setActor($this->uid());
        return $o;
    }

    private function series(): ImpPlanSeries
    {
        $o = Ork3::$Lib->impplanseries;
        $o->setActor($this->uid());
        return $o;
    }

    private function feeds(): ImpPlanFeed
    {
        $o = Ork3::$Lib->impplanfeed;
        $o->setActor($this->uid());
        return $o;
    }

    private function plan(): ImpPlan
    {
        $o = Ork3::$Lib->impplan;
        $o->setActor($this->uid());
        return $o;
    }

    private function press(): ImpPress
    {
        $o = Ork3::$Lib->imppress;
        $o->setActor($this->uid());
        return $o;
    }
}
