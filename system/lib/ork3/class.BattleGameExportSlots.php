<?php

/**
 * BattleGameExportSlots — CA-10's one server slot: an "Export" menu among the game page's action buttons (game_view_actions). Plain
 * links to the download route inside a <details>, so it needs no script. Print to PDF is the browser's print of the game card (CA-01).
 * Cuttable with CA-10: BattleGameFeatures::slots() names it only inside the CA-10 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameExportSlots
{
    /** @param array $ctx {game: the BattleGame::get payload, uid: int, slug: ?string the share slug this visit presented} */
    public static function actions(array $ctx): string
    {
        $g  = (array) ($ctx['game'] ?? []);
        $id = (int) ($g['id'] ?? 0);
        if ($id <= 0) {
            return '';
        }
        $slug = !empty($g['via_slug']) && is_string($ctx['slug'] ?? null) && preg_match('/^[a-z0-9]{16}$/', $ctx['slug']) ? $ctx['slug'] : null;
        $base = UIR . 'BattleGameX/export/' . ($slug !== null ? 's/' . $slug : $id) . '/';
        $o = "\t\t\t\t" . '<details class="bgx-export" id="bgx-export"><summary class="bgl-btn"><i class="fas fa-download" aria-hidden="true"></i> Export</summary>' . "\n";
        $o .= "\t\t\t\t\t" . '<ul class="bgx-export-list">' . "\n";
        foreach (['md' => 'Markdown (.md)', 'json' => 'JSON (.json)', 'easygard' => 'Plain text (.txt)'] as $f => $label) {
            $o .= "\t\t\t\t\t\t" . '<li><a href="' . htmlspecialchars($base . $f, ENT_QUOTES, 'UTF-8') . '" download>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></li>' . "\n";
        }
        return $o . "\t\t\t\t\t" . '</ul>' . "\n\t\t\t\t" . '</details>' . "\n";
    }
}
