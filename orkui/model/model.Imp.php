<?php

/**
 * Model_Imp — thin snake_case facade over the IMP (Integrated Marketing
 * Platform) domain classes: ImpAccess, ImpTag, ImpMedia, ImpPhoto, ImpAlbum, ImpShare,
 * ImpTakedown, ImpDonation, ImpPhotoPlayer and ImpSuite (the suite shell). No domain logic: every method
 * delegates (a few unwrap an envelope) after setting the acting user from the
 * session. This is the ONLY place under orkui/ that touches those classes.
 *
 * Names carry the class as a prefix (access_, tag_, media_, photo_, album_, share_,
 * takedown_, donation_, players_, suite_) because several classes share method names (request, queue,
 * decide, delete).
 */
class Model_Imp extends Model
{
    // -----------------------------------------------------------------------
    // ImpAccess — scopes, ladder, roles, enable flag, memberships
    // -----------------------------------------------------------------------

    public function access_resolve_scope(string $token): ?array
    {
        return $this->access()->resolveScope($token);
    }

    /** ORK admins manage every scope. */
    public function access_is_admin(int $uid): bool
    {
        return $this->access()->isOrkAdmin($uid);
    }

    public function access_role_for(int $uid, int $k, int $p): ?string
    {
        return $this->access()->roleFor($uid, $k, $p);
    }

    /**
     * The scope gate (ImpAccess::checkScope): may $uid use scope $token for
     * $need ('view'|'manage'|'access-page'|'membership'|'toggle')? A lib envelope;
     * on success Scope, Role, Enabled, IsAdmin, IsOfficer.
     */
    public function access_check_scope(int $uid, string $token, string $need): array
    {
        return $this->access()->checkScope($uid, $token, $need);
    }

    public function access_is_enabled(int $k, int $p): bool
    {
        return $this->access()->isEnabled($k, $p);
    }

    public function access_can_toggle(int $uid, int $k, int $p): bool
    {
        return $this->access()->canToggle($uid, $k, $p);
    }

    public function access_set_enabled(int $k, bool $on): array
    {
        return $this->access()->setEnabled($k, $on);
    }

    public function access_my_scopes(int $uid): array
    {
        return $this->access()->myScopes($uid);
    }

    /** "2 saved designs, 1 planner item": what a park still has in tools that shut with Marketing; '' for none. */
    public function access_park_leftovers(int $parkId): string
    {
        return $this->access()->parkLeftovers($parkId);
    }

    public function access_clear_park(int $parkId): array
    {
        return $this->access()->clearParkLeftovers($parkId);
    }

    public function access_grant(int $k, int $p, int $mundaneId, string $role = 'member'): array
    {
        return $this->access()->grant($k, $p, $mundaneId, $role);
    }

    public function access_set_role(int $k, int $p, int $mundaneId, string $role): array
    {
        return $this->access()->setRole($k, $p, $mundaneId, $role);
    }

    public function access_revoke(int $k, int $p, int $mundaneId): array
    {
        return $this->access()->revoke($k, $p, $mundaneId);
    }

    public function access_members(int $k, int $p): array
    {
        return $this->access()->members($k, $p);
    }

    /**
     * Finish a park move whose Marketing rows were left under the old kingdom
     * (ImpAccess::finishParkMove; managers of the park). Idempotent: with
     * nothing left to move it answers Status 0 with zero counts.
     */
    public function access_finish_park_move(int $parkId): array
    {
        return $this->access()->finishParkMove($parkId);
    }

    /** The studio's group lockup lines: ['Rank' => 'Barony of', 'Name' => 'Ambient Forest'] ('' rank for Amtgard). */
    public function access_wordmark(int $k, int $p): array
    {
        $r = $this->access()->wordmark($k, $p);
        return (int) $r['Status'] === 0 ? ['Rank' => (string) $r['Rank'], 'Name' => (string) $r['Name']] : ['Rank' => '', 'Name' => ''];
    }

