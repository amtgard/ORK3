<?php

/**
 * Model_ImpPress — thin snake_case facade over the Press Kit lib
 * (presskit-design §6; spec §5.6): ImpPressKit (the scope's kit row and
 * go-live checklist), ImpPress (items), ImpPressPublic (public and player
 * reads, byte access), ImpPressConsent (Press Use), and the statics of
 * ImpPressMedia, ImpPressBrand and ImpPress. No domain logic: every method
 * delegates after setting the acting user from the session, and the public
 * reads are handed the session user (0 when signed out) as the viewer.
 *
 * Closed (Global Constraints, "Module models are closed"): Model::__call
 * would forward any unknown method to a fresh, actor-less ImpPress, so it is
 * overridden to throw. The suite hooks (suitePendingCount, fileSweep, ...)
 * belong to the shell and the deploy tools, not this model.
 *
 * Photo search, the scope gate and CSRF stay on Model_Imp.
 */
class Model_ImpPress extends Model
{
    public function __call($m, $a)
    {
        throw new BadMethodCallException($m);
    }

    // -----------------------------------------------------------------------
    // The kit row (ImpPressKit)
    // -----------------------------------------------------------------------

    /** ['Status', 'Error', 'Contact', 'QuotaBytes', 'UsedBytes', 'OfficerChangedAt'] for the scope's team. */
    public function kit_get(int $k, int $p): array
    {
        return $this->kits()->get($k, $p);
    }

    /** $in: Name, Email, Phone, Reply. Managers. */
    public function kit_save_contact(int $k, int $p, array $in): array
    {
        return $this->kits()->saveContact($k, $p, $in);
    }

    public function kit_confirm_contact(int $k, int $p): array
    {
        return $this->kits()->confirmContact($k, $p);
    }

    /** ORK admins only (the lib refuses everyone else). */
    public function kit_set_quota(int $k, int $p, int $bytes): array
    {
        return $this->kits()->setQuota($k, $p, $bytes);
    }

    /** ['Lines' => [...], 'Live' => bool] */
    public function kit_checklist(int $k, int $p): array
    {
        return $this->kits()->checklist($k, $p);
    }

    public function kit_is_live(int $k, int $p): bool
    {
        return $this->kits()->isLive($k, $p);
    }

    /**
     * Lazy officer-change detection (presskit-design R20): the team view
     * calls it on load, so items naming officers come up for review at the
     * first visit after a reign change. true when a change was recorded now.
     */
    public function kit_sync_officers(int $k, int $p): bool
    {
        return $this->kits()->syncOfficers($k, $p);
    }

    /** Managers. ['Counts', 'Lines', 'AsOf', 'Token'] (S-SHOULD-2). */
    public function kit_ork_facts(int $k, int $p): array
    {
        return $this->kits()->orkFacts($k, $p);
    }

    /** Any role. ['Event' => {EventId, DetailId, Name, Start, End, City, Province, Address, Place}] (S-SHOULD-4). */
    public function kit_event_prefill(int $k, int $p, int $eventId): array
    {
        return $this->kits()->eventPrefill($k, $p, $eventId);
    }

    /** Managers. Hide (or show again) an inherited item on [k,p]'s public page. ['Hidden'] */
    public function kit_hide(int $k, int $p, int $itemId, bool $hidden): array
    {
        return $this->kits()->hide($k, $p, $itemId, $hidden);
    }

    /** Press / Downloads links for a kingdom or park profile. */
    public function profile_links(int $k, int $p, int $uid): array
    {
        return $this->kits()->profileLinks($k, $p, $uid);
    }

    // -----------------------------------------------------------------------
    // Items (ImpPress)
    // -----------------------------------------------------------------------

    /** ['Status', 'Error', 'Items', 'Inherited'] */
    public function item_team_list(int $k, int $p): array
    {
        return $this->items()->teamList($k, $p);
    }

    /** One item as the team sees it from [k,p], or null. */
    public function item_get(int $itemId, int $k, int $p): ?array
    {
        return $this->items()->get($itemId, $k, $p);
    }

    /** $in: Title, Summary, Body (array), ShowUntil, ReviewBy, NamesOfficers. */
    public function item_save_text(int $k, int $p, int $itemId, string $type, array $in): array
    {
        return $this->items()->saveText($k, $p, $itemId, $type, $in);
    }

    /** $in: Title, Summary, Audience, Attest, ShowUntil. */
    public function item_create_file(int $k, int $p, array $in, string $tmpPath, string $clientName): array
    {
        return $this->items()->createFile($k, $p, $in, $tmpPath, $clientName);
    }

    public function item_add_version(int $itemId, string $note, bool $attest, string $tmpPath, string $clientName): array
    {
        return $this->items()->addVersion($itemId, $note, $attest, $tmpPath, $clientName);
    }

    public function item_delete_version(int $itemId, int $versionNo): array
    {
        return $this->items()->deleteVersion($itemId, $versionNo);
    }

    public function item_add_photo(int $k, int $p, int $photoId, string $caption, string $audience): array
    {
        return $this->items()->addPhoto($k, $p, $photoId, $caption, $audience);
    }

