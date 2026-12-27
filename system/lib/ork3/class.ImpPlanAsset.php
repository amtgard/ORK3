<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner attachments (planner-design §5.4, spec PL-M6 / PL-M13,
 * §7.4 items 5–6, §7.8): the images, PDFs and Print Studio design references
 * on a plan item, and takedown propagation.
 *
 * An attachment remembers the library photos it was made from
 * (ork_imp_plan_asset_photo). Its availability is derived, never stored
 * (Ruling A5): an asset is Blocked when it is flagged gone or any of those
 * photos is missing or not 'active'. `gone` is the only stored flag and is set
 * only when a source photo is removed for good and the file is deleted.
 *
 * The server decides (§7.4 item 6): the credit line is written from the
 * photos' own rows (the client's idea of it is ignored), every source photo
 * must still be placeable in the item's scope, and anything made from a saved
 * Print Studio design must name the design and the rev it came from; the
 * stored photo list is the union of the browser's ids and the design's own
 * (Ruling R43), so a dropped id in the browser can't break the takedown
 * guarantee or the credit line.
 *
 * Takedowns have two halves: the hook (onPhotoStatus, called through
 * ImpSuite::photoStatusChanged after ImpTakedown commits) and the lazy pass
 * (reconcile, on every Planner page). Both drop unposted items back to Draft
 * and tell each person who marked a channel posted, once per channel.
 *
 * A credit correction in the library (ImpPhoto::correctCredit, through
 * ImpSuite::photoCreditChanged) reaches onPhotoCredit: the stored credit
 * lines are rewritten, unposted captions swap the old line for the new one,
 * and items in the ready family drop back to Draft. Credit lines are never
 * cut; an attachment names at most MAX_PHOTOS photos, the design's included.
 *
 * An image made elsewhere (Origin 'upload', spec PL-S11) carries no library
 * photos and needs both attestations ("No one in this image is under 18",
 * "Everyone recognizable agreed to be shown"); who ticked them is stored.
 *
 * copyToItem (spec PL-S1) carries a parent scope's image onto a child
 * scope's adopted item as its own file (origin 'cascade'), never when the
 * image is blocked, is a design reference, or names a photo the child scope
 * cannot place.
 */
class ImpPlanAsset
{
    use ImpPlanBase;

    /** Image attachments per item (PL-M6). */
    public const MAX_IMAGES = 10;

    /** PDF and design attachments per item. */
    public const MAX_OTHER = 5;

    /** Most library photos one attachment may name from the browser. */
    public const MAX_PHOTOS = 12;

    public const E_LOCKED = 'This item is done. Choose Edit anyway first.';
    public const E_PHOTO = 'A photo in this image is no longer available. Make a new image.';
    public const E_DESIGN = 'Save the design first.';
    public const E_IMAGES = 'An item can hold 10 images.';
    public const E_OTHER = 'An item can hold 5 PDFs and designs.';
    public const E_ATTEST = 'Tick both boxes to attach this image.';
    public const E_UPLOAD_PHOTOS = "An image made elsewhere can't name library photos.";
    public const E_TOO_MANY = 'This design uses more than 12 library photos, and an attachment can use at most 12. Take some photos out of the design, save it, and attach it again.';

    /** The takedown bell copy (§4.6), exact. */
    public const TAKEDOWN_COPY = 'A photo you posted on {channel} on {date} was taken down. Please remove that post.';

    /** The same, to whoever sent a post that nobody has marked posted: it may be up. */
    public const TAKEDOWN_SENT_COPY = 'A photo you sent to {channel} on {date} was taken down. If the post went out there, please remove it.';

    /** Statuses a takedown drops back to Draft. */
    private const RESET_FROM = ['ready', 'scheduled', 'awaiting_ok'];

    private const LABEL_MAX = 160;
    private const ALT_MAX = 1000;
    private const USES_MAX = 200;
    private const LINK_MAX = 255;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Attach
    // -----------------------------------------------------------------------

