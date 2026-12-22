<?php

/**
 * BattleGameHintsSlots — CA-08's server slots: "Design notes" on the game page (game_view_notes; the hints come from the fields the
 * reader may already see) and the live panel's container on the edit page (game_edit_side; battlegame-x-hints.js fills it as the
 * form changes). Cuttable with CA-08: BattleGameFeatures::slots() names these only inside the CA-08 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameHintsSlots
{
    /** @param array $ctx {game: the BattleGame::get payload, uid: int, slug: ?string} */
    public static function notes(array $ctx): string
    {
        $g = (array) ($ctx['game'] ?? []);
        if ((int) ($g['id'] ?? 0) <= 0) {
            return '';
        }
        $hints = BattleGameHints::for($g);
        if (!$hints) {
            return '';
        }
        $o  = "\t\t" . '<section class="bgl-section bgx-hints" id="bgx-hints"><h2>Design notes</h2>' . "\n";
        $o .= "\t\t\t" . '<ul class="bgx-hints-list">' . "\n";
        foreach ($hints as $h) {
            $o .= "\t\t\t\t" . '<li data-code="' . htmlspecialchars($h['code'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($h['text'], ENT_QUOTES, 'UTF-8') . '</li>' . "\n";
        }
        $o .= "\t\t\t" . '</ul>' . "\n";
        $o .= "\t\t\t" . '<p class="bgl-muted">Worked out automatically from the fields above. Advisory only.</p>' . "\n";
        return $o . "\t\t" . '</section>' . "\n";
    }

    /** @param array $ctx {game: the edit page's game config or null, uid: int} */
    public static function side(array $ctx): string
    {
        if ((int) ($ctx['uid'] ?? 0) <= 0) {
            return '';
        }
        return "\t\t" . '<aside class="bgx-hints-side" id="bgx-hints-side" aria-label="Design hints">' . "\n"
            . "\t\t\t" . '<h2>Design hints</h2>' . "\n"
            . "\t\t\t" . '<ul class="bgx-hints-list" id="bgx-hints-list" aria-live="polite"></ul>' . "\n"
            . "\t\t\t" . '<p class="bgl-muted" id="bgx-hints-note">Nothing to flag yet. These update as you type and never stop a save.</p>' . "\n"
            . "\t\t" . '</aside>' . "\n";
    }
}