    /** $in (each key optional): Title, Summary, ShowUntil, ReviewBy, NamesOfficers, ShowBelow, Caption. */
    public function item_set_meta(int $itemId, array $in): array
    {
        return $this->items()->setMeta($itemId, $in);
    }

    /** $at: 'Y-m-d H:i' for a scheduled release or statement (managers), '' = now. */
    public function item_publish(int $itemId, string $audience, string $at = ''): array
    {
        return $this->items()->publish($itemId, $audience, $at);
    }

    public function item_request_public(int $itemId): array
    {
        return $this->items()->requestPublic($itemId);
    }

    public function item_unpublish(int $itemId): array
    {
        return $this->items()->unpublish($itemId);
    }

    public function item_archive(int $itemId): array
    {
        return $this->items()->archive($itemId);
    }

    public function item_restore(int $itemId): array
    {
        return $this->items()->restore($itemId);
    }

    public function item_delete(int $itemId): array
    {
        return $this->items()->delete($itemId);
    }

    public function item_mark_reviewed(int $itemId): array
    {
        return $this->items()->markReviewed($itemId);
    }

    /** Managers. Write the ORK facts the manager saw ($token) into the fact sheet. ['ItemId', 'Facts'] */
    public function item_approve_facts(int $k, int $p, string $token): array
    {
        return $this->items()->approveFacts($k, $p, $token);
    }

    /**
     * Store a PDF of saved design $designId at $rev as a document item (or a
     * new version of the item it was published to before). $in: ItemId,
     * Title, Summary, Audience, Note. ['ItemId', 'Version', 'Url', 'Audience', 'Notice']
     */
    public function item_publish_from_design(int $k, int $p, int $designId, int $rev, array $photoIds, array $in, string $pdfPath): array
    {
        return $this->items()->publishFromDesign($k, $p, $designId, $rev, $photoIds, $in, $pdfPath);
    }

    /** The scope's items published from $designId, newest first ([] without a role). */
    public function item_design_items(int $k, int $p, int $designId): array
    {
        return $this->items()->designItems($k, $p, $designId);
    }

    /** Delete the files of [k,p]'s design PDFs whose photos were removed (a missed takedown hook). ['Deleted'] */
    public function item_reconcile_removed(int $k, int $p): array
    {
        return $this->items()->reconcileRemoved($k, $p);
    }

    /**
     * "Copy as email" for a release the viewer's team can see:
     * ['Subject', 'Body'] from the read page's team preview, else null.
     */
    public function item_email(int $itemId): ?array
    {
        $read = $this->publics()->item($this->uid(), $itemId, true);
        $email = is_array($read) ? ($read['Email'] ?? null) : null;
        return is_array($email) && (string) ($read['Item']['Type'] ?? '') === 'release' ? $email : null;
    }

    /** ['Awaiting', 'ReviewDue', 'Blocked', 'ContactStale', 'Total'] for the viewer at [k,p]. */
    public function item_attention(int $k, int $p): array
    {
        return $this->items()->attention($k, $p);
    }

    // -----------------------------------------------------------------------
    // Public and player reads (ImpPressPublic, viewer = the session user)
    // -----------------------------------------------------------------------

    /**
     * The public press page for [k,p] (ImpPressPublic::kit, which carries
     * Brand and News) plus BrandQr: ['size', 'rows'] for a code back to this
     * page, or null when the matrix cannot be made. null = 404.
     */
    public function public_kit(int $k, int $p): ?array
    {
        $kit = $this->publics()->kit($k, $p);
        if ($kit === null) {
            return null;
        }
        $kit['BrandQr'] = null;
        try {
            $token = (string) ($kit['Scope']['token'] ?? '');
            $r = $token === '' ? null : ImpPrintQr::matrixEnvelope(ImpSuite::publicUrl('ImpPress/kit/' . $token));
            if (is_array($r) && (int) ($r['Status'] ?? 1) === 0 && is_array($r['Rows'] ?? null)) {
                $kit['BrandQr'] = ['size' => (int) $r['Size'], 'rows' => array_values($r['Rows'])];
            }
        } catch (\Throwable $e) {
            $kit['BrandQr'] = null;
        }
        try {
            $kit['Customize'] = $this->customizeLinks($k, $p, $kit);
        } catch (\Throwable $e) {
            $kit['Customize'] = [];
        }
        return $kit;
    }