    // -----------------------------------------------------------------------
    // ImpTag — vocabulary and admin operations
    // -----------------------------------------------------------------------

    public function tag_suggest(string $q, int $limit = 10): array
    {
        return $this->tags()->suggest($q, $limit);
    }

    public function tag_admin_list(): array
    {
        return $this->tags()->adminList();
    }

    public function tag_rename(int $id, string $newName): array
    {
        return $this->tags()->rename($id, $newName);
    }

    public function tag_merge(array $sourceIds, int $targetId): array
    {
        return $this->tags()->merge($sourceIds, $targetId);
    }

    public function tag_delete(array $ids): array
    {
        return $this->tags()->delete($ids);
    }

    // -----------------------------------------------------------------------
    // ImpMedia — stored files (no actor)
    // -----------------------------------------------------------------------

    public function media_path(string $fileKey, string $size): ?string
    {
        return Ork3::$Lib->impmedia->path($fileKey, $size);
    }

    /** The master with its credit drawn on it (JPEG bytes), or null when it can't be drawn. */
    public function media_credited(string $fileKey, string $credit): ?string
    {
        return Ork3::$Lib->impmedia->credited($fileKey, $credit);
    }

    /** The upload size-limit message, for refusals made before the lib sees the file. */
    public function media_size_error(): string
    {
        return ImpMedia::sizeError();
    }

    // -----------------------------------------------------------------------
    // ImpPhoto — upload, read, search, edit, file access
    // -----------------------------------------------------------------------

    public function photo_attestation_text(): array
    {
        return ImpPhoto::attestationText();
    }

    public function photo_release_version(): string
    {
        return ImpPhoto::RELEASE_VERSION;
    }

    public function photo_create(int $k, int $p, array $in, string $tmpPath, string $mime): array
    {
        return $this->photos()->create($k, $p, $in, $tmpPath, $mime);
    }

    /** Does [k,p] own any photo that hasn't been removed? */
    public function photo_kept_at(int $k, int $p): bool
    {
        return $this->photos()->keptAt($k, $p);
    }

    public function photo_get(int $photoId, int $viewerK, int $viewerP): ?array
    {
        return $this->photos()->get($photoId, $viewerK, $viewerP);
    }

    public function photo_can_serve(int $uid, int $photoId): bool
    {
        return $this->photos()->canServe($uid, $photoId);
    }

    /** Theirs with no role: the donor's own photo, or one they are tagged in (thumb and display only). */
    public function photo_can_serve_own(int $uid, int $photoId): bool
    {
        return $this->photos()->canServeOwn($uid, $photoId);
    }

    public function photo_file_key(int $photoId): ?string
    {
        return $this->photos()->fileKey($photoId);
    }

    public function photo_search(int $k, int $p, array $f, int $page = 1, int $per = 48): array
    {
        return $this->photos()->search($k, $p, $f, $page, $per);
    }

    public function photo_update(int $photoId, array $in): array
    {
        return $this->photos()->update($photoId, $in);
    }

    public function photo_correct_credit(int $photoId, string $credit, string $reason): array
    {
        return $this->photos()->correctCredit($photoId, $credit, $reason);
    }

    /** ['FileKey', 'Title', 'Credit', 'CreditRequired'] of an active photo, or null. */
    public function photo_download_info(int $photoId): ?array
    {
        return $this->photos()->downloadInfo($photoId);
    }

    /** Most photos one person may upload in a day. */
    public function photo_upload_cap(): int
    {
        return ImpPhoto::UPLOAD_CAP;
    }

    /** Most tags one photo may carry. */
    public function photo_max_tags(): int
    {
        return ImpPhoto::MAX_TAGS;
    }

    // -----------------------------------------------------------------------
    // ImpAlbum — named sets of photos, usually one event's
    // -----------------------------------------------------------------------

    public function album_visible(int $k, int $p, int $eventId = 0): array
    {
        return $this->albums()->visible($k, $p, $eventId);
    }

    public function album_choices(int $k, int $p): array
    {
        return $this->albums()->choices($k, $p);
    }

