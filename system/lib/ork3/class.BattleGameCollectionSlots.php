<?php

/**
 * BattleGameCollectionSlots — CA-06's server slots: the "Collections" entry of the module navigation (library_nav) and an "Add to collection"
 * button among the game page's actions (game_view_actions, signed-in visitors). The picker is drawn by battlegame-x-collections.js.
 * Cuttable with CA-06: BattleGameFeatures::slots() names these only inside the CA-06 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameCollectionSlots
{
    /** The Collections entry of the module navigation; public collections are open to everyone. @param array $ctx {uid, section, exact, park_id} */
    public static function nav(array $ctx): string
    {
        return BattleGameFeatures::navLink($ctx, 'collections', 'Collections', 'BattleGameX/collections');
    }

    /** @param array $ctx {game: the BattleGame::get payload, uid: int, slug: ?string} */
    public static function actions(array $ctx): string
    {
        $id = (int) (((array) ($ctx['game'] ?? []))['id'] ?? 0);
        if ($id <= 0 || (int) ($ctx['uid'] ?? 0) <= 0) {
            return '';
        }
        return "\t\t\t\t" . '<button type="button" class="bgl-btn" id="bgx-col-add" data-game="' . $id . '"><i class="fas fa-layer-group" aria-hidden="true"></i> Add to collection</button>' . "\n";
    }
}
