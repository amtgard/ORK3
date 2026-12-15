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
    // ---- end CA-01 ----

    // ---- CA-02 narrate ----
    public function pitch_get(int $uid, int $gameId, ?string $slug): array
    {
        return (new BattleGamePitch())->get($gameId, $uid, $slug);
    }

    public function pitch_save(int $uid, int $gameId, string $pitchMd, string $teachMd, bool $reset): array
    {
        return (new BattleGamePitch())->save($uid, $gameId, $pitchMd, $teachMd, $reset);
    }
    // ---- end CA-02 ----

    // ---- CA-03 random ----
    public function random(array $viewer, string $mode, array $input, array $exclude): array
    {
        return BattleGameRandom::draw($viewer, $mode, $input, $exclude, static fn(int $max): int => random_int(0, $max - 1));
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
}