    public function album_ensure(int $k, int $p, array $in): array
    {
        return $this->albums()->ensure($k, $p, $in);
    }

    public function album_rename(int $albumId, string $name): array
    {
        return $this->albums()->rename($albumId, $name);
    }

    // -----------------------------------------------------------------------
    // ImpShare — share-up requests and decisions
    // -----------------------------------------------------------------------

    public function share_request(int $photoId): array
    {
        return $this->shares()->request($photoId);
    }

    public function share_queue(int $k): array
    {
        return $this->shares()->queue($k);
    }

    public function share_decide(int $shareId, bool $approve, string $reason): array
    {
        return $this->shares()->decide($shareId, $approve, $reason);
    }

    public function share_history_for(int $photoId): array
    {
        return $this->shares()->historyFor($photoId);
    }

    // -----------------------------------------------------------------------
    // ImpTakedown — reports, direct removals, review
    // -----------------------------------------------------------------------

    public function takedown_request(int $photoId, string $reason, string $details): array
    {
        return $this->takedowns()->request($photoId, $reason, $details);
    }

    /** $onBehalf: RequesterName, RequesterContact, ReceivedAt (see ImpTakedown::direct). */
    public function takedown_direct(int $photoId, string $reason, string $note, array $onBehalf = []): array
    {
        return $this->takedowns()->direct($photoId, $reason, $note, $onBehalf);
    }

    public function takedown_queue(int $k, int $p): array
    {
        return $this->takedowns()->queue($k, $p);
    }

    public function takedown_decide(int $takedownId, string $outcome, string $note): array
    {
        return $this->takedowns()->decide($takedownId, $outcome, $note);
    }

    public function takedown_mine(): array
    {
        return $this->takedowns()->mine();
    }

    // -----------------------------------------------------------------------
    // ImpDonation, ImpPhotoPlayer — photos players give, and who is in a photo
    // -----------------------------------------------------------------------

    public function donation_gate(int $uid, int $k, int $p): array
    {
        return $this->donations()->gate($uid, $k, $p);
    }

    /** The groups $uid can donate to from their own page, own park first. */
    public function donation_groups(int $uid): array
    {
        return $this->donations()->groupsFor($uid);
    }

    public function donation_event_route(int $eventId): string
    {
        return $this->donations()->eventRoute($eventId);
    }

    /** Recent events a donor to [k,p] can file photos under. */
    public function donation_events(int $k, int $p): array
    {
        return $this->albums()->donorEvents($k, $p);
    }

    public function donation_cap(): int
    {
        return ImpPhoto::DONATE_CAP;
    }

    /** Decline reason => the words the donor reads. */
    public function donation_reasons(): array
    {
        return ImpDonation::REASONS;
    }

    public function donation_create(int $k, int $p, array $in, string $tmpPath, string $mime): array
    {
        return $this->photos()->donate($k, $p, $in, $tmpPath, $mime);
    }

    public function donation_queue(int $k, int $p): array
    {
        return $this->donations()->queue($k, $p);
    }

    public function donation_decide(int $photoId, bool $accept, string $reason, string $note): array
    {
        return $this->donations()->decide($photoId, $accept, $reason, $note);
    }

    public function donation_withdraw(int $photoId): array
    {
        return $this->donations()->withdraw($photoId);
    }

    public function donation_mine(): array
    {
        return $this->donations()->mine();
    }

    public function players_suggest(string $q, int $k, int $p): array
    {
        return $this->players()->suggest($q, $k, $p);
    }

    /** ['Id', 'Name'] of these players. */
    public function players_named(array $ids): array
    {
        return $this->players()->named($ids);
    }

    /** Library photos the signed-in player is tagged in. */
    public function players_mine(): array
    {
        return $this->players()->mine();
    }

    public function players_untag(int $photoId): array
    {
        return $this->players()->untag($photoId);
    }

    public function players_opted_out(int $uid): bool
    {
        return $this->players()->optedOut($uid);
    }

