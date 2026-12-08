<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner attachments (planner-design §5.4): the images, PDFs and
 * Print Studio design references on a plan item, and (later) takedown
 * propagation.
 *
 * An attachment remembers the library photos it was made from
 * (ork_imp_plan_asset_photo). Its availability is derived, never stored
 * (Ruling A5): an asset is Blocked when it is flagged gone or any of those
 * photos is missing or not 'active'.
 *
 * First pass (Task 46): forItem() for ImpPlanItem::get and deleteForItem() for
 * ImpPlanItem::delete. Attaching, serving, copying and the takedown hooks
 * arrive with Task 55.
 */
class ImpPlanAsset
{
    use ImpPlanBase;

    /** Image attachments per item (PL-M6). */
    public const MAX_IMAGES = 10;

    /** PDF and design attachments per item. */
    public const MAX_OTHER = 5;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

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
}
