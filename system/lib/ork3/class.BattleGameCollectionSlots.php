<?php

/**
 * BattleGameCollectionSlots — CA-06's server slots: a "Collections" link under the library's tabs (library_tabs) and an "Add to collection"
 * button among the game page's actions (game_view_actions, signed-in visitors). The picker is drawn by battlegame-x-collections.js.
 * Cuttable with CA-06: BattleGameFeatures::slots() names these only inside the CA-06 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameCollectionSlots
{
    /** @param array $ctx {scope, filters, uid, route} */
    public static function tabs(array $ctx): string
    {
        return "\t" . '<p class="bgl-hint bgx-col-link"><a class="bgl-btn" href="' . htmlspecialchars(UIR . 'BattleGameX/collections', ENT_QUOTES, 'UTF-8')
            . '"><i class="fas fa-layer-group" aria-hidden="true"></i> Collections</a></p>' . "\n";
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
