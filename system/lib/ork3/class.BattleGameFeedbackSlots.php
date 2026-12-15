<?php

/**
 * BattleGameFeedbackSlots — CA-07's one server slot: the aggregate line beside the play counts (game_view_stats), from 3 plays with
 * feedback up. The four taps after "We played this" are drawn by battlegame-x-feedback.js (the client slot play_logged in the suggestions
 * panel; on the game page the script notices a successful play_log). Cuttable with CA-07: BattleGameFeatures names it only in its block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameFeedbackSlots
{
    /** @param array $ctx {game: the BattleGame::get payload (the viewer may see it), uid: int, slug: ?string} */
    public static function stats(array $ctx): string
    {
        $id = (int) (((array) ($ctx['game'] ?? []))['id'] ?? 0);
        if ($id <= 0) {
            return '';
        }
        $s = (new BattleGameFeedback())->summary($id);
        $line = (string) ($s['line'] ?? '');
        return $line === '' ? '' : "\t\t\t" . '<p class="bgl-hint bgx-fb-line" id="bgx-fb-line">' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</p>' . "\n";
    }
}