    /**
     * Attach an image or PDF to the item. Edit access; a Posted / Done item is
     * refused. $meta: Kind (image|pdf), Origin (studio|print|upload), SizeKey,
     * AltText, PhotoIds (≤ 12), ReplaceAssetId (an asset of this item: the new
     * one takes its place and the old row and file go), for Origin print the
     * DesignId and DesignRev it was exported from, and for Origin upload (an
     * image made elsewhere, PL-S11) AttestNoMinors and AttestConsent, both
     * true, with no PhotoIds; the attester is stored. Rules in the order of
     * §5.4: count, placeable photos, store, server-written credit, insert in
     * one transaction, caption append (social items), log.
     * → AssetId, CaptionAdded, Count (images now on the item), ReadyOk.
     */
    public function attachFile(int $itemId, string $tmpPath, string $clientMime, array $meta): array
    {
        [$item, $refusal] = $this->editableItem($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $item['kingdom_id'];
        $p = (int) $item['park_id'];
        $kind = trim((string) ($meta['Kind'] ?? ''));
        if (!in_array($kind, ['image', 'pdf'], true)) {
            return $this->fail('Attach an image or a PDF.');
        }
        $origin = trim((string) ($meta['Origin'] ?? ''));
        if (!in_array($origin, ['studio', 'print', 'upload'], true)) {
            return $this->fail('Attach it from Posts or Flyers.');
        }
        $upload = $origin === 'upload';
        if ($upload) {
            if (($meta['AttestNoMinors'] ?? false) !== true || ($meta['AttestConsent'] ?? false) !== true) {
                return $this->fail(self::E_ATTEST);
            }
            if ($kind !== 'image') {
                return $this->fail('Attach an image made elsewhere as a JPEG or PNG.');
            }
        }
        $sizeKey = self::key((string) ($meta['SizeKey'] ?? ''));
        $alt = $this->clip((string) ($meta['AltText'] ?? ''), self::ALT_MAX);
        $photoIds = self::idList($meta['PhotoIds'] ?? []);
        if ($photoIds === null) {
            return $this->fail('An attachment can use at most 12 photos.');
        }
        if ($upload && $photoIds !== []) {
            return $this->fail(self::E_UPLOAD_PHOTOS);
        }
        if ($origin === 'print') {
            $design = $this->savedDesign((int) ($meta['DesignId'] ?? 0), (int) ($meta['DesignRev'] ?? -1), $k, $p);
            if ($design === null) {
                return $this->fail(self::E_DESIGN);
            }
            $photoIds = self::union($photoIds, $design['PhotoIds']);
            if (count($photoIds) > self::MAX_PHOTOS) {
                return $this->fail(self::E_TOO_MANY);
            }
        }
        $replaceId = max(0, (int) ($meta['ReplaceAssetId'] ?? 0));
        if ($replaceId > 0 && $this->assetOf($replaceId, $itemId) === null) {
            return $this->fail('That attachment is not on this item.');
        }

        // 1. Count.
        $countError = $this->countError($itemId, $kind, $replaceId);
        if ($countError !== null) {
            return $this->fail($countError);
        }
        // 2. Every source photo still placeable in the item's scope.
        if (!$this->placeable($photoIds, $k, $p)) {
            return $this->fail(self::E_PHOTO);
        }
        // 3. Store (re-encoded image, or a sniffed PDF).
        $files = new ImpPlanFile();
        $stored = $kind === 'image' ? $files->storeImage($tmpPath, $clientMime) : $files->storePdf($tmpPath);
        if ((int) $stored['Status'] !== 0) {
            return $this->fail((string) $stored['Error']);
        }
        $fileKey = (string) $stored['FileKey'];
        // 4. The credit line, from the photos' own rows.
        $credit = $this->creditLine($photoIds);

        // 5–7. One transaction: the row, its photo links, the replaced row, the caption, the log.
        $px = DB_PREFIX;
        $oldKey = '';
        $captionAdded = false;
        $this->db->BeginTrans();
        try {
            $item = $this->row("SELECT * FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $itemId]);
            $error = null;
            $old = null;
            if ($item === null) {
                $error = 'That item could not be found.';
            } elseif (in_array((string) $item['status'], ImpPlanItem::LOCKED, true)) {
                $error = self::E_LOCKED;
            } elseif ($replaceId > 0 && ($old = $this->assetOf($replaceId, $itemId)) === null) {
                $error = 'That attachment is not on this item.';
            } else {
                $error = $this->countError($itemId, $kind, $replaceId);
            }
            if ($error !== null) {
                $this->db->RollbackTrans();
                $files->delete($fileKey);
                return $this->fail($error);
            }
            $sort = $old !== null ? (int) $old['sort_order'] : $this->nextSort($itemId);
            $ok = $this->exec(
                "INSERT INTO {$px}imp_plan_asset
                    (imp_plan_item_id, kind, origin, size_key, file_key, width, height, bytes, alt_text, credit_line,
                     ref_id, ref_label, attested_by, attested_at, gone, sort_order, created_by, created_at)
                 VALUES (:item, :kind, :origin, :size, :fkey, :w, :h, :bytes, :alt, :credit, 0, '', :att_by, "
                    . ($upload ? ':att_at' : 'NULL') . ", 0, :sort, :by, :at)",
                [
                    'item' => $itemId, 'kind' => $kind, 'origin' => $origin, 'size' => $sizeKey, 'fkey' => $fileKey,
                    'w' => (int) ($stored['Width'] ?? 0), 'h' => (int) ($stored['Height'] ?? 0), 'bytes' => (int) $stored['Bytes'],
                    'alt' => $alt, 'credit' => $credit, 'att_by' => $upload ? $this->actor : 0,
                    'sort' => $sort, 'by' => $this->actor, 'at' => gmdate('Y-m-d H:i:s'),
                ] + ($upload ? ['att_at' => gmdate('Y-m-d H:i:s')] : [])
            );
            $assetId = $ok ? $this->lastId() : 0;
            $ok = $assetId > 0 && $this->linkPhotos($assetId, $photoIds);
            if ($ok && $old !== null) {
                $oldKey = (string) $old['file_key'];
                $ok = $this->deleteRow($replaceId);
            }
            if ($ok) {
                [$ok, $captionAdded] = $this->appendCredit($item, $credit);
            }
            $ok = $ok && $this->itemChanged($itemId);
            if ($ok) {
                $this->planLog('item', $itemId, 'attach', [
                    'title' => (string) $item['title'], 'asset_id' => $assetId, 'kind' => $kind, 'size_key' => $sizeKey,
                ] + ($replaceId > 0 ? ['replaced' => $replaceId] : []), $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                $files->delete($fileKey);
                return $this->fail("The file couldn't be attached. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            $files->delete($fileKey);
            error_log('ImpPlanAsset::attachFile: ' . $e->getMessage());
            return $this->fail("The file couldn't be attached. Please try again.");
        }
        if ($oldKey !== '') {
            $files->delete($oldKey);
        }
        return $this->ok([
            'AssetId' => $assetId,
            'CaptionAdded' => $captionAdded,
            'Count' => $this->imageCount($itemId),
            'ReadyOk' => $this->readyOk($itemId),
        ]);
    }

    /**
     * Carry one asset onto another item (spec PL-S1: a child scope adopting
     * a parent's ask): the file is duplicated under a new key and the row
     * copied with origin 'cascade', its photo links and server-written credit
     * kept (a social target's caption gains any credit line it lacks). The
     * actor needs to be able to open the source item and to edit the target,
     * which must be at exactly [k,p] and not locked. False, with nothing
     * copied, when the asset is blocked or has no file, is a design reference,
     * names a photo that fails ImpPhoto::isVisible($photo, $k, $p), or the
     * target is full.
     */
    public function copyToItem(int $assetId, int $targetItemId, int $k, int $p): bool
    {
        if ($assetId <= 0 || $targetItemId <= 0 || $this->actor <= 0) {
            return false;
        }
        $px = DB_PREFIX;
        $src = $this->row("SELECT * FROM {$px}imp_plan_asset WHERE imp_plan_asset_id = :id", ['id' => $assetId]);
        if ($src === null || (string) $src['kind'] === 'design' || (int) $src['gone'] === 1
            || (string) $src['file_key'] === '' || $this->isBlocked($assetId)) {
            return false;
        }
        $target = $this->row("SELECT * FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id", ['id' => $targetItemId]);
        if ($target === null || (int) $target['kingdom_id'] !== $k || (int) $target['park_id'] !== $p
            || in_array((string) $target['status'], ImpPlanItem::LOCKED, true)) {
            return false;
        }
        $items = $this->items();
        if ($items->accessFor((int) $src['imp_plan_item_id'], $this->actor) === ''
            || $items->accessFor($targetItemId, $this->actor) !== 'edit') {
            return false;
        }
        $photoIds = array_map(
            'intval',
            array_column($this->rows(
                "SELECT imp_photo_id FROM {$px}imp_plan_asset_photo WHERE imp_plan_asset_id = :id ORDER BY imp_photo_id",
                ['id' => $assetId]
            ), 'imp_photo_id')
        );
        if (!$this->placeable($photoIds, $k, $p) || $this->countError($targetItemId, (string) $src['kind'], 0) !== null) {
            return false;
        }
        $files = new ImpPlanFile();
        $fileKey = $files->copy((string) $src['file_key']);
        if ($fileKey === null) {
            return false;
        }
        $this->db->BeginTrans();
        try {
            $item = $this->row("SELECT * FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $targetItemId]);
            $ok = $item !== null && !in_array((string) $item['status'], ImpPlanItem::LOCKED, true)
                && $this->countError($targetItemId, (string) $src['kind'], 0) === null;
            $newId = 0;
            if ($ok) {
                $ok = $this->exec(
                    "INSERT INTO {$px}imp_plan_asset
                        (imp_plan_item_id, kind, origin, size_key, file_key, width, height, bytes, alt_text, credit_line,
                         ref_id, ref_label, gone, sort_order, created_by, created_at)
                     VALUES (:item, :kind, 'cascade', :size, :fkey, :w, :h, :bytes, :alt, :credit, 0, '', 0, :sort, :by, :at)",
                    [
                        'item' => $targetItemId, 'kind' => (string) $src['kind'], 'size' => (string) $src['size_key'],
                        'fkey' => $fileKey, 'w' => (int) $src['width'], 'h' => (int) $src['height'], 'bytes' => (int) $src['bytes'],
                        'alt' => (string) $src['alt_text'], 'credit' => (string) $src['credit_line'],
                        'sort' => $this->nextSort($targetItemId), 'by' => $this->actor, 'at' => gmdate('Y-m-d H:i:s'),
                    ]
                );
                $newId = $ok ? $this->lastId() : 0;
                $ok = $newId > 0 && $this->linkPhotos($newId, $photoIds);
            }
            if ($ok) {
                [$ok] = $this->appendCredit($item, (string) $src['credit_line']);
            }
            if ($ok) {
                $this->planLog('item', $targetItemId, 'attach', [
                    'title' => (string) $item['title'], 'asset_id' => $newId, 'kind' => (string) $src['kind'],
                    'size_key' => (string) $src['size_key'], 'copied_from' => $assetId,
                ], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                $files->delete($fileKey);
                return false;
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            $files->delete($fileKey);
            error_log('ImpPlanAsset::copyToItem: ' . $e->getMessage());
            return false;
        }
        return true;
    }

    /**
     * A reference to a saved Print Studio design (kind design, origin print).
     * Edit access; a Posted / Done item is refused. The design must be
     * readable from the item's scope, active, and at $rev ("Save the design
     * first." otherwise); the stored photos are the union of $photoIds and the
     * design's own, each placeable here. One reference per (item, design):
     * attaching again updates the label, format, credit and photo links.
     * → AssetId, ReadyOk.
     */
    public function attachDesign(int $itemId, int $designId, int $rev, string $label, array $photoIds, string $formatKey = ''): array
    {
        [$item, $refusal] = $this->editableItem($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $item['kingdom_id'];
        $p = (int) $item['park_id'];
        $client = self::idList($photoIds);
        if ($client === null) {
            return $this->fail('An attachment can use at most 12 photos.');
        }
        $design = $this->savedDesign($designId, $rev, $k, $p);
        if ($design === null) {
            return $this->fail(self::E_DESIGN);
        }
        $ids = self::union($client, $design['PhotoIds']);
        if (count($ids) > self::MAX_PHOTOS) {
            return $this->fail(self::E_TOO_MANY);
        }
        if (!$this->placeable($ids, $k, $p)) {
            return $this->fail(self::E_PHOTO);
        }
        $label = $this->clip($label, self::LABEL_MAX);
        if ($label === '') {
            $label = $this->clip((string) $design['Name'], self::LABEL_MAX);
        }
        $formatKey = self::key($formatKey);
        $credit = $this->creditLine($ids);

        $px = DB_PREFIX;
        $this->db->BeginTrans();
        try {
            $item = $this->row("SELECT * FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $itemId]);
            if ($item === null || in_array((string) $item['status'], ImpPlanItem::LOCKED, true)) {
                $this->db->RollbackTrans();
                return $this->fail($item === null ? 'That item could not be found.' : self::E_LOCKED);
            }
            $existing = $this->row(
                "SELECT imp_plan_asset_id FROM {$px}imp_plan_asset
                  WHERE imp_plan_item_id = :item AND kind = 'design' AND ref_id = :ref
                  ORDER BY imp_plan_asset_id LIMIT 1",
                ['item' => $itemId, 'ref' => $designId]
            );
            if ($existing !== null) {
                $assetId = (int) $existing['imp_plan_asset_id'];
                $ok = $this->exec(
                    "UPDATE {$px}imp_plan_asset
                        SET ref_label = :label, size_key = :size, credit_line = :credit, gone = 0
                      WHERE imp_plan_asset_id = :id",
                    ['label' => $label, 'size' => $formatKey, 'credit' => $credit, 'id' => $assetId]
                ) && $this->exec("DELETE FROM {$px}imp_plan_asset_photo WHERE imp_plan_asset_id = :id", ['id' => $assetId]);
            } else {
                $error = $this->countError($itemId, 'design', 0);
                if ($error !== null) {
                    $this->db->RollbackTrans();
                    return $this->fail($error);
                }
                $ok = $this->exec(
                    "INSERT INTO {$px}imp_plan_asset
                        (imp_plan_item_id, kind, origin, size_key, file_key, credit_line, ref_id, ref_label, gone, sort_order, created_by, created_at)
                     VALUES (:item, 'design', 'print', :size, '', :credit, :ref, :label, 0, :sort, :by, :at)",
                    [
                        'item' => $itemId, 'size' => $formatKey, 'credit' => $credit, 'ref' => $designId, 'label' => $label,
                        'sort' => $this->nextSort($itemId), 'by' => $this->actor, 'at' => gmdate('Y-m-d H:i:s'),
                    ]
                );
                $assetId = $ok ? $this->lastId() : 0;
                $ok = $assetId > 0;
            }
            $ok = $ok && $this->linkPhotos($assetId, $ids);
            if ($ok) {
                [$ok] = $this->appendCredit($item, $credit);
            }
            $ok = $ok && $this->itemChanged($itemId);
            if ($ok) {
                $this->planLog('item', $itemId, 'attach', [
                    'title' => (string) $item['title'], 'asset_id' => $assetId, 'kind' => 'design', 'size_key' => $formatKey, 'design_id' => $designId,
                ], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The design couldn't be attached. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanAsset::attachDesign: ' . $e->getMessage());
            return $this->fail("The design couldn't be attached. Please try again.");
        }
        return $this->ok(['AssetId' => $assetId, 'ReadyOk' => $this->readyOk($itemId)]);
    }

    /**
     * Remove an attachment: its row, photo links and file. Edit access; a
     * Posted / Done item is refused like any other edit. Never touches the
     * caption. Logs asset_remove. → AssetId, Count (images left).
     */
    public function remove(int $assetId): array
    {
        $asset = $assetId > 0
            ? $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_asset_id = :id', ['id' => $assetId])
            : null;
        if ($asset === null) {
            return $this->fail('That attachment could not be found.');
        }
        $itemId = (int) $asset['imp_plan_item_id'];
        [$item, $refusal] = $this->editableItem($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $this->db->BeginTrans();
        try {
            $item = $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE', ['id' => $itemId]) ?? $item;
            if (in_array((string) $item['status'], ImpPlanItem::LOCKED, true)) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_LOCKED);
            }
            $ok = $this->deleteRow($assetId) && $this->itemChanged($itemId);
            if ($ok) {
                $this->planLog('item', $itemId, 'asset_remove', [
                    'title' => (string) $item['title'], 'asset_id' => $assetId, 'kind' => (string) $asset['kind'],
                ], (int) $item['kingdom_id'], (int) $item['park_id']);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The attachment couldn't be removed. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanAsset::remove: ' . $e->getMessage());
            return $this->fail("The attachment couldn't be removed. Please try again.");
        }
        if ((string) $asset['file_key'] !== '') {
            (new ImpPlanFile())->delete((string) $asset['file_key']);
        }
        return $this->ok(['AssetId' => $assetId, 'Count' => $this->imageCount($itemId)]);
    }

    /** Tell the item its attachments changed, inside the caller's transaction (ImpPlanItem::assetsChanged). */
    private function itemChanged(int $itemId): bool
    {
        $row = $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id', ['id' => $itemId]);
        return $row !== null && $this->items()->assetsChanged($row);
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /**
     * The item's attachments for Item.Assets, in sort order: [{AssetId, Kind,
     * Origin, SizeKey, Width, Height, Bytes, AltText, CreditLine, RefId,
     * RefLabel, Blocked, Gone}]. No access check: the caller has already
     * checked the item.
     *
     * @return list<array<string, mixed>>
     */
    public function forItem(int $itemId): array
    {
        if ($itemId <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT imp_plan_asset_id, kind, origin, size_key, width, height, bytes, alt_text, credit_line,
                    ref_id, ref_label, gone
               FROM {$px}imp_plan_asset
              WHERE imp_plan_item_id = :id
              ORDER BY sort_order, imp_plan_asset_id",
            ['id' => $itemId]
        );
        if ($rows === []) {
            return [];
        }
        // One grouped read for the whole item: assets with a linked photo that
        // is gone from the library or not active.
        $blocked = [];
        foreach ($this->rows(
            "SELECT DISTINCT ap.imp_plan_asset_id
               FROM {$px}imp_plan_asset a
               JOIN {$px}imp_plan_asset_photo ap ON ap.imp_plan_asset_id = a.imp_plan_asset_id
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id
              WHERE a.imp_plan_item_id = :id
                AND (ph.imp_photo_id IS NULL OR ph.status <> 'active')",
            ['id' => $itemId]
        ) as $b) {
            $blocked[(int) $b['imp_plan_asset_id']] = true;
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_plan_asset_id'];
            $gone = (int) $r['gone'] === 1;
            $out[] = [
                'AssetId' => $id,
                'Kind' => (string) $r['kind'],
                'Origin' => (string) $r['origin'],
                'SizeKey' => (string) $r['size_key'],
                'Width' => (int) $r['width'],
                'Height' => (int) $r['height'],
                'Bytes' => (int) $r['bytes'],
                'AltText' => (string) $r['alt_text'],
                'CreditLine' => (string) $r['credit_line'],
                'RefId' => (int) $r['ref_id'],
                'RefLabel' => (string) $r['ref_label'],
                'Blocked' => $gone || isset($blocked[$id]),
                'Gone' => $gone,
            ];
        }
        return $out;
    }

    /**
     * May $uid receive the asset's bytes? False when it has no file (a design
     * reference, a gone asset) or is blocked by a source photo; otherwise
     * whether $uid can open its item (ImpPlanItem::accessFor).
     */
    public function canServe(int $uid, int $assetId): bool
    {
        if ($uid <= 0 || $assetId <= 0) {
            return false;
        }
        $a = $this->row(
            'SELECT imp_plan_item_id, file_key, gone FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_asset_id = :id',
            ['id' => $assetId]
        );
        if ($a === null || (string) $a['file_key'] === '' || (int) $a['gone'] === 1 || $this->isBlocked($assetId)) {
            return false;
        }
        return $this->items()->accessFor((int) $a['imp_plan_item_id'], $uid) !== '';
    }

    /**
     * The stored file of an asset: Path, Mime (image/jpeg | application/pdf),
     * Name ({slug of the item title}-{size_key}.jpg|pdf). $variant: full |
     * thumb (images only). Null when there is no such file. No access check:
     * callers ask canServe() first.
     *
     * @return array{Path:string, Mime:string, Name:string}|null
     */
    public function file(int $assetId, string $variant): ?array
    {
        if ($assetId <= 0 || !in_array($variant, ['full', 'thumb'], true)) {
            return null;
        }
        $px = DB_PREFIX;
        $a = $this->row(
            "SELECT a.kind, a.file_key, a.size_key, i.title
               FROM {$px}imp_plan_asset a
               JOIN {$px}imp_plan_item i ON i.imp_plan_item_id = a.imp_plan_item_id
              WHERE a.imp_plan_asset_id = :id",
            ['id' => $assetId]
        );
        if ($a === null || (string) $a['file_key'] === '' || (string) $a['kind'] === 'design') {
            return null;
        }
        $isPdf = (string) $a['kind'] === 'pdf';
        if ($isPdf && $variant === 'thumb') {
            return null;
        }
        $path = (new ImpPlanFile())->path((string) $a['file_key'], $variant);
        if ($path === null) {
            return null;
        }
        $size = (string) $a['size_key'];
        return [
            'Path' => $path,
            'Mime' => $isPdf ? 'application/pdf' : 'image/jpeg',
            'Name' => self::slug((string) $a['title']) . ($size !== '' ? '-' . $size : '') . ($isPdf ? '.pdf' : '.jpg'),
        ];
    }

    /**
     * Items whose attachments were made from the photo, that the actor may
     * open (§10.1 C): [{ItemId, Token, ScopeName, Title, Date, Status}],
     * soonest first, at most 200.
     *
     * @return list<array{ItemId:int, Token:string, ScopeName:string, Title:string, Date:string, Status:string}>
     */
    public function usesOfPhoto(int $photoId): array
    {
        if ($photoId <= 0 || $this->actor <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT DISTINCT i.imp_plan_item_id, i.kingdom_id, i.park_id, i.title, i.plan_date, i.status
               FROM {$px}imp_plan_asset_photo ap
               JOIN {$px}imp_plan_asset a ON a.imp_plan_asset_id = ap.imp_plan_asset_id
               JOIN {$px}imp_plan_item i ON i.imp_plan_item_id = a.imp_plan_item_id
              WHERE ap.imp_photo_id = :photo
              ORDER BY i.plan_date, i.imp_plan_item_id
              LIMIT " . self::USES_MAX,
            ['photo' => $photoId]
        );
        $items = $this->items();
        $names = [];
        $out = [];
        foreach ($rows as $r) {
            $itemId = (int) $r['imp_plan_item_id'];
            if ($items->accessFor($itemId, $this->actor) === '') {
                continue;
            }
            $k = (int) $r['kingdom_id'];
            $p = (int) $r['park_id'];
            $token = ImpAccess::scopeToken($k, $p);
            if (!isset($names[$token])) {
                $names[$token] = $this->scopeName($k, $p);
            }
            $out[] = [
                'ItemId' => $itemId,
                'Token' => $token,
                'ScopeName' => $names[$token],
                'Title' => (string) $r['title'],
                'Date' => (string) $r['plan_date'],
                'Status' => (string) $r['status'],
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Takedown propagation
    // -----------------------------------------------------------------------

    /**
     * The takedown hook (called through ImpSuite::photoStatusChanged after
     * ImpTakedown commits; no access check). The photo's stored status is the
     * truth ($status names the change; a missing row counts as removed):
     * - hidden / removed: items in Ready, Scheduled or Waiting for OK that use
     *   it drop to Draft (log takedown_reset); each posted channel of those
     *   items tells its poster, and one the image was sent to but not marked
     *   posted tells its sender, once ("takedown" ledger, ref = channel id);
     *   for removed, the files are deleted and the assets flagged gone.
     * - active (reinstated): the takedown ledger rows of items that are no
     *   longer blocked are cleared so a later takedown notifies again; nobody
     *   is told.
     * → Reset, Notified.
     */
    public function onPhotoStatus(int $photoId, string $status): array
    {
        if ($photoId <= 0 || !in_array($status, ['hidden', 'removed', 'active'], true)) {
            return $this->ok(['Reset' => 0, 'Notified' => 0]);
        }
        $px = DB_PREFIX;
        $photo = $this->row("SELECT status FROM {$px}imp_photo WHERE imp_photo_id = :id", ['id' => $photoId]);
        $actual = $photo === null ? 'removed' : (string) $photo['status'];
        $itemIds = array_map(
            static fn (array $r): int => (int) $r['imp_plan_item_id'],
            $this->rows(
                "SELECT DISTINCT a.imp_plan_item_id
                   FROM {$px}imp_plan_asset_photo ap
                   JOIN {$px}imp_plan_asset a ON a.imp_plan_asset_id = ap.imp_plan_asset_id
                  WHERE ap.imp_photo_id = :photo
                  ORDER BY a.imp_plan_item_id",
                ['photo' => $photoId]
            )
        );
        if ($itemIds === []) {
            return $this->ok(['Reset' => 0, 'Notified' => 0]);
        }
        if ($actual === 'active') {
            $this->clearTakedownLedger($itemIds);
            return $this->ok(['Reset' => 0, 'Notified' => 0]);
        }
        $keys = [];
        if ($actual === 'removed') {
            $keys = $this->markGone($this->rows(
                "SELECT a.imp_plan_asset_id, a.file_key
                   FROM {$px}imp_plan_asset_photo ap
                   JOIN {$px}imp_plan_asset a ON a.imp_plan_asset_id = ap.imp_plan_asset_id
                  WHERE ap.imp_photo_id = :photo AND a.gone = 0",
                ['photo' => $photoId]
            ));
        }
        [$reset, $notified] = $this->propagate($itemIds);
        $this->deleteFiles($keys);
        return $this->ok(['Reset' => $reset, 'Notified' => $notified]);
    }

    /**
     * A library photo's credit was corrected (called through
     * ImpSuite::photoCreditChanged after ImpPhoto::correctCredit writes it; no
     * access check). Every attachment made from the photo has its credit line
     * rewritten from the photos' own rows (creditLine). Then, one transaction
     * per item that is not Posted / Done:
     * - a social item's caption, and each channel caption not yet posted, has
     *   each line no attachment of the item carries any more swapped for the
     *   new lines (any new line still missing is appended);
     * - an item in Ready, Scheduled or Waiting for OK drops to Draft, since
     *   its image may show the old credit;
     * - when anything changed, the version is bumped and credit_corrected is
     *   logged (from / to when the status dropped).
     * A Posted / Done item keeps its caption and status; only its attachment
     * rows take the new credit line. → Assets, Items, Reset.
     */
    public function onPhotoCredit(int $photoId): array
    {
        $none = ['Assets' => 0, 'Items' => 0, 'Reset' => 0];
        if ($photoId <= 0) {
            return $this->ok($none);
        }
        $px = DB_PREFIX;
        $itemIds = array_map(
            static fn (array $r): int => (int) $r['imp_plan_item_id'],
            $this->rows(
                "SELECT DISTINCT a.imp_plan_item_id
                   FROM {$px}imp_plan_asset_photo ap
                   JOIN {$px}imp_plan_asset a ON a.imp_plan_asset_id = ap.imp_plan_asset_id
                  WHERE ap.imp_photo_id = :photo
                  ORDER BY a.imp_plan_item_id",
                ['photo' => $photoId]
            )
        );
        $out = $none;
        foreach ($itemIds as $itemId) {
            $this->db->BeginTrans();
            try {
                $r = $this->recreditItem($itemId, $photoId);
                if ($r === null || !$this->db->CommitTrans()) {
                    $this->db->RollbackTrans();
                    error_log('ImpPlanAsset::onPhotoCredit: item ' . $itemId . ' not updated for photo ' . $photoId);
                    continue;
                }
            } catch (Throwable $e) {
                $this->db->RollbackTrans();
                error_log('ImpPlanAsset::onPhotoCredit: item ' . $itemId . ': ' . $e->getMessage());
                continue;
            }
            $out['Assets'] += $r[0];
            $out['Items'] += $r[1] ? 1 : 0;
            $out['Reset'] += $r[2] ? 1 : 0;
        }
        return $this->ok($out);
    }

    /**
     * onPhotoCredit for one item, inside the caller's transaction. Null when a
     * write failed (the caller rolls back). → [assets rewritten, item
     * changed, item reset].
     *
     * @return array{0:int, 1:bool, 2:bool}|null
     */
    private function recreditItem(int $itemId, int $photoId): ?array
    {
        $px = DB_PREFIX;
        $item = $this->row("SELECT * FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $itemId]);
        if ($item === null) {
            return [0, false, false];
        }
        $assets = $this->rows(
            "SELECT imp_plan_asset_id, credit_line FROM {$px}imp_plan_asset WHERE imp_plan_item_id = :id ORDER BY imp_plan_asset_id",
            ['id' => $itemId]
        );
        $oldLines = [];
        $newLines = [];
        $carried = [];
        $rewritten = 0;
        foreach ($assets as $a) {
            $assetId = (int) $a['imp_plan_asset_id'];
            $old = (string) $a['credit_line'];
            $ids = array_map('intval', array_column($this->rows(
                "SELECT imp_photo_id FROM {$px}imp_plan_asset_photo WHERE imp_plan_asset_id = :id ORDER BY imp_photo_id",
                ['id' => $assetId]
            ), 'imp_photo_id'));
            $new = in_array($photoId, $ids, true) ? $this->creditLine($ids) : $old;
            foreach (self::lines($new) as $line) {
                $carried[$line] = true;
            }
            if ($new === $old) {
                continue;
            }
            if (!$this->exec(
                "UPDATE {$px}imp_plan_asset SET credit_line = :credit WHERE imp_plan_asset_id = :id",
                ['credit' => $new, 'id' => $assetId]
            )) {
                return null;
            }
            $rewritten++;
            $oldLines = array_merge($oldLines, self::lines($old));
            $newLines = array_merge($newLines, self::lines($new));
        }
        $status = (string) $item['status'];
        if (in_array($status, ImpPlanItem::LOCKED, true)) {
            return [$rewritten, false, false];
        }
        // Lines no attachment of this item carries any more; the new lines to put in their place.
        $removed = array_values(array_unique(array_filter($oldLines, static fn (string $l): bool => !isset($carried[$l]))));
        $added = array_values(array_unique($newLines));

        $changed = false;
        if ((string) $item['type'] === 'social' && ($removed !== [] || $added !== [])) {
            $caption = self::swapLines((string) $item['caption'], $removed, $added);
            if ($caption !== (string) $item['caption']) {
                $changed = true;
                if (!$this->exec(
                    "UPDATE {$px}imp_plan_item SET caption = :c WHERE imp_plan_item_id = :id",
                    ['c' => $caption, 'id' => $itemId]
                )) {
                    return null;
                }
            }
            foreach ($this->rows(
                "SELECT imp_plan_channel_id, caption_override FROM {$px}imp_plan_item_channel
                  WHERE imp_plan_item_id = :id AND caption_override <> '' AND state <> 'posted'",
                ['id' => $itemId]
            ) as $r) {
                $next = self::swapLines((string) $r['caption_override'], $removed, $added);
                if ($next === (string) $r['caption_override']) {
                    continue;
                }
                $changed = true;
                if (!$this->exec(
                    "UPDATE {$px}imp_plan_item_channel SET caption_override = :c
                      WHERE imp_plan_item_id = :id AND imp_plan_channel_id = :ch",
                    ['c' => $next, 'id' => $itemId, 'ch' => (int) $r['imp_plan_channel_id']]
                )) {
                    return null;
                }
            }
        }
        $reset = in_array($status, self::RESET_FROM, true);
        if (!$changed && !$reset) {
            return [$rewritten, false, false];
        }
        if (!$this->exec(
            "UPDATE {$px}imp_plan_item
                SET status = :st, version = version + 1, updated_by = :u_by, updated_at = :u_at
              WHERE imp_plan_item_id = :id",
            ['st' => $reset ? 'draft' : $status, 'u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s'), 'id' => $itemId]
        )) {
            return null;
        }
        $this->planLog('item', $itemId, 'credit_corrected', [
            'title' => (string) $item['title'], 'photo_id' => $photoId,
        ] + ($reset ? ['from' => $status, 'to' => 'draft'] : []), (int) $item['kingdom_id'], (int) $item['park_id']);
        return [$rewritten, true, $reset];
    }

    /**
     * The lazy pass for one scope (every Planner page; need view): assets of
     * a removed photo lose their files and are flagged gone, items with a
     * blocked asset in Ready, Scheduled or Waiting for OK drop to Draft, and
     * posted channels of items with a blocked asset that have not had their
     * takedown notice get it. A missed hook only delays the notice.
     * → Reset, Notified.
     */
    public function reconcile(int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $px = DB_PREFIX;
        [$where, $bind] = $p > 0 ? ['i.park_id = :p', ['p' => $p]] : ['i.kingdom_id = :k AND i.park_id = 0', ['k' => $k]];
        $keys = $this->markGone($this->rows(
            "SELECT DISTINCT a.imp_plan_asset_id, a.file_key
               FROM {$px}imp_plan_item i
               JOIN {$px}imp_plan_asset a ON a.imp_plan_item_id = i.imp_plan_item_id
               JOIN {$px}imp_plan_asset_photo ap ON ap.imp_plan_asset_id = a.imp_plan_asset_id
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id
              WHERE {$where} AND a.gone = 0
                AND (ph.imp_photo_id IS NULL OR ph.status = 'removed')",
            $bind
        ));
        $itemIds = array_map(
            static fn (array $r): int => (int) $r['imp_plan_item_id'],
            $this->rows(
                "SELECT DISTINCT i.imp_plan_item_id
                   FROM {$px}imp_plan_item i
                   JOIN {$px}imp_plan_asset a ON a.imp_plan_item_id = i.imp_plan_item_id
                  WHERE {$where}
                    AND (a.gone = 1 OR EXISTS (
                        SELECT 1 FROM {$px}imp_plan_asset_photo ap
                          LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id
                         WHERE ap.imp_plan_asset_id = a.imp_plan_asset_id
                           AND (ph.imp_photo_id IS NULL OR ph.status <> 'active')))
                  ORDER BY i.imp_plan_item_id",
                $bind
            )
        );
        [$reset, $notified] = $itemIds === [] ? [0, 0] : $this->propagate($itemIds);
        $this->deleteFiles($keys);
        return $this->ok(['Reset' => $reset, 'Notified' => $notified]);
    }

    /**
     * Delete the item's asset rows and their photo links; the stored files
     * are left for the caller to unlink (ImpPlanFile::delete) after its own
     * commit, so a rollback never leaves a row pointing at a missing file.
     * Opens no transaction of its own. No access check (ImpPlanItem::delete
     * has checked).
     *
     * @return array{Status:int, Error:string, FileKeys?:list<string>}
     */
    public function deleteForItem(int $itemId): array
    {
        if ($itemId <= 0) {
            return $this->ok(['FileKeys' => []]);
        }
        $px = DB_PREFIX;
        $keys = [];
        foreach ($this->rows(
            "SELECT file_key FROM {$px}imp_plan_asset WHERE imp_plan_item_id = :id AND file_key <> '' ORDER BY imp_plan_asset_id",
            ['id' => $itemId]
        ) as $r) {
            $keys[] = (string) $r['file_key'];
        }
        $ok = $this->exec(
            "DELETE ap FROM {$px}imp_plan_asset_photo ap
               JOIN {$px}imp_plan_asset a ON a.imp_plan_asset_id = ap.imp_plan_asset_id
              WHERE a.imp_plan_item_id = :id",
            ['id' => $itemId]
        ) && $this->exec("DELETE FROM {$px}imp_plan_asset WHERE imp_plan_item_id = :id", ['id' => $itemId]);
        if (!$ok) {
            return $this->fail("The item's attachments couldn't be removed. Please try again.");
        }
        return $this->ok(['FileKeys' => array_values(array_unique($keys))]);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * The item row when the actor may edit it and it is not Posted / Done,
     * else the refusal: [row, null] or [null, envelope]. Unknown item =
     * Status 1; no access = Status 3 (the scope gate's own refusal first).
     *
     * @return array{0: ?array, 1: ?array}
     */
    private function editableItem(int $itemId): array
    {
        $row = $itemId > 0
            ? $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id', ['id' => $itemId])
            : null;
        if ($row === null) {
            return [null, $this->fail('That item could not be found.')];
        }
        $gate = $this->need((int) $row['kingdom_id'], (int) $row['park_id']);
        if ((int) $gate['Status'] !== 0) {
            return [null, $gate];
        }
        if ($this->items()->accessFor($itemId, $this->actor) !== 'edit') {
            return [null, $this->denied('This item is private to its team.')];
        }
        if (in_array((string) $row['status'], ImpPlanItem::LOCKED, true)) {
            return [null, $this->fail(self::E_LOCKED)];
        }
        return [$row, null];
    }

    private function items(): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($this->actor);
        return $i;
    }

    /**
     * A saved design readable from [k,p] at exactly $rev: ['Name', 'PhotoIds']
     * (the design's own stored photos), or null — unknown, deleted, another
     * scope's or a different rev.
     *
     * @return array{Name:string, PhotoIds:list<int>}|null
     */
    private function savedDesign(int $designId, int $rev, int $k, int $p): ?array
    {
        if ($designId <= 0) {
            return null;
        }
        $d = new ImpDesign();
        $d->setActor($this->actor);
        $s = $d->summary($designId, $k, $p);
        if ($s === null || (string) $s['Status'] !== 'active' || (int) $s['Rev'] !== $rev) {
            return null;
        }
        return [
            'Name' => (string) $s['Name'],
            'PhotoIds' => array_values(array_map('intval', (array) $s['PhotoIds'])),
        ];
    }

    /** Every photo passes ImpPhoto::isVisible for [k,p] (active and placed there). */
    private function placeable(array $photoIds, int $k, int $p): bool
    {
        foreach ($photoIds as $id) {
            if (!Ork3::$Lib->impphoto->isVisible((int) $id, $k, $p)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Rule 4: "Photo: {credit}" for each credit-required photo, distinct lines
     * joined with "\n", from the photos' own rows. Never cut: a required
     * credit always reaches the stored line (the column is TEXT; the photo
     * count is capped at MAX_PHOTOS before this runs).
     */
    private function creditLine(array $photoIds): string
    {
        if ($photoIds === []) {
            return '';
        }
        $lines = [];
        foreach ($this->rows(
            'SELECT photographer_credit FROM ' . DB_PREFIX . 'imp_photo
              WHERE imp_photo_id IN (' . implode(',', array_map('intval', $photoIds)) . ') AND credit_required = 1
              ORDER BY imp_photo_id'
        ) as $r) {
            $credit = trim((string) $r['photographer_credit']);
            if ($credit !== '') {
                $lines['Photo: ' . $credit] = true;
            }
        }
        return implode("\n", array_keys($lines));
    }

    /**
     * Rule 6, inside the caller's transaction on a locked item row: for a
     * social item, each credit line not already in the caption is appended on
     * its own line, and likewise in every non-empty channel caption; the
     * version is bumped when anything changed. → [ok, added].
     *
     * @return array{0: bool, 1: bool}
     */
    private function appendCredit(array $item, string $credit): array
    {
        if ($credit === '' || (string) $item['type'] !== 'social') {
            return [true, false];
        }
        $px = DB_PREFIX;
        $itemId = (int) $item['imp_plan_item_id'];
        $lines = explode("\n", $credit);
        $ok = true;
        $added = false;
        $caption = self::withLines((string) $item['caption'], $lines);
        if ($caption !== (string) $item['caption']) {
            $added = true;
            $ok = $this->exec(
                "UPDATE {$px}imp_plan_item SET caption = :c WHERE imp_plan_item_id = :id",
                ['c' => $caption, 'id' => $itemId]
            );
        }
        foreach ($this->rows(
            "SELECT imp_plan_channel_id, caption_override FROM {$px}imp_plan_item_channel
              WHERE imp_plan_item_id = :id AND caption_override <> ''",
            ['id' => $itemId]
        ) as $r) {
            $next = self::withLines((string) $r['caption_override'], $lines);
            if ($ok && $next !== (string) $r['caption_override']) {
                $added = true;
                $ok = $this->exec(
                    "UPDATE {$px}imp_plan_item_channel SET caption_override = :c
                      WHERE imp_plan_item_id = :id AND imp_plan_channel_id = :ch",
                    ['c' => $next, 'id' => $itemId, 'ch' => (int) $r['imp_plan_channel_id']]
                );
            }
        }
        if ($ok && $added) {
            $ok = $this->exec(
                "UPDATE {$px}imp_plan_item SET version = version + 1, updated_by = :u_by, updated_at = :u_at
                  WHERE imp_plan_item_id = :id",
                ['u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s'), 'id' => $itemId]
            );
        }
        return [$ok, $added];
    }

    /** $text with each line it doesn't already contain appended on its own line. */
    private static function withLines(string $text, array $lines): string
    {
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || str_contains($text, $line)) {
                continue;
            }
            $text = rtrim($text) === '' ? $line : rtrim($text) . "\n" . $line;
        }
        return $text;
    }

    /**
     * $text with every line that reads (trimmed) as one of $removed taken out;
     * the $added lines it doesn't already contain go where the first removed
     * line was, else on their own lines at the end (withLines).
     */
    private static function swapLines(string $text, array $removed, array $added): string
    {
        if ($removed !== []) {
            $out = [];
            $put = false;
            foreach (explode("\n", $text) as $line) {
                if (!in_array(trim($line), $removed, true)) {
                    $out[] = $line;
                    continue;
                }
                if (!$put) {
                    foreach ($added as $new) {
                        if ($new !== '' && !str_contains($text, $new)) {
                            $out[] = $new;
                        }
                    }
                    $put = true;
                }
            }
            $text = implode("\n", $out);
        }
        return self::withLines($text, $added);
    }

    /** @return list<string> the non-empty trimmed lines of a stored credit line */
    private static function lines(string $credit): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $credit)), static fn (string $l): bool => $l !== ''));
    }

    /** Rule 1 for a new $kind asset on the item, not counting $exceptId; null when it fits. */
    private function countError(int $itemId, string $kind, int $exceptId): ?string
    {
        $images = $kind === 'image';
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_plan_asset
              WHERE imp_plan_item_id = :item AND imp_plan_asset_id <> :except AND kind ' . ($images ? "= 'image'" : "<> 'image'"),
            ['item' => $itemId, 'except' => $exceptId]
        );
        $n = $r === null ? 0 : (int) $r['n'];
        if ($images) {
            return $n >= self::MAX_IMAGES ? self::E_IMAGES : null;
        }
        return $n >= self::MAX_OTHER ? self::E_OTHER : null;
    }

    /** An asset row of this item, or null. */
    private function assetOf(int $assetId, int $itemId): ?array
    {
        return $this->row(
            'SELECT * FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_asset_id = :id AND imp_plan_item_id = :item',
            ['id' => $assetId, 'item' => $itemId]
        );
    }

    private function nextSort(int $itemId): int
    {
        $r = $this->row(
            'SELECT COALESCE(MAX(sort_order), 0) AS m FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_item_id = :item',
            ['item' => $itemId]
        );
        return ($r === null ? 0 : (int) $r['m']) + 1;
    }

    private function linkPhotos(int $assetId, array $photoIds): bool
    {
        foreach ($photoIds as $photoId) {
            if (!$this->exec(
                'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES (:a, :ph)',
                ['a' => $assetId, 'ph' => (int) $photoId]
            )) {
                return false;
            }
        }
        return true;
    }

    /** Delete an asset row and its photo links (no file). */
    private function deleteRow(int $assetId): bool
    {
        return $this->exec('DELETE FROM ' . DB_PREFIX . 'imp_plan_asset_photo WHERE imp_plan_asset_id = :id', ['id' => $assetId])
            && $this->exec('DELETE FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_asset_id = :id', ['id' => $assetId]);
    }

    /** The asset has a linked photo that is missing or not active. */
    private function isBlocked(int $assetId): bool
    {
        $px = DB_PREFIX;
        return $this->row(
            "SELECT 1 AS hit FROM {$px}imp_plan_asset_photo ap
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id
              WHERE ap.imp_plan_asset_id = :id AND (ph.imp_photo_id IS NULL OR ph.status <> 'active')
              LIMIT 1",
            ['id' => $assetId]
        ) !== null;
    }

    private function imageCount(int $itemId): int
    {
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . "imp_plan_asset WHERE imp_plan_item_id = :item AND kind = 'image'",
            ['item' => $itemId]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /** The item now passes ImpPlanItem::readyProblems (caption, and a usable image where a channel needs one). */
    private function readyOk(int $itemId): bool
    {
        $px = DB_PREFIX;
        $item = $this->row("SELECT caption, image_elsewhere FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id", ['id' => $itemId]);
        if ($item === null) {
            return false;
        }
        $platforms = array_map(
            static fn (array $r): string => (string) $r['platform'],
            $this->rows(
                "SELECT c.platform FROM {$px}imp_plan_item_channel ic
                   JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
                  WHERE ic.imp_plan_item_id = :id",
                ['id' => $itemId]
            )
        );
        $usable = 0;
        foreach ($this->forItem($itemId) as $a) {
            if ($a['Kind'] === 'image' && !$a['Blocked']) {
                $usable++;
            }
        }
        return ImpPlanItem::readyProblems((string) $item['caption'], $platforms, $usable, (int) $item['image_elsewhere'] === 1) === [];
    }

    /**
     * Flag the given assets gone (file_key emptied) and return their file
     * keys for deleteFiles() once the rows say so.
     *
     * @param list<array<string, mixed>> $assets rows with imp_plan_asset_id, file_key
     * @return list<string>
     */
    private function markGone(array $assets): array
    {
        $keys = [];
        foreach ($assets as $a) {
            $ok = $this->exec(
                "UPDATE " . DB_PREFIX . "imp_plan_asset SET gone = 1, file_key = '' WHERE imp_plan_asset_id = :id",
                ['id' => (int) $a['imp_plan_asset_id']]
            );
            if ($ok && (string) $a['file_key'] !== '') {
                $keys[] = (string) $a['file_key'];
            }
        }
        return $keys;
    }

    private function deleteFiles(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $files = new ImpPlanFile();
        foreach (array_unique($keys) as $key) {
            $files->delete($key);
        }
    }

    /**
     * Steps 2–3 for items that carry a blocked asset: reset the open ready
     * family to Draft, then the takedown notice for each posted channel that
     * has not had one. → [reset, notified].
     *
     * @param list<int> $itemIds
     * @return array{0:int, 1:int}
     */
    private function propagate(array $itemIds): array
    {
        $px = DB_PREFIX;
        $in = implode(',', array_map('intval', $itemIds));
        $family = "'" . implode("', '", self::RESET_FROM) . "'";
        $reset = 0;
        foreach ($this->rows(
            "SELECT imp_plan_item_id, kingdom_id, park_id, title, status
               FROM {$px}imp_plan_item
              WHERE imp_plan_item_id IN ({$in}) AND status IN ({$family})"
        ) as $r) {
            $itemId = (int) $r['imp_plan_item_id'];
            $ok = $this->exec(
                "UPDATE {$px}imp_plan_item
                    SET status = 'draft', version = version + 1, updated_by = :u_by, updated_at = :u_at
                  WHERE imp_plan_item_id = :id AND status IN ({$family})",
                ['u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s'), 'id' => $itemId]
            );
            if ($ok) {
                $reset++;
                $this->planLog('item', $itemId, 'takedown_reset', [
                    'title' => (string) $r['title'], 'from' => (string) $r['status'], 'to' => 'draft',
                ], (int) $r['kingdom_id'], (int) $r['park_id']);
            }
        }

        $reminder = new ImpPlanReminder();
        $reminder->setActor($this->actor);
        $notified = 0;
        foreach ($this->rows(
            "SELECT ic.imp_plan_item_id, ic.imp_plan_channel_id, ic.posted_by, ic.posted_at, ic.post_url,
                    c.name, i.kingdom_id, i.park_id
               FROM {$px}imp_plan_item_channel ic
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
               JOIN {$px}imp_plan_item i ON i.imp_plan_item_id = ic.imp_plan_item_id
               LEFT JOIN {$px}imp_plan_notice n
                      ON n.imp_plan_item_id = ic.imp_plan_item_id AND n.kind = 'takedown'
                     AND n.ref = ic.imp_plan_channel_id AND n.mundane_id = ic.posted_by
              WHERE ic.imp_plan_item_id IN ({$in}) AND ic.state = 'posted' AND ic.posted_by > 0
                AND n.imp_plan_notice_id IS NULL
              ORDER BY ic.imp_plan_item_id, ic.imp_plan_channel_id"
        ) as $r) {
            $itemId = (int) $r['imp_plan_item_id'];
            $ts = strtotime((string) $r['posted_at'] . ' UTC');
            $message = strtr(self::TAKEDOWN_COPY, [
                '{channel}' => (string) $r['name'],
                '{date}' => $ts === false ? substr((string) $r['posted_at'], 0, 10) : gmdate('j M Y', $ts),
            ]);
            $link = $this->httpUrl((string) $r['post_url'], self::LINK_MAX);
            if ($link === '') {
                $link = ImpSuite::publicUrl(
                    'ImpPlan/item/' . ImpAccess::scopeToken((int) $r['kingdom_id'], (int) $r['park_id']) . '&id=' . $itemId
                );
            }
            if ($reminder->notifyOnce($itemId, 'takedown', (int) $r['imp_plan_channel_id'], (int) $r['posted_by'], $message, $link)) {
                $notified++;
            }
        }
        return [$reset, $notified + $this->notifySenders($itemIds, $reminder)];
    }

    /**
     * Zapier and Make sends stay pending until a person marks them posted, so
     * a post can be up on a channel that isn't marked. Tell whoever sent an
     * image that is now blocked, once per channel. → how many were told.
     *
     * @param list<int> $itemIds
     */
    private function notifySenders(array $itemIds, ImpPlanReminder $reminder): int
    {
        $px = DB_PREFIX;
        $told = 0;
        foreach ($itemIds as $itemId) {
            $blocked = [];
            foreach ($this->forItem((int) $itemId) as $a) {
                if ($a['Blocked']) {
                    $blocked[] = (int) $a['AssetId'];
                }
            }
            if ($blocked === []) {
                continue;
            }
            foreach ($this->rows(
                "SELECT s.imp_plan_channel_id, s.sent_by, MAX(s.sent_at) AS sent_at, c.name, i.kingdom_id, i.park_id
                   FROM {$px}imp_plan_send s
                   JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = s.imp_plan_channel_id
                   JOIN {$px}imp_plan_item i ON i.imp_plan_item_id = s.imp_plan_item_id
                   LEFT JOIN {$px}imp_plan_item_channel ic
                          ON ic.imp_plan_item_id = s.imp_plan_item_id AND ic.imp_plan_channel_id = s.imp_plan_channel_id
                  WHERE s.imp_plan_item_id = :id AND s.imp_plan_asset_id IN (" . implode(',', $blocked) . ")
                    AND s.state IN ('sending', 'sent', 'unknown') AND s.sent_by > 0
                    AND (ic.state IS NULL OR ic.state <> 'posted')
                  GROUP BY s.imp_plan_channel_id, s.sent_by, c.name, i.kingdom_id, i.park_id",
                ['id' => (int) $itemId]
            ) as $r) {
                $message = strtr(self::TAKEDOWN_SENT_COPY, [
                    '{channel}' => (string) $r['name'],
                    '{date}' => gmdate('j M Y', (int) strtotime($r['sent_at'] . ' UTC')),
                ]);
                $link = ImpSuite::publicUrl(
                    'ImpPlan/item/' . ImpAccess::scopeToken((int) $r['kingdom_id'], (int) $r['park_id']) . '&id=' . (int) $itemId
                );
                if ($reminder->notifyOnce((int) $itemId, 'takedown', (int) $r['imp_plan_channel_id'], (int) $r['sent_by'], $message, $link)) {
                    $told++;
                }
            }
        }
        return $told;
    }

    /**
     * Reinstatement: drop the takedown ledger rows of the items that no
     * longer carry a blocked asset, so a later takedown notifies again.
     *
     * @param list<int> $itemIds
     */
    private function clearTakedownLedger(array $itemIds): void
    {
        foreach ($itemIds as $itemId) {
            $stillBlocked = false;
            foreach ($this->forItem($itemId) as $a) {
                if ($a['Blocked']) {
                    $stillBlocked = true;
                    break;
                }
            }
            if (!$stillBlocked) {
                $this->exec(
                    'DELETE FROM ' . DB_PREFIX . "imp_plan_notice WHERE imp_plan_item_id = :id AND kind = 'takedown'",
                    ['id' => $itemId]
                );
            }
        }
    }

    /**
     * Positive, distinct photo ids in input order; null when more than
     * MAX_PHOTOS were sent.
     *
     * @return list<int>|null
     */
    private static function idList($in): ?array
    {
        $out = [];
        foreach (is_array($in) ? $in : [] as $v) {
            $id = is_numeric($v) ? (int) $v : 0;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        return count($out) > self::MAX_PHOTOS ? null : array_values($out);
    }

    /** @return list<int> the sorted union of two id lists */
    private static function union(array $a, array $b): array
    {
        $ids = array_values(array_unique(array_map('intval', array_merge($a, $b))));
        sort($ids);
        return array_values(array_filter($ids, static fn (int $i): bool => $i > 0));
    }

    /** A size or format key: [a-z0-9_], at most 24; anything else is ''. */
    private static function key(string $s): string
    {
        $s = trim($s);
        return preg_match('/^[a-z0-9_]{1,24}$/', $s) === 1 ? $s : '';
    }

    /** A file-name slug of the item title; 'attachment' when nothing is left. */
    private static function slug(string $title): string
    {
        $s = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $title), '-'));
        $s = trim(substr($s, 0, 60), '-');
        return $s === '' ? 'attachment' : $s;
    }
}