    public function players_opt_out(bool $off): array
    {
        return $this->players()->setOptOut($off);
    }

    /** The own-profile card: ['Donate' => can give photos now], or [] when there is nothing for $uid. */
    public function my_photos_card(int $uid): array
    {
        $can = $this->donation_groups($uid) !== [];
        return $can || $this->players_mine() !== [] || $this->donation_mine() !== [] ? ['Donate' => $can] : [];
    }

    /**
     * What waits on the scope's managers, for the badge: ImpSuite::pendingCounts()
     * — ['Shares' => n, 'Takedowns' => n, 'Donations' => n, 'Modules' => [key => n], 'Total' => n].
     * Zeros for anyone who may not review there.
     */
    public function queue_counts(int $k, int $p): array
    {
        return $this->suite()->pendingCounts($k, $p);
    }

    // -----------------------------------------------------------------------
    // ImpSuite — the suite shell: header, hub, pending work, marks, hooks
    // -----------------------------------------------------------------------

    public function suite_page(array $scope, string $role, bool $isAdmin, string $module, string $page): array
    {
        return $this->suite()->page($scope, $role, $isAdmin, $module, $page);
    }

    /** Where Marketing opens for $uid: the first enabled scope's hub, else an access page; null for none. */
    public function suite_landing_route(int $uid): ?string
    {
        return ImpSuite::landingRoute($this->access()->myScopes($uid));
    }

    /**
     * $module's first page in the first enabled scope of $uid where the module
     * opens for their role; null when there is none.
     */
    public function suite_module_route(string $module, int $uid): ?string
    {
        $m = ImpSuite::module($module);
        if ($m === null || $m['pages'] === []) {
            return null;
        }
        $first = reset($m['pages']);
        $needsManager = !empty($m['manager']) || !empty($first['manager']) || !empty($first['admin']);
        foreach ($this->access()->myScopes($uid) as $s) {
            if (empty($s['enabled']) || ($needsManager && ($s['role'] ?? '') !== 'manager')) {
                continue;
            }
            $route = ImpSuite::route($module, (string) $s['token']);
            return $route === '' ? null : $route;
        }
        return null;
    }

    public function suite_shipped(string $module): bool
    {
        return ImpSuite::shipped($module);
    }

    public function suite_route(string $module, string $token, array $query = [], string $page = ''): string
    {
        return ImpSuite::route($module, $token, $query, $page);
    }

    public function suite_hub(int $k, int $p): array
    {
        return $this->suite()->hub($k, $p);
    }

    /** Needs you for the scope, the $limit oldest-urgent-first items (the hub shows 20). */
    public function suite_needs_you(int $k, int $p, int $limit = 20): array
    {
        return $this->suite()->needsYou($k, $p, $limit);
    }

    public function suite_context(int $k, int $p, string $module, array $params): ?array
    {
        return $this->suite()->context($k, $p, $module, $params);
    }

    public function suite_mark_posted(int $k, int $p, int $itemId): array
    {
        return $this->suite()->markPosted($k, $p, $itemId);
    }

    public function suite_dismiss(int $k, int $p, string $what): array
    {
        return $this->suite()->dismiss($k, $p, $what);
    }

    public function suite_reports_seen(): array
    {
        return $this->suite()->setUserMark('reports_seen');
    }

    public function suite_team_review(int $k, int $p): array
    {
        return $this->suite()->teamReview($k, $p);
    }

    public function suite_team_reviewed(int $k, int $p): array
    {
        return $this->suite()->teamReviewed($k, $p);
    }

    public function suite_help_doc(string $key): ?array
    {
        return ImpSuite::helpDoc($key);
    }

    /** True when $key names a help topic (its guide may not be written yet). */
    public function suite_help_known(string $key): bool
    {
        return array_key_exists($key, ImpSuite::HELP_FILES);
    }

    /** The member brand for the scope, or null (Brand not shipped, or it refused). */
    public function suite_brand(int $k, int $p): ?array
    {
        return $this->suite()->brand($k, $p);
    }

