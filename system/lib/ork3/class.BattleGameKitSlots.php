<?php

/**
 * BattleGameKitSlots — CA-09's server slot: under the game page's props, "Your park can run this" or a bring list, from the signed-in
 * viewer's home park kit (game_view_props), with "Enough for up to N players" when the kit limits the headcount. The suggestions panel part (pre-ticking "Props we have") is battlegame-x-kit.js.
 * Cuttable with CA-09: BattleGameFeatures::slots() names it only inside the CA-09 block.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameKitSlots
{
    private static function h($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** The most players the game takes: its derived total maximum, else players_max; 0 when it names none. */
    private static function gameMax(array $game): int
    {
        $max = (int) (((array) ($game['totals'] ?? []))['max'] ?? 0);
        return $max > 0 ? $max : (int) (((array) ($game['core'] ?? []))['players_max'] ?? 0);
    }

    /** @param array $ctx {game: the BattleGame::get payload, uid: int, slug: ?string} */
    public static function props(array $ctx): string
    {
        $uid = (int) ($ctx['uid'] ?? 0);
        $c   = (new BattleGameKit())->check($uid, (array) ($ctx['game'] ?? []));
        if ($c === null) {
            return '';
        }
        $link = '<a href="' . self::h(UIR . 'BattleGameX/kit/' . (int) $c['park_id']) . '">' . self::h($c['park_name']) . ' kit</a>';
        $o = "\t\t" . '<section class="bgl-section bgx-kit-check" id="bgx-kit-check">' . "\n";
        $max    = self::gameMax((array) ($ctx['game'] ?? []));
        $enough = isset($c['enough_for']) ? (int) $c['enough_for'] : null;
        $upTo   = $enough !== null && $enough > 0 ? 'Enough for up to ' . $enough . ' player' . ($enough === 1 ? '' : 's') : '';
        // Review head-reeve-11: when the kit covers fewer players than the game takes, "can run this" would promise too much.
        $short  = $upTo !== '' && $max > 0 && $enough < $max;
        $takes  = $short ? ' This game takes up to ' . $max . '.' : '';
        if (!$c['missing']) {
            if ($short) {
                return $o . "\t\t\t" . '<p class="bgx-kit-ok bgx-kit-enough"><strong>' . $upTo . '</strong> with its kit.' . $takes . ' (' . $link . ')</p>' . "\n\t\t" . '</section>' . "\n";
            }
            $o .= "\t\t\t" . '<p class="bgx-kit-ok"><strong>Your park can run this</strong> with its kit. (' . $link . ')</p>' . "\n";
            if ($upTo !== '') {
                $o .= "\t\t\t" . '<p class="bgx-kit-enough">' . $upTo . '.</p>' . "\n";
            }
            return $o . "\t\t" . '</section>' . "\n";
        }
        if (!$c['ok']) {
            $head = 'Bring';
        } elseif ($short) {
            $head = $upTo . ' with substitutes';
        } else {
            $head = 'Your park can run this with substitutes';
        }
        $o .= "\t\t\t" . '<p class="' . ($c['ok'] ? 'bgx-kit-ok' : 'bgx-kit-bring') . '"><strong>' . $head . '</strong>' . ($c['ok'] ? $takes : '') . ' (' . $link . ')</p>' . "\n";
        if (!$c['ok'] && $upTo !== '') {
            $o .= "\t\t\t" . '<p class="bgx-kit-enough">The kit has ' . lcfirst($upTo) . '.' . $takes . '</p>' . "\n";
        }
        $o .= "\t\t\t" . '<ul class="bgx-kit-list">' . "\n";
        foreach ($c['missing'] as $m) {
            $line = $m['label'] . ': need ' . (int) $m['need'] . ', the kit has ' . (int) $m['have'];
            if ($m['substitute'] !== '') {
                $line .= '. Instead: ' . $m['substitute'];
            }
            $o .= "\t\t\t\t" . '<li>' . self::h($line) . '</li>' . "\n";
        }
        return $o . "\t\t\t" . '</ul>' . "\n\t\t" . '</section>' . "\n";
    }
}
