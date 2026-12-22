<?php

/**
 * Model_BattleGameX — the creative additions' model (phase 9). Thin snake_case delegates, one delimited group per addition
 * ("---- CA-nn ... ---- end CA-nn ----"); this is the ONLY place under orkui/ that instantiates an addition's domain class, so
 * cutting an addition never edits a core file.
 *
 * Model::__construct looks for class.BattleGameX.php, which does not exist, so no APIModel is created and Model::__call must
 * never be relied on: call only the explicit delegates below.
 */
class Model_BattleGameX extends Model
{
    /** Whether an addition (card, narrate, random, runner, plan, ...) is switched on. */
    public function on(string $name): bool
    {
        return BattleGameFeatures::on($name);
    }

    // ---- CA-01 card ----
    /** The card page's data (BattleGameCard::forPage); a QR of the share link is drawn only for a link holder or the owner. */
    public function card_page(int $id, int $uid, ?string $slug, string $mode, int $layoutId): array
    {
        return BattleGameCard::forPage($id, $uid, $slug, $mode, $layoutId, UIR);
    }

    /** The card's front (objective, teams, lives, respawn, refresh, win, zones, chants and whatever the card adds) as plain text, for the runner's quick reference. */
    public function card_front(array $game, string $mode): array
    {
        return BattleGameCard::build($game, $mode)['front'];
    }
    // ---- end CA-01 ----

    // ---- CA-02 narrate ----
    public function pitch_get(int $uid, int $gameId, ?string $slug): array
    {
        return (new BattleGamePitch())->get($gameId, $uid, $slug);
    }

    /** $token: the version the page read (optional); BattleGamePitch::save answers a stale one with Stale. */
    public function pitch_save(int $uid, int $gameId, string $pitchMd, string $teachMd, bool $reset, ?string $token = null): array
    {
        return (new BattleGamePitch())->save($uid, $gameId, $pitchMd, $teachMd, $reset, $token);
    }
    // ---- end CA-02 ----

    // ---- CA-03 random ----
    public function random(array $viewer, string $mode, array $input, array $exclude): array
    {
        return BattleGameRandom::draw($viewer, $mode, $input, $exclude, static fn (int $max): int => random_int(0, $max - 1));
    }
    // ---- end CA-03 ----

    // ---- CA-04 runner ----
    // ---- end CA-04 ----

    // ---- CA-05 plan ----
    public function plan_list(int $uid): array
    {
        return (new BattleGamePlan())->listFor($uid);
    }

    public function plan_get(int $uid, int $planId): array
    {
        return (new BattleGamePlan())->get($planId, $uid);
    }

    public function plan_fill(int $uid, int $n, int $parkId, ?string $date, int $planId): array
    {
        return (new BattleGamePlan())->fill($uid, $n, $parkId, $date, $planId);
    }

    public function plan_create(int $uid, string $title, int $parkId, ?string $date, bool $shared): array
    {
        return (new BattleGamePlan())->create($uid, $title, $parkId, $date, $shared);
    }

    public function plan_update(int $uid, int $planId, string $title, int $parkId, ?string $date, bool $shared): array
    {
        return (new BattleGamePlan())->update($uid, $planId, $title, $parkId, $date, $shared);
    }

    public function plan_delete(int $uid, int $planId): array
    {
        return (new BattleGamePlan())->delete($uid, $planId);
    }

    public function plan_items_save(int $uid, int $planId, array $items): array
    {
        return (new BattleGamePlan())->itemsSave($uid, $planId, $items);
    }

    /** The plan page's server-side data: the caller's parks, and the plan (or list) payload. */
    public function plan_parks(int $uid): array
    {
        return (new BattleGamePlay())->parksFor($uid);
    }
    // ---- end CA-05 ----

    // ---- CA-06 collections ----
    public function collection_list(int $uid, string $tab, int $offset): array
    {
        return (new BattleGameCollection())->listFor($uid, $tab, $offset);
    }

    public function collection_get(int $uid, int $id, ?string $slug): array
    {
        return (new BattleGameCollection())->get($id, $uid, $slug);
    }

    public function collection_create(int $uid, string $title, string $description): array
    {
        return (new BattleGameCollection())->create($uid, $title, $description);
    }

    public function collection_update(int $uid, int $id, string $title, string $description): array
    {
        return (new BattleGameCollection())->update($uid, $id, $title, $description);
    }

    public function collection_visibility(int $uid, int $id, string $visibility): array
    {
        return (new BattleGameCollection())->setVisibility($uid, $id, $visibility);
    }

    public function collection_share_link(int $uid, int $id, string $mode): array
    {
        return (new BattleGameCollection())->setShareLink($uid, $id, $mode);
    }

    public function collection_items_save(int $uid, int $id, array $items): array
    {
        return (new BattleGameCollection())->itemsSave($uid, $id, $items);
    }

    public function collection_add(int $uid, int $id, int $gameId): array
    {
        return (new BattleGameCollection())->add($uid, $id, $gameId);
    }

    public function collection_delete(int $uid, int $id): array
    {
        return (new BattleGameCollection())->delete($uid, $id);
    }

    public function collection_remove(int $uid, int $id): array
    {
        return (new BattleGameCollection())->remove($uid, $id);
    }
    // ---- end CA-06 ----

    // ---- CA-07 feedback ----
    public function feedback_save(int $uid, int $playId, array $f): array
    {
        return (new BattleGameFeedback())->save($uid, $playId, $f);
    }

    public function feedback_mine(int $uid, int $playId): array
    {
        return (new BattleGameFeedback())->mine($uid, $playId);
    }

    public function feedback_summary(int $uid, int $gameId, ?string $slug): array
    {
        return (new BattleGameFeedback())->summaryFor($gameId, $uid, $slug);
    }
    // ---- end CA-07 ----

    // ---- CA-08 hints ----
    /** @return list<array{code: string, text: string}> */
    public function hints(array $game): array
    {
        return BattleGameHints::for($game);
    }
    // ---- end CA-08 ----

    // ---- CA-09 kit ----
    public function kit_get(int $uid, int $parkId): array
    {
        return (new BattleGameKit())->get($uid, $parkId);
    }

    /** $token: the version the page read (optional); BattleGameKit::save answers a stale one with Stale. */
    public function kit_save(int $uid, int $parkId, array $items, ?string $token = null): array
    {
        return (new BattleGameKit())->save($uid, $parkId, $items, $token);
    }
    // ---- end CA-09 ----

    // ---- CA-10 export ----
    public function export_get(int $gameId, int $uid, ?string $slug, string $format): array
    {
        return BattleGameExport::build($gameId, $uid, $slug, $format);
    }
    // ---- end CA-10 ----
}
