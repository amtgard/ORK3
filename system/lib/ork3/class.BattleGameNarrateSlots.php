<?php

/**
 * BattleGameNarrateSlots — CA-02's server slots. `top` (game_view_top) prints the "In short" box: the automatic summary as plain
 * escaped text, plus an empty container that battlegame-x-narrate.js fills with the author's own text (Markdown HTML is only ever
 * inserted after DOMPurify, as on every other page of the library). `edit` (game_edit_extra) prints the author's editor.
 * Cuttable with CA-02: BattleGameFeatures::slots() names these only inside the CA-02 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameNarrateSlots
{
    private static function h($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** @param array $ctx {game: BattleGame::get payload, uid: int, slug: ?string} */
    public static function top(array $ctx): string
    {
        $g  = (array) ($ctx['game'] ?? []);
        $id = (int) ($g['id'] ?? 0);
        if ($id <= 0) {
            return '';
        }
        $has  = (new BattleGamePitch())->exists($id);
        $auto = BattleGameNarrator::pitch($g);
        if (!$has && $auto === '') {
            return '';
        }
        $slug = is_string($ctx['slug'] ?? null) && preg_match('/^[a-z0-9]{16}$/', $ctx['slug']) ? $ctx['slug'] : '';
        $o  = "\t\t" . '<section class="bgl-section bgx-pitch" id="bgx-pitch" data-game="' . $id . '" data-slug="' . self::h($slug) . '" data-has="' . ($has ? '1' : '0') . '">' . "\n";
        $o .= "\t\t\t" . '<h2>In short</h2>' . "\n";
        $o .= "\t\t\t" . '<p class="bgx-pitch-text">' . self::h($auto) . '</p>' . "\n";
        $o .= "\t\t\t" . '<p class="bgl-muted bgx-pitch-auto">Written automatically from the game\'s fields.</p>' . "\n";
        $o .= "\t\t\t" . '<div class="bgx-pitch-md" hidden></div>' . "\n";
        $o .= "\t\t\t" . '<details class="bgx-teach" hidden><summary>How to teach it</summary><div class="bgx-teach-md"></div></details>' . "\n";
        return $o . "\t\t" . '</section>' . "\n";
    }

    /** @param array $ctx {game: the edit page's game config (id) or null, uid: int} */
    public static function edit(array $ctx): string
    {
        $g  = (array) ($ctx['game'] ?? []);
        $id = (int) ($g['id'] ?? 0);
        if ($id <= 0) {
            return '';
        }
        $o  = "\t" . '<section class="bgl-section bgx-pitch-edit" id="bgx-pitch-edit" data-game="' . $id . '">' . "\n";
        $o .= "\t\t" . '<h2>In short and how to teach it</h2>' . "\n";
        $o .= "\t\t" . '<p class="bgl-muted">The game page shows a summary written automatically from your fields. Write your own here to replace it.</p>' . "\n";
        $o .= "\t\t" . '<label for="bgx-pitch-md">Your summary (Markdown)</label>' . "\n";
        $o .= "\t\t" . '<textarea id="bgx-pitch-md" rows="4" maxlength="5000"></textarea>' . "\n";
        $o .= "\t\t" . '<label for="bgx-teach-md">How to teach it (Markdown)</label>' . "\n";
        $o .= "\t\t" . '<textarea id="bgx-teach-md" rows="4" maxlength="5000"></textarea>' . "\n";
        $o .= "\t\t" . '<p class="bgx-pitch-auto-preview bgl-muted" id="bgx-pitch-preview"></p>' . "\n";
        $o .= "\t\t" . '<div class="bgx-pitch-buttons"><button type="button" class="bgl-btn bgl-btn-primary" id="bgx-pitch-save">Save summary</button> '
            . '<button type="button" class="bgl-btn" id="bgx-pitch-reset">Reset to automatic</button> <span class="bgl-muted" id="bgx-pitch-status" role="status"></span></div>' . "\n";
        return $o . "\t" . '</section>' . "\n";
    }
}
