<?php

/**
 * BattleGamePlanSlots — CA-05's one server slot: an "Add to plan" button among the game page's action buttons (game_view_actions),
 * for signed-in visitors only. The picker itself is drawn by battlegame-x-plan.js.
 * Cuttable with CA-05: BattleGameFeatures::slots() names it only inside the CA-05 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGamePlanSlots
{
    /** @param array $ctx {game: the BattleGame::get payload, uid: int, slug: ?string} */
    public static function actions(array $ctx): string
    {
        $id = (int) (((array) ($ctx['game'] ?? []))['id'] ?? 0);
        if ($id <= 0 || (int) ($ctx['uid'] ?? 0) <= 0) {
            return '';
        }
        return "\t\t\t\t" . '<button type="button" class="bgl-btn" id="bgx-plan-add" data-game="' . $id . '"><i class="fas fa-clipboard-list" aria-hidden="true"></i> Add to plan</button>' . "\n";
    }

    /** The plans entry of the module navigation (signed-in viewers). @param array $ctx {uid, section, exact, park_id} */
    public static function nav(array $ctx): string
    {
        return (int) ($ctx['uid'] ?? 0) > 0 ? BattleGameFeatures::navLink($ctx, 'plans', 'Plans', 'BattleGameX/plans') : '';
    }
}
