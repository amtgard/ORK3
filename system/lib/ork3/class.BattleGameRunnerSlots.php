<?php

/**
 * BattleGameRunnerSlots — CA-04's two server slots: the game page's primary "Run this game" link (game_view_primary) and the "Run"
 * link on each library card (library_card_actions). A modifier is not a game to run, so neither prints for one.
 * Cuttable with CA-04: BattleGameFeatures::slots() names them only inside the CA-04 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameRunnerSlots
{
    private const ICON = '<i class="fas fa-stopwatch" aria-hidden="true"></i>';

    /** @param array $ctx {game: the BattleGame::get payload, uid: int, slug: ?string the share slug this visit presented} */
    public static function primary(array $ctx): string
    {
        $g  = (array) ($ctx['game'] ?? []);
        $id = (int) ($g['id'] ?? 0);
        if ($id <= 0 || !empty(((array) ($g['core'] ?? []))['is_modifier'])) {
            return '';
        }
        $slug = !empty($g['via_slug']) && is_string($ctx['slug'] ?? null) && preg_match('/^[a-z0-9]{16}$/', $ctx['slug']) ? $ctx['slug'] : null;
        $href = UIR . 'BattleGameX/run/' . ($slug !== null ? 's/' . $slug : $id);
        return "\t\t\t\t" . '<a class="bgl-btn bgl-btn-primary" id="bgx-run-link" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . self::ICON . ' Run this game</a>' . "\n";
    }

    /** @param array $ctx {game: {id: int, is_modifier: bool}, uid: int, scope, filters, route} */
    public static function card(array $ctx): string
    {
        $g  = (array) ($ctx['game'] ?? []);
        $id = (int) ($g['id'] ?? 0);
        if ($id <= 0 || !empty($g['is_modifier'])) {
            return '';
        }
        return '<a class="bgl-btn bgl-btn-primary bgl-card-run" href="' . htmlspecialchars(UIR . 'BattleGameX/run/' . $id, ENT_QUOTES, 'UTF-8') . '">' . self::ICON . ' <span>Run</span></a>';
    }
}