    /**
     * "Customize this for your park" (spec 7.6): ItemId => the Print Studio
     * route that copies the template a kit document was published from,
     * opened at [k,p]. Only for a viewer with a role at [k,p] (a reporter
     * gets none: they cannot use Print Studio), only for a design that is
     * still a template readable from [k,p], and only while Print Studio is
     * shipped.
     *
     * @return array<int, string>
     */
    private function customizeLinks(int $k, int $p, array $kit): array
    {
        $uid = $this->uid();
        $token = (string) ($kit['Scope']['token'] ?? '');
        if ($uid <= 0 || $token === '' || !ImpSuite::shipped('print') || !$this->items()->canViewTeam($uid, $k, $p)) {
            return [];
        }
        $out = [];
        $designs = [];   // designId => summary|null: one lookup per design, however many rows share it
        $sections = is_array($kit['Sections'] ?? null) ? $kit['Sections'] : [];
        foreach (['documents', 'graphics'] as $sec) {
            foreach (is_array($sections[$sec] ?? null) ? $sections[$sec] : [] as $row) {
                $id = (int) ($row['ItemId'] ?? 0);
                $item = $id > 0 ? $this->items()->get($id, $k, $p) : null;
                $designId = (int) ($item['SourceDesignId'] ?? 0);
                if ($designId <= 0) {
                    continue;
                }
                if (!array_key_exists($designId, $designs)) {
                    $designs[$designId] = $this->designs()->summary($designId, $k, $p);
                }
                $design = $designs[$designId];
                if ($design === null || empty($design['IsTemplate']) || (string) $design['Status'] !== 'active') {
                    continue;
                }
                $route = ImpSuite::route('print', $token, ['template' => $designId]);
                if ($route !== '') {
                    $out[$id] = $route;
                }
            }
        }
        return $out;
    }

    /** One release, statement or fact sheet for the read page; null = 404. */
    public function public_item(int $itemId, bool $preview = false): ?array
    {
        return $this->publics()->item($this->uid(), $itemId, $preview);
    }

    /** ['Status', 'Error', 'Scope', 'Items'] for any signed-in viewer. */
    public function public_downloads(int $k, int $p): array
    {
        return $this->publics()->downloads($this->uid(), $k, $p);
    }

    /** ['Path', 'Kind', 'Name', 'Bytes', 'ItemId', 'VersionNo'] or null. $versionNo 0 = current. */
    public function file_for(int $itemId, int $versionNo = 0): ?array
    {
        return $this->publics()->fileFor($this->uid(), $itemId, $versionNo);
    }

    /** ['Bytes', 'Mime', 'Name', 'Inline', 'ItemId'] or null. */
    public function photo_for(int $itemId, string $variant): ?array
    {
        return $this->publics()->photoFor($this->uid(), $itemId, $variant);
    }

    /** ['Path', 'Mime', 'Name'] or null. */
    public function logo_for(int $k, int $p, string $logoKey, string $variantKey): ?array
    {
        return $this->publics()->logoFor($this->uid(), $k, $p, $logoKey, $variantKey);
    }

    /** Never fails the download; bots and empty agents are not counted. */
    public function count_download(int $itemId, int $versionNo, string $userAgent): void
    {
        $this->publics()->countDownload($itemId, $versionNo, $this->uid() > 0, $userAgent);
    }

    // -----------------------------------------------------------------------
    // Press Use (ImpPressConsent)
    // -----------------------------------------------------------------------

    /** ['Granted', 'Version', 'ChangedAt', 'CanSet', 'InKits'] as the session user sees it. */
    public function consent_state(int $photoId): array
    {
        return $this->consents()->state($photoId);
    }

    /** The uploader only. */
    public function consent_set(int $photoId, bool $on): array
    {
        return $this->consents()->set($photoId, $on);
    }

    /** @return array<int, bool> */
    public function consent_map(array $ids): array
    {
        return $this->consents()->grantedMap($ids);
    }

    public function consent_version(): string
    {
        return ImpPressConsent::VERSION;
    }

    // -----------------------------------------------------------------------
    // Statics
    // -----------------------------------------------------------------------

    /** @return list<string> header lines for a stored file of $kind */
    public function media_headers(string $kind, string $name, int $bytes): array
    {
        return ImpPressMedia::headersFor($kind, $name, $bytes);
    }

    public function media_size_error(string $kind = ''): string
    {
        return ImpPressMedia::sizeError($kind);
    }

    /** The upload attestation for 'graphic' or 'document'. */
    public function attestation_text(string $family): string
    {
        return ImpPress::attestationText($family);
    }

    public function takedown_contact(): string
    {
        return ImpPressPublic::takedownContact();
    }

    /** Logos, usage notes and brand facts for the team view (ImpPressBrand::assets). */
    public function press_assets(int $k, int $p): array
    {
        return Ork3::$Lib->imppressbrand->assets($k, $p);
    }

    // -----------------------------------------------------------------------
    // The lib singletons, handed the session user as actor before use
    // -----------------------------------------------------------------------

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    private function kits(): ImpPressKit
    {
        $o = Ork3::$Lib->imppresskit;
        $o->setActor($this->uid());
        return $o;
    }

    private function items(): ImpPress
    {
        $o = Ork3::$Lib->imppress;
        $o->setActor($this->uid());
        return $o;
    }

    private function publics(): ImpPressPublic
    {
        $o = Ork3::$Lib->imppresspublic;
        $o->setActor($this->uid());
        return $o;
    }

    /** Print Studio's designs, read only for the "Customize this" link. */
    private function designs(): ImpDesign
    {
        $o = Ork3::$Lib->impdesign;
        $o->setActor($this->uid());
        return $o;
    }

    private function consents(): ImpPressConsent
    {
        $o = Ork3::$Lib->imppressconsent;
        $o->setActor($this->uid());
        return $o;
    }
}
