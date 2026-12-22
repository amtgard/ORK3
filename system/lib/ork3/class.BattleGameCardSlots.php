<?php

/**
 * BattleGameCardSlots — CA-01's one server slot: a "Game card" link among the game page's action buttons (slot game_view_actions).
 * Cuttable with CA-01: BattleGameFeatures::slots() names it only inside the CA-01 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameCardSlots
{
    /** @param array $ctx {game: the BattleGame::get payload, uid: int, slug: ?string the share slug this visit presented} */
    public static function actions(array $ctx): string
    {
        $g = (array) ($ctx['game'] ?? []);
        $id = (int) ($g['id'] ?? 0);
        if ($id <= 0) {
            return '';
        }
        $slug = !empty($g['via_slug']) && is_string($ctx['slug'] ?? null) && preg_match('/^[a-z0-9]{16}$/', $ctx['slug']) ? $ctx['slug'] : null;
        $href = UIR . 'BattleGameX/card/' . ($slug !== null ? 's/' . $slug : $id);
        return "\t\t\t\t" . '<a class="bgl-btn" id="bgl-card-link" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"><i class="fas fa-id-card" aria-hidden="true"></i> Game card</a>' . "\n";
    }
}