    public function suite_profile_links(int $k, int $p, int $uid): array
    {
        return $this->suite()->profileLinks($k, $p, $uid);
    }

    public function suite_event_actions(int $eventId): array
    {
        return $this->suite()->eventActions($eventId);
    }

    /**
     * The address links and QR codes would use when the server has no fixed one
     * (IMP_PUBLIC_URL missing from its config), or null when it is set.
     */
    public function suite_unfixed_base(): ?string
    {
        return ImpSuite::publicBaseIsFixed() ? null : ImpSuite::publicBase();
    }

    public function suite_public_url(string $route): string
    {
        return ImpSuite::publicUrl($route);
    }

    // -----------------------------------------------------------------------
    // Entry points on pages outside Marketing (Park, Kingdom, Event, Admin)
    // -----------------------------------------------------------------------

    /**
     * $read()'s answer, or $fallback when it throws (the error is logged):
     * a fault in Marketing must never take down the page that links to it.
     */
    public function guarded(callable $read, $fallback)
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            error_log('Marketing left out of a page: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            return $fallback;
        }
    }

    /**
     * What the Park ('p34') and Kingdom ('k12') profiles show of Marketing.
     * Never throws; whatever can't be read stays at its empty value.
     *
     * ImpEnabled, ImpRole (null while off or signed out), ImpPending (what waits
     * on this scope's managers; null for everyone else), ImpCanToggle (off, and
     * the viewer may switch it on: kingdom level only), ImpRecruitUrl (parks:
     * the recruiting flyer in Print Studio, for the team), ImpDonateUrl (where a
     * signed-in player with no role here can share photos) and ImpProfileLinks
     * (Press, Downloads, Brand; for every viewer, signed in or not).
     *
     * @return array<string, mixed>
     */
    public function profile_page(string $token, int $uid): array
    {
        $out = [
            'ImpEnabled' => false, 'ImpRole' => null, 'ImpPending' => null,
            'ImpCanToggle' => false, 'ImpRecruitUrl' => '', 'ImpDonateUrl' => '', 'ImpProfileLinks' => [],
            'ImpOversightUrl' => '',
        ];
        $scope = $this->guarded(fn () => $this->access()->resolveScope($token), null);
        if ($scope === null) {
            return $out;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        $out['ImpProfileLinks'] = $this->guarded(fn () => $this->suite_profile_links($k, $p, $uid), []);
        if ($uid <= 0) {
            return $out;
        }
        return $this->guarded(function () use ($out, $token, $uid, $k, $p): array {
            $found = $out;
            $found['ImpEnabled'] = $this->access_is_enabled($k, $p);
            if (!$found['ImpEnabled']) {
                $found['ImpCanToggle'] = $this->access_can_toggle($uid, $k, $p);
                // Marketing is off, but its photos are still kept: an ORK admin can look after them.
                if ($this->access_is_admin($uid)) {
                    if ($this->photo_kept_at($k, $p)) {
                        $found['ImpOversightUrl'] = UIR . 'Imp/index/' . $token;
                    } elseif ($p > 0 && $this->access_park_leftovers($p) !== '') {
                        $found['ImpOversightUrl'] = UIR . 'Imp/access/' . $token;
                    }
                }
                return $found;
            }
            $found['ImpRole'] = $this->access_role_for($uid, $k, $p);
            if ($found['ImpRole'] === null && (int) $this->donation_gate($uid, $k, $p)['Status'] === 0) {
                $found['ImpDonateUrl'] = UIR . 'Imp/donate/' . $token;
            }
            if ($found['ImpRole'] === 'manager') {
                $found['ImpPending'] = $this->queue_counts($k, $p);
            }
            if ($p > 0 && $found['ImpRole'] !== null) {
                // '' until Print Studio ships.
                $route = $this->suite_route('print', $token, ['job' => 'recruit']);
                $found['ImpRecruitUrl'] = $route === '' ? '' : UIR . $route;
            }
            return $found;
        }, $out);
    }

    // -----------------------------------------------------------------------
    // Studio context — heraldry and the calendar (non-IMP lib classes)
    // -----------------------------------------------------------------------

    /**
     * Heraldry::GetHeraldryUrl for a 'Kingdom' or 'Park'. The lib appends a
     * ?v= cache-buster only when the file exists; a bare URL means none.
     */
    public function scope_heraldry_url(string $type, int $id): string
    {
        $r = Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => $type, 'Id' => $id]);
        return (string) ($r['Url'] ?? '');
    }

    // -----------------------------------------------------------------------
    // Saved posts (Imp/studio)
    // -----------------------------------------------------------------------

    /** $in: DesignId, Name, Doc, Rev. A stale Rev answers Status 1, Conflict true, Rev. */
    public function post_save(int $k, int $p, array $in): array
    {
        return $this->posts()->save($k, $p, $in);
    }

    public function post_get(int $designId, int $k, int $p): array
    {
        return $this->posts()->get($designId, $k, $p);
    }

    public function post_list(int $k, int $p): array
    {
        return $this->posts()->listFor($k, $p);
    }

    public function post_delete(int $designId): array
    {
        return $this->posts()->delete($designId);
    }

    public function post_duplicate(int $designId, int $k, int $p): array
    {
        return $this->posts()->duplicate($designId, $k, $p);
    }

    /** The next published events for a kingdom ($p = 0) or a park, soonest first (ImpSuite::upcomingEvents): rows of id, name, date, place. */
    public function events_upcoming(int $k, int $p, int $limit): array
    {
        return $this->suite()->upcomingEvents($k, $p, $limit);
    }

    // -----------------------------------------------------------------------
    // CSRF — per-session token for ImpAjax mutations (X-CSRF-Token)
    // -----------------------------------------------------------------------

    /** Mint the session's IMP CSRF token once, then keep returning it. */
    public function csrf_token(): string
    {
        $token = $this->session->imp_csrf;
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->session->imp_csrf = $token;
        }
        return $token;
    }

    /** True when $presented matches the session token. Never mints one. */
    public function csrf_valid($presented): bool
    {
        $token = $this->session->imp_csrf;
        return is_string($token) && strlen($token) === 64
            && is_string($presented) && hash_equals($token, $presented);
    }

    // -----------------------------------------------------------------------
    // Domain singletons, each handed the session user as actor before use
    // -----------------------------------------------------------------------

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    private function access(): ImpAccess
    {
        $o = Ork3::$Lib->impaccess;
        $o->setActor($this->uid());
        return $o;
    }

    private function tags(): ImpTag
    {
        $o = Ork3::$Lib->imptag;
        $o->setActor($this->uid());
        return $o;
    }

    private function photos(): ImpPhoto
    {
        $o = Ork3::$Lib->impphoto;
        $o->setActor($this->uid());
        return $o;
    }

    private function donations(): ImpDonation
    {
        $o = Ork3::$Lib->impdonation;
        $o->setActor($this->uid());
        return $o;
    }

    private function players(): ImpPhotoPlayer
    {
        $o = Ork3::$Lib->impphotoplayer;
        $o->setActor($this->uid());
        return $o;
    }

    private function albums(): ImpAlbum
    {
        $o = Ork3::$Lib->impalbum;
        $o->setActor($this->uid());
        return $o;
    }

    private function shares(): ImpShare
    {
        $o = Ork3::$Lib->impshare;
        $o->setActor($this->uid());
        return $o;
    }

    /** Saved posts: the design library over module 'image'. */
    private function posts(): ImpDesign
    {
        $o = Ork3::$Lib->impdesign->forModule(ImpDesign::MODULE_IMAGE);
        $o->setActor($this->uid());
        return $o;
    }

    private function takedowns(): ImpTakedown
    {
        $o = Ork3::$Lib->imptakedown;
        $o->setActor($this->uid());
        return $o;
    }

    private function suite(): ImpSuite
    {
        $o = Ork3::$Lib->impsuite;
        $o->setActor($this->uid());
        return $o;
    }
}
